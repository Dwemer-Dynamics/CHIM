<?php

/**
 * core()->quests(): reads the quest objectives the game showed the player and the player's newest journal, and writes
 * authored quests.
 *
 * Authored quests are the ones the Quest Authoring page makes: drafts with revisions, then an active revision NPCs
 * play out. The methods go through the same store with its checks and limits; they belong to the active playthrough
 * and are not removed when the plugin is uninstalled.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\QuestAuthoringDAO;
use Chim\Core\Entities\System\AssistantStore;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\QuestAuthoring;
use Chim\Lib\Logger;
use Chim\Managers\ContextManager\QuestProgressText;
use InvalidArgumentException;
use LogicException;

final class QuestReader
{
    private const MAX_LIMIT = 50;

    /**
     * Keeps the core service whose active playthrough every read uses.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core, private readonly string $pluginId = '')
    {
    }

    /**
     * Returns the newest objective updates, newest first: an objective shown as new, completed or failed.
     *
     * quest is the quest's name; plugin and baseId name the quest record. Updates the game sent without the journal's
     * wording are left out.
     *
     * @return list<array{eventId: int, gamets: int, quest: string, objective: string, state: string, plugin: string, baseId: string}>
     * @throws InvalidArgumentException When $limit is not 1 to 50.
     */
    public function recent(int $limit = 10): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('recent() reads 1 to ' . self::MAX_LIMIT . ' quest updates.');
        }
        $playthrough = $this->core->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $updates = [];
        $events = ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, $limit, ['quest.objective_displayed']);
        foreach ($events as $event) {
            $payload = $event->getPayload();
            $change = QuestProgressText::change($payload);
            if ($change === null) {
                continue;
            }
            $updates[] = [
                'eventId' => (int) $event->getId(),
                'gamets' => $event->getGamets(),
                'quest' => $change['name'],
                'objective' => $change['text'],
                'state' => $change['state'],
                'plugin' => (string) ($payload['plugin'] ?? ''),
                'baseId' => (string) ($payload['baseid'] ?? ''),
            ];
        }

        return $updates;
    }

    /**
     * Returns the player's quest journal as the game last sent it, or null when it sent none.
     *
     * active marks a tracked quest. complete is false when the game had more quests than it sends.
     *
     * @return array{gamets: int, complete: bool, quests: list<array{name: string, objectives: list<string>, active?: bool}>}|null
     */
    public function journal(): ?array
    {
        $playthrough = $this->core->playthrough();
        if ($playthrough === null) {
            return null;
        }
        $event = ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, 1, ['quest.journal'])[0] ?? null;
        $payload = $event?->getPayload();
        if ($event === null || !is_array($payload['quests'] ?? null)) {
            return null;
        }

        return ['gamets' => $event->getGamets(), 'complete' => ($payload['complete'] ?? null) === true, 'quests' => array_values($payload['quests'])];
    }

    /**
     * Returns the authored quest drafts of the active playthrough, with their latest and active revisions.
     *
     * @return list<array<string, mixed>>
     * @throws LogicException When no playthrough is active.
     */
    public function drafts(): array
    {
        return QuestAuthoringDAO::listDrafts($this->core->requirePlaythrough()['id']);
    }

    /**
     * Saves an authored quest draft as a new revision and returns the store's answer.
     *
     * Null $questId creates a quest; otherwise $expectedRevision must be its latest revision. $definition is the quest
     * as the Quest Authoring page saves it. A refusal is {"outcome": "rejected", "reason": ...}, such as
     * invalid_definition, unknown_character or stale_revision. Saving never activates.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     * @throws LogicException When no playthrough is active.
     */
    public function saveDraft(?string $questId, ?int $expectedRevision, array $definition): array
    {
        // A new quest needs a request id, which makes a retried create safe; each call here is its own request.
        $requestId = $questId === null ? AssistantStore::uuid() : null;

        return $this->logged('saved', QuestAuthoringDAO::saveDraft($this->core->requirePlaythrough()['id'], $questId, $expectedRevision, $definition, $requestId));
    }

    /**
     * Activates one revision of an authored quest, which must be its latest, and returns the store's answer.
     *
     * @return array<string, mixed>
     * @throws LogicException When no playthrough is active.
     */
    public function activate(string $questId, int $revision): array
    {
        return $this->logged('activated', QuestAuthoringDAO::activate($this->core->requirePlaythrough()['id'], $questId, $revision));
    }

    /**
     * Stops one active authored quest, or every one when $questId is null, in the current load, and returns the answer.
     *
     * @return array<string, mixed>
     * @throws LogicException When no save is loaded.
     */
    public function stop(?string $questId = null): array
    {
        $session = Playthrough::findActiveSession() ?? throw new LogicException('No save is loaded; load a save first.');

        return $this->logged('stopped', QuestAuthoring::stop($session['playthrough_id'], $session['session_id'], $questId));
    }

    /**
     * Writes an accepted quest change to the plugin's log and returns the store's answer as it is.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function logged(string $what, array $answer): array
    {
        if (($answer['outcome'] ?? null) !== 'rejected') {
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, 'Authored quest ' . ($answer['quest_id'] ?? 'all') . " {$what}.");
        }

        return $answer;
    }
}
