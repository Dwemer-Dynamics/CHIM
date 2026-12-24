<?php

/**
 * Saved NPC scripts and the triggers that start them, shipped in a plugin's "content.scripts" and "content.triggers"
 * files.
 *
 * "content.scripts" is {"scripts": [{"name", "description", "params", "program"}, ...]} in the format of the
 * assistant's npc_script save (NpcScriptLibrary). Each script is stored in the library as "<plugin id>.<name>", owned
 * by the plugin, so it never meets a name the player or the assistant chose. "content.triggers" is
 * {"triggers": [{"script", "event", "filter", "args", "cooldown_minutes", "once"}, ...]} in the format of
 * npc_trigger add (NpcScriptTriggers), naming scripts of the same plugin by their own name, also in a script_finished
 * filter.
 *
 * Reading the manifest checks both files with the script and trigger checks themselves; NPC, place and plugin event
 * type names are checked only as names there, because they belong to a playthrough or another plugin. A broken entry refuses the whole manifest.
 *
 * sync() runs whenever the registry is rebuilt (an enable, a disable, an install) and when a save loads. It makes the
 * library match the enabled plugins, hides the scripts and triggers of a disabled plugin (they come back as they were
 * when it is enabled again), deletes those a plugin no longer ships, and adds each missing trigger to the playthrough
 * with the full checks of npc_trigger add. A trigger that cannot be added (an NPC or place this playthrough does
 * not know) is skipped and logged and tried again at the next sync; it never fails the load. A trigger the player
 * switched off stays off until the plugin ships it changed. Uninstalling with delete-data deletes every script of the
 * plugin and, with them, its triggers in every playthrough (forget()).
 *
 * Scripts and triggers a plugin made at run time (core()->automations(): plugin_runtime scripts, triggers whose
 * plugin_key starts with RUNTIME_KEY) are not shipped, so sync() keeps them; they are hidden and shown with the plugin
 * like the shipped ones, and forget() deletes them too.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\NpcPlanManager\NpcScriptLibrary;
use Chim\Managers\NpcPlanManager\NpcScriptTriggers;
use Chim\Managers\NpcPlanManager\NpcScriptValidator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use Throwable;

final class PluginScripts
{
    private const SCRIPT_KEYS = ['name', 'description', 'params', 'program'];
    private const TRIGGER_KEYS = ['script', 'event', 'filter', 'args', 'cooldown_minutes', 'once'];
    // The plugin_key start of a trigger a plugin added at run time (core()->automations()).
    public const RUNTIME_KEY = 'rt:';
    // Scripts nest blocks and conditions; this is deep enough for every program the validator accepts.
    private const JSON_DEPTH = 64;

    /**
     * Reads and checks a scripts file; every problem goes to $problems, so the manifest is refused instead.
     *
     * @param list<string> $problems
     * @return list<array{name: string, description: string, params: list<array<string, mixed>>, program: list<mixed>}>
     */
    public static function readScripts(string $file, string $where, array &$problems): array
    {
        $data = json_decode((string) @file_get_contents($file), true, self::JSON_DEPTH);
        $entries = is_array($data) ? ($data['scripts'] ?? null) : null;
        if (!is_array($entries) || !array_is_list($entries)) {
            $problems[] = "{$where} must hold {\"scripts\": [...]}.";
            return [];
        }
        $before = count($problems);
        $scripts = [];
        foreach ($entries as $index => $entry) {
            $at = "{$where} scripts[{$index}]";
            if (!is_array($entry) || array_is_list($entry)) {
                $problems[] = "{$at} must be an object.";
                continue;
            }
            $unknown = array_diff(array_keys($entry), self::SCRIPT_KEYS);
            if ($unknown !== []) {
                $problems[] = "{$at} has unknown fields: " . implode(', ', $unknown) . '; use ' . implode(', ', self::SCRIPT_KEYS) . '.';
                continue;
            }
            if (is_string($entry['name'] ?? null) && str_contains($entry['name'], '.')) {
                $problems[] = "{$at}.name must not hold a dot; chim puts the plugin id in front of it.";
                continue;
            }
            try {
                $script = NpcScriptLibrary::check($entry['name'] ?? null, $entry['description'] ?? null, $entry['params'] ?? null, $entry['program'] ?? null, null, '');
            } catch (InvalidArgumentException $error) {
                $problems[] = "{$at}: {$error->getMessage()}";
                continue;
            }
            $key = mb_strtolower($script['name']);
            if (isset($scripts[$key])) {
                $problems[] = "{$at} repeats the name {$script['name']}.";
                continue;
            }
            $scripts[$key] = $script;
        }

        return count($problems) === $before ? array_values($scripts) : [];
    }

    /**
     * Reads and checks a triggers file against the plugin's own $scripts (readScripts()); every problem goes to
     * $problems. Each trigger comes back with its defaults filled in and a key naming it in every playthrough.
     *
     * @param list<array{name: string, params: list<array<string, mixed>>, program: list<mixed>}> $scripts
     * @param list<string> $problems
     * @return list<array{script: string, event: string, filter: array<string, mixed>, args: array<string, mixed>, cooldown_minutes: int, once: bool, key: string}>
     */
    public static function readTriggers(string $file, string $where, array $scripts, array &$problems): array
    {
        $data = json_decode((string) @file_get_contents($file), true, self::JSON_DEPTH);
        $entries = is_array($data) ? ($data['triggers'] ?? null) : null;
        if (!is_array($entries) || !array_is_list($entries)) {
            $problems[] = "{$where} must hold {\"triggers\": [...]}.";
            return [];
        }
        $byName = array_column($scripts, null, 'name');
        $byName = array_change_key_case($byName, CASE_LOWER);
        $before = count($problems);
        $triggers = [];
        foreach ($entries as $index => $entry) {
            $at = "{$where} triggers[{$index}]";
            if (!is_array($entry) || array_is_list($entry)) {
                $problems[] = "{$at} must be an object.";
                continue;
            }
            $unknown = array_diff(array_keys($entry), self::TRIGGER_KEYS);
            if ($unknown !== []) {
                $problems[] = "{$at} has unknown fields: " . implode(', ', $unknown) . '; use ' . implode(', ', self::TRIGGER_KEYS) . '.';
                continue;
            }
            $script = is_string($entry['script'] ?? null) ? ($byName[mb_strtolower(trim($entry['script']))] ?? null) : null;
            if ($script === null) {
                $problems[] = "{$at}.script must name a script of this plugin's \"content.scripts\"" . ($byName === [] ? ', which has none.' : ': ' . implode(', ', array_column($scripts, 'name')) . '.');
                continue;
            }
            $event = $entry['event'] ?? null;
            if (!is_string($event) || !in_array($event, NpcScriptTriggers::EVENTS, true)) {
                $problems[] = "{$at}.event must be one of " . implode(', ', NpcScriptTriggers::EVENTS) . '.';
                continue;
            }
            $filter = $entry['filter'] ?? [];
            $args = $entry['args'] ?? [];
            $once = $entry['once'] ?? false;
            $cooldown = $entry['cooldown_minutes'] ?? 0;
            if (!is_array($filter) || ($filter !== [] && array_is_list($filter))) {
                $problems[] = "{$at}.filter must be an object.";
                continue;
            }
            if (!is_bool($once)) {
                $problems[] = "{$at}.once must be true or false.";
                continue;
            }
            if (!is_int($cooldown) || $cooldown < 0 || $cooldown > 10080) {
                $problems[] = "{$at}.cooldown_minutes must be a whole number of game minutes from 0 to 10080.";
                continue;
            }
            if ($event === 'script_finished' && isset($filter['script'])) {
                // A plugin's chain names another script of the same plugin, by its own name.
                $watched = is_string($filter['script']) ? ($byName[mb_strtolower(trim($filter['script']))] ?? null) : null;
                if ($watched === null) {
                    $problems[] = "{$at}.filter.script must name a script of this plugin's \"content.scripts\": " . implode(', ', array_column($scripts, 'name')) . '.';
                    continue;
                }
                $filter['script'] = $watched['name'];
            }
            try {
                [, , $fields] = NpcScriptTriggers::filter($event, $filter, null, '', $script['name']);
                (new NpcScriptValidator(null, ''))->normalize(NpcScriptLibrary::withArguments($script['params'], $script['program'],
                    NpcScriptTriggers::checkedArgs($script['params'], $args, $fields)));
            } catch (InvalidArgumentException $error) {
                $problems[] = "{$at}: {$error->getMessage()}";
                continue;
            }
            $trigger = ['script' => $script['name'], 'event' => $event, 'filter' => $filter, 'args' => $args, 'cooldown_minutes' => $cooldown, 'once' => $once];
            $key = substr(sha1(json_encode($trigger, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
            if (isset($triggers[$key])) {
                $problems[] = "{$at} repeats an earlier trigger.";
                continue;
            }
            $triggers[$key] = $trigger + ['key' => $key];
        }

        return count($problems) === $before ? array_values($triggers) : [];
    }

    /** The library name of a plugin's script. */
    public static function scriptName(string $pluginId, string $name): string
    {
        return "{$pluginId}.{$name}";
    }

    /**
     * Makes the library and the active playthrough's triggers match the enabled plugins; a failure is only logged.
     *
     * $shipped is PluginRegistry::npcScripts(); null reads it from the installed plugins. Before the first save or load
     * only the library and the hidden markers change.
     *
     * @param array<string, array{scripts: list<array<string, mixed>>, triggers: list<array<string, mixed>>}>|null $shipped
     */
    public static function sync(?array $shipped = null): void
    {
        try {
            $shipped ??= PluginManager::createDefault()->loadRegistry()->npcScripts();
            Database::boot();
            $db = Database::getEntityManager()->getConnection();
            $released = $db->transactional(static fn (): array => self::syncLibrary($db, $shipped));
            self::releaseWatches($released);
            $playthrough = Playthrough::findActiveId();
            if ($playthrough !== null) {
                self::install($db, $playthrough, $shipped);
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'PluginScripts', 'Plugin scripts not synchronised (' . $exception::class . ': ' . $exception->getMessage() . ').');
        }
    }

    /**
     * Deletes every script of the plugin and, with them, its triggers in every playthrough (delete-data).
     */
    public static function forget(string $pluginId): void
    {
        $db = Database::getEntityManager()->getConnection();
        self::releaseWatches($db->transactional(static function () use ($db, $pluginId): array {
            $released = $db->fetchAllAssociative(
                'DELETE FROM core_npc_script_trigger WHERE def_id IN (SELECT def_id FROM core_npc_script_def WHERE plugin_id = ?) RETURNING playthrough_id, state',
                [$pluginId]
            );
            $db->executeStatement('DELETE FROM core_npc_script_def WHERE plugin_id = ?', [$pluginId]);

            return $released;
        }));
    }

    /**
     * Brings the plugin rows of the library in line with $shipped, then hides or shows every trigger of a hidden or
     * shown script. Returns the removed or hidden triggers whose condition watch is to be let go.
     *
     * @param array<string, array{scripts: list<array<string, mixed>>, triggers: list<array<string, mixed>>}> $shipped
     * @return list<array{playthrough_id: string, state: string}>
     */
    private static function syncLibrary(Connection $db, array $shipped): array
    {
        $json = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $wanted = [];
        foreach ($shipped as $pluginId => $content) {
            foreach ($content['scripts'] as $script) {
                $wanted[mb_strtolower(self::scriptName((string) $pluginId, $script['name']))] = ['plugin_id' => (string) $pluginId] + $script;
            }
        }
        $released = [];
        $rows = $db->fetchAllAssociative('SELECT def_id, name, plugin_id, plugin_hidden, plugin_runtime, description, params, program FROM core_npc_script_def '
            . 'WHERE plugin_id IS NOT NULL');
        $present = [];
        foreach ($rows as $row) {
            $key = mb_strtolower((string) $row['name']);
            $script = $wanted[$key] ?? null;
            if (!isset($shipped[$row['plugin_id']])) {
                // A disabled or removed plugin: hidden until it is enabled again.
                if (!$row['plugin_hidden']) {
                    $db->executeStatement('UPDATE core_npc_script_def SET plugin_hidden = true, updated_at = now() WHERE def_id = ?', [$row['def_id']]);
                }
                continue;
            }
            if ($row['plugin_runtime']) {
                // Made at run time: kept while the plugin is enabled, shown again when it comes back.
                if ($row['plugin_hidden']) {
                    $db->executeStatement('UPDATE core_npc_script_def SET plugin_hidden = false, updated_at = now() WHERE def_id = ?', [$row['def_id']]);
                }
                continue;
            }
            if ($script === null || $script['plugin_id'] !== $row['plugin_id']) {
                // No longer shipped: the script goes, and its triggers with it.
                array_push($released, ...$db->fetchAllAssociative('DELETE FROM core_npc_script_trigger WHERE def_id = ? RETURNING playthrough_id, state', [$row['def_id']]));
                $db->executeStatement('DELETE FROM core_npc_script_def WHERE def_id = ?', [$row['def_id']]);
                continue;
            }
            $present[$key] = true;
            $changed = $row['plugin_hidden'] || (string) $row['description'] !== $script['description']
                // jsonb keeps its own key order, so the stored values are compared without it.
                || json_decode((string) $row['params'], true) != $script['params'] || json_decode((string) $row['program'], true) != $script['program'];
            if ($changed) {
                $db->executeStatement(
                    'UPDATE core_npc_script_def SET description = ?, params = ?, program = ?, plugin_hidden = false, updated_at = now() WHERE def_id = ?',
                    [$script['description'], $json($script['params']), $json($script['program']), $row['def_id']]
                );
            }
        }
        foreach ($wanted as $key => $script) {
            if (isset($present[$key])) {
                continue;
            }
            $name = self::scriptName($script['plugin_id'], $script['name']);
            if ($db->fetchOne('SELECT 1 FROM core_npc_script_def WHERE lower(name) = lower(?)', [$name]) !== false) {
                Logger::log(Logger::INFO, 'PluginScripts', "plugin_script_skipped plugin={$script['plugin_id']} name={$name} reason=name_taken");
                continue;
            }
            $db->executeStatement(
                'INSERT INTO core_npc_script_def (def_id, name, description, params, program, plugin_id) VALUES (gen_random_uuid(), ?, ?, ?, ?, ?)',
                [$name, $script['description'], $json($script['params']), $json($script['program']), $script['plugin_id']]
            );
        }
        // Triggers of an enabled plugin's entry it no longer ships go; the others follow their script's hidden marker.
        foreach ($shipped as $pluginId => $content) {
            $keys = '{' . implode(',', array_column($content['triggers'], 'key')) . '}';
            array_push($released, ...$db->fetchAllAssociative(
                'DELETE FROM core_npc_script_trigger WHERE plugin_id = ? AND plugin_key <> ALL(?::text[]) AND plugin_key NOT LIKE ? RETURNING playthrough_id, state',
                [(string) $pluginId, $keys, self::RUNTIME_KEY . '%']
            ));
        }
        array_push($released, ...$db->fetchAllAssociative(
            'UPDATE core_npc_script_trigger t SET plugin_hidden = d.plugin_hidden, updated_at = now() FROM core_npc_script_def d '
            . 'WHERE d.def_id = t.def_id AND t.plugin_hidden <> d.plugin_hidden RETURNING t.playthrough_id, t.state, t.plugin_hidden'
        ));

        return array_values(array_filter($released, static fn (array $row): bool => ($row['plugin_hidden'] ?? true) === true));
    }

    /**
     * Adds every trigger of the enabled plugins that $playthrough does not hold yet, with npc_trigger add's checks.
     *
     * @param array<string, array{scripts: list<array<string, mixed>>, triggers: list<array<string, mixed>>}> $shipped
     */
    private static function install(Connection $db, string $playthrough, array $shipped): void
    {
        $held = [];
        foreach ($db->fetchAllAssociative('SELECT plugin_id, plugin_key FROM core_npc_script_trigger WHERE playthrough_id = ? AND plugin_id IS NOT NULL', [$playthrough]) as $row) {
            $held[$row['plugin_id'] . "\0" . $row['plugin_key']] = true;
        }
        $triggers = new NpcScriptTriggers($db);
        foreach ($shipped as $pluginId => $content) {
            foreach ($content['triggers'] as $trigger) {
                if (isset($held[$pluginId . "\0" . $trigger['key']])) {
                    continue;
                }
                $filter = $trigger['filter'];
                if ($trigger['event'] === 'script_finished' && isset($filter['script'])) {
                    $filter['script'] = self::scriptName((string) $pluginId, $filter['script']);
                }
                try {
                    $triggers->addTo($playthrough, $trigger['event'], $filter, self::scriptName((string) $pluginId, $trigger['script']), $trigger['args'],
                        $trigger['once'], $trigger['cooldown_minutes'], ['id' => (string) $pluginId, 'key' => $trigger['key']]);
                } catch (UniqueConstraintViolationException) {
                    // Added meanwhile by another sync.
                } catch (InvalidArgumentException $error) {
                    Logger::log(Logger::INFO, 'PluginScripts', "plugin_trigger_skipped plugin={$pluginId} script={$trigger['script']} event={$trigger['event']} reason="
                        . mb_substr($error->getMessage(), 0, 200));
                }
            }
        }
    }

    /**
     * Lets the condition watches of removed or hidden triggers go; a game that does not answer drops them with its load.
     *
     * @param list<array{playthrough_id: string, state: string}> $rows
     */
    private static function releaseWatches(array $rows): void
    {
        $rows = array_filter($rows, static fn (array $row): bool => str_contains((string) $row['state'], 'watch_id'));
        if ($rows === []) {
            return;
        }
        $triggers = new NpcScriptTriggers(Database::getEntityManager()->getConnection(), GameRpcClient::fromConfig(require __DIR__ . '/../../config/config.inc.php'));
        foreach ($rows as $row) {
            $triggers->releaseWatch((json_decode((string) $row['state'], true) ?: []) + ['playthrough_id' => (string) $row['playthrough_id']]);
        }
    }
}
