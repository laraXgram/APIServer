<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

/**
 * RFC 6455 constants, the opening handshake and server frames.
 */
final class Protocol
{
    public const OPCODE_CONTINUATION = 0x0;
    public const OPCODE_TEXT = 0x1;
    public const OPCODE_BINARY = 0x2;
    public const OPCODE_CLOSE = 0x8;
    public const OPCODE_PING = 0x9;
    public const OPCODE_PONG = 0xA;

    public const CLOSE_NORMAL = 1000;
    public const CLOSE_GOING_AWAY = 1001;
    public const CLOSE_PROTOCOL_ERROR = 1002;
    public const CLOSE_UNSUPPORTED_DATA = 1003;
    public const CLOSE_INVALID_PAYLOAD = 1007;
    public const CLOSE_MESSAGE_TOO_BIG = 1009;

    /** Close codes of Bot API errors: 4000 + error_code, like 4409 for a conflict. */
    public const CLOSE_API_ERROR = 4000;

    private const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /**
     * Whether a request asks to switch to the WebSocket protocol.
     *
     * @param list<array{0: string, 1: string}> $headers lower-cased names
     */
    public static function isUpgradeRequest(array $headers): bool
    {
        foreach ($headers as [$name, $value]) {
            if ($name === 'upgrade' && self::hasToken($value, 'websocket')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Sec-WebSocket-Accept value of a valid opening handshake.
     *
     * @param list<array{0: string, 1: string}> $headers lower-cased names
     *
     * @throws HandshakeException
     */
    public static function acceptKey(string $httpMethod, array $headers): string
    {
        if ($httpMethod !== 'GET') {
            throw new HandshakeException(400, 'Bad Request: WebSocket connections must use GET');
        }

        $connection = $version = $key = '';
        foreach ($headers as [$name, $value]) {
            match ($name) {
                'connection' => $connection .= ','.$value,
                'sec-websocket-version' => $version = $value,
                'sec-websocket-key' => $key = $value,
                default => null,
            };
        }
        if (!self::hasToken($connection, 'upgrade')) {
            throw new HandshakeException(400, 'Bad Request: "Connection: Upgrade" header expected');
        }
        if ($version !== '13') {
            throw new HandshakeException(426, 'Upgrade Required: only WebSocket version 13 is supported');
        }
        $decoded = base64_decode($key, true);
        if ($decoded === false || strlen($decoded) !== 16) {
            throw new HandshakeException(400, 'Bad Request: invalid Sec-WebSocket-Key');
        }

        return base64_encode(sha1($key.self::GUID, true));
    }

    public static function handshakeResponse(string $acceptKey): string
    {
        return "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$acceptKey}\r\n\r\n";
    }

    /**
     * A complete, unmasked server frame.
     */
    public static function frame(int $opcode, string $payload): string
    {
        $length = strlen($payload);
        if ($length < 126) {
            return chr(0x80 | $opcode).chr($length).$payload;
        }
        if ($length < 65536) {
            return chr(0x80 | $opcode)."\x7E".pack('n', $length).$payload;
        }

        return chr(0x80 | $opcode)."\x7F".pack('J', $length).$payload;
    }

    public static function closeFrame(int $code, string $reason = ''): string
    {
        // a control frame carries at most 125 bytes: the code and 123 bytes of reason
        if (strlen($reason) > 123) {
            $reason = mb_strcut($reason, 0, 123, 'UTF-8');
        }

        return self::frame(self::OPCODE_CLOSE, pack('n', $code).$reason);
    }

    private static function hasToken(string $list, string $token): bool
    {
        foreach (explode(',', $list) as $item) {
            if (strcasecmp(trim($item), $token) === 0) {
                return true;
            }
        }

        return false;
    }
}
