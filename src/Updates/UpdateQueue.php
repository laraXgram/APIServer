<?php

declare(strict_types=1);

namespace LaraGram\Server\Updates;

use LaraGram\MTProto\Contracts\Store;

/**
 * The pending updates of one bot: a port of td::TQueue for a single queue.
 *
 * The queue lives in memory and is persisted in an {@see UpdateLog}, so a
 * restart resumes with the same updates and update identifiers.
 */
final class UpdateQueue
{
    public const MAX_ID = 2000000000;
    private const MAX_EVENT_LENGTH = 65536 * 8;
    private const MAX_QUEUE_EVENTS = 100000;
    private const MAX_TOTAL_EVENT_LENGTH = 1 << 27;

    /** @var array<int, array{0: string, 1: int, 2: int}> id => [data, expires_at, extra], ascending */
    private array $events = [];

    private int $tailId = 0;

    private int $totalEventLength = 0;

    /** The log is rewritten once it is this large and mostly forgotten events. */
    private const COMPACT_MIN_SIZE = 1 << 20;

    /**
     * @param Store|null $legacy the store earlier versions kept the queue in, one key per event;
     *                           its events are moved into the log when the log is new
     */
    public function __construct(private readonly UpdateLog $log, ?Store $legacy = null)
    {
        [$this->events, $this->tailId] = $log->replay();
        foreach ($this->events as [$data]) {
            $this->totalEventLength += strlen($data);
        }

        if ($legacy !== null && $this->events === [] && $this->tailId === 0) {
            $this->importLegacy($legacy);
        }
    }

    /**
     * @return int the new event identifier, or 0 when the event is rejected
     */
    public function push(string $data, int $expiresAt, int $extra = 0): int
    {
        $length = strlen($data);
        if ($length === 0 || $length > self::MAX_EVENT_LENGTH || count($this->events) >= self::MAX_QUEUE_EVENTS
            || $this->totalEventLength > self::MAX_TOTAL_EVENT_LENGTH - $length || $expiresAt <= 0) {
            return 0;
        }

        if ($this->tailId === 0 || $this->tailId + 1 >= self::MAX_ID) {
            if ($this->tailId !== 0) {
                $this->clear(0);
                $this->log->flush();
            }
            $this->tailId = random_int(2 * max(self::MAX_QUEUE_EVENTS, 1000000) + 1, intdiv(self::MAX_ID, 2));
        }

        $id = $this->tailId;
        $this->events[$id] = [$data, $expiresAt, $extra];
        $this->totalEventLength += $length;
        $this->tailId = $id + 1;

        $this->log->push($id, $data, $expiresAt, $extra);

        return $id;
    }

    public function getHead(): int
    {
        return $this->events === [] ? $this->tailId : array_key_first($this->events);
    }

    public function getTail(): int
    {
        return $this->tailId;
    }

    public function size(): int
    {
        return count($this->events);
    }

    /**
     * TQueue::get: events from $fromId on, dropping expired ones (and, with
     * $forgetPrevious, everything before $fromId).
     *
     * @return array{0: list<array{id: int, data: string, expires_at: int, extra: int}>, 1: int}|null
     *         [events, queue size], or null when $fromId is out of range
     */
    public function get(int $fromId, bool $forgetPrevious, int $now, int $limit): ?array
    {
        if ($this->tailId === 0 && $this->events === []) {
            return [[], 0];
        }
        if ($fromId > $this->tailId + 10 || $fromId < $this->getHead() - self::MAX_QUEUE_EVENTS) {
            return null;
        }

        if ($forgetPrevious) {
            $this->forgetBefore($fromId);
        }

        $result = [];
        if ($this->tailId - $fromId < count($this->events)) {
            // close to the tail, as a consumer that keeps up is: look the identifiers up instead of walking the whole queue
            for ($id = max($fromId, 0); $id < $this->tailId; $id++) {
                if (!isset($this->events[$id])) {
                    continue;
                }
                [$data, $expiresAt, $extra] = $this->events[$id];
                if ($expiresAt < $now) {
                    $this->remove($id);
                    $this->log->forget($id);
                    continue;
                }
                if (count($result) === $limit) {
                    break;
                }
                $result[] = ['id' => $id, 'data' => $data, 'expires_at' => $expiresAt, 'extra' => $extra];
            }
        } else {
            foreach ($this->events as $id => [$data, $expiresAt, $extra]) {
                if ($id < $fromId) {
                    continue;
                }
                if ($expiresAt < $now) {
                    $this->remove($id);
                    $this->log->forget($id);
                    continue;
                }
                if (count($result) === $limit) {
                    break;
                }
                $result[] = ['id' => $id, 'data' => $data, 'expires_at' => $expiresAt, 'extra' => $extra];
            }
        }

        $this->compactIfWasteful();

        return [$result, count($this->events)];
    }

    /**
     * Forget every event before $id (the offset of getUpdates).
     */
    public function forgetBefore(int $id): void
    {
        $removed = false;
        foreach ($this->events as $eventId => $_) {
            if ($eventId >= $id) {
                break;
            }
            $this->remove($eventId);
            $removed = true;
        }

        if ($removed) {
            $this->log->forgetBefore($id);
            $this->compactIfWasteful();
        }
    }

    public function forget(int $id): void
    {
        if (isset($this->events[$id])) {
            $this->remove($id);
            $this->log->forget($id);
            $this->compactIfWasteful();
        }
    }

    /**
     * Drop everything but the newest $keepCount events.
     */
    public function clear(int $keepCount): void
    {
        $drop = count($this->events) - $keepCount;
        if ($drop <= 0) {
            return;
        }
        foreach ($this->events as $id => $_) {
            if ($drop-- <= 0) {
                break;
            }
            $this->remove($id);
        }

        $this->log->forgetBefore($this->getHead());
        $this->compactIfWasteful();
    }

    /**
     * Delete expired events.
     */
    public function runGc(int $now): int
    {
        $deleted = 0;
        foreach ($this->events as $id => [, $expiresAt]) {
            if ($expiresAt < $now) {
                $this->remove($id);
                $this->log->forget($id);
                $deleted++;
            }
        }

        if ($deleted > 0) {
            $this->compactIfWasteful();
        }

        return $deleted;
    }

    /**
     * Forget the queue entirely (logOut).
     */
    public function destroy(): void
    {
        $this->events = [];
        $this->totalEventLength = 0;
        $this->tailId = 0;
        $this->log->delete();
    }

    private function remove(int $id): void
    {
        $this->totalEventLength -= strlen($this->events[$id][0]);
        unset($this->events[$id]);
    }

    /**
     * Rewrite the log once forgotten events make up most of it.
     */
    private function compactIfWasteful(): void
    {
        $size = $this->log->size();
        $live = count($this->events) * UpdateLog::PUSH_OVERHEAD + $this->totalEventLength;
        if ($size >= self::COMPACT_MIN_SIZE && $size > 2 * $live) {
            $this->log->rewrite($this->tailId, $this->events);
        }
    }

    /**
     * Move the events of the store earlier versions kept the queue in
     * ("meta" = "<tail>:<head>", one "e<id>" key per event) into the log.
     */
    private function importLegacy(Store $store): void
    {
        $meta = $store->get('meta');
        if ($meta === null || !str_contains($meta, ':')) {
            return;
        }

        [$tail, $head] = array_map('intval', explode(':', $meta, 2));
        if ($tail <= 0 || $head <= 0 || $head > $tail) {
            return;
        }

        // events pushed after the last meta write: the tail moves on while keys exist
        while ($store->has('e'.$tail)) {
            $tail++;
        }

        for ($id = $head; $id < $tail; $id++) {
            $raw = $store->get('e'.$id);
            if ($raw === null) {
                continue;
            }
            $event = json_decode($raw, true);
            if (!is_array($event) || count($event) !== 3) {
                continue;
            }
            $this->events[$id] = [(string) $event[0], (int) $event[1], (int) $event[2]];
            $this->totalEventLength += strlen((string) $event[0]);
        }
        $this->tailId = $tail;

        $this->log->rewrite($this->tailId, $this->events);
    }
}
