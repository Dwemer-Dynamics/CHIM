<?php

/** Shared item, appearance and recipe rules for installed character assets. */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Dao\ItemDescriptionDAO;
use Doctrine\DBAL\Connection;

final class CharacterCatalog
{
    // The game sends at most this many installed armour pieces and outfits with a scan.
    public const MAX_DETECTED_ITEMS = 16384;
    public const MAX_DETECTED_OUTFITS = 4096;

    /** The bundled catalog retains its original Skyrim.esm keys and face order. */
    private static function vanilla(): array
    {
        static $catalog;
        if ($catalog === null) {
            $resources = __DIR__ . '/../../resources/';
            $base = json_decode(file_get_contents($resources . 'creator.json'), true, 16, JSON_THROW_ON_ERROR);
            $visuals = json_decode(file_get_contents($resources . 'creator-outfits.json'), true, 16, JSON_THROW_ON_ERROR);
            foreach ($base['outfits'] as $key => [$name, $pieces]) {
                $visual = $visuals[$key] ?? throw new \RuntimeException('Missing outfit description for ' . $key);
                $base['outfits'][$key] = [
                    $visual['displayName'] ?? $name, $pieces, $visual['tags'], '', $visual['description'],
                ];
            }
            $catalog = $base;
        }
        return $catalog;
    }

    /** Merge resolved item metadata without changing vanilla identity or trusting arbitrary form types. */
    public static function load(mixed $assets = null): array
    {
        // PHP copies on write. Never cache an installation's custom records between calls.
        $catalog = self::vanilla() + ['locations' => [], 'voices' => []];
        if ($assets === null) {
            return $catalog;
        }
        if (!is_array($assets) || !is_array($assets['items'] ?? null) || count($assets['items']) > 512
            || !is_array($assets['outfits'] ?? null) || count($assets['outfits']) > 128
            || !is_array($assets['packs'] ?? null) || count($assets['packs']) > 32 || !array_is_list($assets['packs'])) {
            throw EditError::invalid('Invalid character asset catalog.');
        }
        $text = static fn ($s, $limit = 120) => is_string($s) && strlen($s) <= $limit && !preg_match('/[\x00-\x1f\x7f]/', $s);
        // Accept custom records only from packs that passed the native scan.
        $enabled = [];
        foreach ($assets['packs'] as $pack) {
            if (!is_array($pack) || !$text($pack['name'] ?? null, 48) || !$text($pack['error'] ?? null, 512)) {
                throw EditError::invalid('Invalid asset pack status.');
            }
            if ($pack['error'] === '') {
                $enabled[$pack['name']] = true;
            }
        }
        $catalog['packs'] = $assets['packs'];
        // Custom faces use stable plugin-local keys. Never append them to the vanilla base arithmetic.
        $faces = $assets['faces'] ?? [];
        if (!is_array($faces) || count($faces) > 128) {
            throw EditError::invalid('Invalid face catalog.');
        }
        $races = array_unique(array_column($catalog['faces'], 0));
        $bases = [];
        foreach ($faces as $key => $face) {
            $donor = str_starts_with((string) $key, 'donor/');
            $source = $donor ? substr($key, 6) : (string) $key;
            if (!preg_match('~^([^/\\\\:*?"<>|\x00-\x1fA-Z]{1,124}\.es[mpl]):[0-9A-F]{6}$~D', $source, $match)
                || str_ends_with($source, ':000000') || in_array($match[1], ['skyrim.esm', 'chim.esp'], true)
                || !is_array($face) || !array_is_list($face) || count($face) !== 7
                || !in_array($face[0], $races, true) || !in_array($face[1], ['Male', 'Female'], true)
                || !$text($face[2]) || trim($face[2]) === '' || !$text($face[3])
                || !$text($face[4], 48) || !isset($enabled[$face[4]]) || !preg_match('/^[A-Za-z0-9_-]+$/D', $face[4])
                || !is_string($face[5]) || ($face[5] !== '' && !preg_match('/^[A-Za-z0-9_-]{1,48}\.png$/D', $face[5]))
                || !is_array($face[6]) || (!$donor && ($face[6]['normal'] ?? null) !== $key)
                || array_diff(array_keys($face[6]), ['normal', 'protected', 'essential'])) {
                throw EditError::invalid('Invalid custom face.');
            }
            $owner = $donor ? 'chim.esp' : $match[1];
            if ($donor) {
                // Each donor owns exactly one aligned triple in the reserved CHIM.esp range.
                $normal = $face[6]['normal'] ?? null;
                $first = is_string($normal) && preg_match('/^chim\.esp:[0-9A-F]{6}$/D', $normal)
                    ? hexdec(substr($normal, -6)) : 0;
                if ($first < 0xA00 || $first >= 0xB80 || ($first - 0xA00) % 3 !== 0) {
                    throw EditError::invalid('Invalid appearance slot.');
                }
                foreach (['normal', 'protected', 'essential'] as $offset => $mode) {
                    if (($face[6][$mode] ?? null) !== sprintf('chim.esp:%06X', $first + $offset)) {
                        throw EditError::invalid('Mismatched appearance variant.');
                    }
                }
            }
            foreach ($face[6] as $base) {
                if (!is_string($base) || !str_starts_with($base, $owner . ':')
                    || !preg_match('/^[0-9A-F]{6}$/D', substr($base, strlen($owner) + 1))
                    || str_ends_with($base, ':000000') || isset($bases[$base]) || isset($assets['items'][$base])) {
                    throw EditError::invalid('Invalid or duplicate custom actor base.');
                }
                $bases[$base] = true;
            }
            $catalog['faces'][$key] = $face;
        }
        self::addItems($catalog, $assets['items'], $enabled);
        foreach ($assets['outfits'] as $key => $outfit) {
            if (!preg_match('/^([A-Za-z0-9_-]{1,48}):[A-Za-z0-9_-]{1,48}$/D', (string) $key, $match)
                || !isset($enabled[$match[1]]) || !is_array($outfit) || !array_is_list($outfit) || !in_array(count($outfit), [3, 4, 5], true)
                || (count($outfit) >= 4 && (!is_string($outfit[3])
                    || (!(count($outfit) === 5 && $outfit[3] === '')
                        && !preg_match('/^[A-Za-z0-9_-]{1,48}\.(?:png|layers)$/D', $outfit[3]))))
                || (count($outfit) === 5 && (!$text($outfit[4], 240) || trim($outfit[4]) === ''))
                || !$text($outfit[0]) || trim($outfit[0]) === '' || !$text($outfit[2])
                || !is_array($outfit[1]) || !array_is_list($outfit[1]) || !$outfit[1] || count($outfit[1]) > 32) {
                throw EditError::invalid('Invalid custom outfit.');
            }
            $slots = 0;
            foreach ($outfit[1] as $id) {
                $mask = is_string($id) ? ($catalog['items'][$id][2] ?? 0) : 0;
                if (!$mask || ($mask & $slots)) {
                    throw EditError::invalid('Missing or overlapping equipment in ' . $key . '.');
                }
                $slots |= $mask;
            }
            $catalog['outfits'][$key] = $outfit;
        }
        return $catalog;
    }

    /** Keep explicit outfit pieces and accept the previous client's source label during upgrades. */
    public static function addDescribedItems(array &$catalog, array $rows): void
    {
        if ($rows) {
            foreach ($rows as &$row) {
                if (($row[7] ?? null) === 'Item Descriptions') {
                    $row[7] = 'Items';
                }
            }
            unset($row);
            self::addItems($catalog, array_diff_key($rows, $catalog['items']), ['Items' => true]);
            $catalog['packs'][] = ['name' => 'Items', 'error' => ''];
        }
    }

    /**
     * Checks the armour and outfits the game detected in its installed plugins, before anything is stored. Items take
     * the described-item rules; outfits are only shaped here and checked against the items in addDetectedOutfits().
     *
     * @return array{items: array<string, list<mixed>>, outfits: array<string, list<mixed>>, skipped: int}
     */
    public static function detected(mixed $detected): array
    {
        if ($detected === null) {
            return ['items' => [], 'outfits' => [], 'skipped' => 0];
        }
        if (!is_array($detected) || !is_array($detected['items'] ?? null) || count($detected['items']) > self::MAX_DETECTED_ITEMS
            || !is_array($detected['outfits'] ?? null) || count($detected['outfits']) > self::MAX_DETECTED_OUTFITS
            || !is_int($detected['skipped'] ?? null) || $detected['skipped'] < 0) {
            throw EditError::invalid('Invalid installed item catalog.');
        }
        $catalog = ['items' => []];
        self::addItems($catalog, $detected['items'], ['Items' => true]);

        return ['items' => $catalog['items'], 'outfits' => $detected['outfits'], 'skipped' => $detected['skipped']];
    }

    /**
     * Adds the outfits detected in installed plugins: "plugin.esp:00ABCD" keys, a name, known non-overlapping pieces
     * and the plugin as the tag. An outfit whose pieces are no longer installed is left out rather than refused.
     *
     * @param array<string, mixed> $outfits
     */
    public static function addDetectedOutfits(array &$catalog, array $outfits): void
    {
        $text = static fn ($s, $limit = 120) => is_string($s) && strlen($s) <= $limit && !preg_match('/[\x00-\x1f\x7f]/', $s);
        foreach ($outfits as $key => $outfit) {
            if (!preg_match('~^([^/\\\\:*?"<>|\x00-\x1fA-Z]{1,124}\.es[mpl]):([0-9A-F]{6})$~D', (string) $key, $match)
                || $match[1] === 'skyrim.esm' || $match[2] === '000000' || isset($catalog['outfits'][$key])
                || !is_array($outfit) || !array_is_list($outfit) || count($outfit) !== 3
                || !$text($outfit[0]) || trim($outfit[0]) === '' || $outfit[2] !== $match[1]
                || !is_array($outfit[1]) || !array_is_list($outfit[1]) || !$outfit[1] || count($outfit[1]) > 32) {
                throw EditError::invalid('Invalid installed outfit.');
            }
            $slots = 0;
            foreach ($outfit[1] as $id) {
                $mask = is_string($id) ? ($catalog['items'][$id][2] ?? 0) : 0;
                if (!$mask || ($mask & $slots)) {
                    continue 2;
                }
                $slots |= $mask;
            }
            $catalog['outfits'][$key] = $outfit;
        }
    }

    /** Apply identical slot, type and text checks to both sources of native item metadata. */
    private static function addItems(array &$catalog, array $rows, array $enabled): void
    {
        $text = static fn ($s, $limit = 120) => is_string($s) && strlen($s) <= $limit && !preg_match('/[\x00-\x1f\x7f]/', $s);
        $kinds = ['Apparel', 'Goods', 'Food & potions', 'Ingredients', 'Soul gems', 'Books', 'Scrolls', 'Weapons', 'Ammunition'];
        foreach ($rows as $key => $item) {
            if (!preg_match('~^([^/\\\\:*?"<>|\x00-\x1fA-Z]{1,124}\.es[mpl]):([0-9A-F]{6})$~D', (string) $key, $match)
                || $match[1] === 'skyrim.esm' || $match[2] === '000000'
                || !is_array($item) || !array_is_list($item) || count($item) !== 8
                || !$text($item[0]) || trim($item[0]) === '' || !in_array($item[1], $kinds, true)
                || !is_int($item[2]) || $item[2] < 0 || $item[2] > 0xffffffff
                || ($item[1] === 'Apparel') !== ($item[2] !== 0)
                || (!is_int($item[3]) && !is_float($item[3])) || !is_finite($item[3]) || !is_int($item[4])
                || !$text($item[5], 128) || !$text($item[6]) || !$text($item[7], 48) || !isset($enabled[$item[7]])) {
                throw EditError::invalid('Invalid custom item metadata.');
            }
            $catalog['items'][$key] = $item;
        }
    }

    /** Load placement choices without depending on a menu or an active game session. */
    public static function locations(Connection $db): array
    {
        return $db->fetchAllKeyValue("SELECT upper(baseid), min(name) FROM core_location
            WHERE lower(plugin) = 'skyrim.esm' AND kind = 'game' AND playthrough_id IS NULL AND name <> ''
            GROUP BY upper(baseid) ORDER BY min(name) LIMIT 3000");
    }

    /** Apply shared item edits without changing slot, ownership or source metadata. */
    public static function applyItemOverrides(Connection $db, array &$catalog): void
    {
        foreach (ItemDescriptionDAO::creatorOverrides($db, array_keys($catalog['items'])) as $row) {
            $id = $row['id'];
            $label = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $row['name'] ?? ''));
            if ($label !== '') {
                $catalog['items'][$id][0] = $label;
            }
            $catalog['items'][$id][6] = $row['tags'];
        }
    }

    /** Enrich the caller's catalog once for a draft or a whole cast. */
    public static function forDraft(Connection $db, array $catalog): array
    {
        self::applyItemOverrides($db, $catalog);
        $catalog['locations'] = self::locations($db);
        $catalog['voices'] = $db->fetchFirstColumn("SELECT DISTINCT voiceid FROM core_npc
            WHERE voiceid ~ '^[a-zA-Z0-9_. -]{1,80}$' ORDER BY voiceid LIMIT 100");
        return $catalog;
    }

    /** Imports and interactive edits share the exact same validation. */
    public static function validate(mixed $recipe, array $catalog): array
    {
        if (!is_array($recipe) || count($recipe) !== 7 || !is_string($recipe['face'] ?? null)
            || !isset($catalog['faces'][$recipe['face']])
            || !in_array($recipe['protection'] ?? null, ['normal', 'protected', 'essential'], true)
            || !in_array($recipe['disposition'] ?? null, ['friendly', 'neutral', 'hostile'], true)
            || !is_bool($recipe['background'] ?? null) || !is_array($recipe['items'] ?? null)
            || !array_is_list($recipe['items']) || count($recipe['items']) > 64) {
            throw EditError::invalid('Choose an appearance, disposition, protection and up to 64 different items.');
        }
        foreach (['location', 'destination'] as $field) {
            if (!array_key_exists($field, $recipe) || ($recipe[$field] !== null
                && (!is_string($recipe[$field]) || !preg_match('/^00[0-9A-F]{6}$/D', $recipe[$field])))) {
                throw EditError::invalid('Choose a vanilla location.');
            }
        }
        $face = $catalog['faces'][$recipe['face']];
        if (isset($face[6]) && !isset($face[6][$recipe['protection']])) {
            throw EditError::invalid('That face does not support the selected protection level.');
        }
        $seen = [];
        $slots = 0;
        foreach ($recipe['items'] as $row) {
            $id = $row['id'] ?? null;
            if (is_string($id) && !isset($catalog['items'][$id])
                && preg_match('/^([^:\x00-\x1f]{1,128}\.es[mpl]):[0-9A-F]{6}$/D', $id, $match)) {
                throw EditError::invalid("Item unavailable from {$match[1]}. Restore its pack or replace the item.");
            }
            if (!is_array($row) || !is_string($id) || !isset($catalog['items'][$id]) || isset($seen[$id]) || count($row) !== 3
                || !is_int($row['count'] ?? null) || $row['count'] < 1 || $row['count'] > ($id === '00000F' ? 1000000 : 1000)
                || !is_bool($row['equip'] ?? null)) {
                throw EditError::invalid('Check item IDs, duplicate items and quantities.');
            }
            $seen[$id] = true;
            if ($row['equip']) {
                $mask = $catalog['items'][$id][2];
                if (!$mask || ($slots & $mask)) {
                    throw EditError::invalid('Only wearable items with separate slots can be equipped.');
                }
                $slots |= $mask;
            }
        }
        return $recipe;
    }
}
