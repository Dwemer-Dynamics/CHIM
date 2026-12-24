<?php

/**
 * Provides application-facing operations for item descriptions: the key rules, the catalog import, its status,
 * and the one read a dialogue prompt makes.
 *
 * A description belongs to one exact key: the plugin's canonical name and the
 * FormID local to that plugin. Nothing is matched by name, by a wildcard or
 * by a partial key. An authored description with text wins over the supplied
 * one of the same key; a blank one, or none, shows the supplied text.
 *
 * The supplied table holds only the catalog the server ships. For a key no
 * catalog covers, CHIM writes the text itself into the custom table: the
 * game's own item text, and later what the vision model saw in a picture of
 * the item, written in front of it (ItemVision). Those rows carry origin game
 * or picture, so an author's row is never replaced and a catalog import that
 * describes the key removes them.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ItemDescriptionCustomDAO;
use Chim\Core\DbManager\Dao\ItemDescriptionDAO;
use Chim\Core\Entities\Base\AbstractItemDescription;
use DateTimeImmutable;
use InvalidArgumentException;

class ItemDescription extends AbstractItemDescription
{
    // A local FormID: the load-order byte is zero. A .esl plugin is always light, so its local part has three digits.
    private const BASEID_PATTERN = '/^00[0-9A-F]{6}$/D';
    private const LIGHT_BASEID_PATTERN = '/^00000[0-9A-F]{3}$/D';
    private const MAX_PLUGIN_LENGTH = 255;

    // A written description is at most this long, the same limit as an authored one.
    public const MAX_DESCRIPTION_LENGTH = 4000;

    /**
     * Checks a key and returns it the way both tables store it.
     *
     * The plugin is trimmed and lowercased, the rule
     * LoadOrderSynchronizer::canonicalName() applies to the manifest, so
     * a key matches the plugin whatever case the game reports. The baseid is
     * uppercased and must already be a local FormID; it is never padded or
     * decoded here.
     *
     * @return array{plugin: string, baseid: string}
     * @throws InvalidArgumentException When the plugin is empty, too long or has control characters, or the baseid is not a local FormID.
     */
    public static function canonicalKey(mixed $plugin, mixed $baseid): array
    {
        if (!is_string($plugin) || trim($plugin) === '' || mb_strlen(trim($plugin)) > self::MAX_PLUGIN_LENGTH
            || preg_match('/[\x00-\x1F\x7F|]/', $plugin) === 1 || !mb_check_encoding($plugin, 'UTF-8')) {
            throw new InvalidArgumentException('An item description needs a printable plugin name of at most 255 characters.');
        }
        $canonicalPlugin = mb_strtolower(trim($plugin));
        $canonicalBaseid = is_string($baseid) ? strtoupper(trim($baseid)) : '';
        if (preg_match(self::BASEID_PATTERN, $canonicalBaseid) !== 1) {
            throw new InvalidArgumentException("The baseid of an item description must be a local FormID such as 00012EB7 (plugin {$canonicalPlugin}).");
        }
        if (str_ends_with($canonicalPlugin, '.esl') && preg_match(self::LIGHT_BASEID_PATTERN, $canonicalBaseid) !== 1) {
            throw new InvalidArgumentException("The light plugin {$canonicalPlugin} only has local FormIDs 00000000 to 00000FFF.");
        }

        return ['plugin' => $canonicalPlugin, 'baseid' => $canonicalBaseid];
    }

    /**
     * Returns the description a prompt shows for one exact key, or null when there is none.
     *
     * One statement reads the supplied and the authored row. Authored text wins
     * while it is not blank; otherwise the supplied text is used. The key comes
     * from a decoded runtime FormID, so it is already canonical.
     */
    public static function forPrompt(string $plugin, string $baseid): ?string
    {
        return self::preferredText(ItemDescriptionDAO::findForPrompt($plugin, $baseid));
    }

    /**
     * Returns descriptions by exact key. A null value still confirms a verified active owner.
     *
     * @param list<array{string, int, string, string}> $keys
     * @return array<string, ?string>
     */
    public static function forNearbyPrompt(array $keys): array {
        $descriptions = [];
        foreach (ItemDescriptionDAO::findNearbyForPrompt($keys) as $row) {
            $descriptions[$row['prefix'] . '|' . $row['plugin'] . '|' . $row['baseid']] = self::preferredText($row);
        }
        return $descriptions;
    }

    /** Resolve a page or shortlist of validated creator IDs using the same overrides as other item views. */
    public static function forCreator(array $ids): array
    {
        $keys = [];
        foreach ($ids as $id) {
            $id = (string) $id;
            [$plugin, $local] = str_contains($id, ':') ? explode(':', $id, 2) : ['skyrim.esm', $id];
            $keys[] = [$id, mb_strtolower($plugin), '00' . $local];
        }
        $descriptions = [];
        foreach (ItemDescriptionDAO::findForCreator($keys) as $row) {
            $description = self::preferredText($row);
            if ($description !== null) {
                $descriptions[$row['id']] = $description;
            }
        }
        return $descriptions;
    }

    // Keep the same authored-over-supplied precedence for crosshair and nearby items.
    private static function preferredText(array $found): ?string {
        if ($found['custom'] !== null && preg_match('/\S/u', $found['custom']) === 1) {
            return $found['custom'];
        }
        if ($found['factory'] !== null && preg_match('/\S/u', $found['factory']) === 1) {
            return $found['factory'];
        }

        return null;
    }

    /**
     * Describes the stored catalog rows, authored rows and generated rows, for the command line.
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $summary = ItemDescriptionDAO::summary();

        return [
            'status' => $summary['rows'] === 0 ? 'not_imported' : 'imported',
            'stored_rows' => $summary['rows'],
            'catalog_versions' => $summary['catalog_versions'],
            'custom_rows' => ItemDescriptionCustomDAO::count(),
            'generated_rows' => ItemDescriptionCustomDAO::countGenerated(),
        ];
    }

    /**
     * Tells what importing the package would do, without writing anything.
     *
     * @param array{catalog_version: string, rows: list<array<string, string>>} $package
     * @return array<string, mixed>
     */
    public static function planImport(array $package): array
    {
        $stored = ItemDescriptionDAO::checksums();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        $packageKeys = [];
        foreach ($package['rows'] as $row) {
            $key = $row['plugin'] . '|' . $row['baseid'];
            $packageKeys[$key] = true;
            if (!isset($stored[$key])) {
                $counts['inserted']++;
            } elseif ($stored[$key] === $row['row_sha256']) {
                $counts['unchanged']++;
            } else {
                $counts['updated']++;
            }
        }

        return ['catalog_version' => $package['catalog_version'], ...$counts, 'kept_absent' => count(array_diff_key($stored, $packageKeys))];
    }

    /**
     * Imports a checked package: every new or changed row in one transaction, or nothing.
     *
     * Authored rows are never read or written here, and keys the package no
     * longer has are kept, so repeating an import, or importing a newer one,
     * loses nothing an author wrote. Text CHIM generated for a key the package
     * now describes is removed, so the catalog's text shows.
     *
     * @param array{catalog_version: string, rows: list<array<string, string>>} $package
     * @return array<string, mixed>
     */
    public static function importCatalog(array $package, DateTimeImmutable $now): array
    {
        return ItemDescriptionDAO::inImportTransaction(static function () use ($package, $now): array {
            $stored = ItemDescriptionDAO::checksums();
            $counts = ItemDescriptionDAO::saveRows($package['rows'], $stored, $package['catalog_version'], $now);
            ItemDescriptionDAO::removeGeneratedCovered(ItemDescriptionCustom::ORIGIN_GAME_TEXT, ItemDescriptionCustom::ORIGIN_PICTURE);
            $packageKeys = array_flip(array_map(static fn (array $row): string => $row['plugin'] . '|' . $row['baseid'], $package['rows']));

            return [
                'catalog_version' => $package['catalog_version'],
                ...$counts,
                'kept_absent' => count(array_diff_key($stored, $packageKeys)),
                'custom_rows' => ItemDescriptionCustomDAO::count(),
            ];
        });
    }
}
