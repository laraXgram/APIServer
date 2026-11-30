<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

use LaraGram\Log\LoggerInterface;
use LaraGram\MTProto\Core\Client as MTProtoClient;
use LaraGram\Server\Http\HttpReaderException;
use LaraGram\Server\Http\Query;
use LaraGram\Server\Updates\UpdateQueue;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Event;

/**
 * subscribeWebsocket: the updates of a bot pushed over a WebSocket
 * connection, which also carries the bot's requests.
 *
 * Server messages are {"type": "update" | "response" | "error", "data": …};
 * an update's data is the official Update object. The bot sends requests as
 * {"id": …, "method": "…", "body": {…}} text messages, or as binary messages
 * when they upload files ({@see UploadReader}).
 *
 * Updates are confirmed as getUpdates confirms them on its next call: after
 * sending updates the server sends a ping, and the pong, which every
 * WebSocket client sends on its own, confirms everything sent before it.
 */
final class Subscription implements Handler
{
    /** Seconds between keep-alive pings; proxies often drop connections silent for 60 seconds. */
    private const PING_INTERVAL = 30.0;

    /** A client that answered nothing for this long is gone. */
    private const DEAD_TIMEOUT = 75.0;

    /** Updates read from the queue at once, and the most bytes written at once. */
    private const BATCH_SIZE = 100;
    private const BATCH_BYTES = 1 << 20;

    /** Requests of a subscription in progress at the same time. */
    private const MAX_ACTIVE_REQUESTS = 1000;

    private Channel $wakeup;

    /** A wake-up of the sender is on its way ({@see notify()}). */
    private bool $wakeupScheduled = false;

    private bool $open = false;

    private bool $ended = false;

    /** Set by {@see finish()}: no more updates, close once the running requests are answered. */
    private ?array $finishing = null;

    /** The identifier of the next update to send. */
    private int $cursor;

    /** How many updates were sent, and the last of them. */
    private int $sentCount = 0;

    private int $lastSentId = 0;

    /** The count and last update a ping is confirming; 0 when no confirmation is on its way. */
    private int $confirmingCount = 0;

    private int $confirmingId = 0;

    private float $lastPingAt;

    private int $activeRequests = 0;

    private ?UploadReader $upload = null;

    private readonly int $startDate;

    /**
     * @param \Closure(Request): Query $execute sends a request of the bot and returns its query
     * @param \Closure(self, int, string): void $onEnd the subscription ended, with its close code and reason
     * @param (\Closure(): ?MTProtoClient)|null $uploadClient the bot's connection, when uploads go to Telegram while they arrive
     */
    public function __construct(
        private readonly Connection $socket,
        private readonly UpdateQueue $tqueue,
        private readonly \Closure $execute,
        private readonly \Closure $onEnd,
        private readonly string $tempDirectory,
        private readonly ?\Closure $uploadClient = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->cursor = $tqueue->getHead();
        $this->wakeup = new Channel(1);
        $this->lastPingAt = microtime(true);
        $this->startDate = time();
        $socket->setHandler($this);
    }

    public function startDate(): int
    {
        return $this->startDate;
    }

    public function remoteAddress(): string
    {
        return $this->socket->remoteAddress();
    }

    public function activeRequestCount(): int
    {
        return $this->activeRequests;
    }

    /**
     * New updates were queued. The sender wakes up once the current event
     * loop iteration ends, so the updates queued together go out together:
     * in one write, confirmed by one ping.
     */
    public function notify(): void
    {
        if (!$this->open || $this->finishing !== null || $this->wakeupScheduled) {
            return;
        }

        $this->wakeupScheduled = true;
        Event::defer(function (): void {
            $this->wakeupScheduled = false;
            if (!$this->ended && $this->wakeup->isEmpty()) {
                // a channel is pushed to from a coroutine
                Coroutine::create(function (): void {
                    if (!$this->ended && $this->wakeup->isEmpty()) {
                        $this->wakeup->push(true);
                    }
                });
            }
        });
    }

    /**
     * End the subscription with an error: the error, as an "error" message,
     * then a close with code 4000 + error code. With $immediately, as when
     * the bot or the server stops, the connection is dropped right after.
     */
    public function closeWithError(int $errorCode, string $description, bool $immediately = false): void
    {
        if ($this->ended || $this->socket->isClosing()) {
            return;
        }

        $this->socket->sendText('{"type":"error","data":'.self::withoutOk(Query::errorJson($errorCode, $description)).'}');
        $this->socket->close(Protocol::CLOSE_API_ERROR + $errorCode, $description, $immediately);
    }

    /**
     * End the subscription normally: no more updates, then a close once the
     * requests still running are answered.
     */
    public function finish(int $code = Protocol::CLOSE_NORMAL, string $reason = ''): void
    {
        if ($this->finishing !== null || $this->ended) {
            return;
        }

        $this->finishing = [$code, $reason];
        $this->closeIfFinished();
    }

    public function onOpen(): void
    {
        if ($this->ended) {
            return;
        }

        $this->open = true;
        Coroutine::create(fn () => $this->run());
    }

    public function onClose(int $code, string $reason): void
    {
        if ($this->ended) {
            return;
        }

        $this->ended = true;
        $this->wakeup->close();
        $this->upload?->discard();
        $this->upload = null;
        ($this->onEnd)($this, $code, $reason);
    }

    public function onPong(string $payload): void
    {
        if ($this->confirmingCount === 0 || $payload !== (string) $this->confirmingCount) {
            return;
        }

        // everything sent before the ping reached the client; an identifier
        // from before the identifiers started over is above the cursor
        if ($this->confirmingId < $this->cursor) {
            $this->tqueue->forgetBefore($this->confirmingId + 1);
        }
        $confirmed = $this->confirmingCount;
        $this->confirmingCount = 0;
        if ($this->sentCount > $confirmed) {
            $this->confirm();
        }
    }

    public function onText(string $text): void
    {
        try {
            $request = Request::fromEnvelope(Request::envelope($text), $this->tempDirectory);
        } catch (HttpReaderException $e) {
            // nothing can be answered without the request's id
            $this->logger?->info("Wrong WebSocket request from {$this->remoteAddress()}: {$e->getMessage()}");

            return;
        }
        $this->handle($request);
    }

    public function onBinary(string $chunk, bool $last): void
    {
        $this->upload ??= new UploadReader($this->tempDirectory, $this->uploadClient);
        $this->upload->write($chunk);
        if ($last) {
            $upload = $this->upload;
            $this->upload = null;
            $this->handle($upload->finish());
        }
    }

    private function handle(Request $request): void
    {
        $id = $request->id === 'null' ? null : $request->id;

        $reject = function (int $code, string $description, array $parameters = []) use ($request, $id): void {
            foreach ($request->files as $file) {
                $file->delete();
            }
            if ($id !== null) {
                $this->respond($id, Query::errorJson($code, $description, $parameters));
            }
        };

        if ($request->error !== null) {
            $reject($request->error[0], $request->error[1]);

            return;
        }
        if ($this->finishing !== null) {
            $reject(409, 'Conflict: the subscription is closing');

            return;
        }
        if ($this->activeRequests >= self::MAX_ACTIVE_REQUESTS) {
            $reject(429, 'Too Many Requests: retry after 1', ['retry_after' => 1]);

            return;
        }

        $this->activeRequests++;
        // a request may wait for Telegram: the messages after it are read meanwhile
        Coroutine::create(function () use ($request, $id): void {
            $query = null;
            try {
                $query = ($this->execute)($request);
                $query->wait();
                if ($id !== null) {
                    $this->respond($id, $query->answerBody());
                }
            } catch (\Throwable $e) {
                $this->logger?->error("WebSocket request {$request->method} failed: {$e->getMessage()}");
                if ($id !== null) {
                    $this->respond($id, Query::errorJson(500, 'Internal Server Error: '.$e->getMessage()));
                }
            } finally {
                $this->activeRequests--;
                if ($query !== null) {
                    $query->cleanup();
                } else {
                    foreach ($request->files as $file) {
                        $file->delete();
                    }
                }
                $this->closeIfFinished();
            }
        });
    }

    /**
     * Send the response of a request: the answer an HTTP request would get,
     * with "id" in place of "ok".
     */
    private function respond(string $id, string $answer): void
    {
        $this->socket->sendText('{"type":"response","data":{"id":'.$id.','.substr(self::withoutOk($answer), 1).'}');
    }

    /**
     * An answer without its leading "ok" field: `{"ok":true,"result":…}` becomes `{"result":…}`.
     */
    private static function withoutOk(string $answer): string
    {
        foreach (['{"ok":true,', '{"ok":false,'] as $prefix) {
            if (str_starts_with($answer, $prefix)) {
                return '{'.substr($answer, strlen($prefix));
            }
        }

        return $answer;
    }

    private function closeIfFinished(): void
    {
        if ($this->finishing !== null && $this->activeRequests === 0) {
            $this->socket->close($this->finishing[0], $this->finishing[1]);
        }
    }

    private function run(): void
    {
        while (!$this->ended) {
            $sent = $this->finishing === null && $this->deliver();
            if ($this->ended) {
                return;
            }

            // keep-alive, also while updates flow
            $now = microtime(true);
            if ($now - $this->lastPingAt >= self::PING_INTERVAL) {
                if ($now - $this->socket->lastReceivedAt() > self::DEAD_TIMEOUT) {
                    $this->logger?->info("WebSocket client {$this->remoteAddress()} stopped answering pings");
                    $this->socket->close(Protocol::CLOSE_GOING_AWAY, 'no answer to pings');

                    return;
                }
                $this->lastPingAt = $now;
                $this->socket->ping();
            }

            if (!$sent) {
                $this->wakeup->pop(max(0.001, $this->lastPingAt + self::PING_INTERVAL - microtime(true)));
            }
        }
    }

    /**
     * Send the queued updates after the cursor.
     *
     * @return bool whether anything was sent
     */
    private function deliver(): bool
    {
        $now = time();
        $result = $this->cursor < UpdateQueue::MAX_ID ? $this->tqueue->get($this->cursor, false, $now, self::BATCH_SIZE) : null;
        if ($result === null) {
            // the identifiers started over
            $this->cursor = $this->tqueue->getHead();
            $result = $this->tqueue->get($this->cursor, false, $now, self::BATCH_SIZE) ?? [[]];
        }

        $frames = '';
        $count = 0;
        foreach ($result[0] as $update) {
            // the data is the object getUpdates returns and a webhook receives
            $frames .= Protocol::frame(Protocol::OPCODE_TEXT, '{"type":"update","data":{"update_id":'.$update['id'].",\n".$update['data'].'}}');
            $this->cursor = $update['id'] + 1;
            $this->lastSentId = $update['id'];
            $count++;
            if (strlen($frames) >= self::BATCH_BYTES) {
                break;
            }
        }
        if ($count === 0) {
            return false;
        }

        $this->sentCount += $count;
        // waits while the client reads slower than updates come
        if (!$this->socket->send($frames)) {
            return false;
        }
        if ($this->confirmingCount === 0) {
            $this->confirm();
        }

        return true;
    }

    /**
     * Ask the client for a pong confirming everything sent so far.
     */
    private function confirm(): void
    {
        $this->confirmingCount = $this->sentCount;
        $this->confirmingId = $this->lastSentId;
        $this->lastPingAt = microtime(true);
        $this->socket->ping((string) $this->confirmingCount);
    }
}
