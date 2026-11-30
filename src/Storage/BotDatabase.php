<?php

declare(strict_types=1);

namespace LaraGram\Server\Storage;

/**
 * Everything a bot keeps besides its update queue, in one file: the MTProto
 * session and update state, the options, the users and chats it knows and
 * the files it downloaded (TDLib keeps these in its binlog and databases).
 *
 * The file is an append-only log of the values set and deleted, read back
 * at start-up into memory, where values stay as the strings they were
 * stored as. A change is written once the current event loop iteration
 * ends, together with the other changes of that iteration
 * ({@see LogWriter}). Every record carries a checksum: a record cut short by
 * a crash is dropped with everything after it. The log is rewritten with
 * only the current values once most of it is replaced ones.
 */
final class BotDatabase
{
    private const MAGIC = "LGDB\x01";

    private const SET = 'S';
    private const DELETE = 'D';

    /** Type, key length and value length; the checksum follows the value. */
    private const SET_OVERHEAD = 1 + 1 + 4 + 4;

    private const DELETE_OVERHEAD = 1 + 1 + 4;

    /** The log is rewritten once it is this many times what the values take, and at least this big. */
    private const REWRITE_RATIO = 3;
    private const REWRITE_MIN_SIZE = 1 << 20;

    private const READ_CHUNK = 1 << 20;

    /** @var array<string, string> */
    private array $values = [];

    /** The bytes the current values take in the log. */
    private int $liveSize = 0;

    private LogWriter $writer;

    private bool $closed = false;

    public function __construct(string $path)
    {
        $this->writer = new LogWriter($path);
        $this->load($path);
    }

    /**
     * Write the records of $log added so far before writing any of this
     * database: it holds the update state, which may skip queued updates.
     */
    public function writeAfter(LogWriter $log): void
    {
        $this->writer->writeAfter($log);
    }

    public function get(string $key): ?string
    {
        return $this->values[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }

    /**
     * @return bool whether the value changed
     */
    public function set(string $key, string $value): bool
    {
        $old = $this->values[$key] ?? null;
        if ($old === $value || $this->closed) {
            return false;
        }
        if (strlen($key) > 255) {
            throw new \InvalidArgumentException("Too long database key {$key}");
        }

        if ($old !== null) {
            $this->liveSize -= self::SET_OVERHEAD + strlen($key) + strlen($old);
        }
        $this->values[$key] = $value;
        $this->liveSize += self::SET_OVERHEAD + strlen($key) + strlen($value);
        $this->writer->append(self::setRecord($key, $value));
        $this->rewriteIfWasteful();

        return true;
    }

    public function delete(string $key): bool
    {
        $old = $this->values[$key] ?? null;
        if ($old === null || $this->closed) {
            return false;
        }

        unset($this->values[$key]);
        $this->liveSize -= self::SET_OVERHEAD + strlen($key) + strlen($old);
        $record = self::DELETE.chr(strlen($key)).$key;
        $this->writer->append($record.pack('N', crc32($record)));
        $this->rewriteIfWasteful();

        return true;
    }

    /**
     * Set many values at once, written before this returns (an import).
     *
     * @param array<string, string> $values
     */
    public function import(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->set((string) $key, $value);
        }
        $this->writer->flush();
    }

    /**
     * The values whose keys start with $prefix.
     *
     * @return \Generator<string, string>
     */
    public function withPrefix(string $prefix): \Generator
    {
        foreach ($this->values as $key => $value) {
            if (str_starts_with((string) $key, $prefix)) {
                yield (string) $key => $value;
            }
        }
    }

    public function count(): int
    {
        return count($this->values);
    }

    /**
     * The bytes the file takes, with what is not written yet.
     */
    public function fileSize(): int
    {
        return $this->writer->size();
    }

    /**
     * Write what is pending now.
     */
    public function flush(): void
    {
        $this->writer->flush();
    }

    /**
     * Remove the file and forget everything (the bot logged out).
     */
    public function destroy(): void
    {
        $this->values = [];
        $this->liveSize = 0;
        $this->closed = true;
        $this->writer->delete();
    }

    private static function setRecord(string $key, string $value): string
    {
        $record = self::SET.chr(strlen($key)).pack('N', strlen($value)).$key.$value;

        return $record.pack('N', crc32($record));
    }

    private function rewriteIfWasteful(): void
    {
        $size = $this->writer->size();
        if ($size >= self::REWRITE_MIN_SIZE && $size > self::REWRITE_RATIO * ($this->liveSize + strlen(self::MAGIC))) {
            $this->rewrite();
        }
    }

    /**
     * Replace the log with one holding only the current values.
     */
    public function rewrite(): void
    {
        $content = self::MAGIC;
        foreach ($this->values as $key => $value) {
            $content .= self::setRecord((string) $key, $value);
        }
        $this->writer->replace($content);
    }

    private function load(string $path): void
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            $this->writer->replace(self::MAGIC, true);

            return;
        }

        $buffer = (string) fread($handle, self::READ_CHUNK);
        if (strlen($buffer) < strlen(self::MAGIC) && str_starts_with(self::MAGIC, $buffer)) {
            // cut short while being created
            fclose($handle);
            $this->writer->replace(self::MAGIC, true);

            return;
        }
        if (!str_starts_with($buffer, self::MAGIC)) {
            fclose($handle);
            // not a database of this server: keep it aside rather than lose it
            @rename($path, $path.'.unreadable.'.time());
            $this->writer->replace(self::MAGIC, true);

            return;
        }

        // nothing is read past the end of the file, whatever a damaged record claims
        $fileSize = (int) (fstat($handle)['size'] ?? 0);
        $offset = strlen(self::MAGIC);
        $consumed = 0;
        while (true) {
            $available = strlen($buffer) - $offset;
            $record = $this->readRecord($buffer, $offset, $available);
            if ($record > 0) {
                $offset += $record;
                continue;
            }
            if ($record < 0) {
                break;
            }

            // more of the file is needed for the next record
            $consumed += $offset;
            $buffer = substr($buffer, $offset);
            $offset = 0;
            $left = $fileSize - $consumed - strlen($buffer);
            $needed = $this->recordLength($buffer);
            if ($left <= 0 || $consumed + $needed > $fileSize) {
                // cut short, or a length no record of this file can have
                break;
            }
            $chunk = fread($handle, min($left, max(self::READ_CHUNK, $needed - strlen($buffer))));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }
        fclose($handle);

        $this->writer->opened($consumed + $offset);
    }

    /**
     * The length of the record at the start of $buffer, as far as it is known.
     */
    private function recordLength(string $buffer): int
    {
        if (strlen($buffer) >= 6 && $buffer[0] === self::SET) {
            return self::SET_OVERHEAD + ord($buffer[1]) + unpack('N', $buffer, 2)[1];
        }

        return 0;
    }

    /**
     * Apply the record at $offset.
     *
     * @return int its length, 0 when it is not all in the buffer, -1 when it is damaged
     */
    private function readRecord(string $buffer, int $offset, int $available): int
    {
        if ($available < 2) {
            return 0;
        }
        $type = $buffer[$offset];
        $keyLength = ord($buffer[$offset + 1]);

        if ($type === self::SET) {
            if ($available < self::SET_OVERHEAD + $keyLength) {
                return 0;
            }
            $valueLength = unpack('N', $buffer, $offset + 2)[1];
            $length = self::SET_OVERHEAD + $keyLength + $valueLength;
            if ($available < $length) {
                return 0;
            }
            if (unpack('N', $buffer, $offset + $length - 4)[1] !== crc32(substr($buffer, $offset, $length - 4))) {
                return -1;
            }
            $key = substr($buffer, $offset + 6, $keyLength);
            $value = substr($buffer, $offset + 6 + $keyLength, $valueLength);
            $old = $this->values[$key] ?? null;
            if ($old !== null) {
                $this->liveSize -= self::SET_OVERHEAD + strlen($key) + strlen($old);
            }
            $this->values[$key] = $value;
            $this->liveSize += $length;

            return $length;
        }

        if ($type === self::DELETE) {
            $length = self::DELETE_OVERHEAD + $keyLength;
            if ($available < $length) {
                return 0;
            }
            if (unpack('N', $buffer, $offset + $length - 4)[1] !== crc32(substr($buffer, $offset, $length - 4))) {
                return -1;
            }
            $key = substr($buffer, $offset + 2, $keyLength);
            $old = $this->values[$key] ?? null;
            if ($old !== null) {
                $this->liveSize -= self::SET_OVERHEAD + strlen($key) + strlen($old);
                unset($this->values[$key]);
            }

            return $length;
        }

        return -1;
    }
}
