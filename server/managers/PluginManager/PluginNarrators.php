<?php

/**
 * Private narrators a plugin ships in its manifest's "content.narrators" file.
 *
 * The file is {"narrators": [{"id", "name", "personality", "background", "style", "voice", "profile"}, ...]}. Each one
 * becomes an offline narrator row of every playthrough, owned by the plugin (core_narrator_authored.plugin_id), the
 * next time a save of that playthrough loads: the witnessed narrator sync stores the row with a next-load draft and
 * applies it to that load's checkpoint like a narrator created on the Narrators page. The player then selects it in
 * CHIM chat, edits it as their own revision (a later plugin version never overwrites a stored row) or retires it.
 *
 * While the plugin is disabled, or no longer ships that narrator, the sync retires the row and marks it plugin-hidden;
 * enabling it again shows the row again. A narrator the player retired stays retired. Uninstalling with delete-data
 * retires every row of the plugin and drops its plugin marker, so a later install does not bring them back; older saves
 * keep the narrator in their own checkpoint, as with any retired narrator.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\NarratorAuthoredDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\Narrator\NarratorAuthoring;
use Doctrine\DBAL\Connection;
use Throwable;

final class PluginNarrators
{
    public const MAX_NARRATORS = 8;
    private const KEYS = ['id', 'name', 'personality', 'background', 'style', 'voice', 'profile'];
    private const ID_PATTERN = '/\A[a-z][a-z0-9_]{0,40}\z/';
    private const PROFILE_MAX = 120;

    /**
     * Reads and checks a narrators file; every problem goes to $problems, so the manifest is refused instead.
     *
     * Each narrator is returned as {id, profile, settings}: profile is the profile name or null, settings the six base
     * fields (profile_id null) and read_all_history false, with the limits of a Narrators page edit.
     *
     * @param list<string> $problems
     * @return list<array{id: string, profile: ?string, settings: array<string, mixed>}>
     */
    public static function read(string $file, string $where, array &$problems): array
    {
        $data = json_decode((string) @file_get_contents($file), true, 16);
        $entries = is_array($data) ? ($data['narrators'] ?? null) : null;
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::MAX_NARRATORS) {
            $problems[] = "{$where} must hold {\"narrators\": [...]} with at most " . self::MAX_NARRATORS . ' narrators.';
            return [];
        }
        $before = count($problems);
        $narrators = [];
        $seen = [];
        foreach ($entries as $index => $entry) {
            $at = "{$where} narrator " . ($index + 1);
            if (!is_array($entry) || array_is_list($entry)) {
                $problems[] = "{$at} must be an object.";
                continue;
            }
            $unknown = array_diff(array_keys($entry), self::KEYS);
            if ($unknown !== []) {
                $problems[] = "{$at} has unknown fields: " . implode(', ', $unknown) . '; use ' . implode(', ', self::KEYS) . '.';
                continue;
            }
            $id = $entry['id'] ?? null;
            if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1) {
                $problems[] = "{$at} needs an id of 1 to 41 lowercase letters, digits or underscores, starting with a letter.";
                continue;
            }
            if (isset($seen[$id])) {
                $problems[] = "{$at} repeats the id {$id}.";
                continue;
            }
            $seen[$id] = true;
            $profile = $entry['profile'] ?? null;
            if ($profile !== null && (!is_string($profile) || trim($profile) === '' || mb_strlen($profile) > self::PROFILE_MAX)) {
                $problems[] = "{$at} \"profile\" must be a profile name of at most " . self::PROFILE_MAX . ' characters.';
                continue;
            }
            $definition = ['profile_id' => null];
            foreach (['name', 'personality', 'background', 'style', 'voice'] as $field) {
                $definition[$field] = $entry[$field] ?? '';
            }
            $settings = NarratorAuthoring::snapshot($definition, false);
            if ($settings === null) {
                $problems[] = "{$at} needs a name; name, personality, background, style and voice are texts within the Narrators page limits.";
                continue;
            }
            $narrators[] = ['id' => $id, 'profile' => $profile === null ? null : trim($profile), 'settings' => $settings];
        }

        return count($problems) === $before ? $narrators : [];
    }

    /**
     * The narrator id of a plugin narrator: a UUID derived from the plugin id and the narrator's own id, the same in
     * every playthrough (the playthrough key keeps each copy apart, as for the shipped narrator).
     */
    public static function narratorId(string $pluginId, string $id): string
    {
        $hash = sha1("chim.plugin-narrator\0{$pluginId}\0{$id}");
        $hash[12] = '4';
        $hash[16] = '89ab'[hexdec($hash[16]) & 3];

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-' . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    /**
     * Brings one playthrough's plugin rows in line with the enabled plugins, inside the witnessed narrator sync.
     *
     * The caller holds the playthrough lock; the drafts staged here are next-load drafts, which the same sync then
     * folds into its child checkpoint. A registry that cannot be read changes nothing, so a failure never retires
     * narrators of plugins that are still enabled. A missing row is added only while the playthrough has room.
     * $shipped is PluginRegistry::narrators(); null reads it from the installed plugins.
     *
     * @param array<string, list<array{id: string, profile: ?string, settings: array<string, mixed>}>>|null $shipped
     */
    public static function sync(NarratorAuthoredDAO $store, Connection $db, ?array $shipped = null): void
    {
        try {
            $shipped ??= PluginManager::createDefault()->loadRegistry()->narrators();
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'PluginNarrators', 'Plugin narrators could not be read (' . $exception::class . ').');

            return;
        }
        $wanted = [];
        foreach ($shipped as $pluginId => $narrators) {
            foreach ($narrators as $narrator) {
                $wanted[self::narratorId((string) $pluginId, $narrator['id'])] ??= ['plugin_id' => (string) $pluginId] + $narrator;
            }
        }
        $rows = array_column($store->rows(), null, 'id');
        foreach ($store->pluginMarkers() as $id => $marker) {
            $row = $rows[$id] ?? null;
            if ($row === null) {
                continue;
            }
            if (($wanted[$id]['plugin_id'] ?? null) !== $marker['plugin_id']) {
                if (!$row['retired']) {
                    $store->markRetired($id, true);
                    $store->markPlugin($id, $marker['plugin_id'], true);
                    $store->stageDraft($id, $row['revision'], [NarratorAuthoring::RETIRE_CHANGE => true], null, true);
                }
                continue;
            }
            if (!$marker['plugin_hidden']) {
                continue;
            }
            if ($row['retired']) {
                if ($store->count() >= NarratorAuthoring::MAX_NARRATORS) {
                    continue;
                }
                $store->markRetired($id, false);
                $store->stageDraft($id, $row['revision'], $row['settings'], null, true);
            }
            $store->markPlugin($id, $marker['plugin_id'], false);
        }
        foreach ($wanted as $id => $narrator) {
            if (isset($rows[$id])) {
                continue;
            }
            if ($store->count() >= NarratorAuthoring::MAX_NARRATORS || $store->totalCount() >= NarratorAuthoring::MAX_STORED) {
                break;
            }
            $settings = $narrator['settings'];
            if ($narrator['profile'] !== null) {
                $settings['profile_id'] = NarratorAuthoredDAO::profileIdNamed($db, $narrator['profile']);
            }
            $store->insert($id, null, $settings);
            $store->markPlugin($id, $narrator['plugin_id'], false);
            $store->stageDraft($id, 1, $settings, null, true);
        }
    }

    /**
     * Retires every narrator row of the plugin in every playthrough and drops its plugin marker (delete-data).
     *
     * Each playthrough's next load leaves the narrators out of its checkpoint. The rows stay, retired and no longer
     * owned by the plugin, so that load's sync does not copy them back from the checkpoint.
     */
    public static function forget(string $pluginId): void
    {
        $db = Database::getEntityManager()->getConnection();
        foreach (NarratorAuthoredDAO::pluginPlaythroughs($db, $pluginId) as $playthrough) {
            $db->transactional(static function () use ($db, $playthrough, $pluginId): void {
                if (!NarratorAuthoredDAO::lockPlaythrough($db, $playthrough)) {
                    return;
                }
                $store = new NarratorAuthoredDAO($db, $playthrough);
                $rows = array_column($store->rows(), null, 'id');
                foreach ($store->pluginMarkers() as $id => $marker) {
                    if ($marker['plugin_id'] !== $pluginId || !isset($rows[$id])) {
                        continue;
                    }
                    if (!$rows[$id]['retired']) {
                        $store->markRetired($id, true);
                        $store->stageDraft($id, $rows[$id]['revision'], [NarratorAuthoring::RETIRE_CHANGE => true], null, true);
                    }
                    $store->markPlugin($id, null, false);
                }
            });
        }
    }
}
