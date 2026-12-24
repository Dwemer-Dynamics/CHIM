<?php

// Validates private NPC skill readings and formats them for the answering NPC.
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceField;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use stdClass;

final class SkillObservation {
    public const FIELD = 'listener_skills';
    private const MAX_JSON_BYTES = 4096;
    private const SKILLS = [
        'one_handed', 'two_handed', 'archery', 'block', 'smithing', 'heavy_armor', 'light_armor',
        'pickpocket', 'lockpicking', 'sneak', 'alchemy', 'speech', 'alteration', 'conjuration',
        'destruction', 'illusion', 'restoration', 'enchanting',
    ];
    private const TURN_FIELDS = ['session_id', 'chain_id', 'gamets', 'gametm'];

    // Keep the original direct player turn and effective reference IDs across both request filters.
    public static function binding(array $input): ?array {
        $dialogue = $input['dialogue'] ?? null;
        $routing = $input['routing'] ?? null;
        if (!is_array($dialogue) || !is_array($routing) || ($routing['target_mode'] ?? null) !== 'direct'
            || !in_array($dialogue['input_mode'] ?? null, ['standard', 'voice'], true)) {
            return null;
        }

        $speaker = RuntimeId::tryParse(ReferenceField::readRid(
            $dialogue, 'speaker', 'speaker_rid', ActorReferenceResolver::REFERENCE_TYPE
        ))?->value;
        $owner = RuntimeId::tryParse(ReferenceField::readRid(
            $routing, 'listener', 'listener_rid', ActorReferenceResolver::REFERENCE_TYPE
        ))?->value;
        if ($speaker !== RuntimeId::PLAYER || $owner === null || $owner === RuntimeId::PLAYER || $owner === '00000000') {
            return null;
        }

        $binding = ['owner_rid' => $owner, 'input_mode' => $dialogue['input_mode'], 'playthrough_id' => $input['playthrough_id'] ?? null];
        foreach (self::TURN_FIELDS as $field) {
            $binding[$field] = $input[$field] ?? null;
        }
        return $binding;
    }

    // Accept only literal finite measurements. Missing keys carry no numeric meaning.
    public static function validate(mixed $value, ?array $binding): ?array {
        if (!$value instanceof stdClass || !($value->skills ?? null) instanceof stdClass
            || !is_int($value->level ?? null) || $value->level < 0 || $value->level > 65535
            || !is_string($value->session_id ?? null) || $value->session_id === '' || strlen($value->session_id) > 128
            || !is_string($value->chain_id ?? null) || $value->chain_id === '' || strlen($value->chain_id) > 128
            || !is_int($value->gamets ?? null) || !is_int($value->gametm ?? null)
            || strlen(json_encode($value, JSON_THROW_ON_ERROR)) > self::MAX_JSON_BYTES) {
            throw new InvalidArgumentException('Invalid listener_skills snapshot.');
        }
        $owner = RuntimeId::tryParse($value->owner_rid ?? null)?->value;
        if ($owner === null || $owner === RuntimeId::PLAYER || $owner === '00000000') {
            throw new InvalidArgumentException('Invalid listener_skills owner.');
        }

        $skills = [];
        foreach ($value->skills as $name => $pair) {
            if (!in_array($name, self::SKILLS, true) || !$pair instanceof stdClass) {
                throw new InvalidArgumentException('Invalid listener_skills entry.');
            }
            foreach ($pair as $measurement => $number) {
                if (!in_array($measurement, ['base', 'current'], true)
                    || (!is_int($number) && !is_float($number)) || !is_finite((float) $number)) {
                    throw new InvalidArgumentException('Invalid listener_skills measurement.');
                }
                $skills[$name][$measurement] = $number;
            }
        }

        if ($binding === null || $owner !== $binding['owner_rid']) {
            return null;
        }
        foreach (self::TURN_FIELDS as $field) {
            if ($value->$field !== $binding[$field]) {
                return null;
            }
        }
        return ['owner_rid' => $owner, 'level' => $value->level, 'skills' => $skills];
    }

    // Show each measurement and its own proficiency band without rounding, one Markdown line per skill.
    // Equal base and current readings are written once, and such Novice skills share one closing line with their range.
    public static function render(array $observation): string {
        $band = static fn (int|float $number): string => match (true) {
            $number >= 100 => 'Master',
            $number >= 75 => 'Expert',
            $number >= 50 => 'Adept',
            $number >= 25 => 'Apprentice',
            default => 'Novice',
        };
        $lines = [];
        $novice = [];
        foreach ($observation['skills'] as $name => $pair) {
            $label = ucwords(str_replace('_', ' ', $name));
            if (isset($pair['base'], $pair['current']) && $pair['base'] === $pair['current']) {
                if ($band($pair['base']) === 'Novice') {
                    $novice[] = $pair['base'];
                    continue;
                }
                $lines[] = "- {$label}: {$pair['base']} ({$band($pair['base'])})";
                continue;
            }
            $readings = [];
            foreach ($pair as $measurement => $number) {
                $readings[] = "{$measurement} {$number} ({$band($number)})";
            }
            $lines[] = "- {$label}: " . implode(', ', $readings);
        }
        if ($novice !== []) {
            $range = min($novice) === max($novice) ? (string) min($novice) : min($novice) . '–' . max($novice);
            // "All" only when every skill was read, so a missing reading never reads as Novice.
            $all = count($observation['skills']) === count(self::SKILLS);
            $lines[] = match (true) {
                $all && $lines === [] => '- All skills',
                $all => '- All other skills',
                default => '- The other read skills',
            } . ": Novice ({$range})";
        }
        return "## Level and skills\n- Level: {$observation['level']}\n" . ($lines === [] ? '- Skills: none read' : implode("\n", $lines));
    }
}
