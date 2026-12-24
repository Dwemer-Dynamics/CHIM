<?php

/**
 * Describes the MiniMe service: it classifies whether a line needs memories and turns text into a vector.
 */
declare(strict_types=1);

namespace Chim\Managers\MemoryManager\MiniMe;

use Chim\Managers\MemoryManager\DialogueIntent;

interface MiniMeClientInterface
{
    /**
     * Asks for the triggers and the embedding of a line at once; any answer that fails or is not asked for is null in the result.
     */
    public function analyze(string $text): DialogueIntent;

    /**
     * Returns the embedding of a text, or null when MiniMe did not answer with the installed 384-number model.
     *
     * @return array<int, float>|null
     */
    public function embed(string $text): ?array;

    /**
     * Returns the name stored with the vectors this client writes: minime-384.
     */
    public function modelName(): string;
}
