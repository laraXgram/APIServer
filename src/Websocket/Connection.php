<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

use LaraGram\Log\LoggerInterface;
use LaraGram\Server\Http\HttpInboundConnection;
use Swoole\Timer;

/**
 * The WebSocket protocol on an accepted connection after the opening
 * handshake: decodes the client's frames, answers control frames and runs
 * the closing handshake. What the messages mean is up to the handler.
 *
 * Frames written before the handshake response is sent wait for it, so the
 * handler can be attached while the upgrade request is still being answered.
 */
final class Connection
{
    /** The largest text message: as large as the parameters of an HTTP request. */
    public const MAX_TEXT_SIZE = 1 << 20;

    /** Close code of a connection that ended without a closing handshake (RFC 6455 7.1.5). */
    public const CLOSE_ABNORMAL = 1006;

    /** How long a closing handshake waits for the client's close frame, in milliseconds. */
    private const CLOSE_TIMEOUT = 1000;

    private FrameReader $reader;

    private ?Handler $handler = null;

    private bool $open = false;

    /** A close frame was sent or received: nothing else may follow it. */
    private bool $closing = false;

    private bool $closed = false;

    /** Set when the client broke the protocol: what it sends after that is dropped. */
    private bool $ignoreInput = false;

    private string $pendingOutput = '';

    private float $lastReceivedAt;

    /** The close code and reason the connection ended with, as reported to the handler. */
    private int $closeCode = self::CLOSE_ABNORMAL;

    private string $closeReason = 'The connection was lost';

    public function __construct(
        private readonly HttpInboundConnection $connection,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->reader = new FrameReader(self::MAX_TEXT_SIZE);
        $this->lastReceivedAt = microtime(true);
    }

    public function setHandler(Handler $handler): void
    {
        $this->handler = $handler;
    }

    public function remoteAddress(): string
    {
        return $this->connection->remoteAddress;
    }

    /**
     * Send the handshake response, then everything written meanwhile.
     */
    public function open(string $handshakeResponse): void
    {
        if ($this->open || $this->closed) {
            return;
        }

        $this->open = true;
        $output = $handshakeResponse.$this->pendingOutput;
        $this->pendingOutput = '';
        if (!$this->connection->writePart($output)) {
            $this->onClosed();

            return;
        }

        if ($this->closing) {
            // closed before the handshake response went out
            $this->awaitClose();

            return;
        }
        $this->handler?->onOpen();
    }

    public function isClosing(): bool
    {
        return $this->closing || $this->closed;
    }

    /**
     * When the client last sent anything; a live client answers every ping.
     */
    public function lastReceivedAt(): float
    {
        return $this->lastReceivedAt;
    }

    /**
     * Write complete frames; false once the connection is closing or gone.
     */
    public function send(string $frames): bool
    {
        if ($this->closing || $this->closed) {
            return false;
        }

        return $this->write($frames);
    }

    public function sendText(string $text): bool
    {
        return $this->send(Protocol::frame(Protocol::OPCODE_TEXT, $text));
    }

    public function ping(string $payload = ''): bool
    {
        return $this->send(Protocol::frame(Protocol::OPCODE_PING, $payload));
    }

    /**
     * Start the closing handshake. With $immediately, as when the server
     * stops, the connection is dropped once the close frame is sent rather
     * than after the client's answer.
     */
    public function close(int $code = Protocol::CLOSE_NORMAL, string $reason = '', bool $immediately = false): void
    {
        if ($this->closing || $this->closed) {
            return;
        }

        $this->closing = true;
        $this->closeCode = $code;
        $this->closeReason = $reason;
        $this->write(Protocol::closeFrame($code, $reason));
        if ($immediately && $this->open) {
            $this->disconnect();
        } elseif ($this->open) {
            $this->awaitClose();
        }
    }

    /**
     * Bytes from the client.
     */
    public function receive(string $data): void
    {
        if ($this->closed || $this->ignoreInput) {
            return;
        }

        $this->lastReceivedAt = microtime(true);
        $this->reader->append($data);

        try {
            while (!$this->closed && ($event = $this->reader->next()) !== null) {
                $this->dispatch($event[0], $event[1]);
            }
        } catch (ProtocolException $e) {
            $this->logger?->info("WebSocket protocol error from {$this->connection->remoteAddress}: {$e->getMessage()}");
            $this->ignoreInput = true;
            $this->close($e->getCode(), $e->getMessage());
        }
    }

    /**
     * The TCP connection is gone.
     */
    public function onClosed(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closing = true;
        $this->pendingOutput = '';
        $handler = $this->handler;
        $this->handler = null;
        $handler?->onClose($this->closeCode, $this->closeReason);
    }

    /**
     * @throws ProtocolException
     */
    private function dispatch(string $event, string $payload): void
    {
        switch ($event) {
            case FrameReader::TEXT:
                if (!mb_check_encoding($payload, 'UTF-8')) {
                    throw new ProtocolException(Protocol::CLOSE_INVALID_PAYLOAD, 'text message is not valid UTF-8');
                }
                if (!$this->closing) {
                    $this->handler?->onText($payload);
                }
                break;
            case FrameReader::BINARY:
            case FrameReader::BINARY_END:
                if (!$this->closing) {
                    $this->handler?->onBinary($payload, $event === FrameReader::BINARY_END);
                }
                break;
            case FrameReader::PING:
                $this->send(Protocol::frame(Protocol::OPCODE_PONG, $payload));
                break;
            case FrameReader::PONG:
                $this->handler?->onPong($payload);
                break;
            case FrameReader::CLOSE:
                $this->onCloseFrame($payload);
                break;
        }
    }

    /**
     * @throws ProtocolException
     */
    private function onCloseFrame(string $payload): void
    {
        if ($this->closing) {
            // the answer to our close frame
            $this->disconnect();

            return;
        }
        if (strlen($payload) === 1) {
            throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'invalid close frame');
        }

        $code = strlen($payload) >= 2 ? unpack('n', $payload)[1] : 1005;
        $valid = $code >= 1000 && $code < 5000 && !in_array($code, [1004, 1005, 1006, 1015], true);

        // echo the close frame, then the connection is done
        $this->closing = true;
        $this->closeCode = $code;
        $this->closeReason = (string) substr($payload, 2);
        $this->write(Protocol::closeFrame($valid ? $code : ($code === 1005 ? Protocol::CLOSE_NORMAL : Protocol::CLOSE_PROTOCOL_ERROR)));
        $this->disconnect();
    }

    private function write(string $data): bool
    {
        if (!$this->open) {
            $this->pendingOutput .= $data;

            return true;
        }

        return $this->connection->writePart($data);
    }

    /**
     * Give the client a moment to answer a close frame before dropping the connection.
     */
    private function awaitClose(): void
    {
        Timer::after(self::CLOSE_TIMEOUT, fn () => $this->disconnect());
    }

    private function disconnect(): void
    {
        if ($this->closed) {
            return;
        }

        $this->connection->disconnect();
        $this->onClosed();
    }
}
