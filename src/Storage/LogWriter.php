<?php

declare(strict_types=1);

namespace LaraGram\Server\Storage;

/**
 * Writes an append-only log file for {@see \LaraGram\Server\Updates\UpdateLog}
 * and {@see BotDatabase}.
 *
 * Records are collected and written together once the current event loop
 * iteration ends, so a hundred changes cost a single write. File operations
 * yield to other coroutines under Swoole's hooks, so one caller at a time
 * writes: what others add meanwhile is written by it right after, all in one
 * write (a group commit), and callers that wait return once their records
 * are written.
 */
final class LogWriter
{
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

    /** A log whose records are written before the records of this one. */
    private ?self $after = null;

    /** Changes with every replacement: bytes still being written went to a file being replaced. */
    private int $generation = 0;

    public function __construct(private readonly string $path)
    {
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Write the records of $log added so far before writing any of this
     * log: what this log records may depend on them being on disk.
     */
    public function writeAfter(self $log): void
    {
        $this->after = $log;
    }

    /**
     * The log was read back up to $size bytes; what follows is cut off.
     */
    public function opened(int $size): void
    {
        clearstatcache(true, $this->path);
        if (is_file($this->path) && filesize($this->path) > $size) {
            // a record cut short by a crash, or garbage: keep what was read before it
            $handle = @fopen($this->path, 'r+b');
            if ($handle !== false) {
                ftruncate($handle, $size);
                fclose($handle);
            }
        }
        $this->size = $size;
    }

    /**
     * Add records. With $wait they are on disk when this returns; otherwise
     * they are written once the current event loop iteration ends.
     */
    public function append(string $records, bool $wait = false): void
    {
        $this->pending .= $records;
        if ($wait) {
            $this->commit(true);

            return;
        }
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
     * The bytes the log takes, including the records not written yet.
     */
    public function size(): int
    {
        return $this->size + strlen($this->pending);
    }

    /**
     * Replace the log with $content. The records not written yet are part of
     * it already, so they are dropped.
     */
    public function replace(string $content, bool $wait = false): void
    {
        $this->generation++;
        $this->pending = '';
        $this->replacement = $content;
        $this->size = strlen($content);
        // the callers waiting for their records are served by the new content
        $this->replacementWaiters = array_merge($this->replacementWaiters, $this->waiters);
        $this->waiters = [];
        $this->commit($wait);
    }

    /**
     * Write the collected records now.
     */
    public function flush(): void
    {
        $this->commit(true);
    }

    /**
     * Remove the log.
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
        $this->closeHandle();
    }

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
                // the log written first may yield: what to write is decided after it,
                // so a replacement asked for meanwhile is not overtaken
                $this->after?->flush();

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
                    if (!$this->writeFile($content)) {
                        // tried again with the next write; the current file stays whole meanwhile
                        $this->replacement ??= $content;
                        self::release($waiters);
                        break;
                    }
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
                if (!$this->appendBytes($bytes)) {
                    // kept for the next write, ahead of what came since
                    $this->pending = $bytes.$this->pending;
                    self::release($waiters);
                    break;
                }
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

    /**
     * Append whole records: a write cut short is undone, so the records
     * after it never start in the middle of one.
     */
    private function appendBytes(string $bytes): bool
    {
        $generation = $this->generation;
        if ($this->handle === null) {
            $handle = @fopen($this->path, 'ab');
            if ($handle === false) {
                return false;
            }
            @chmod($this->path, 0600);
            $this->handle = $handle;
        }

        $start = $this->size;
        $length = strlen($bytes);
        $written = 0;
        while ($written < $length) {
            $count = @fwrite($this->handle, $written === 0 ? $bytes : substr($bytes, $written));
            if ($count === false || $count === 0) {
                if ($generation === $this->generation) {
                    @ftruncate($this->handle, $start);
                }
                $this->closeHandle();

                return false;
            }
            $written += $count;
        }

        // bytes written to a file being replaced are in its replacement already
        if ($generation === $this->generation) {
            $this->size += $length;
        }

        return true;
    }

    private function writeFile(string $content): bool
    {
        $this->closeHandle();
        $temporary = $this->path.'.tmp';
        // owner-only before it takes the place of the log: it holds the session
        if (@file_put_contents($temporary, $content) === strlen($content) && @chmod($temporary, 0600) && @rename($temporary, $this->path)) {
            return true;
        }
        @unlink($temporary);

        return false;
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
