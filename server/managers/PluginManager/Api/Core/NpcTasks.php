<?php

/**
 * core()->tasks(): assigns, edits, cancels and completes NPC tasks in the active playthrough.
 *
 * Every call goes through the same task store as the NPC editor's Tasks tab, with its checks and limits. A task is
 * playthrough data: an assignment or cancellation stays across loads, while a completion is save state and loading an
 * older save removes it. Tasks are not removed when the plugin is uninstalled.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\Entities\System\AssistantStore;
use Chim\Lib\Logger;
use InvalidArgumentException;
use LogicException;

final class NpcTasks
{
    /**
     * Keeps the core service whose active playthrough every call uses, and the plugin the changes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core, private readonly string $pluginId)
    {
    }

    /**
     * Returns the assigned tasks of the active playthrough, of one NPC when given, with the witness complete() needs.
     *
     * @return array<string, mixed>|null Null when the playthrough is not known.
     * @throws LogicException When no playthrough is active.
     */
    public function list(?int $characterId = null): ?array
    {
        return NpcTaskDAO::listFor($this->core->requirePlaythrough()['id'], $characterId);
    }

    /**
     * Assigns a new task to an NPC and returns the store's answer, with the new task under "task".
     *
     * $definition is {"format_version": 1, "kind": "reminder", "text": "..."} or
     * {"format_version": 1, "kind": "destination", "destination": {"location_id": "<decimal id>"}}.
     * A refusal is {"outcome": "rejected", "reason": ...}, such as unknown_character or a limit.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the definition is invalid.
     * @throws LogicException When no playthrough is active.
     */
    public function assign(int $characterId, array $definition): array
    {
        $taskId = AssistantStore::uuid();

        return $this->logged('assigned', $taskId, NpcTaskDAO::assign($this->core->requirePlaythrough()['id'], $taskId, $characterId, $definition));
    }

    /**
     * Replaces a task's definition at the revision list() showed.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    public function edit(string $taskId, int $characterId, array $definition, int $expectedRevision): array
    {
        return $this->logged('edited', $taskId,
            NpcTaskDAO::edit($this->core->requirePlaythrough()['id'], $taskId, $characterId, $definition, $expectedRevision));
    }

    /**
     * Cancels a task at the revision list() showed; a cancellation stays across loads.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $taskId, int $characterId, int $expectedRevision): array
    {
        return $this->logged('cancelled', $taskId,
            NpcTaskDAO::cancel($this->core->requirePlaythrough()['id'], $taskId, $characterId, $expectedRevision));
    }

    /**
     * Marks a task complete at the revision and with the witness list() returned; loading an older save removes it.
     *
     * @param array{control_revision: int, playthrough_id: string} $witness
     * @return array<string, mixed>
     */
    public function complete(string $taskId, int $characterId, int $expectedRevision, array $witness): array
    {
        return $this->logged('completed', $taskId,
            NpcTaskDAO::complete($this->core->requirePlaythrough()['id'], $taskId, $characterId, $expectedRevision, $witness));
    }

    /**
     * Writes an accepted change to the plugin's log and returns the store's answer as it is.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function logged(string $what, string $taskId, array $answer): array
    {
        if (($answer['changed'] ?? false) === true) {
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Task {$taskId} {$what}.");
        }

        return $answer;
    }
}
