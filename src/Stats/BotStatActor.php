<?php

declare(strict_types=1);

namespace LaraGram\Server\Stats;

/**
 * BotStatActor: the statistics of a bot (or of the whole server when it has
 * no parent) over the whole run, 5 seconds, a minute and an hour; events of
 * a bot are also added to its parent.
 *
 * The events of the current second are summed up first and added to the
 * windows once the second is over or the statistics are read, so a request
 * costs a few additions instead of an update of every window.
 */
final class BotStatActor
{
    private const DESCRIPTIONS = ['inf', '5sec', '1min', '1hour'];
    private const DURATIONS = [0, 5, 60, 60 * 60];

    /** @var list<TimedStat<BotStat>> */
    private array $stats = [];

    private float $lastActivityTimestamp = -1e9;

    private int $activeRequestCount = 0;

    private int $activeFileUploadBytes = 0;

    private int $activeFileUploadCount = 0;

    /** The events of the second that started at $pendingSecond, not added to the windows yet. */
    private BotStat $pending;

    private float $pendingSecond = 0.0;

    private bool $hasPending = false;

    public function __construct(private readonly ?self $parent = null)
    {
        $this->pending = new BotStat();
        $now = microtime(true);
        foreach (self::DURATIONS as $duration) {
            $this->stats[] = new TimedStat(static fn (): BotStat => new BotStat(), (float) $duration, $now);
        }
    }

    public function addRequest(int $size, int $fileCount, int $filesSize, int $filesMaxSize): void
    {
        $stat = $this->pending(microtime(true));
        $stat->requestCount++;
        $stat->requestBytes += $size;
        $stat->requestFileCount += $fileCount;
        $stat->requestFilesBytes += $filesSize;
        if ($filesMaxSize > $stat->requestFilesMaxBytes) {
            $stat->requestFilesMaxBytes = $filesMaxSize;
        }
        $this->activeRequestCount++;
        $this->activeFileUploadCount += $fileCount;
        $this->activeFileUploadBytes += $filesSize;
        $this->parent?->addRequest($size, $fileCount, $filesSize, $filesMaxSize);
    }

    public function addResponse(bool $isOk, int $size, int $fileCount, int $filesSize): void
    {
        $stat = $this->pending(microtime(true));
        $stat->responseCount++;
        if ($isOk) {
            $stat->responseCountOk++;
        } else {
            $stat->responseCountError++;
        }
        $stat->responseBytes += $size;
        $this->activeRequestCount = max(0, $this->activeRequestCount - 1);
        $this->activeFileUploadCount = max(0, $this->activeFileUploadCount - $fileCount);
        $this->activeFileUploadBytes = max(0, $this->activeFileUploadBytes - $filesSize);
        $this->parent?->addResponse($isOk, $size, $fileCount, $filesSize);
    }

    public function addUpdate(): void
    {
        $this->pending(microtime(true))->updateCount++;
        $this->parent?->addUpdate();
    }

    /**
     * The sums of the current second, after adding those of an earlier one to the windows.
     */
    private function pending(float $now): BotStat
    {
        $this->lastActivityTimestamp = $now;
        $second = floor($now);
        if ($second !== $this->pendingSecond) {
            $this->flush();
            $this->pendingSecond = $second;
        }
        $this->hasPending = true;

        return $this->pending;
    }

    private function flush(): void
    {
        if (!$this->hasPending) {
            return;
        }
        $pending = $this->pending;
        $this->pending = new BotStat();
        $this->hasPending = false;
        $apply = static function (BotStat $stat) use ($pending): void {
            $stat->add($pending);
        };
        foreach ($this->stats as $stat) {
            $stat->addEvent($apply, $this->pendingSecond);
        }
    }

    /**
     * BotStatActor::as_vector: each counter per second over every duration.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function asVector(float $now): array
    {
        $this->flush();
        $result = [];
        foreach ($this->stats as $i => $timed) {
            [$stat, $duration] = $timed->statDuration($now);
            $stat->normalize($duration);
            foreach ($stat->asVector() as $j => [$key, $value]) {
                if ($i === 0) {
                    $result[$j] = [$key, $value];
                } else {
                    $result[$j][1] .= "\t".$value;
                }
            }
        }

        return $result;
    }

    public static function getDescription(): string
    {
        return 'DURATION'."\t".implode("\t", self::DESCRIPTIONS);
    }

    public function getScore(float $now): float
    {
        $this->flush();
        [$minute, $minuteDuration] = $this->stats[2]->statDuration($now);
        $minuteScore = $minute->requestCount + $minute->updateCount;
        if ($minuteDuration != 0.0) {
            $minuteScore /= $minuteDuration;
        }
        [$all, $allDuration] = $this->stats[0]->statDuration($now);
        $allTimeScore = 0.01 * ($all->requestCount + $all->updateCount);
        if ($allDuration != 0.0) {
            $allTimeScore /= $allDuration;
        }

        return $minuteScore + $allTimeScore + (float) max($this->activeRequestCount - 10, 0) + $this->activeFileUploadBytes * 1e-8;
    }

    public function getMinuteUpdateCount(float $now): float
    {
        // asked on every request: the current second is not added for it
        $minute = $this->stats[2]->getStat($now);
        $duration = $this->stats[2]->duration($now);
        $count = $minute->updateCount + ($this->hasPending ? $this->pending->updateCount : 0.0);

        return $duration != 0.0 ? $count / $duration : $count;
    }

    public function getActiveRequestCount(): int
    {
        return $this->activeRequestCount;
    }

    public function getActiveFileUploadBytes(): int
    {
        return $this->activeFileUploadBytes;
    }

    public function getActiveFileUploadCount(): int
    {
        return $this->activeFileUploadCount;
    }

    public function isActive(float $now): bool
    {
        return $this->lastActivityTimestamp > $now - 86400;
    }
}
