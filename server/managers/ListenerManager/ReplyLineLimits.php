<?php

/**
 * Holds the four length limits ReplyChunker uses to cut a reply into lines.
 *
 * Without arguments these are ReplyChunker's built-in lengths. Callers may
 * pass other lengths; nothing here reads configuration.
 */
declare(strict_types=1);

namespace Chim\Managers\ListenerManager;

final class ReplyLineLimits
{
    /** Characters the first line needs before a sentence end can close it. */
    public readonly int $firstLineMin;

    /** Characters every later line needs before a full stop can close it. */
    public readonly int $laterLineMin;

    /** A line or sentence longer than this many characters is closed or cut at other punctuation. */
    public readonly int $max;

    /** Fewest characters a cut inside a sentence leaves before it. */
    public readonly int $minCut;

    /**
     * Creates the limits; without arguments they are the defaults of ReplyChunker.
     *
     * A minimum above the cap counts as the cap, so a line that has reached
     * the cap can always be closed.
     */
    public function __construct(
        int $firstLineMin = ReplyChunker::FIRST_LINE_MIN_CHARACTERS,
        int $laterLineMin = ReplyChunker::LATER_LINE_MIN_CHARACTERS,
        int $max = ReplyChunker::MAX_SENTENCE_CHARACTERS,
        int $minCut = ReplyChunker::MIN_CUT_CHARACTERS
    ) {
        $this->max = max(1, $max);
        $this->firstLineMin = min($firstLineMin, $this->max);
        $this->laterLineMin = min($laterLineMin, $this->max);
        $this->minCut = min($minCut, $this->max);
    }
}
