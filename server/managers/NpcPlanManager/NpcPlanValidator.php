<?php

/**
 * Checks the steps of an NPC plan the assistant wrote and turns them into the stored form.
 *
 * A plan is 1 to MAX_STEPS steps. Each step names its type and its own fields, plus the optional on_fail
 * (skip, abort or retry), retries (0 to 3) and, for a step that moves the NPC, timeout_minutes of game time.
 * Places are resolved here once, by name, to one location of the catalogue that has a marker the game can
 * use; a name that matches several places is refused with the candidates so the assistant can pick one.
 * Every refusal is an InvalidArgumentException whose message the assistant reads.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Managers\WorldManager\WorldManager;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class NpcPlanValidator
{
    public const MAX_STEPS = 12;
    public const TYPES = ['travel', 'stay', 'wait', 'say', 'follow_player', 'approach', 'give'];
    // Two game days, the longest Stay the game's schedule slot holds.
    public const MAX_MINUTES = 2880;
    public const MAX_RETRIES = 3;
    public const MAX_SAY_CHARACTERS = 300;
    public const MAX_NOTE_TITLE_CHARACTERS = 120;
    public const MAX_NOTE_BODY_CHARACTERS = 2000;
    public const MAX_ITEM_COUNT = 100;
    public const MAX_ACTOR_NAME_CHARACTERS = 80;
    // Game minutes a step may take before its on_fail applies, by type. A step that does not move has none.
    private const DEFAULT_TIMEOUT_MINUTES = ['travel' => 360, 'stay' => 360, 'approach' => 60, 'give' => 60, 'follow_player' => 30];
    // What a failed step does when the assistant did not say: moving steps try again, the rest are skipped.
    private const DEFAULT_ON_FAIL = [
        'travel' => ['retry', 2], 'stay' => ['retry', 2], 'approach' => ['retry', 2], 'give' => ['retry', 2],
        'follow_player' => ['retry', 2], 'wait' => ['skip', 0], 'say' => ['skip', 0],
    ];
    private const ON_FAIL = ['skip', 'abort', 'retry'];
    private const CANDIDATE_LIMIT = 8;

    /**
     * Reads places from the same database the plans are stored in. Without a connection a place is only checked as a
     * name (a plugin's script, checked when its manifest is read) and resolved when the plan or script is made.
     */
    public function __construct(private readonly ?Connection $connection)
    {
    }

    /**
     * Returns the stored steps: each with its normalized fields, resolved place and empty progress.
     *
     * @param mixed $steps The assistant's list of step objects.
     * @return list<array<string, mixed>>
     * @throws InvalidArgumentException When a step is not usable; the message names the step and the fix.
     */
    public function normalize(mixed $steps, string $playthroughId): array
    {
        if (!is_array($steps) || !array_is_list($steps) || $steps === [] || count($steps) > self::MAX_STEPS) {
            throw new InvalidArgumentException('steps must be a list of 1 to ' . self::MAX_STEPS . ' step objects.');
        }
        $normalized = [];
        foreach ($steps as $index => $step) {
            $label = 'Step ' . ($index + 1);
            if (!is_array($step) || !is_string($step['type'] ?? null) || !in_array($step['type'], self::TYPES, true)) {
                throw new InvalidArgumentException("{$label}: type must be one of " . implode(', ', self::TYPES) . '.');
            }
            $type = $step['type'];
            $fields = match ($type) {
                'travel' => ['place' => $this->place($step['place'] ?? null, $playthroughId, $label)],
                'stay' => ['place' => $this->place($step['place'] ?? null, $playthroughId, $label), 'minutes' => self::minutes($step['minutes'] ?? null, $label)],
                'wait' => ['minutes' => self::minutes($step['minutes'] ?? null, $label)],
                'say' => self::say($step, $label),
                'follow_player' => [],
                'approach' => ['actor_name' => self::actorName($step['actor_name'] ?? null, $label)],
                'give' => self::give($step, $label),
            };
            [$onFail, $retries] = self::DEFAULT_ON_FAIL[$type];
            if (array_key_exists('on_fail', $step)) {
                if (!in_array($step['on_fail'], self::ON_FAIL, true)) {
                    throw new InvalidArgumentException("{$label}: on_fail must be skip, abort or retry.");
                }
                $onFail = $step['on_fail'];
                $retries = $onFail === 'retry' ? max(1, $retries) : 0;
            }
            if (array_key_exists('retries', $step)) {
                if (!is_int($step['retries']) || $step['retries'] < 0 || $step['retries'] > self::MAX_RETRIES) {
                    throw new InvalidArgumentException("{$label}: retries must be 0 to " . self::MAX_RETRIES . '.');
                }
                $retries = $step['retries'];
            }
            $timeout = null;
            if (isset(self::DEFAULT_TIMEOUT_MINUTES[$type])) {
                $timeout = array_key_exists('timeout_minutes', $step)
                    ? self::minutes($step['timeout_minutes'], $label, 'timeout_minutes')
                    : self::DEFAULT_TIMEOUT_MINUTES[$type];
            }
            $normalized[] = ['type' => $type] + $fields + [
                'on_fail' => $onFail,
                'retries' => $onFail === 'retry' ? $retries : 0,
                'timeout_minutes' => $timeout,
                'state' => 'pending',
                'attempt' => 0,
                'reason' => null,
                'completed_gamets' => null,
            ];
        }

        return $normalized;
    }

    /** Turns game minutes into gamets, the game clock's unit. */
    public static function gametsOf(int $minutes): int
    {
        return intdiv($minutes * WorldManager::GAMETS_PER_DAY, 1440);
    }

    /**
     * One plain sentence per step, for the assistant to read back to the player.
     *
     * @param list<array<string, mixed>> $steps
     * @return list<string>
     */
    public static function describe(array $steps): array
    {
        return array_map(static fn (array $step): string => match ($step['type']) {
            'travel' => "walk to {$step['place']['name']}",
            'stay' => "stay at {$step['place']['name']} for {$step['minutes']} game minutes",
            'wait' => "wait {$step['minutes']} game minutes",
            'say' => ($step['mode'] === 'improvise' ? 'say something in character about: ' : 'say: ') . "\"{$step['text']}\"",
            'follow_player' => 'follow the player',
            'approach' => "walk up to {$step['actor_name']}",
            'give' => 'give ' . (isset($step['note']) ? "a note \"{$step['note']['title']}\"" : "{$step['count']} x {$step['item']}") . " to {$step['actor_name']}",
        }, $steps);
    }

    /**
     * Resolves a place name to one catalogue location with a usable marker: an exact name first, then a name that contains it.
     *
     * @return array{location_id: int, name: string, kind: string}
     */
    private function place(mixed $name, string $playthroughId, string $label): array
    {
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException("{$label}: place must name a place (1 to 120 characters).");
        }
        if ($this->connection === null) {
            return ['location_id' => 0, 'name' => trim($name), 'kind' => 'unchecked'];
        }
        $wanted = mb_strtolower(trim($name), 'UTF-8');
        // Game locations need a marker inside them; a curated or player place needs a position of its own.
        $rows = $this->connection->fetchAllAssociative(
            "SELECT l.location_id, COALESCE(c.name, l.name) AS name, l.kind FROM core_location l
                LEFT JOIN core_location_custom c ON c.location_id = l.location_id
                WHERE COALESCE(c.hidden, FALSE) = FALSE AND lower(COALESCE(c.name, l.name)) LIKE :pattern
                AND ((l.kind = 'game' AND EXISTS (SELECT 1 FROM core_location_marker m WHERE m.location_id = l.location_id
                        AND NOT m.disabled AND m.baseid <> '00000000'))
                    OR (l.position_source = 'manual' AND (l.kind = 'curated' OR (l.kind = 'player' AND l.playthrough_id = :play))))
                ORDER BY lower(COALESCE(c.name, l.name)) = :wanted DESC, length(COALESCE(c.name, l.name)), l.location_id LIMIT 40",
            ['pattern' => '%' . addcslashes($wanted, '%_\\') . '%', 'wanted' => $wanted, 'play' => $playthroughId]
        );
        $exact = array_values(array_filter($rows, static fn (array $row): bool => mb_strtolower($row['name'], 'UTF-8') === $wanted));
        $matches = $exact !== [] ? $exact : $rows;
        if (count($matches) !== 1) {
            $names = array_slice(array_values(array_unique(array_column($matches, 'name'))), 0, self::CANDIDATE_LIMIT);
            throw new InvalidArgumentException($matches === []
                ? "{$label}: no known place with a usable marker is called \"{$name}\"."
                : "{$label}: several places match \"{$name}\": " . implode(', ', $names) . '. Name one exactly.');
        }

        return ['location_id' => (int) $matches[0]['location_id'], 'name' => (string) $matches[0]['name'], 'kind' => (string) $matches[0]['kind']];
    }

    /** Game minutes from 1 to MAX_MINUTES. */
    private static function minutes(mixed $value, string $label, string $field = 'minutes'): int
    {
        if (!is_int($value) || $value < 1 || $value > self::MAX_MINUTES) {
            throw new InvalidArgumentException("{$label}: {$field} must be a whole number of game minutes from 1 to " . self::MAX_MINUTES . '.');
        }

        return $value;
    }

    /**
     * A fixed line, or with mode "improvise" a topic the NPC speaks about in its own words.
     *
     * @param array<mixed> $step
     * @return array{text: string, mode: string}
     */
    private static function say(array $step, string $label): array
    {
        $text = self::oneLine($step['text'] ?? null);
        if ($text === null || mb_strlen($text) > self::MAX_SAY_CHARACTERS) {
            throw new InvalidArgumentException("{$label}: text must be 1 to " . self::MAX_SAY_CHARACTERS . ' characters.');
        }
        $mode = $step['mode'] ?? 'line';
        if (!in_array($mode, ['line', 'improvise'], true)) {
            throw new InvalidArgumentException("{$label}: mode must be line or improvise.");
        }

        return ['text' => $text, 'mode' => $mode];
    }

    /**
     * An item the NPC carries, by name and count, or a note written for the recipient.
     *
     * @param array<mixed> $step
     * @return array<string, mixed>
     */
    private static function give(array $step, string $label): array
    {
        $fields = ['actor_name' => self::actorName($step['actor_name'] ?? null, $label)];
        $note = $step['note'] ?? null;
        if (is_array($note) === isset($step['item'])) {
            throw new InvalidArgumentException("{$label}: give takes either item (a name the NPC carries) or note {title, body}.");
        }
        if (is_array($note)) {
            $title = self::oneLine($note['title'] ?? null);
            $body = is_string($note['body'] ?? null) && mb_check_encoding($note['body'], 'UTF-8') ? trim($note['body']) : '';
            if ($title === null || mb_strlen($title) > self::MAX_NOTE_TITLE_CHARACTERS || $body === '' || mb_strlen($body) > self::MAX_NOTE_BODY_CHARACTERS) {
                throw new InvalidArgumentException("{$label}: note needs a one-line title of 1 to " . self::MAX_NOTE_TITLE_CHARACTERS
                    . ' characters and a body of 1 to ' . self::MAX_NOTE_BODY_CHARACTERS . '.');
            }

            return $fields + ['note' => ['title' => $title, 'body' => $body]];
        }
        $item = self::oneLine($step['item']);
        $count = $step['count'] ?? 1;
        if ($item === null || mb_strlen($item) > self::MAX_ACTOR_NAME_CHARACTERS || !is_int($count) || $count < 1 || $count > self::MAX_ITEM_COUNT) {
            throw new InvalidArgumentException("{$label}: item must name an item the NPC carries, and count be 1 to " . self::MAX_ITEM_COUNT . '.');
        }

        return $fields + ['item' => $item, 'count' => $count];
    }

    /** The name of an actor near the NPC, or "player". */
    private static function actorName(mixed $value, string $label): string
    {
        $name = self::oneLine($value);
        if ($name === null || mb_strlen($name) > self::MAX_ACTOR_NAME_CHARACTERS) {
            throw new InvalidArgumentException("{$label}: actor_name must name an actor near the NPC, or \"player\".");
        }

        return $name;
    }

    /** Trimmed one-line UTF-8 text with no control characters, or null. */
    private static function oneLine(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}]/u', $value) === 1) {
            return null;
        }
        $text = trim($value);

        return $text === '' ? null : $text;
    }
}
