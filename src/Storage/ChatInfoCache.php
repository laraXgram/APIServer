<?php

declare(strict_types=1);

namespace LaraGram\Server\Storage;

/**
 * The users and chats a bot knows (use_chat_info_database), kept in its
 * {@see BotDatabase} as serialized strings: a fifth of the memory the
 * decoded objects take. The objects in use are kept decoded in a bounded
 * cache.
 *
 * Keys are "u" (users), "c" (basic groups), "ch" (channels and supergroups)
 * and "co" (communities) followed by the identifier.
 */
final class ChatInfoCache
{
    /** Decoded objects kept at most. */
    private const DECODED_LIMIT = 4096;

    /** Fields that change all the time without mattering to the Bot API. */
    private const VOLATILE = ['flags' => true, 'flags2' => true, 'status' => true];

    /** @var array<string, array<string, mixed>> the most recently used last */
    private array $decoded = [];

    /** @var array<string, array<string, mixed>> objects known without being stored */
    private array $transient = [];

    public function __construct(private readonly BotDatabase $database)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $key): ?array
    {
        if (isset($this->decoded[$key])) {
            $value = $this->decoded[$key];
            if (array_key_last($this->decoded) !== $key) {
                unset($this->decoded[$key]);
                $this->decoded[$key] = $value;
            }

            return $value;
        }

        $packed = $this->database->get($key);
        if ($packed === null) {
            return $this->transient[$key] ?? null;
        }
        $value = @unserialize($packed, ['allowed_classes' => false]);
        if (!is_array($value)) {
            return null;
        }
        $this->remember($key, $value);

        return $value;
    }

    public function has(string $key): bool
    {
        return isset($this->decoded[$key]) || $this->database->has($key) || isset($this->transient[$key]);
    }

    /**
     * Keep an object, unless it is what is kept already.
     *
     * @param array<string, mixed> $value
     * @return bool whether it changed
     */
    public function put(string $key, array $value): bool
    {
        $value = array_diff_key($value, self::VOLATILE);
        if (!$this->database->set($key, serialize($value))) {
            return false;
        }
        $this->remember($key, $value);

        return true;
    }

    /**
     * An object stored by an earlier version, as it is stored now.
     */
    public static function repack(string $serialized): ?string
    {
        $value = @unserialize($serialized, ['allowed_classes' => false]);

        return is_array($value) ? serialize(array_diff_key($value, self::VOLATILE)) : null;
    }

    /**
     * Keep an object in memory only (TDLib's offline service users).
     *
     * @param array<string, mixed> $value
     */
    public function putTransient(string $key, array $value): void
    {
        $this->transient[$key] = $value;
    }

    /**
     * @param array<string, mixed> $value
     */
    private function remember(string $key, array $value): void
    {
        unset($this->decoded[$key]);
        $this->decoded[$key] = $value;
        if (count($this->decoded) > self::DECODED_LIMIT) {
            unset($this->decoded[array_key_first($this->decoded)]);
        }
    }
}
