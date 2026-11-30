<?php

declare(strict_types=1);

namespace LaraGram\Server\Bot;

use LaraGram\MTProto\Core\PeerDatabase;

/**
 * The peer cache of a bot's MTProto connection, answered from the users and
 * chats the bot keeps anyway ({@see Client::addEntities()}). MTProto needs it
 * for the peers it addresses on its own, as the channels it fetches the
 * difference of; a cache of its own would keep every user twice and write
 * them all to disk again whenever one is added.
 */
final class ChatPeers extends PeerDatabase
{
    /**
     * @param \Closure(int): ?array<string, mixed> $lookup the peer entry of an identifier
     * @param \Closure(list<array<string, mixed>>, list<array<string, mixed>>): void $remember keep users and chats
     */
    public function __construct(
        private readonly \Closure $lookup,
        private readonly \Closure $remember,
    ) {
        // nothing of its own to load: the parent's storage is not used
    }

    public function load(): void
    {
    }

    public function save(): void
    {
    }

    public function addFromTL(array $object): void
    {
        $type = $object['_'] ?? '';
        if ($type === 'user') {
            ($this->remember)([$object], []);
        } elseif ($type !== '' && $type !== 'userEmpty') {
            ($this->remember)([], [$object]);
        }
    }

    public function cachePeersFromResponse(array $response): void
    {
        $users = is_array($response['users'] ?? null) ? $response['users'] : [];
        $chats = is_array($response['chats'] ?? null) ? $response['chats'] : [];
        if (isset($response['_'])) {
            if ($response['_'] === 'user') {
                $users[] = $response;
            } else {
                $chats[] = $response;
            }
        }
        ($this->remember)(array_values(array_filter($users, 'is_array')), array_values(array_filter($chats, 'is_array')));
    }

    public function getPeer(int $id): ?array
    {
        return ($this->lookup)($id);
    }

    public function hasPeer(int $id): bool
    {
        return ($this->lookup)($id) !== null;
    }

    public function getByUsername(string $username): ?array
    {
        return null;
    }

    public function getByPhone(string $phone): ?array
    {
        return null;
    }

    public function getAll(): array
    {
        return [];
    }

    public function count(): int
    {
        return 0;
    }
}
