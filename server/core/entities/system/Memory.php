<?php

/**
 * Provides application-facing operations for long-term memories (core_memory).
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\MemoryDAO;
use Chim\Core\Entities\Base\AbstractMemory;
use InvalidArgumentException;

class Memory extends AbstractMemory
{
    use CopiesMappedEntity;

    // source_type of the memories summarized from context events.
    public const SOURCE_CONTEXT = MemoryDAO::SOURCE_CONTEXT;
    public const SOURCE_INDIVIDUAL = MemoryDAO::SOURCE_INDIVIDUAL;
    // The tags of a memory of quest lines, remembered only by the followers who learned them.
    public const QUEST_PROGRESS_TAGS = MemoryDAO::QUEST_PROGRESS_TAGS;
    // The status of a marker row that closes a context window with no dialogue; it is not a memory.
    public const STATUS_SKIPPED = MemoryDAO::STATUS_SKIPPED;
    // The installed MiniMe embedding. Callers use these instead of a saved size or model override.
    public const EMBEDDING_DIMENSIONS = MemoryDAO::EMBEDDING_DIMENSIONS;
    public const EMBEDDING_MODEL = MemoryDAO::EMBEDDING_MODEL;

    // How a memory can have felt, in lower case; '' means no clear emotion. A dialogue reply stores its mood as
    // one free emotion word, which emotionOf() turns into one of these before it is compared with a memory.
    public const EMOTIONS = [
        'happy', 'sad', 'angry', 'fearful', 'surprised', 'disgusted', 'calm', 'amused',
        'proud', 'grateful', 'hopeful', 'worried', 'ashamed', 'affectionate', 'curious',
    ];
    // What kind of event a memory is.
    public const TYPES = ['experience', 'relationship', 'conflict', 'loss', 'achievement', 'discovery', 'promise', 'routine'];
    // What a memory counts as when nothing judged it: memories stored before these fields, and copied entries.
    public const DEFAULT_TYPE = MemoryDAO::DEFAULT_TYPE;
    public const DEFAULT_IMPORTANCE = MemoryDAO::DEFAULT_IMPORTANCE;
    // Free emotion words a reply or the LLM may use, and the emotion of EMOTIONS each one counts as.
    // "neutral", the reply's usual word, is left out on purpose: it is no clear emotion.
    private const EMOTION_SYNONYMS = [
        'irritated' => 'angry', 'annoyed' => 'angry', 'furious' => 'angry', 'enraged' => 'angry', 'mad' => 'angry',
        'irate' => 'angry', 'frustrated' => 'angry', 'hostile' => 'angry', 'resentful' => 'angry', 'offended' => 'angry',
        'indignant' => 'angry', 'outraged' => 'angry',
        'sorrowful' => 'sad', 'melancholy' => 'sad', 'melancholic' => 'sad', 'grieving' => 'sad', 'upset' => 'sad',
        'unhappy' => 'sad', 'depressed' => 'sad', 'mournful' => 'sad', 'disappointed' => 'sad', 'gloomy' => 'sad',
        'joyful' => 'happy', 'cheerful' => 'happy', 'glad' => 'happy', 'delighted' => 'happy', 'excited' => 'happy',
        'content' => 'happy', 'pleased' => 'happy', 'elated' => 'happy',
        'afraid' => 'fearful', 'scared' => 'fearful', 'frightened' => 'fearful', 'terrified' => 'fearful',
        'anxious' => 'worried', 'nervous' => 'worried', 'concerned' => 'worried', 'uneasy' => 'worried',
        'apprehensive' => 'worried',
        'shocked' => 'surprised', 'astonished' => 'surprised', 'amazed' => 'surprised', 'startled' => 'surprised',
        'repulsed' => 'disgusted', 'revolted' => 'disgusted', 'contemptuous' => 'disgusted',
        'relaxed' => 'calm', 'serene' => 'calm', 'peaceful' => 'calm', 'composed' => 'calm',
        'playful' => 'amused', 'teasing' => 'amused', 'sarcastic' => 'amused', 'mischievous' => 'amused',
        'laughing' => 'amused',
        'confident' => 'proud', 'smug' => 'proud', 'triumphant' => 'proud',
        'thankful' => 'grateful', 'appreciative' => 'grateful',
        'optimistic' => 'hopeful', 'eager' => 'hopeful',
        'embarrassed' => 'ashamed', 'guilty' => 'ashamed', 'sheepish' => 'ashamed',
        'loving' => 'affectionate', 'tender' => 'affectionate', 'warm' => 'affectionate', 'fond' => 'affectionate',
        'flirtatious' => 'affectionate',
        'inquisitive' => 'curious', 'intrigued' => 'curious', 'interested' => 'curious', 'puzzled' => 'curious',
    ];

    /**
     * Returns the emotion of EMOTIONS a free emotion word counts as, or '' when it is none of them.
     *
     * The word is compared trimmed and in lower case, first with EMOTIONS,
     * then with the synonyms, so "Irritated" counts as "angry". This is the
     * one place a reply's mood and the LLM's answer are mapped onto the list.
     */
    public static function emotionOf(string $word): string
    {
        $word = mb_strtolower(trim($word));
        if (in_array($word, self::EMOTIONS, true)) {
            return $word;
        }

        return self::EMOTION_SYNONYMS[$word] ?? '';
    }

    /**
     * Checks a value written to emotion, importance or memory_type through the edit API, and returns what is stored.
     *
     * An author must give exactly one of EMOTIONS or '', one of TYPES, and an
     * importance from 0 to 1; any other column is returned unchanged.
     *
     * @throws InvalidArgumentException When the value is not allowed.
     */
    public static function checkEditedField(string $column, mixed $value): mixed
    {
        $allowed = match ($column) {
            'emotion' => ['', ...self::EMOTIONS],
            'memory_type' => self::TYPES,
            'importance' => null,
            default => false,
        };
        if ($allowed === false) {
            return $value;
        }
        if ($allowed === null) {
            if (!is_float($value) || $value < 0.0 || $value > 1.0) {
                throw new InvalidArgumentException('must be a number from 0 to 1.');
            }

            return $value;
        }
        if (!in_array($value, $allowed, true)) {
            throw new InvalidArgumentException('must be one of: ' . implode(', ', $column === 'emotion' ? ["''", ...self::EMOTIONS] : $allowed) . '.');
        }

        return $value;
    }

    /**
     * Reads and locks one context window's events, the names used, and the previous window, in a worker capture.
     *
     * @param array<int, int> $eventIds
     * @param array<int, int> $characterIds
     * @return array{fingerprint: ?string, names: array<int, ?string>, end: ?array, previous: list<array{id: int, text: string, owner: ?int, characters: list<int>}>}
     */
    public static function captureContextWork(string $playthroughId, array $eventIds, array $characterIds): array
    {
        return MemoryDAO::captureContextWork($playthroughId, $eventIds, $characterIds);
    }

    /**
     * Stores a captured window's episodes, all or none, only if every captured input is unchanged.
     *
     * Throws UnexpectedValueException when the window is already stored, so
     * the guarded publication rolls back as a whole; catch it outside it.
     *
     * @param array<string, mixed> $work
     * @param array<int, array{text: string, tags: string, emotion?: string, importance?: float, type?: string}> $episodes
     */
    public static function commitContextWork(string $playthroughId, array $work, array $episodes): bool
    {
        return MemoryDAO::commitContextWork($playthroughId, $work, $episodes);
    }

    /**
     * Reads and locks the memory an embedding is computed from, in a worker capture; null when gone or empty.
     *
     * @return array{id: int, playthrough_id: string, text: string, tags: string}|null
     */
    public static function captureEmbeddingWork(int $memoryId): ?array
    {
        return MemoryDAO::captureEmbeddingWork($memoryId);
    }

    /**
     * Returns what a memory's vector is made from: its text, then its tags on a "Tags:" line when it has any.
     *
     * The tags the summary wrote name the people, places and things of the
     * episode; with them the vector matches lines about those better, and
     * fewer unrelated memories come back (tests/memory-eval.php).
     */
    public static function embeddingInput(string $text, string $tags): string
    {
        return trim($tags) === '' ? $text : "{$text}\nTags: {$tags}";
    }

    /**
     * Stores a captured minime-384 embedding only on the exact unchanged memory row.
     *
     * Returns false, writing nothing, when it was deleted or changed, or when
     * another model already owns the row.
     *
     * @param array{id: int, playthrough_id: string, text: string} $work
     * @param array<int, float> $embedding
     */
    public static function commitEmbedding(array $work, int $dimensions, array $embedding, string $model): bool
    {
        return MemoryDAO::commitEmbedding($work, $dimensions, $embedding, $model);
    }

    /**
     * Stores entries copied from a source table, skipping those already stored, and returns how many were added.
     *
     * @param array<int, array{playthrough_id: string, gamets: int, gametm: int, source_type: string, source_key: string,
     *     source_id: int|null, owner_character_id: int|null, character_ids: array<int, int>, location_id: int|null,
     *     text: string, tags: string, plugin_id?: string|null}> $entries
     */
    public static function recordCopies(array $entries): int
    {
        return MemoryDAO::addCopies($entries);
    }

    /**
     * Returns where the last summarized context window ends, or null before the first one.
     *
     * @return array{gamets: int, gametm: int, event_id: int}|null
     */
    public static function findLastContextEnd(string $playthroughId): ?array
    {
        return MemoryDAO::findLastContextEnd($playthroughId);
    }

    /**
     * Returns the episodes of the last summarized context window, in order.
     *
     * @return array<int, string>
     */
    public static function findLastContextTexts(string $playthroughId): array
    {
        return MemoryDAO::findLastContextTexts($playthroughId);
    }

    /**
     * Returns the memories a character remembers after a game time, oldest first.
     *
     * @return array<int, self>
     */
    public static function findRememberedAfter(
        string $playthroughId,
        int $characterId,
        int $afterGamets,
        int $limit,
        bool $individualBank = false
    ): array {
        return array_map(
            static fn (AbstractMemory $memory): self => self::copyOf($memory),
            MemoryDAO::findRememberedAfter($playthroughId, $characterId, $afterGamets, $limit, $individualBank)
        );
    }

    /**
     * Tells whether a carried recall of this memory may be shown to this NPC.
     */
    public static function allowsCarriedRecall(string $playthroughId, int $characterId, int $memoryId): bool
    {
        return MemoryDAO::allowsCarriedRecall($playthroughId, $characterId, $memoryId);
    }

    /**
     * Finds the memories a character remembers that best match a text, with their vector and full-text signals.
     *
     * Each also carries its place, characters, emotion, importance and type, to order the ones that pass.
     *
     * @param array<int, float>|null $embedding
     * @param array<int, int> $excludeIds
     * @return array<int, array{id: int, text: string, gamets: int, reinforced_at: int|null, strength: int, similarity: float|null, text_rank: float,
     *     location_id: int|null, location_name: string, tags: string, character_ids: array<int, int>, emotion: string, importance: float, memory_type: string}>
     */
    public static function search(
        string $playthroughId,
        int $characterId,
        int $newestGamets,
        ?array $embedding,
        int $dimensions,
        string $textQuery,
        array $excludeIds,
        int $perSignal,
        bool $english = false
    ): array {
        return MemoryDAO::search($playthroughId, $characterId, $newestGamets, $embedding, $dimensions, $textQuery, $excludeIds, $perSignal, $english);
    }

    /**
     * Returns a page of the memories an NPC can recall now, newest first. See MemoryDAO::listRecalled().
     *
     * @return list<array<string, mixed>>
     */
    public static function listRecalled(
        string $playthroughId,
        int $characterId,
        int $newestGamets,
        ?int $fromGamets,
        ?int $toGamets,
        ?string $pluginId,
        bool $withEmbedding,
        int $limit,
        int $offset
    ): array {
        return MemoryDAO::listRecalled($playthroughId, $characterId, $newestGamets, $fromGamets, $toGamets, $pluginId, $withEmbedding, $limit, $offset);
    }

    /**
     * Deletes one memory a plugin added; false when no memory of that source and plugin has this id.
     */
    public static function removePluginMemory(int $memoryId, string $sourceType, string $pluginId): bool
    {
        return MemoryDAO::deletePluginMemory($memoryId, $sourceType, $pluginId);
    }

    /**
     * Returns memories still waiting for a minime-384 vector, newest first.
     *
     * Rows named for another model are not included.
     *
     * @return array<int, array{id: int, text: string}>
     */
    public static function findUnembedded(int $dimensions, string $model, int $limit): array
    {
        return MemoryDAO::findUnembedded($dimensions, $model, $limit);
    }

    /**
     * Counts the memories still waiting for a vector of this size from this model.
     */
    public static function countUnembedded(int $dimensions, string $model): int
    {
        return MemoryDAO::countUnembedded($dimensions, $model);
    }

    /**
     * Stores the vector of one memory; returns false when the memory no longer exists.
     *
     * @param array<int, float> $embedding
     */
    public static function saveEmbedding(int $memoryId, int $dimensions, array $embedding, string $model): bool
    {
        return MemoryDAO::saveEmbedding($memoryId, $dimensions, $embedding, $model);
    }

    /**
     * Returns the NPCs whose middle-term memory is due for an update, the one waiting longest first.
     *
     * Only NPCs with an eligible current actor endpoint under the captured
     * control's registration protocol count; null control means protocol 1.
     *
     * @param array<string, mixed>|null $control
     * @return array<int, array{character_id: int, name: string, cursor: int, pending: int}>
     */
    public static function findMiddleTermCandidates(
        string $playthroughId,
        bool $globalEnabled,
        int $minNew,
        int $minFirst,
        int $limit,
        ?array $control = null
    ): array {
        return MemoryDAO::findMiddleTermCandidates($playthroughId, $globalEnabled, $minNew, $minFirst, $limit, $control);
    }
}
