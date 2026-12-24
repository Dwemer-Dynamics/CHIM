<?php

/**
 * Validates and renders the NPC profile values that have rules beyond plain text: goals, expertise and Custom.
 *
 * Goals are stored in core_npc.goals (JSONB) as a list of objects
 * {"id": "...", "text": "...", "status": "active|completed|abandoned"}.
 * Free text stored as a JSON string is never split into goals or given a
 * status, it is only shown as it was. Catalog goals are read only from an
 * explicit bullet list (parseCatalogGoals()). Only active goals reach the
 * prompt. The retired skills column is not
 * edited any more; text still stored there is shown as expertise after the
 * background, the same form the biography import writes into the background.
 * Custom is the author's own guidance for one NPC (core_npc_custom, see
 * validateCustom()). Background Life goals are a separate text column
 * (validateBackgroundLifeGoals()); they are not dialogue goals. A copy of
 * that text left under the same name in metadata or extended_data is not a
 * second store (withoutBackgroundLifeGoals()). Every rule here works on plain
 * values and never touches the database. A sentiment seed (core_npc.sentiments)
 * holds an NPC's authored start feelings towards other named NPCs
 * (validateSentimentSeed()); SentimentSeeds turns it into the NPC's NPC -> NPC start state in each save.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Managers\SentimentManager\SentimentClassifier;
use InvalidArgumentException;

final class NpcProfileValues
{
    public const GOAL_STATUSES = ['active', 'completed', 'abandoned'];
    public const MAX_GOALS = 20;
    public const MAX_GOAL_TEXT_LENGTH = 500;
    // The line that introduces expertise after the background; the expertise text follows on the next line.
    public const EXPERTISE_HEADING = 'Expertise:';

    // The longest Custom text, in characters.
    public const MAX_CUSTOM_LENGTH = 4000;

    // The document format of core_npc.sentiments.
    public const SENTIMENT_SEED_FORMAT = 'chim-sentiment-seed-1';
    public const SENTIMENT_SEED_KINDS = ['npc'];
    // Evidence sources a seed may claim: what the author knows of the pair, never observed behaviour.
    public const SENTIMENT_SEED_SOURCES = ['Context', 'History'];
    private const SENTIMENT_SEED_TEXTS = ['relation', 'note', 'best', 'worst'];

    // The NPC column, and the legacy metadata/extended_data key of the same text.
    public const BACKGROUND_LIFE_GOALS = 'background_life_goals';
    // The longest Background Life goals text a new write may store, in characters.
    public const MAX_BACKGROUND_LIFE_GOALS_LENGTH = 20000;

    private const GOAL_ID_PATTERN = '/\A[a-z0-9][a-z0-9_-]{0,63}\z/';
    private const GOAL_KEYS = ['id', 'status', 'text'];
    // One catalog goals line: "* ", then the goal text, which neither starts nor ends with white space.
    private const CATALOG_GOAL_PATTERN = '/\A\* (\S(?:.*\S)?)\z/u';

    /**
     * Returns Custom text as it is stored, or null when it clears Custom.
     *
     * Null and blank text clear it. Other text is stored exactly as given: it
     * must be valid UTF-8 without NUL, at most MAX_CUSTOM_LENGTH characters.
     *
     * @throws InvalidArgumentException When the value cannot be Custom text.
     */
    public static function validateCustom(mixed $custom): ?string
    {
        if ($custom === null || (is_string($custom) && trim($custom) === '')) {
            return null;
        }
        if (!is_string($custom) || !mb_check_encoding($custom, 'UTF-8') || str_contains($custom, "\0")) {
            throw new InvalidArgumentException('must be UTF-8 text without NUL characters, or null.');
        }
        if (mb_strlen($custom) > self::MAX_CUSTOM_LENGTH) {
            throw new InvalidArgumentException('is longer than ' . self::MAX_CUSTOM_LENGTH . ' characters.');
        }

        return $custom;
    }

    /**
     * Returns Background Life goals as they are stored, or null when they are cleared.
     *
     * Null and blank text clear them. Other text is stored exactly as given:
     * valid UTF-8 without NUL, at most MAX_BACKGROUND_LIFE_GOALS_LENGTH
     * characters. Text already stored may be sent back unchanged when it is
     * longer, so a whole record read back can be saved.
     *
     * @throws InvalidArgumentException When the value cannot be Background Life goals.
     */
    public static function validateBackgroundLifeGoals(mixed $goals, mixed $stored = null): ?string
    {
        if ($goals === null || (is_string($goals) && trim($goals) === '')) {
            return null;
        }
        if (!is_string($goals) || !mb_check_encoding($goals, 'UTF-8') || str_contains($goals, "\0")) {
            throw new InvalidArgumentException('must be UTF-8 text without NUL characters, or null.');
        }
        if (mb_strlen($goals) > self::MAX_BACKGROUND_LIFE_GOALS_LENGTH && $goals !== $stored) {
            throw new InvalidArgumentException('is longer than ' . self::MAX_BACKGROUND_LIFE_GOALS_LENGTH . ' characters.');
        }

        return $goals;
    }

    /**
     * Returns a metadata or extended_data object without a legacy Background Life goals entry.
     *
     * The column is the only copy the editor stores. Any other value is returned unchanged.
     */
    public static function withoutBackgroundLifeGoals(mixed $document): mixed
    {
        if (!is_array($document) || !array_key_exists(self::BACKGROUND_LIFE_GOALS, $document)) {
            return $document;
        }
        unset($document[self::BACKGROUND_LIFE_GOALS]);

        return $document;
    }

    /**
     * Returns goals as they may be stored, or explains why they cannot be.
     *
     * Null clears the goals. A list must hold at most MAX_GOALS goals, each with
     * exactly id, text and status: a unique id of lower-case letters, digits,
     * "_" or "-" (at most 64), a text that is not blank (at most
     * MAX_GOAL_TEXT_LENGTH characters) and one of GOAL_STATUSES. A string is
     * legacy free text: it is accepted only when it is exactly $stored, so a
     * whole record read back can be saved unchanged, but new free text cannot
     * be written.
     *
     * @return list<array{id: string, text: string, status: string}>|string|null
     * @throws InvalidArgumentException When the value is not valid goals.
     */
    public static function validateGoals(mixed $goals, mixed $stored = null): array|string|null
    {
        if ($goals === null) {
            return null;
        }
        if (is_string($goals)) {
            if ($goals === $stored) {
                return $goals;
            }
            throw new InvalidArgumentException(
                'Goals must be a list of {"id", "text", "status"} objects; free text is only kept as it was stored.'
            );
        }
        if (!is_array($goals) || !array_is_list($goals)) {
            throw new InvalidArgumentException('Goals must be a list of {"id", "text", "status"} objects, or null.');
        }
        if (count($goals) > self::MAX_GOALS) {
            throw new InvalidArgumentException('Goals hold at most ' . self::MAX_GOALS . ' entries.');
        }
        $ids = [];
        foreach ($goals as $index => $goal) {
            $keys = is_array($goal) ? array_keys($goal) : null;
            if ($keys !== null) {
                sort($keys);
            }
            if ($keys !== self::GOAL_KEYS) {
                throw new InvalidArgumentException("Goal {$index} must have exactly the keys id, text and status.");
            }
            $id = $goal['id'];
            if (!is_string($id) || preg_match(self::GOAL_ID_PATTERN, $id) !== 1) {
                throw new InvalidArgumentException("Goal {$index} needs an id of lower-case letters, digits, '_' or '-', at most 64.");
            }
            if (isset($ids[$id])) {
                throw new InvalidArgumentException("Goal id '{$id}' is used twice.");
            }
            $ids[$id] = true;
            $text = $goal['text'];
            if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || trim($text) === ''
                || mb_strlen($text, 'UTF-8') > self::MAX_GOAL_TEXT_LENGTH) {
                throw new InvalidArgumentException(
                    "Goal '{$id}' needs a text that is not blank, at most " . self::MAX_GOAL_TEXT_LENGTH . ' characters.'
                );
            }
            if (!in_array($goal['status'], self::GOAL_STATUSES, true)) {
                throw new InvalidArgumentException("Goal '{$id}' needs a status of " . implode(', ', self::GOAL_STATUSES) . '.');
            }
        }

        return array_map(
            static fn (array $goal): array => ['id' => $goal['id'], 'text' => $goal['text'], 'status' => $goal['status']],
            $goals
        );
    }

    /**
     * Returns the JSON Schema of the goals column, as the edit API describes it.
     *
     * A string is listed only so legacy free text reads back as valid; validateGoals() accepts it unchanged only.
     *
     * @return array<string, mixed>
     */
    public static function goalsJsonSchema(): array
    {
        return [
            'oneOf' => [
                ['type' => 'null'],
                [
                    'type' => 'array',
                    'maxItems' => self::MAX_GOALS,
                    'items' => [
                        'type' => 'object',
                        'required' => ['id', 'text', 'status'],
                        'additionalProperties' => false,
                        'properties' => [
                            'id' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]{0,63}$'],
                            'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_GOAL_TEXT_LENGTH],
                            'status' => ['enum' => self::GOAL_STATUSES],
                        ],
                    ],
                ],
                ['type' => 'string', 'description' => 'Free text stored before goals were structured; it can only be kept unchanged.'],
            ],
        ];
    }

    /**
     * Returns the goals written in a catalog goals text, or null when the text is not a plain bullet list.
     *
     * Every line must be one explicit "* text" bullet: no blank, indented,
     * padded or other lines. Each text is kept as written and becomes an
     * active goal (completion is never guessed), with an id derived from its
     * text only, so the same text always gets the same id. Null also when the
     * goals would not pass validateGoals(), duplicates included.
     *
     * @return list<array{id: string, text: string, status: string}>|null
     */
    public static function parseCatalogGoals(string $text): ?array
    {
        $goals = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match(self::CATALOG_GOAL_PATTERN, $line, $match) !== 1) {
                return null;
            }
            $goals[] = ['id' => 'catalog-' . substr(hash('sha256', $match[1]), 0, 16), 'text' => $match[1], 'status' => 'active'];
        }
        try {
            return self::validateGoals($goals);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Returns stored goals as prompt text: legacy free text as it is, and one "- text" line per active goal.
     *
     * Completed and abandoned goals stay stored and editable but are not
     * sent to the prompt. A stored value that is neither is left out rather
     * than guessed at.
     */
    public static function goalsText(mixed $stored): ?string
    {
        if (is_string($stored)) {
            return $stored;
        }
        if (!is_array($stored) || !array_is_list($stored)) {
            return null;
        }
        $lines = [];
        foreach ($stored as $goal) {
            if (is_array($goal) && is_string($goal['text'] ?? null) && ($goal['status'] ?? null) === 'active') {
                $lines[] = "- {$goal['text']}";
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * Returns the background followed by expertise, or the background alone when there is no expertise text.
     *
     * Blank expertise adds nothing; a blank or missing background gives the expertise alone.
     */
    public static function withExpertise(?string $background, ?string $expertise): ?string
    {
        if ($expertise === null || trim($expertise) === '') {
            return $background;
        }
        $line = self::EXPERTISE_HEADING . "\n" . trim($expertise);

        return $background === null || trim($background) === '' ? $line : rtrim($background) . "\n\n" . $line;
    }

    /**
     * Returns a sentiment seed document, decoded, after checking it; null stays null.
     *
     * The document is {"format": SENTIMENT_SEED_FORMAT, "targets": {name: target}}. Each target is one NPC, never
     * a group: kind npc, a vector of exactly SentimentClassifier::DIMENSIONS, a list of evidence records the
     * classifier accepts with a Context or History source, and optional relation, note, best and worst text.
     * The player is never a target.
     *
     * @return array{format: string, targets: array<string, array<string, mixed>>}|null
     * @throws InvalidArgumentException When the value is not such a document.
     */
    public static function validateSentimentSeed(mixed $seed): ?array
    {
        if ($seed === null) {
            return null;
        }
        if (is_string($seed)) {
            $seed = json_decode($seed, true, 16);
        }
        if (!is_array($seed) || array_keys($seed) !== ['format', 'targets'] || $seed['format'] !== self::SENTIMENT_SEED_FORMAT
            || !is_array($seed['targets']) || ($seed['targets'] !== [] && array_is_list($seed['targets']))) {
            throw new InvalidArgumentException('Sentiments must be a ' . self::SENTIMENT_SEED_FORMAT . ' document with an object of targets.');
        }
        static $classifier = new SentimentClassifier();
        foreach ($seed['targets'] as $name => $target) {
            $name = (string) $name;
            if (trim($name) === '' || mb_strlen($name) > 128 || strcasecmp(trim($name), 'player') === 0) {
                throw new InvalidArgumentException('Each sentiment target needs a name of at most 128 characters, never the player.');
            }
            if (!is_array($target) || array_diff(array_keys($target), ['kind', 'vector', 'evidence', ...self::SENTIMENT_SEED_TEXTS]) !== []
                || !in_array($target['kind'] ?? null, self::SENTIMENT_SEED_KINDS, true)
                || !is_array($target['vector'] ?? null) || !is_array($target['evidence'] ?? null) || !array_is_list($target['evidence'])) {
                throw new InvalidArgumentException("Sentiment target '{$name}' needs a kind, a vector and a list of evidence.");
            }
            foreach (self::SENTIMENT_SEED_TEXTS as $key) {
                if (isset($target[$key]) && (!is_string($target[$key]) || mb_strlen($target[$key]) > 2000)) {
                    throw new InvalidArgumentException("Sentiment target '{$name}' has an invalid {$key}.");
                }
            }
            foreach ($target['evidence'] as $record) {
                if (!in_array(is_array($record) ? ($record['source'] ?? null) : null, self::SENTIMENT_SEED_SOURCES, true)) {
                    throw new InvalidArgumentException("Sentiment target '{$name}' has evidence without a Context or History source.");
                }
            }
            // The classifier checks the vector and every evidence record.
            $classifier->classify($target['vector'], $target['evidence']);
        }

        return $seed;
    }
}
