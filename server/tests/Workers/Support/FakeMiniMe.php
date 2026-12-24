<?php

/**
 * Stands in for the MiniMe service in tests: scripted triggers and embeddings made from keywords.
 *
 * An embedding has one axis per keyword of KEYWORDS; a text points along the
 * axes of the keywords it contains, so texts that share keywords are similar.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers\Support;

use Chim\Core\Entities\System\Memory;
use Chim\Managers\MemoryManager\DialogueIntent;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClientInterface;
use Closure;

final class FakeMiniMe implements MiniMeClientInterface
{
    private const KEYWORDS = ['dragon', 'sweetroll', 'bandit', 'wedding', 'sword'];

    /** @var array<int, string> Texts given to embed(), in order. */
    public array $embedded = [];

    /** Called after each embed() records its text, including a call that returns no vector. */
    public ?Closure $afterEmbed = null;

    /**
     * Keeps the memory trigger answer analyze() gives; $available false makes embed() answer nothing.
     */
    public function __construct(
        private readonly ?bool $memoryTrigger = true,
        private readonly bool $available = true,
        private readonly int $dimensions = 384,
    ) {
    }

    /**
     * Returns the scripted memory trigger with the keyword embedding of the text.
     */
    public function analyze(string $text): DialogueIntent
    {
        return new DialogueIntent($this->memoryTrigger, null, $this->embed($text));
    }

    /**
     * Returns the normalized keyword vector of the text, or null when unavailable or when it has no keyword.
     *
     * @return array<int, float>|null
     */
    public function embed(string $text): ?array
    {
        $this->embedded[] = $text;
        if ($this->afterEmbed !== null) {
            ($this->afterEmbed)();
        }
        if (!$this->available) {
            return null;
        }

        return self::vector($text, $this->dimensions);
    }

    /**
     * Names the fake model like the real client does.
     */
    public function modelName(): string
    {
        return Memory::EMBEDDING_MODEL;
    }

    /**
     * Builds the keyword vector of a text; a text without keywords points along the last axis.
     *
     * @return array<int, float>
     */
    public static function vector(string $text, int $dimensions = 384): array
    {
        $vector = array_fill(0, $dimensions, 0.0);
        foreach (self::KEYWORDS as $axis => $keyword) {
            if (str_contains(mb_strtolower($text), $keyword)) {
                $vector[$axis] = 1.0;
            }
        }
        if (array_sum($vector) === 0.0) {
            $vector[$dimensions - 1] = 1.0;
        }
        $length = sqrt(array_sum(array_map(static fn (float $value): float => $value * $value, $vector)));

        return array_map(static fn (float $value): float => $value / $length, $vector);
    }
}
