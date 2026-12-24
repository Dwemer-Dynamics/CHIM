<?php

// Binds a private bounty reading to the original direct turn and renders a limited guard fact.
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use InvalidArgumentException;

final class GuardBountyObservation {
    public const FIELD = 'guard_bounty';
    private const MAX_TOTAL = 2147483647;

    // Guard bounty uses the same direct player and listener binding as active effects.
    public static function binding(array $input): ?array {
        $binding = EffectObservation::binding($input);
        if ($binding === null || ($input['routing']['source'] ?? null) !== 'chim_nearest_npc') {
            return null;
        }
        $binding['routing'] = $input['routing'];
        return $binding;
    }

    // Accept a known total only with a reported guard and a crime faction. Null means unknown.
    public static function validate(array $value, ?array $binding): ?array {
        $owner = RuntimeId::tryParse($value['owner_rid'] ?? null)?->value;
        $factionRid = RuntimeId::tryParse($value['faction_rid'] ?? null)?->value;
        $factionPlugin = $value['faction_plugin'] ?? null;
        $total = $value['total'] ?? null;
        $hasFaction = $factionRid !== null && $factionRid !== '00000000'
            && is_string($factionPlugin) && $factionPlugin !== '' && strlen($factionPlugin) <= 255;

        if (($value['is_guard'] ?? null) !== true || ($value['player_rid'] ?? null) !== RuntimeId::PLAYER
            || $owner === null || $owner === '00000000' || $owner === RuntimeId::PLAYER
            || !is_string($value['session_id'] ?? null) || strlen($value['session_id']) > 128
            || !is_string($value['chain_id'] ?? null) || $value['chain_id'] === '' || strlen($value['chain_id']) > 128
            || !is_int($value['gamets'] ?? null) || !is_int($value['gametm'] ?? null)
            || !array_key_exists('total', $value)
            || (!$hasFaction && (isset($value['faction_rid']) || $factionPlugin !== null))
            || ($total !== null && (!$hasFaction || !is_int($total) || $total < 0 || $total > self::MAX_TOTAL))) {
            throw new InvalidArgumentException('Invalid guard bounty observation.');
        }

        if ($binding === null || $owner !== $binding['owner_rid']) {
            return null;
        }
        foreach (['session_id', 'chain_id', 'gamets', 'gametm'] as $key) {
            if ($value[$key] !== $binding[$key]) {
                return null;
            }
        }

        return ['owner_rid' => $owner, 'total' => $total, 'faction_rid' => $factionRid, 'faction_plugin' => $factionPlugin];
    }

    // Check the faction against the active manifest without treating it as an actor.
    // Only the resulting fact reaches the guard's prompt.
    public static function render(array $observation, RuntimeReferenceResolver $resolver): string {
        $total = $observation['total'];
        if ($total !== null) {
            $faction = $resolver->decode($observation['faction_rid']);
            if ($faction === null || strcasecmp($faction->plugin, $observation['faction_plugin']) !== 0) {
                $total = null;
            }
        }

        $fact = $total === null
            ? "The player's current bounty in your jurisdiction is unknown."
            : "The player's current total bounty in your jurisdiction is {$total} gold.";
        return $fact . ' A bounty total alone does not identify a particular crime, witnesses, guilt, or intent to arrest.';
    }
}
