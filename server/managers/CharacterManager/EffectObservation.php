<?php

// Checks private effect observations and formats them for the answering NPC's prompt.
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceField;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class EffectObservation {
    public const FIELD = 'listener_effects';
    public const REQUEST_BYTES = 1048576;
    private const MAX_ENTRIES = 8;
    private const NAME_BYTES = 160;
    private const MAX_JSON_BYTES = 8192;
    private const KINDS = ['disease', 'poison', 'effect'];

    // Freeze the selected actor and the original direct turn before plugins can redirect it.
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

        $binding = ['owner_rid' => $owner, 'input_mode' => $dialogue['input_mode']];
        foreach (['playthrough_id', 'session_id', 'chain_id', 'gamets', 'gametm'] as $key) {
            $binding[$key] = $input[$key] ?? null;
        }
        return $binding;
    }

    // Reject malformed snapshots without echoing data. A valid snapshot for a different turn is unavailable.
    public static function validate(mixed $value, ?array $binding): ?array {
        if (!is_array($value) || !is_bool($value['complete'] ?? null)
            || !is_string($value['session_id'] ?? null) || strlen($value['session_id']) > 128
            || !is_string($value['chain_id'] ?? null) || $value['chain_id'] === '' || strlen($value['chain_id']) > 128
            || !is_int($value['gamets'] ?? null) || !is_int($value['gametm'] ?? null)
            || !is_array($value['effects'] ?? null) || !array_is_list($value['effects'])
            || count($value['effects']) > self::MAX_ENTRIES
            || strlen(json_encode($value, JSON_THROW_ON_ERROR)) > self::MAX_JSON_BYTES) {
            throw new InvalidArgumentException('Invalid listener_effects snapshot.');
        }

        $owner = RuntimeId::tryParse($value['owner_rid'] ?? null)?->value;
        if ($owner === null || $owner === '00000000' || $owner === RuntimeId::PLAYER) {
            throw new InvalidArgumentException('Invalid listener_effects owner.');
        }

        $complete = $value['complete'];
        $entries = [];
        foreach ($value['effects'] as $row) {
            $source = is_array($row) ? RuntimeId::tryParse($row['source_rid'] ?? null)?->value : null;
            $effect = is_array($row) ? RuntimeId::tryParse($row['effect_rid'] ?? null)?->value : null;
            if ($source === null || $source === '00000000' || $effect === null || $effect === '00000000'
                || !in_array($row['kind'] ?? null, self::KINDS, true)
                || !is_string($row['name'] ?? null) || strlen($row['name']) > self::NAME_BYTES) {
                throw new InvalidArgumentException('Invalid listener_effects entry.');
            }
            $name = trim(preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $row['name']) ?? '');
            if ($name === '' || $name === '<Missing Name>') {
                $complete = false;
                continue;
            }
            $key = $source . '/' . $effect;
            $entry = ['name' => $name, 'kind' => $row['kind']];
            if (isset($entries[$key]) && $entries[$key] !== $entry) {
                throw new InvalidArgumentException('Conflicting listener_effects entries.');
            }
            $entries[$key] = $entry;
        }

        if ($binding === null || $owner !== $binding['owner_rid']) {
            return null;
        }
        foreach (['session_id', 'chain_id', 'gamets', 'gametm'] as $key) {
            if ($value[$key] !== $binding[$key]) {
                return null;
            }
        }
        return ['owner_rid' => $owner, 'complete' => $complete, 'effects' => array_values($entries)];
    }

    // The provider sees bounded labels, never runtime IDs or inferred medical clearance. Names were cleaned of line breaks.
    public static function render(array $observation): string {
        $lines = array_map(static fn (array $effect): string => "- {$effect['name']} ({$effect['kind']})", $observation['effects']);
        if ($lines === []) {
            $lines[] = '- none listed';
        }
        return '## Effects on you now (' . ($observation['complete'] ? 'complete' : 'partial') . ' list; newer than the history; '
            . 'a missing one proves nothing; not spells or items; do not diagnose from a name)' . "\n" . implode("\n", $lines);
    }
}
