<?php

declare(strict_types=1);

namespace LaraGram\Server\Updates;

/**
 * The file an {@see UpdateQueue} is kept in: an append-only log of what
 * happened to the queue, replayed at start-up (like the binlog TDLib keeps
 * its TQueue in).
 *
 * A queued update is written at once, so it is on disk before the update
 * state that skips it is saved. Forgetting updates only costs a few bytes;
 * those records are collected and written together once the current event
 * loop iteration ends, so confirming a hundred updates is a single write.
 * A crash before that write only means the updates are delivered again.
 *
 * Every queued update carries a checksum: a record cut short by a crash is
 * dropped with everything after it when the log is replayed. The queue
 * rewrites the log once most of it is forgotten updates ({@see rewrite()}).
 */
final class UpdateLog
{
    private const MAGIC = "LGTQ\x01";

    private const PUSH = 'P';
    private const FORGET = 'F';
    private const FORGET_BEFORE = 'B';
    private const TAIL = 'T';

    /** Type, identifier, expiry, extra, length, and the checksum after the data. */
    public const PUSH_OVERHEAD = 1 + 8 + 8 + 8 + 4 + 4;

    /** @var resource|null */
    private $handle = null;

    private string $pending = '';

    private bool $flushScheduled = false;

    /** A caller is writing; see {@see commit()}. */
    private bool $busy = false;

    /** @var list<\Swoole\Coroutine\Channel> callers waiting for the records pending now */
    private array $waiters = [];

    /** The content the log is to be replaced with, when a rewrite is pending. */
    private ?string $replacement = null;

    /** @var list<\Swoole\Coroutine\Channel> */
    private array $replacementWaiters = [];

    private bool $deleteRequested = false;

    private int $size = 0;

    public function __construct(private readonly string $path)
    {
    }

    /**
     * Read the log back.
     *
     * @return array{0: array<int, array{0: string, 1: int, 2: int}>, 1: int} the events by identifier in queue order, and the tail identifier
     */
    public function replay(): array
    {
        $events = [];
        $tail = 0;

        $data = is_file($this->path) ? @file_get_contents($this->path) : '';
        if ($data === false || !str_starts_with($data, self::MAGIC)) {
            // missing or unreadable: start a new log
            $this->rewrite(0, []);

            return [$events, $tail];
        }

        $length = strlen($data);
        $offset = strlen(self::MAGIC);
        while ($offset < $length) {
            $type = $data[$offset];
            if ($type === self::PUSH) {
                if ($offset + self::PUSH_OVERHEAD > $length) {
                    break;
                }
                ['id' => $id, 'expires' => $expiresAt, 'extra' => $extra, 'length' => $dataLength] = unpack('Jid/Jexpires/Jextra/Nlength', $data, $offset + 1);
                $end = $offset + self::PUSH_OVERHEAD + $dataLength;
                if ($end > $length || unpack('N', $data, $end - 4)[1] !== crc32(substr($data, $offset, $end - 4 - $offset))) {
                    break;
                }
                $events[$id] = [substr($data, $offset + self::PUSH_OVERHEAD - 4, $dataLength), $expiresAt, $extra];
                $tail = $id + 1;
                $offset = $end;
                continue;
            }

            if ($offset + 9 > $length || ($type !== self::FORGET && $type !== self::FORGET_BEFORE && $type !== self::TAIL)) {
                break;
            }
            $id = unpack('J', $data, $offset + 1)[1];
            $offset += 9;
            if ($type === self::FORGET) {
                unset($events[$id]);
            } elseif ($type === self::FORGET_BEFORE) {
                foreach ($events as $eventId => $_) {
                    if ($eventId >= $id) {
                        break;
                    }
                    unset($events[$eventId]);
                }
            } else {
                $tail = $id;
            }
        }

        if ($offset < $length) {
            // a record cut short by a crash, or garbage: keep what was read before it
            $handle = @fopen($this->path, 'r+b');
            if ($handle !== false) {
                ftruncate($handle, $offset);
                fclose($handle);
            }
        }
        $this->size = $offset;

        return [$events, $tail];
    }

    public function push(int $id, string $data, int $expiresAt, int $extra): void
    {
        $this->pending .= self::pushRecord($id, $data, $expiresAt, $extra);
        // on disk before the update state that skips this update is saved
        $this->commit(true);
    }

    public function forget(int $id): void
    {
        $this->append(self::FORGET.pack('J', $id));
    }

    /**
     * Forget every event before $id.
     */
    public function forgetBefore(int $id): void
    {
        $this->append(self::FORGET_BEFORE.pack('J', $id));
    }

    /**
     * The bytes the log takes, including the records not written yet.
     */
    public function size(): int
    {
        return $this->size + strlen($this->pending);
    }

    /**
     * Replace the log with one holding only the given events. The records
     * not written yet are part of this state already, so they are dropped.
     *
     * @param array<int, array{0: string, 1: int, 2: int}> $events
     */
    public function rewrite(int $tail, array $events): void
    {
        $content = self::MAGIC.self::TAIL.pack('J', $tail);
        foreach ($events as $id => [$data, $expiresAt, $extra]) {
            $content .= self::pushRecord($id, $data, $expiresAt, $extra);
        }

        $this->pending = '';
        $this->replacement = $content;
        $this->size = strlen($content);
        // the callers waiting for their records are served by the new content
        $this->replacementWaiters = array_merge($this->replacementWaiters, $this->waiters);
        $this->waiters = [];
        $this->commit(false);
    }

    /**
     * Write the collected records now.
     */
    public function flush(): void
    {
        $this->commit(false);
    }

    /**
     * Remove the log (the bot logged out).
     */
    public function delete(): void
    {
        $this->pending = '';
        $this->replacement = null;
        $this->deleteRequested = true;
        $this->size = 0;
        $this->commit(false);
    }

    public function __destruct()
    {
        $this->commit(false);
        if ($this->handle !== null) {
            @fclose($this->handle);
        }
    }

    private static function pushRecord(int $id, string $data, int $expiresAt, int $extra): string
    {
        $record = self::PUSH.pack('JJJN', $id, $expiresAt, $extra, strlen($data)).$data;

        return $record.pack('N', crc32($record));
    }

    private function append(string $record): void
    {
        $this->pending .= $record;
        if ($this->flushScheduled || $this->busy) {
            return;
        }

        if (class_exists(\Swoole\Event::class, false) && \Swoole\Coroutine::getCid() !== -1) {
            $this->flushScheduled = true;
            \Swoole\Event::defer(function (): void {
                $this->flushScheduled = false;
                $this->commit(false);
            });

            return;
        }

        $this->commit(false);
    }

    /**
     * Write what is pending. File operations yield to other coroutines
     * under Swoole's hooks, so one caller at a time writes: what others add
     * meanwhile is written by it right after, all in one write (a group
     * commit), and with $wait they return once it is written.
     */
    private function commit(bool $wait): void
    {
        if ($this->busy) {
            if ($wait && \Swoole\Coroutine::getCid() !== -1) {
                $waiter = new \Swoole\Coroutine\Channel(1);
                $this->waiters[] = $waiter;
                $waiter->pop();
            }

            return;
        }

        $this->busy = true;
        try {
            while (true) {
                if ($this->deleteRequested) {
                    $this->deleteRequested = false;
                    $this->closeHandle();
                    @unlink($this->path);
                    continue;
                }
                if ($this->replacement !== null) {
                    $content = $this->replacement;
                    $waiters = $this->replacementWaiters;
                    $this->replacement = null;
                    $this->replacementWaiters = [];
                    $this->replace($content);
                    self::release($waiters);
                    continue;
                }
                if ($this->pending === '') {
                    // what the remaining callers waited for was written or replaced (a deleted log)
                    self::release($this->waiters);
                    $this->waiters = [];
                    break;
                }

                $bytes = $this->pending;
                $waiters = $this->waiters;
                $this->pending = '';
                $this->waiters = [];
                $this->appendBytes($bytes);
                self::release($waiters);
            }
        } finally {
            $this->busy = false;
        }
    }

    /**
     * @param list<\Swoole\Coroutine\Channel> $waiters
     */
    private static function release(array $waiters): void
    {
        foreach ($waiters as $waiter) {
            $waiter->push(true);
        }
    }

    private function appendBytes(string $bytes): void
    {
        if ($this->handle === null) {
            $handle = @fopen($this->path, 'ab');
            if ($handle === false) {
                return;
            }
            @chmod($this->path, 0600);
            $this->handle = $handle;
        }

        if (@fwrite($this->handle, $bytes) === strlen($bytes)) {
            $this->size += strlen($bytes);
        }
    }

    private function replace(string $content): void
    {
        $this->closeHandle();
        $temporary = $this->path.'.tmp';
        if (@file_put_contents($temporary, $content) === strlen($content)) {
            @chmod($temporary, 0600);
            @rename($temporary, $this->path);
        } else {
            @unlink($temporary);
        }
    }

    private function closeHandle(): void
    {
        if ($this->handle !== null) {
            // forget the handle before closing it: closing yields under Swoole's hooks
            $handle = $this->handle;
            $this->handle = null;
            @fclose($handle);
        }
    }
}
