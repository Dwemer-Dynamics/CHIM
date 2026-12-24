<?php

// Validates and formats a transient NPC spell observation for one direct player turn.
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceField;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\WorldManager\CrosshairDescription;
use InvalidArgumentException;

final class SpellObservation
{
    private const WIRE_BYTES = 24 * 1024;
    private const SPELL_LIMIT = 128;
    private const NAME_BYTES = 160;
    private const RENDER_LIMIT = 32;
    private const RENDER_CHARS = 6000;
    private const PROMPT_PREFIX = '## Your spellbook (only listed spells are yours; descriptions are generic)';

    // Freeze the normalized route and times so the observation cannot follow a redirected line.
    public static function binding(array $input): ?array
    {
        if (!is_array($input['dialogue'] ?? null) || !is_array($input['routing'] ?? null)) {
            return null;
        }
        $mode = $input['dialogue']['input_mode'] ?? null;
        $speaker = ReferenceField::readRid($input['dialogue'], 'speaker', 'speaker_rid', ActorReferenceResolver::REFERENCE_TYPE);
        $listener = ReferenceField::readRid($input['routing'], 'listener', 'listener_rid', ActorReferenceResolver::REFERENCE_TYPE);
        if ($speaker !== RuntimeId::PLAYER || $listener === null || $listener === RuntimeId::PLAYER
            || !in_array($mode, ['standard', 'voice'], true) || ($input['routing']['target_mode'] ?? null) !== 'direct'
            || ($input['type'] ?? null) !== 'dialogue.request' || array_key_exists('observation', $input['dialogue'])
            || !is_int($input['gamets'] ?? null) || $input['gamets'] < 0
            || !is_int($input['gametm'] ?? null) || $input['gametm'] < 0) {
            return null;
        }

        $playthrough = $input['playthrough_id'] ?? null;
        $session = $input['session_id'] ?? null;
        if (!is_string($playthrough) || !is_string($session)) {
            return null;
        }
        return [
            'owner_rid' => $listener,
            'playthrough_id' => strtolower(trim($playthrough)),
            'session_id' => strtolower(trim($session)),
            'gamets' => $input['gamets'],
            'gametm' => $input['gametm'],
            'input_mode' => $mode,
        ];
    }

    // Check the envelope and reduce it to bounded plain values before any hook or storage can see it.
    // Missing or redirected captures are handled by the caller as unknown.
    public static function validate(mixed $value, ?array $binding): ?array
    {
        if (!is_array($value) || !is_bool($value['complete'] ?? null)
            || !is_string($value['session_id'] ?? null) || strlen($value['session_id']) > 128
            || !is_int($value['gamets'] ?? null) || !is_int($value['gametm'] ?? null)
            || !is_array($value['spells'] ?? null) || !array_is_list($value['spells'])
            || count($value['spells']) > self::SPELL_LIMIT
            || strlen(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) > self::WIRE_BYTES) {
            throw new InvalidArgumentException('Invalid or oversized listener_spells.');
        }
        $owner = RuntimeId::tryParse($value['owner_rid'] ?? null)?->value;
        if ($owner === null || $owner === '00000000' || $owner === RuntimeId::PLAYER) {
            throw new InvalidArgumentException('Invalid listener_spells owner.');
        }
        $complete = $value['complete'];
        $spells = [];
        foreach ($value['spells'] as $row) {
            $id = is_array($row) ? RuntimeId::tryParse($row['rid'] ?? null) : null;
            if ($id === null || $id->value === '00000000' || !is_string($row['name'] ?? null)
                || strlen($row['name']) > self::NAME_BYTES) {
                throw new InvalidArgumentException('Invalid listener_spells entry.');
            }
            $name = self::clean($row['name']);
            if ($name === '' || $name === '<Missing Name>') {
                $complete = false;
                continue;
            }
            $spell = ['rid' => $id, 'name' => $name, 'plugin' => CrosshairDescription::canonicalPlugin($row['plugin'] ?? null)];
            if (isset($spells[$id->value]) && ($spells[$id->value]['name'] !== $name
                || $spells[$id->value]['plugin'] !== $spell['plugin'])) {
                // Conflicting reports for one ID cannot establish completeness or a canonical name.
                throw new InvalidArgumentException('Conflicting listener_spells entries.');
            }
            $spells[$id->value] = $spell;
        }

        if ($binding === null || $owner !== $binding['owner_rid'] || $value['session_id'] !== $binding['session_id']
            || $value['gamets'] !== $binding['gamets'] || $value['gametm'] !== $binding['gametm']) {
            return null;
        }
        return ['complete' => $complete, 'spells' => array_values($spells)];
    }

    // Prioritize whole names in the player's line, then order the remainder by name and runtime ID.
    // The Markdown list omits runtime identifiers and marks any truncation before the model sees it.
    public static function render(array $observation, string $text, RuntimeReferenceResolver $resolver): string
    {
        $spells = $observation['spells'];
        $nameCounts = [];
        foreach ($spells as &$spell) {
            $spell['folded'] = mb_convert_case($spell['name'], MB_CASE_FOLD, 'UTF-8');
            $nameCounts[$spell['folded']] = ($nameCounts[$spell['folded']] ?? 0) + 1;
            $pattern = '~(?<![\p{L}\p{N}])' . preg_quote($spell['name'], '~') . '(?![\p{L}\p{N}])~iu';
            $spell['mentioned'] = preg_match($pattern, $text) === 1;
        }
        unset($spell);
        usort($spells, static fn (array $left, array $right): int =>
            [$left['mentioned'] ? 0 : 1, $left['folded'], $left['rid']->value]
            <=> [$right['mentioned'] ? 0 : 1, $right['folded'], $right['rid']->value]);

        $catalog = require __DIR__ . '/../../resources/spell-descriptions/skyrim.php';
        $pluginByPrefix = [];
        $lines = [];
        $used = mb_strlen(self::PROMPT_PREFIX . "\nA partial list: a spell missing here may still be known.", 'UTF-8');
        foreach ($spells as $spell) {
            if (count($lines) === self::RENDER_LIMIT) {
                break;
            }
            $line = '- ' . $spell['name'];
            if ($nameCounts[$spell['folded']] > 1) {
                $line .= ' (several spells share this name; do not guess which one the player means)';
            }
            $id = $spell['rid'];
            $description = $catalog[$id->localFormId()] ?? null;
            if (!$id->isRuntime() && $description !== null && $spell['plugin'] === 'skyrim.esm') {
                $prefix = $id->pluginPrefix();
                if (!array_key_exists($prefix, $pluginByPrefix)) {
                    $pluginByPrefix[$prefix] = $resolver->decode($id->value)?->plugin;
                }
                if ($pluginByPrefix[$prefix] === 'skyrim.esm') {
                    $line .= ': ' . self::clean($description);
                }
            }
            $length = mb_strlen($line, 'UTF-8') + 1;
            if ($used + $length > self::RENDER_CHARS) {
                break;
            }
            $used += $length;
            $lines[] = $line;
        }

        $complete = $observation['complete'] && count($lines) === count($spells);
        if ($lines === []) {
            return self::PROMPT_PREFIX . "\n" . ($complete
                ? '- None: a complete list, so you know no ordinary spells'
                : '- None read; that does not mean you know none');
        }
        return self::PROMPT_PREFIX . "\n" . ($complete ? '' : "A partial list: a spell missing here may still be known.\n")
            . implode("\n", $lines);
    }

    // Remove controls that could split the prompt data into apparent instructions.
    private static function clean(string $value): string
    {
        return trim(preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $value) ?? '');
    }
}
