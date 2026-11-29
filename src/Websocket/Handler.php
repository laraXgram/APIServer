<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

/**
 * What a WebSocket connection carries: told about the connection life cycle
 * and the messages of the client.
 */
interface Handler
{
    /** The handshake response was sent: messages can flow. */
    public function onOpen(): void;

    /** A complete text message. */
    public function onText(string $text): void;

    /** The next piece of a binary message; $chunk is '' with $last once it ended. */
    public function onBinary(string $chunk, bool $last): void;

    /** A pong, with the payload of the ping it answers. */
    public function onPong(string $payload): void;

    /** The connection is gone; called once, with the close code and reason. */
    public function onClose(int $code, string $reason): void;
}
