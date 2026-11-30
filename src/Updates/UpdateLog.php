<?php

declare(strict_types=1);

namespace LaraGram\Server\Updates;

use LaraGram\Server\Storage\LogWriter;

/**
 * The file an {@see UpdateQueue} is kept in: an append-only log of what
 * happened to the queue, replayed at start-up (like the binlog TDLib keeps
 * its TQueue in).
 *
 * Records are collected and written together once the current event loop
 * iteration ends, so queuing or confirming a hundred updates is a single
 * write. The bot's database, which holds the update state that skips a
 * queued update, writes this log first ({@see LogWriter::writeAfter()}): a
 * crash loses an update only with the state that skips it, so Telegram sends
 * it again. A crash before forgetting updates is written only means they are
 * delivered again.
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

    private LogWriter $writer;

    public function __construct(private readonly string $path)
    {
        $this->writer = new LogWriter($path);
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

        $this->writer->opened($offset);

        return [$events, $tail];
    }

    public function push(int $id, string $data, int $expiresAt, int $extra): void
    {
        $this->writer->append(self::pushRecord($id, $data, $expiresAt, $extra));
    }

    /**
     * The writer of the log, for logs that are to be written after it.
     */
    public function writer(): LogWriter
    {
        return $this->writer;
    }

    public function forget(int $id): void
    {
        $this->writer->append(self::FORGET.pack('J', $id));
    }

    /**
     * Forget every event before $id.
     */
    public function forgetBefore(int $id): void
    {
        $this->writer->append(self::FORGET_BEFORE.pack('J', $id));
    }

    /**
     * The bytes the log takes, including the records not written yet.
     */
    public function size(): int
    {
        return $this->writer->size();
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

        $this->writer->replace($content);
    }

    /**
     * Write the collected records now.
     */
    public function flush(): void
    {
        $this->writer->flush();
    }

    /**
     * Remove the log (the bot logged out).
     */
    public function delete(): void
    {
        $this->writer->delete();
    }

    private static function pushRecord(int $id, string $data, int $expiresAt, int $extra): string
    {
        $record = self::PUSH.pack('JJJN', $id, $expiresAt, $extra, strlen($data)).$data;

        return $record.pack('N', crc32($record));
    }
}
