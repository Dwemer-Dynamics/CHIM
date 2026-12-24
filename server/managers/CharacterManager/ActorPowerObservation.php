<?php

// Validates the answering NPC's private actor level reading and words it as relative strength impressions.
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ContextManager\NearbyCreatures;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\ReferenceResolver\RuntimeId;
use stdClass;

final class ActorPowerObservation {
    public const FIELD = 'actor_power_observation';
    // The prompt subsection under nearby_actors that context.prompt_excluded_sections can leave out.
    public const SECTION = 'nearby_actors.power_awareness';
    private const MAX_TARGETS = 16;
    private const MAX_LEVEL = 65535;
    private const FIELDS = ['owner_rid', 'session_id', 'chain_id', 'gamets', 'gametm', 'observer_level', 'targets'];
    private const TURN_FIELDS = ['session_id', 'chain_id', 'gamets', 'gametm'];

    // Bind the original direct player turn, its exact player and listener IDs, and the scene the prompt can show.
    public static function binding(array $input): ?array {
        $binding = SkillObservation::binding($input);
        if (($input['type'] ?? null) !== 'dialogue.request' || $binding === null
            || ($input['dialogue']['speaker_rid'] ?? null) !== RuntimeId::PLAYER
            || ($input['routing']['listener_rid'] ?? null) !== $binding['owner_rid']) {
            return null;
        }
        $binding['scene'] = self::roster($input, $binding['owner_rid']);
        return $binding;
    }

    // Return the exact level reading of a well-formed observation for this turn, or null so the line goes on without it.
    public static function validate(mixed $value, ?array $binding): ?array {
        if ($binding === null || !$value instanceof stdClass) {
            return null;
        }
        $fields = array_keys(get_object_vars($value));
        sort($fields);
        $expected = self::FIELDS;
        sort($expected);
        if ($fields !== $expected || !self::isLevel($value->observer_level) || $value->owner_rid !== $binding['owner_rid']
            || !is_array($value->targets) || !array_is_list($value->targets)
            || $value->targets === [] || count($value->targets) > self::MAX_TARGETS) {
            return null;
        }
        foreach (self::TURN_FIELDS as $field) {
            if ($value->$field !== $binding[$field]) {
                return null;
            }
        }
        $targets = [];
        foreach ($value->targets as $row) {
            if (!$row instanceof stdClass || count(get_object_vars($row)) !== 2 || !is_string($row->rid ?? null)
                || RuntimeId::tryParse($row->rid)?->value !== $row->rid || $row->rid === '00000000'
                || $row->rid === $binding['owner_rid'] || isset($targets[$row->rid]) || !self::isLevel($row->level ?? null)) {
                return null;
            }
            $targets[$row->rid] = $row->level;
        }
        return ['owner_rid' => $binding['owner_rid'], 'observer_level' => $value->observer_level, 'targets' => $targets];
    }

    /**
     * Returns the names of the actors the turn's prompt can show, by exact runtime ID, the player and the owner excluded.
     *
     * Present rows follow the nearby_actors section; nearby rows must be among the entries NearbyCreatures keeps.
     *
     * @return array<string, string>
     */
    public static function roster(array $input, string $ownerRid): array {
        $roster = [];
        $present = $input['actors']['present'] ?? null;
        foreach (is_array($present) ? $present : [] as $actor) {
            $rid = is_array($actor) ? ($actor['rid'] ?? null) : null;
            $name = self::boundedName($actor['name'] ?? null);
            if (self::isSceneRid($rid, $ownerRid) && !isset($roster[$rid]) && $name !== '') {
                $roster[$rid] = $name;
            }
        }
        foreach (NearbyCreatures::fromRequest($input) as $actor) {
            $rid = $actor['rid'];
            if (self::isSceneRid($rid, $ownerRid) && !isset($roster[$rid])) {
                $roster[$rid] = $actor['name'];
            }
        }
        return $roster;
    }

    // Word each admitted target's level against the owner's with HerikaServer's thresholds; levels and IDs stay out.
    public static function render(array $observation, array $roster, string $playerName, bool $compact): ?string {
        $lines = [];
        foreach ($observation['targets'] as $rid => $level) {
            $name = self::boundedName($rid === RuntimeId::PLAYER ? $playerName : ($roster[$rid] ?? null));
            if ($name === '') {
                continue;
            }
            $lines[] = '- ' . htmlspecialchars($name, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8') . ' '
                . self::comparison($observation['observer_level'], $level);
        }
        if ($lines === []) {
            return null;
        }
        $section = "<power_awareness>\nHow strong the people around you look compared with you, judged by eye right now. "
            . "These are rough impressions, not certainties; do not mention levels or numbers.\n" . implode("\n", $lines) . "\n</power_awareness>";
        return PromptManager::formatSection('power_awareness', $section, $compact);
    }

    // HerikaServer 47eaae9 calculatePowerComparison(): target level minus the observer's.
    private static function comparison(int $observerLevel, int $targetLevel): string {
        $difference = $targetLevel - $observerLevel;
        return match (true) {
            $difference >= 10 => 'appears overwhelmingly powerful',
            $difference >= 5 => 'appears considerably stronger',
            $difference >= 2 => 'appears somewhat stronger',
            $difference >= -1 => 'appears evenly matched',
            $difference >= -4 => 'appears somewhat weaker',
            $difference >= -9 => 'appears considerably weaker',
            default => 'appears far beneath you',
        };
    }

    // Keep each name on one line with the same bound as nearby actor names.
    private static function boundedName(mixed $name): string {
        $normalized = is_string($name) ? trim(preg_replace('/[\s\p{C}]+/u', ' ', $name) ?? '') : '';

        return mb_substr($normalized, 0, 80, 'UTF-8');
    }

    // A game level is a positive 16-bit integer.
    private static function isLevel(mixed $level): bool {
        return is_int($level) && $level >= 1 && $level <= self::MAX_LEVEL;
    }

    // Only an exact canonical runtime ID of another scene actor counts; names never identify one.
    private static function isSceneRid(mixed $rid, string $ownerRid): bool {
        return is_string($rid) && RuntimeId::tryParse($rid)?->value === $rid && $rid !== '00000000'
            && $rid !== RuntimeId::PLAYER && $rid !== $ownerRid;
    }
}
