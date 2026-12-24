<?php

/**
 * Splits a run of context events into the windows that become long-term memories.
 *
 * The split depends only on the events, so the same events always give the
 * same windows, which is what lets the worker resume and repeat safely. A new
 * segment starts at every location change, when the game-time bucket changes,
 * or when the segment would grow past the token limit. A bucket change does
 * not cut a conversation still going on: the cut waits until that
 * conversation ends, at a spoken line after the quiet gap or between NPCs who
 * did not speak or listen in it, or at any other event after the quiet gap.
 * Segments with fewer
 * events than the minimum are joined with the next ones. A window is closed,
 * and can be summarized, only when the next segment has already started and
 * its last event is old enough that no late event can still belong to it.
 */
declare(strict_types=1);

namespace Chim\Workers\MemoryContext;

final class ContextWindows
{
    // The lines of a conversation with the player; barks and Background Life talk do not keep one going.
    private const SPOKEN_TYPES = ['dialogue', 'menu_dialogue'];

    /**
     * Keeps the settings of the split.
     *
     * @param int $bucketGamets Length of a time bucket, in gamets.
     * @param int $minEvents Fewest events a window may have.
     * @param int $settleGamets How long a window must have ended before the newest event.
     * @param int $maxTokens Largest estimated size of a segment.
     * @param int $quietGamets Silence after which a conversation is over; 0 lets bucket changes cut conversations at once.
     */
    public function __construct(
        private readonly int $bucketGamets,
        private readonly int $minEvents,
        private readonly int $settleGamets,
        private readonly int $maxTokens,
        private readonly int $quietGamets = 0
    ) {
    }

    /**
     * Returns the closed windows, in order, as lists of positions in $events.
     *
     * @param array<int, array{type: string, gamets: int, tokens: int}> $events Events in timeline order.
     * @param int $latestGamets Game time of the newest event of the playthrough.
     * @return array<int, array<int, int>>
     */
    public function closed(array $events, int $latestGamets): array
    {
        $events = array_values($events);
        $windows = [];
        $window = [];
        foreach ($this->segments($events) as $segment) {
            if (count($window) >= $this->minEvents) {
                // The window is complete and a following segment exists, so nothing can be added to it.
                $windows[] = $window;
                $window = [];
            }
            $window = [...$window, ...$segment];
        }

        $closed = [];
        foreach ($windows as $positions) {
            if ($events[end($positions)]['gamets'] > $latestGamets - $this->settleGamets) {
                break;
            }
            $closed[] = $positions;
        }

        return $closed;
    }

    /**
     * Cuts the events into segments at location changes, bucket changes, and the token limit.
     *
     * @param array<int, array{type: string, gamets: int, tokens: int}> $events
     * @return array<int, array<int, int>>
     */
    private function segments(array $events): array
    {
        $segments = [];
        $segment = [];
        $tokens = 0;
        $bucket = null;
        // The current conversation: when its last line was said and who spoke or listened in it.
        $lastSpoken = null;
        $lastLive = null;
        $talkers = [];
        // A bucket change that waits for the current conversation to end.
        $bucketCutWaiting = false;
        foreach ($events as $position => $event) {
            $eventBucket = intdiv($event['gamets'], $this->bucketGamets);
            $spoken = in_array($event['type'], self::SPOKEN_TYPES, true);
            $eventTalkers = $event['talkers'] ?? [];
            $conversation = $event['conversation'] ?? null;
            // A second conversation can start just over a bucket boundary while the first is still
            // audible. Keep the cut pending for both, up to the usual hard location and token limits.
            $continues = ($lastLive !== null && $event['gamets'] - $lastLive < $this->quietGamets)
                || ($conversation === null && $this->continuesConversation($event['gamets'], $spoken, $eventTalkers, $lastSpoken, $talkers));
            $bucketCutWaiting = $bucketCutWaiting || ($bucket !== null && $eventBucket !== $bucket);
            $startsNew = $segment !== [] && (
                $event['type'] === 'location'
                || ($bucketCutWaiting && !$continues)
                || $tokens + $event['tokens'] > $this->maxTokens
            );
            if ($startsNew) {
                $segments[] = $segment;
                $segment = [];
                $tokens = 0;
                $lastLive = null;
                $bucketCutWaiting = false;
            }
            if ($conversation !== null) {
                $lastLive = $event['gamets'];
            }
            if ($spoken) {
                $talkers = $continues || $lastSpoken === null ? array_values(array_unique([...$talkers, ...$eventTalkers])) : $eventTalkers;
                $lastSpoken = $event['gamets'];
            }
            $segment[] = $position;
            $tokens += $event['tokens'];
            $bucket = $eventBucket;
        }
        if ($segment !== []) {
            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * Tells whether an event belongs to the conversation going on, so a waiting bucket change must not cut before it.
     *
     * Without a quiet gap nothing does. A spoken line continues it when it
     * comes within the quiet gap of the last one and shares a speaking or
     * listening NPC with it (or names none, like the player alone); any other
     * event continues it within the quiet gap.
     *
     * @param list<int> $eventTalkers
     * @param list<int> $talkers
     */
    private function continuesConversation(int $gamets, bool $spoken, array $eventTalkers, ?int $lastSpoken, array $talkers): bool
    {
        if ($this->quietGamets <= 0 || $lastSpoken === null || $gamets - $lastSpoken >= $this->quietGamets) {
            return false;
        }

        return !$spoken || $eventTalkers === [] || $talkers === [] || array_intersect($eventTalkers, $talkers) !== [];
    }
}
