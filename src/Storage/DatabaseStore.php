<?php

declare(strict_types=1);

namespace LaraGram\Server\Storage;

use LaraGram\MTProto\Contracts\Store;

/**
 * A part of a {@see BotDatabase} as an MTProto store: the MTProto session
 * and update state of a bot live in the bot's database.
 */
final class DatabaseStore implements Store
{
    public function __construct(
        private readonly BotDatabase $database,
        private readonly string $prefix,
    ) {
    }

    public function get(string $key): ?string
    {
        return $this->database->get($this->prefix.$key);
    }

    public function put(string $key, string $value): void
    {
        $this->database->set($this->prefix.$key, $value);
    }

    public function has(string $key): bool
    {
        return $this->database->has($this->prefix.$key);
    }

    public function forget(string $key): bool
    {
        $this->database->delete($this->prefix.$key);

        return true;
    }
}
