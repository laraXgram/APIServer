<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

/**
 * An opening handshake that is answered with an HTTP error instead of 101.
 */
final class HandshakeException extends \RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
