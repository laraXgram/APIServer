<?php

declare(strict_types=1);

namespace LaraGram\Server\Websocket;

/**
 * A client broke the WebSocket protocol; the code is the close code to send.
 */
final class ProtocolException extends \RuntimeException
{
    public function __construct(int $code, string $message)
    {
        parent::__construct($message, $code);
    }
}
