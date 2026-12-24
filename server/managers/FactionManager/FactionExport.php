<?php

/**
 * Stores the game's Send All Factions export: every faction of the load order, batch by batch, into core_faction.
 *
 * The game sends each loaded faction with its runtime ID, owning plugin,
 * display name, vendor flag and, when the game knows it, editor ID. A record
 * is decoded with the loaded load order, exactly as npc.add memberships
 * are, so both write the same row. Only the game's values are written; the
 * user's name, description and visibility are never touched, and the
 * automatic visibility rules of FactionCatalog apply when the page reads the
 * rows. One bad record is refused with a reason and the others are kept.
 *
 * A batch with final true closes a complete export: the plugins loaded then
 * are kept as a fingerprint, so syncStatus() can tell the game, after a later
 * load, whether its load order changed and it should export again.
 */
declare(strict_types=1);

namespace Chim\Managers\FactionManager;

use Chim\Core\Entities\System\Faction;
use Chim\Core\Entities\System\Location;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use DateTimeImmutable;
use InvalidArgumentException;

final class FactionExport
{
    // Records per batch the server takes. The game sends 200.
    public const MAX_RECORDS = 500;
    private const MAX_NAME_LENGTH = 128;
    private const MAX_PLUGIN_LENGTH = 255;
    private const MAX_EDITOR_ID_LENGTH = 255;

    public function __construct(private readonly RuntimeReferenceResolver $resolver)
    {
    }

    /**
     * Creates the export with the default resolver.
     */
    public static function createDefault(): self
    {
        return new self(RuntimeReferenceResolver::createDefault());
    }

    /**
     * Stores one batch and returns the counts and every refused record with its position and reason.
     *
     * Reasons: invalid (malformed record), runtime (a run-time FormID has no
     * stable identity), unknown_plugin (no loaded plugin owns the rid),
     * plugin_mismatch (the reported plugin is not that owner), duplicate (the
     * same faction earlier in the batch).
     *
     * @param mixed $records The factions list of the request.
     * @return array{inserted: int, updated: int, unchanged: int, refused: list<array{index: int, reason: string}>}
     * @throws InvalidArgumentException When factions is not a list of at most MAX_RECORDS entries.
     */
    public function storeBatch(mixed $records): array
    {
        if (!is_array($records) || !array_is_list($records) || count($records) > self::MAX_RECORDS) {
            throw new InvalidArgumentException('factions must be a list of at most ' . self::MAX_RECORDS . ' records.');
        }
        $factions = [];
        $refused = [];
        // One manifest read per plugin: a batch holds factions of few plugins.
        $owners = [];
        foreach ($records as $index => $record) {
            $reason = null;
            $faction = self::read($record, $reason);
            if ($faction === null) {
                $refused[] = ['index' => $index, 'reason' => $reason];
                continue;
            }
            $rid = $faction['rid'];
            $prefix = $rid->pluginPrefix();
            if (!array_key_exists($prefix, $owners)) {
                $owners[$prefix] = $this->resolver->decode($rid->value)?->plugin;
            }
            $plugin = $owners[$prefix];
            if ($plugin === null) {
                $refused[] = ['index' => $index, 'reason' => 'unknown_plugin'];
                continue;
            }
            if (LoadOrderSynchronizer::canonicalName($faction['plugin']) !== $plugin) {
                $refused[] = ['index' => $index, 'reason' => 'plugin_mismatch'];
                continue;
            }
            $localFormid = $rid->localFormId();
            $key = $plugin . '|' . $localFormid;
            if (isset($factions[$key])) {
                $refused[] = ['index' => $index, 'reason' => 'duplicate'];
                continue;
            }
            $factions[$key] = [
                'plugin' => $plugin,
                'local_formid' => $localFormid,
                'game_name' => $faction['name'],
                'is_vendor' => $faction['vendor'],
                'editor_id' => $faction['editor_id'],
            ];
        }

        return Faction::import($factions) + ['refused' => $refused];
    }

    /**
     * Records a complete export: called for the final batch.
     */
    public function recordFullExport(?string $exportId, DateTimeImmutable $now): void
    {
        Faction::recordFullExport($exportId, LocationManager::loadOrderFingerprint(Location::loadedGameFileNames()), Faction::countAll(), $now);
    }

    /**
     * Says whether the game should export its factions again, and why.
     *
     * - never_exported: no export ever reached its final batch (factions known
     *   only from NPC registration do not count, as they are a few of many);
     * - load_order_changed: the plugins the latest manifest loaded differ from those of the last complete export.
     *
     * @return array{game_factions: int, last_full_export_at: ?string, load_order_changed: bool, needs_sync: bool,
     *     reason: 'never_exported'|'load_order_changed'|null}
     */
    public function syncStatus(): array
    {
        $state = Faction::catalogState();
        $loaded = Location::loadedGameFileNames();
        $changed = $state !== null && $state['load_order_fingerprint'] !== null && $loaded !== []
            && !hash_equals($state['load_order_fingerprint'], LocationManager::loadOrderFingerprint($loaded));
        $reason = null;
        if ($state === null || $state['last_full_export_at'] === null) {
            $reason = 'never_exported';
        } elseif ($changed) {
            $reason = 'load_order_changed';
        }

        return [
            'game_factions' => Faction::countAll(),
            'last_full_export_at' => $state['last_full_export_at'] ?? null,
            'load_order_changed' => $changed,
            'needs_sync' => $reason !== null,
            'reason' => $reason,
        ];
    }

    /**
     * Reads one record, or returns null with the reason it cannot be used.
     *
     * The name is cleaned like an npc.add membership name, so both write the same game_name.
     *
     * @return array{rid: RuntimeId, plugin: string, name: string, vendor: bool, editor_id: ?string}|null
     */
    private static function read(mixed $record, ?string &$reason): ?array
    {
        $reason = 'invalid';
        if (!is_array($record)) {
            return null;
        }
        $rid = RuntimeId::tryParse($record['rid'] ?? null);
        $plugin = $record['plugin'] ?? null;
        $name = $record['name'] ?? '';
        $vendor = $record['vendor'] ?? false;
        $editorId = $record['editor_id'] ?? null;
        if ($rid === null || !is_string($plugin) || trim($plugin) === '' || mb_strlen($plugin) > self::MAX_PLUGIN_LENGTH
            || !is_string($name) || !mb_check_encoding($name, 'UTF-8') || !is_bool($vendor)
            || ($editorId !== null && (!is_string($editorId) || preg_match('/\A[\x21-\x7E]{1,' . self::MAX_EDITOR_ID_LENGTH . '}\z/', $editorId) !== 1))) {
            return null;
        }
        if ($rid->isRuntime()) {
            $reason = 'runtime';
            return null;
        }
        $name = trim((string) preg_replace(['/\p{Cf}+/u', '/[\s\p{Cc}]+/u'], ['', ' '], $name));
        $reason = null;

        return [
            'rid' => $rid,
            'plugin' => trim($plugin),
            'name' => trim(mb_substr($name, 0, self::MAX_NAME_LENGTH)),
            'vendor' => $vendor,
            'editor_id' => $editorId,
        ];
    }
}
