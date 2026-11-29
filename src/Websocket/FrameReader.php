<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

/**
 * Incremental decoder of client frames: bytes arrive in any pieces, events
 * come out. A text message is returned whole; a binary message is returned
 * in chunks as its bytes arrive, so an upload is never held in memory.
 */
final class FrameReader
{
    public const TEXT = 'text';
    public const BINARY = 'binary';
    public const BINARY_END = 'binary_end';
    public const PING = 'ping';
    public const PONG = 'pong';
    public const CLOSE = 'close';

    /** The buffer is compacted once this much of it was read. */
    private const COMPACT_AT = 1 << 16;

    private string $buffer = '';

    private int $offset = 0;

    /**
     * The frame being read, once its header was.
     *
     * @var array{opcode: int, fin: bool, remaining: int, mask: string, maskOffset: int}|null
     */
    private ?array $frame = null;

    /** Opcode of the data message being read, -1 between messages. */
    private int $messageOpcode = -1;

    private string $text = '';

    public function __construct(private readonly int $maxTextSize)
    {
    }

    public function append(string $data): void
    {
        if ($this->offset >= self::COMPACT_AT || $this->offset === strlen($this->buffer)) {
            $this->buffer = (string) substr($this->buffer, $this->offset);
            $this->offset = 0;
        }
        $this->buffer .= $data;
    }

    /**
     * The next event, or null when more bytes are needed.
     *
     * @return array{0: string, 1: string}|null [event, payload]
     *
     * @throws ProtocolException
     */
    public function next(): ?array
    {
        while (true) {
            if ($this->frame === null && !$this->readHeader()) {
                return null;
            }

            $frame = &$this->frame;
            $available = strlen($this->buffer) - $this->offset;

            if ($frame['opcode'] >= 0x8) {
                // control frames are short and come whole
                if ($available < $frame['remaining']) {
                    return null;
                }
                $payload = $this->take($frame['remaining']);
                $opcode = $frame['opcode'];
                $this->frame = null;

                return [match ($opcode) {
                    Protocol::OPCODE_PING => self::PING,
                    Protocol::OPCODE_PONG => self::PONG,
                    default => self::CLOSE,
                }, $payload];
            }

            if ($this->messageOpcode === Protocol::OPCODE_TEXT) {
                if ($available < $frame['remaining']) {
                    return null;
                }
                $this->text .= $this->take($frame['remaining']);
                $fin = $frame['fin'];
                $this->frame = null;
                if ($fin) {
                    $text = $this->text;
                    $this->text = '';
                    $this->messageOpcode = -1;

                    return [self::TEXT, $text];
                }
                continue;
            }

            // binary: hand out whatever arrived of the frame
            if ($frame['remaining'] > 0) {
                if ($available === 0) {
                    return null;
                }

                return [self::BINARY, $this->take(min($available, $frame['remaining']))];
            }
            $fin = $frame['fin'];
            $this->frame = null;
            if ($fin) {
                $this->messageOpcode = -1;

                return [self::BINARY_END, ''];
            }
        }
    }

    /**
     * @throws ProtocolException
     */
    private function readHeader(): bool
    {
        $available = strlen($this->buffer) - $this->offset;
        if ($available < 2) {
            return false;
        }

        $first = ord($this->buffer[$this->offset]);
        $second = ord($this->buffer[$this->offset + 1]);
        if (($first & 0x70) !== 0) {
            throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'no extension was negotiated');
        }
        if (($second & 0x80) === 0) {
            throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'client frames must be masked');
        }

        $length = $second & 0x7F;
        $headerLength = 6;
        if ($length === 126) {
            $headerLength = 8;
            if ($available < $headerLength) {
                return false;
            }
            $length = unpack('n', $this->buffer, $this->offset + 2)[1];
        } elseif ($length === 127) {
            $headerLength = 14;
            if ($available < $headerLength) {
                return false;
            }
            $length = unpack('J', $this->buffer, $this->offset + 2)[1];
            if ($length < 0) {
                throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'invalid frame length');
            }
        }
        if ($available < $headerLength) {
            return false;
        }

        $fin = ($first & 0x80) !== 0;
        $opcode = $first & 0x0F;
        if ($opcode >= 0x8) {
            if (!in_array($opcode, [Protocol::OPCODE_CLOSE, Protocol::OPCODE_PING, Protocol::OPCODE_PONG], true)) {
                throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'unknown control opcode');
            }
            if (!$fin || $length > 125) {
                throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'invalid control frame');
            }
        } elseif ($opcode === Protocol::OPCODE_CONTINUATION) {
            if ($this->messageOpcode === -1) {
                throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'unexpected continuation frame');
            }
        } elseif ($opcode === Protocol::OPCODE_TEXT || $opcode === Protocol::OPCODE_BINARY) {
            if ($this->messageOpcode !== -1) {
                throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'fragmented message is not finished');
            }
            $this->messageOpcode = $opcode;
        } else {
            throw new ProtocolException(Protocol::CLOSE_PROTOCOL_ERROR, 'unknown opcode');
        }

        if ($this->messageOpcode === Protocol::OPCODE_TEXT && $opcode < 0x8 && strlen($this->text) + $length > $this->maxTextSize) {
            throw new ProtocolException(Protocol::CLOSE_MESSAGE_TOO_BIG, 'message is too big');
        }

        $this->frame = [
            'opcode' => $opcode,
            'fin' => $fin,
            'remaining' => $length,
            'mask' => substr($this->buffer, $this->offset + $headerLength - 4, 4),
            'maskOffset' => 0,
        ];
        $this->offset += $headerLength;

        return true;
    }

    /**
     * Read and unmask the next $length bytes of the current frame.
     */
    private function take(int $length): string
    {
        $frame = &$this->frame;
        $payload = (string) substr($this->buffer, $this->offset, $length);
        $this->offset += $length;
        $frame['remaining'] -= $length;
        if ($length === 0) {
            return '';
        }

        // the mask continues where the previous piece of the frame stopped
        $shift = $frame['maskOffset'];
        $mask = $shift === 0 ? $frame['mask'] : substr($frame['mask'].$frame['mask'], $shift, 4);
        $frame['maskOffset'] = ($shift + $length) % 4;

        return (string) substr($payload ^ str_repeat($mask, intdiv($length + 3, 4)), 0, $length);
    }
}
