<?php

/**
 * core()->automations(): a plugin's own NPC scripts and triggers, made, run and stopped from PHP at run time.
 *
 * The same automations the Automations page and the assistant use (script-help.md has the script language, the
 * trigger events and the limits). Everything is owned by the plugin: scripts are saved as "<plugin id>.<name>" and
 * named here by their own name, triggers run only the plugin's scripts, and only its own runs can be stopped. They
 * are hidden while the plugin is disabled and deleted with its data on uninstall. A plugin may have any number of
 * scripts and triggers. A run started here has origin "plugin:<id>"; one a
 * trigger started has "trigger:<first 8 of its id>". Hear how runs end with the npc.plan.finished hook (kind script).
 *
 * Every refusal is an InvalidArgumentException with a plain message. Triggers and runs need a loaded playthrough.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\NpcPlanManager\NpcPlanStore;
use Chim\Managers\NpcPlanManager\NpcScriptLibrary;
use Chim\Managers\NpcPlanManager\NpcScripts;
use Chim\Managers\NpcPlanManager\NpcScriptTriggers;
use Chim\Managers\PluginManager\PluginScripts;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class Automations
{
    /**
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Saves one of this plugin's scripts, or replaces the one it saved before under that name.
     *
     * $name has no dot; $params and $program are those of npc_script save. A script the plugin ships in
     * "content.scripts" cannot be replaced.
     *
     * @param list<array<string, mixed>> $params
     * @param list<mixed> $program
     * @return string The script's library name, "<plugin id>.<name>".
     */
    public function saveScript(string $name, string $description, array $params, array $program): string
    {
        $db = $this->connection();
        if (str_contains($name, '.')) {
            throw new InvalidArgumentException('A script name has no dot; chim puts the plugin id in front of it.');
        }
        $checked = NpcScriptLibrary::check($name, $description, $params, $program, $db, Playthrough::findActiveId() ?? '');
        $full = PluginScripts::scriptName($this->pluginId, $checked['name']);
        $existing = $db->fetchAssociative('SELECT def_id, plugin_id, plugin_runtime FROM core_npc_script_def WHERE lower(name) = lower(?)', [$full]);
        if ($existing !== false && ($existing['plugin_id'] !== $this->pluginId || !$existing['plugin_runtime'])) {
            throw new InvalidArgumentException("The script {$checked['name']} comes with the plugin's content.scripts; save under another name.");
        }
        $json = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($existing !== false) {
            $db->executeStatement('UPDATE core_npc_script_def SET description = ?, params = ?, program = ?, updated_at = now() WHERE def_id = ?',
                [$checked['description'], $json($checked['params']), $json($checked['program']), $existing['def_id']]);
        } else {
            $db->executeStatement('INSERT INTO core_npc_script_def (def_id, name, description, params, program, plugin_id, plugin_runtime) '
                . 'VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, true)', [$full, $checked['description'], $json($checked['params']), $json($checked['program']), $this->pluginId]);
        }
        Logger::log(Logger::INFO, 'PluginScripts', "plugin_script_saved plugin={$this->pluginId} name={$full}");

        return $full;
    }

    /**
     * Deletes a script this plugin saved with saveScript() and, in every playthrough, the triggers that run it.
     * Returns false when it saved none of that name.
     */
    public function deleteScript(string $name): bool
    {
        $db = $this->connection();
        $released = $db->transactional(function () use ($db, $name): ?array {
            $defId = $db->fetchOne('SELECT def_id FROM core_npc_script_def WHERE lower(name) = lower(?) AND plugin_id = ? AND plugin_runtime',
                [PluginScripts::scriptName($this->pluginId, $name), $this->pluginId]);
            if ($defId === false) {
                return null;
            }
            $released = $db->fetchAllAssociative('DELETE FROM core_npc_script_trigger WHERE def_id = ? RETURNING playthrough_id, state', [$defId]);
            $db->executeStatement('DELETE FROM core_npc_script_def WHERE def_id = ?', [$defId]);

            return $released;
        });
        if ($released === null) {
            return false;
        }
        $triggers = $this->triggerService();
        foreach ($released as $row) {
            $triggers->releaseWatch((json_decode((string) $row['state'], true) ?: []) + ['playthrough_id' => (string) $row['playthrough_id']]);
        }

        return true;
    }

    /**
     * Adds a trigger to the active playthrough that runs one of this plugin's scripts, by its own name, with npc_trigger
     * add's checks. A script_finished filter names this plugin's scripts by their own name too.
     *
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $args
     * @return array{trigger_id: string, event: string, when: string, script: string, once: bool, cooldown_minutes: int}
     */
    public function addTrigger(string $event, array $filter, string $script, array $args = [], bool $once = false, int $cooldownMinutes = 0): array
    {
        $playthrough = $this->playthrough();
        if ($event === 'script_finished' && is_string($filter['script'] ?? null)) {
            $filter['script'] = PluginScripts::scriptName($this->pluginId, $filter['script']);
        }
        $full = $this->ownScript($script);

        return $this->triggerService()->addTo($playthrough, $event, $filter, $full, $args, $once, $cooldownMinutes,
            ['id' => $this->pluginId, 'key' => PluginScripts::RUNTIME_KEY . bin2hex(random_bytes(8))]);
    }

    /**
     * Changes a trigger this plugin added with addTrigger(); what is left null stays.
     *
     * @param array<string, mixed>|null $args
     * @param array<string, mixed>|null $filter
     * @return array{trigger_id: string, args: array<string, mixed>, once: bool, cooldown_minutes: int, when?: string}
     */
    public function editTrigger(string $triggerId, ?array $args = null, ?bool $once = null, ?int $cooldownMinutes = null, ?array $filter = null): array
    {
        $this->playthrough();

        return $this->triggerService()->edit($triggerId, $args, $once, $cooldownMinutes, $filter, $this->pluginId);
    }

    /**
     * Removes a trigger this plugin added with addTrigger(), or switches off one it ships. False when the active
     * playthrough has no trigger of this plugin with that id.
     */
    public function removeTrigger(string $triggerId): bool
    {
        $playthrough = $this->playthrough();
        $id = strtolower(trim($triggerId));
        $db = $this->connection();
        $row = $db->fetchAssociative('SELECT plugin_key FROM core_npc_script_trigger WHERE trigger_id::text = ? AND playthrough_id = ? AND plugin_id = ? AND NOT plugin_hidden',
            [$id, $playthrough, $this->pluginId]);
        if ($row === false) {
            return false;
        }
        if (!str_starts_with((string) $row['plugin_key'], PluginScripts::RUNTIME_KEY)) {
            $this->triggerService()->remove($id);

            return true;
        }
        $state = $db->fetchOne('DELETE FROM core_npc_script_trigger WHERE trigger_id::text = ? RETURNING state', [$id]);
        if ($state !== false) {
            $this->triggerService()->releaseWatch((json_decode((string) $state, true) ?: []) + ['playthrough_id' => $playthrough]);
        }

        return true;
    }

    /**
     * Every one of this plugin's triggers in the active playthrough, shipped and added here, as npc_trigger list shows
     * them (no page limit); runtime is true for one added here.
     *
     * @return list<array<string, mixed>>
     */
    public function triggers(): array
    {
        if (Playthrough::findActiveId() === null) {
            return [];
        }
        $runtime = $this->connection()->fetchFirstColumn('SELECT trigger_id::text FROM core_npc_script_trigger WHERE plugin_id = ? AND plugin_key LIKE ?',
            [$this->pluginId, PluginScripts::RUNTIME_KEY . '%']);

        return array_values(array_map(
            static fn (array $trigger): array => $trigger + ['runtime' => in_array($trigger['trigger_id'], $runtime, true)],
            $this->triggerService()->list(0, $this->pluginId, null)['triggers']
        ));
    }

    /**
     * Runs one of this plugin's scripts now, by its own name, with $args for its parameters, as npc_script run with use.
     *
     * @param array<string, mixed> $args
     * @return array{script_id: string, name: ?string, nodes: int, npcs: list<string>}
     */
    public function run(string $script, array $args = []): array
    {
        $this->playthrough();
        $bound = (new NpcScriptLibrary($this->connection()))->program($this->ownScript($script), $args);

        return (new NpcScripts($this->connection()))->run($bound['program'], null, $bound['name'], false, false, "plugin:{$this->pluginId}");
    }

    /**
     * Stops a run this plugin started with run(). False when it is not one of its runs or has already ended.
     */
    public function stop(string $scriptId): bool
    {
        $run = (new NpcPlanStore($this->connection()))->find(strtolower(trim($scriptId)));
        if ($run === null || $run['origin'] !== "plugin:{$this->pluginId}" || $run['status'] !== 'active') {
            return false;
        }
        try {
            (new NpcScripts($this->connection()))->cancel($run['plan_id'], null);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * The newest runs this plugin started with run() in the active playthrough, active ones first: script_id, name,
     * status (active, completed, failed, cancelled or rewound) and reason.
     *
     * @return list<array{script_id: string, name: ?string, status: string, reason: ?string}>
     */
    public function runs(int $limit = 10): array
    {
        $playthrough = Playthrough::findActiveId();
        if ($playthrough === null || $limit < 1 || $limit > 50) {
            return [];
        }
        $runs = array_filter((new NpcPlanStore($this->connection()))->scripts($playthrough, 50), fn (array $run): bool => $run['origin'] === "plugin:{$this->pluginId}");

        return array_slice(array_values(array_map(static fn (array $run): array => [
            'script_id' => (string) $run['plan_id'], 'name' => $run['name'], 'status' => (string) $run['status'], 'reason' => $run['reason'],
        ], $runs)), 0, $limit);
    }

    // The library name of one of this plugin's visible scripts, shipped or saved here; refuses any other.
    private function ownScript(string $name): string
    {
        $script = (new NpcScriptLibrary($this->connection()))->show(PluginScripts::scriptName($this->pluginId, $name));
        if ($script['plugin'] !== $this->pluginId) {
            throw new InvalidArgumentException("{$name} is not a script of this plugin.");
        }

        return $script['name'];
    }

    // The active playthrough's id; triggers and runs belong to a loaded game.
    private function playthrough(): string
    {
        Database::boot();

        return Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active; load a save first.');
    }

    private function connection(): Connection
    {
        Database::boot();

        return Database::getEntityManager()->getConnection();
    }

    // The trigger service; without a config (tests) a condition watch is not let go in the game.
    private function triggerService(): NpcScriptTriggers
    {
        $config = __DIR__ . '/../../../../config/config.inc.php';

        return new NpcScriptTriggers($this->connection(), is_file($config) ? GameRpcClient::fromConfig(require $config) : null);
    }
}
