<?php

/**
 * Finds the catalog description of the object in the player's crosshair, from the base form the game reported.
 *
 * The game sends the placed reference (rid) and, from newer DLLs, the base
 * form behind it (base_rid). Only base_rid is looked up: a placed reference
 * is never taken for its base. base_rid is decoded with the active plugin
 * manifest into the plugin and the FormID local to it. That exact key is
 * read only when the decoded plugin agrees with the owner captured by the DLL.
 * A placed reference created while the game runs (FF) still has
 * a description when its base comes from a plugin. Nothing is returned for a
 * base created while the game runs (FF), a prefix no loaded plugin owns,
 * a form type that is not an object, a missing or malformed field, or a key
 * with no description.
 */
declare(strict_types=1);

namespace Chim\Managers\WorldManager;

use Chim\Core\Entities\System\ItemDescription;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;

final class CrosshairDescription
{
    // Base form types, as the game names them, that can carry an object description; actors and anything else get none.
    public const OBJECT_FORM_TYPES = [
        'WEAP', 'ARMO', 'AMMO', 'MISC', 'BOOK', 'ALCH', 'INGR', 'KEYM', 'SLGM', 'SCRL', 'LIGH',
        'ACTI', 'CONT', 'DOOR', 'FURN', 'FLOR', 'TREE', 'STAT', 'MSTT',
    ];

    /**
     * Uses the resolver that decodes runtime FormIDs with the active load order.
     */
    public function __construct(private readonly RuntimeReferenceResolver $resolver)
    {
    }

    /**
     * Validates the reported owner before normalizing it like a manifest entry.
     */
    public static function canonicalPlugin(mixed $plugin): ?string
    {
        if (!is_string($plugin) || strlen($plugin) > 1020 || !mb_check_encoding($plugin, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F|]/', $plugin) === 1) {
            return null;
        }
        $canonical = LoadOrderSynchronizer::canonicalName($plugin);

        return $canonical !== '' && mb_strlen($canonical) <= 255 ? $canonical : null;
    }

    /**
     * Returns the description of the crosshair target's base form, or null when there is none to give.
     *
     * Every check that needs no database comes first, so a request without a
     * valid base or owner, or with an actor or an FF base in the crosshair, reads nothing.
     * A mismatched manifest prefix never reaches the catalog.
     *
     * @param array<string, mixed>|null $crosshairTarget The target as the dialogue request carries it.
     */
    public function describe(?array $crosshairTarget): ?string
    {
        if ($crosshairTarget === null || !in_array($crosshairTarget['form_type'] ?? null, self::OBJECT_FORM_TYPES, true)) {
            return null;
        }
        $key = $this->baseKey($crosshairTarget);

        return $key === null ? null : ItemDescription::forPrompt($key['plugin'], $key['baseid']);
    }

    /**
     * Returns the catalog key of a reported base form ({base_rid, base_plugin}), or null when it has none.
     *
     * The base is decoded with the active manifest, and the decoded plugin must
     * be the owner the game captured with it. A base created while the game
     * runs (FF), or one with a prefix no loaded plugin owns, has no key.
     *
     * @param array<string, mixed> $reported
     * @return array{plugin: string, baseid: string}|null
     */
    public function baseKey(array $reported): ?array
    {
        $baseRid = RuntimeId::tryParse($reported['base_rid'] ?? null);
        $owner = self::canonicalPlugin($reported['base_plugin'] ?? null);
        if ($baseRid === null || $baseRid->isRuntime() || $baseRid->value === '00000000' || $owner === null) {
            return null;
        }
        $formId = $this->resolver->decode($baseRid->value);
        if ($formId === null || $formId->plugin !== $owner) {
            return null;
        }

        return ['plugin' => $formId->plugin, 'baseid' => $formId->baseId];
    }

    /**
     * Projects checked loose items using a single active-manifest and catalog lookup.
     * Only the exact base prefix, owner and local ID can contribute a description or item.
     */
    public function describeNearby(array $items, ?string $crosshairRid): array {
        $keys = [];
        $placed = [];
        foreach ($items as $item) {
            if ($item['rid'] === $crosshairRid) {
                continue;
            }
            $base = RuntimeId::tryParse($item['base_rid']);
            if ($base === null || $base->isRuntime()) {
                continue;
            }
            $plugin = $item['base_plugin'];
            $prefix = $base->pluginPrefix();
            $local = $base->localFormId();
            $key = $prefix . '|' . $plugin . '|' . $local;
            $keys[$key] = [$prefix, (int) $base->isLight(), $plugin, $local];
            $placed[] = [$key, $item];
        }
        $descriptions = ItemDescription::forNearbyPrompt(array_values($keys));
        $nearby = [];
        foreach ($placed as [$key, $item]) {
            if (array_key_exists($key, $descriptions)) {
                $nearby[] = ['name' => $item['name'], 'type' => $item['form_type'], 'distance' => $item['distance'],
                    'description' => $descriptions[$key], 'base_key' => $key]
                    + (($item['stealing'] ?? false) === true ? ['stealing' => true] : [])
                    + (($item['looking_at'] ?? false) === true ? ['looking_at' => true] : []);
            }
        }
        return $nearby;
    }
}
