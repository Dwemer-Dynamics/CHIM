<?php

/**
 * Keeps NPC data in step with the save the player is playing, on a single timeline.
 *
 * On each save the NPCs' changed states are copied; on a load they are
 * restored to that save, NPCs created later are kept inactive, and dialogue still
 * pending is cancelled, because all of that belongs to a future that no
 * longer happened. Other timelines are left to the future playthrough manager.
 * Plugins hear about both through the save.created and save.loaded
 * events, and about a playthrough seen for the first time through the
 * deferred playthrough.started event.
 *
 * A retry repeats the session_id and game time of the active playthrough's
 * last completed load. The server accepts it without applying it again.
 * Sessionless loads always run in full.
 *
 * Pending dialogue is cancelled inside the load's transaction. Plugins
 * are told after the commit; a crash between the commit and the
 * notification loses that notification.
 *
 * A rollback of at least "timeline.rollback_prompt_days" in-game days is
 * still applied at once, but what it removes is archived as a pending
 * timeline branch; the answer carries it under "rollback" so the player can
 * keep or delete it. Nothing waits for that answer. Loading a save that a
 * kept or unanswered branch holds later puts that branch back first; the
 * answer then names it under "timeline_returned".
 */
declare(strict_types=1);

namespace Chim\Managers\SaveState;

use Chim\Core\DbManager\Dao\CompanionReadingDAO;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\DirectorSceneNote;
use Chim\Core\Entities\System\DirectorScenePlan;
use Chim\Managers\ContextManager\CombatBarkDialogue;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Managers\BookManager\CompanionReading;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughStartedEvent;
use Chim\Managers\PluginManager\Api\Payload\SaveEvent;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginScripts;
use Chim\Managers\MessageHandler\MessageHandler;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class SaveStateManager
{
    public const DEFAULT_KEPT_SAVES = 50;

    // The message scopes of player dialogue: the dialogue endpoint and the user input endpoint.
    private const DIALOGUE_SCOPES = ['player', 'user_input', CompanionReading::QUEUE_SCOPE];
    private const LOG_CLASSIFIER = 'SaveState';
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    /**
     * Uses the given queue, retention and plugin host; tests pass a queue with a fake notifier.
     *
     * @param int $keptSaves How many of the newest save points keep their NPC history.
     * @param PluginHost|null $plugins The host told about saves and loads; null means the shared one.
     * @param int $archiveGap Game time units a rollback must span before its cut is archived as a timeline branch; 0 never archives.
     * @param int $keptBranches How many timeline branches each playthrough keeps.
     * @throws InvalidArgumentException When fewer than one save would be kept.
     */
    public function __construct(
        private readonly MessageHandler $messages,
        private readonly int $keptSaves = self::DEFAULT_KEPT_SAVES,
        private readonly ?PluginHost $plugins = null,
        private readonly int $archiveGap = 0,
        private readonly int $keptBranches = PlaythroughDAO::DEFAULT_KEPT_BRANCHES,
    ) {
        if ($keptSaves < 1) {
            throw new InvalidArgumentException('At least one save point must be kept.');
        }
    }

    /**
     * Creates a manager with the retention setting "npc_history_saves" from config/config.inc.php and the timeline settings.
     *
     * Call it after Database::boot(). Unreadable timeline settings fall back to their defaults.
     */
    public static function createDefault(): self
    {
        $config = require self::CONFIG_FILE;
        [$archiveGap, $keptBranches] = self::timelineSettings();

        return new self(
            MessageHandler::createDefault(),
            (int) ($config['npc_history_saves'] ?? self::DEFAULT_KEPT_SAVES),
            archiveGap: $archiveGap,
            keptBranches: $keptBranches,
        );
    }

    /**
     * Reads the rollback threshold, in game time units, and the kept branch count from the global settings.
     *
     * @return array{0: int, 1: int}
     */
    private static function timelineSettings(): array
    {
        $days = 1.0;
        $kept = PlaythroughDAO::DEFAULT_KEPT_BRANCHES;
        try {
            $values = (new ConfigManager())->getMany(ConfigManager::TIMELINE_ROLLBACK_PROMPT_DAYS, ConfigManager::TIMELINE_KEPT_BRANCHES);
            $days = (float) ($values[ConfigManager::TIMELINE_ROLLBACK_PROMPT_DAYS] ?? $days);
            $kept = (int) ($values[ConfigManager::TIMELINE_KEPT_BRANCHES] ?? $kept);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG_CLASSIFIER, 'Timeline settings unreadable, defaults used: ' . $exception::class);
        }

        return [(int) round(max(0.0, $days) * PlaythroughDAO::GAMETS_PER_DAY), max(1, $kept)];
    }

    /**
     * Copies the NPCs that changed since their last copy, as their state at this save.
     *
     * @return array<string, mixed> The answer for the DLL; "outcome" is always accepted.
     */
    public function recordSave(SaveSignal $signal): array
    {
        $result = Playthrough::recordSave(
            $signal->playthroughId,
            $signal->gamets,
            $this->keptSaves,
            $signal->sessionId,
            $this->archiveGap,
            $this->keptBranches,
            $signal->player,
            $signal->newGame
        );
        $this->logApplied($signal, $result);
        $this->tellPlugins(Hooks::SAVE_CREATED, $signal, $result['switched'], $result['started'], $result['branch']['branch_id'] ?? null);

        return $this->answer(SaveSignal::SAVE_CREATED, $result) + ['outcome' => Playthrough::ACCEPTED];
    }

    /**
     * Restores NPCs to the loaded save, discards what came after it, and cancels pending dialogue.
     *
     * A retry with the same session and game time skips the restore and plugin notifications.
     * Dialogue is cancelled in the same transaction as the restore, so both
     * are committed or neither is.
     *
     * @return array<string, mixed> The answer for the DLL; "outcome" is always accepted.
     */
    public function restoreLoad(SaveSignal $signal): array
    {
        $result = Playthrough::restoreLoad($signal->playthroughId, $signal->gamets, function (): int {
            return $this->cancelPendingDialogue();
        }, $signal->sessionId, $this->archiveGap, $this->keptBranches, $signal->player);
        if (!($result['duplicate'] ?? false)) {
            $this->logApplied($signal, $result);
            $this->tellPlugins(Hooks::SAVE_LOADED, $signal, $result['switched'], $result['started'], $result['branch']['branch_id'] ?? null);
        }

        return $this->answer(SaveSignal::SAVE_LOADED, $result) + ['outcome' => Playthrough::ACCEPTED];
    }

    /**
     * Cancels pending player dialogue and its requests; runs inside the load's transaction.
     *
     * Returns how many queued messages were cancelled.
     */
    private function cancelPendingDialogue(): int
    {
        CompanionReadingDAO::clearForLoad();
        // Director scene notes belong to the load that ends here.
        DirectorSceneNote::clearForLoad();
        DirectorScenePlan::clearForLoad();
        DialogueRequest::pruneRechat();
        $cancelled = 0;
        foreach (self::DIALOGUE_SCOPES as $scope) {
            $cancelled += $this->messages->cancelScope($scope);
        }
        $comments = $this->messages->cancelInScopes(['companion_comment', CombatBarkDialogue::SCOPE]);
        if ($comments !== []) {
            ContextManager::createDefault()->cancelDialogueForMessages($comments, 'load');
            $cancelled += count($comments);
        }
        DialogueRequest::cancelPending(new DateTimeImmutable('now', new DateTimeZone('UTC')));

        return $cancelled;
    }

    /**
     * Turns the result of a save or load into the answer fields the DLL already knows.
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function answer(string $type, array $result): array
    {
        if ($type === SaveSignal::SAVE_LOADED) {
            $answer = [
                'type' => 'save.restored',
                'playthrough_switched' => $result['switched'],
                'npcs_restored' => $result['restored'],
                'npcs_deleted' => $result['deleted'],
                'messages_cancelled' => $result['messages_cancelled'],
                'context_events_discarded' => $result['events_discarded'],
            ];
        } else {
            $answer = ['type' => 'save.recorded', 'playthrough_switched' => $result['switched'], 'npcs_copied' => $result['copied']];
        }
        if (($result['branch'] ?? null) !== null) {
            $answer['rollback'] = self::rollbackField($result['branch']);
        }
        if (($result['returned'] ?? null) !== null) {
            $answer['timeline_returned'] = [
                'branch_id' => $result['returned']['branch_id'],
                'events' => $result['returned']['events'],
                'memories' => $result['returned']['memories'],
            ];
        }

        return $answer;
    }

    /**
     * Describes an archived rollback for the DLL: what to show the player and the branch id to answer with.
     *
     * @param array<string, mixed> $branch
     * @return array<string, mixed>
     */
    private static function rollbackField(array $branch): array
    {
        return [
            'branch_id' => $branch['branch_id'],
            'status' => $branch['status'],
            'from_gamets' => $branch['from_gamets'],
            'to_gamets' => $branch['to_gamets'],
            'days' => $branch['days'],
            'events' => $branch['events'],
            'memories' => $branch['memories'],
            'decision_path' => '/api/v1/save/rollback-decision',
        ];
    }

    /**
     * Logs what an accepted save or load changed.
     *
     * @param array<string, mixed> $result
     */
    private function logApplied(SaveSignal $signal, array $result): void
    {
        if ($result['switched']) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Playthrough %s is now active; the previous playthrough\'s NPC history was kept and this playthrough\'s runtime was applied.',
                $signal->playthroughId
            ));
        }

        if (($result['returned'] ?? null) !== null) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Load at gamets %d of %s returned to timeline branch %s: %d event(s), %d memory(ies), %d row(s) put back.',
                $signal->gamets,
                $signal->playthroughId,
                $result['returned']['branch_id'],
                $result['returned']['events'],
                $result['returned']['memories'],
                $result['returned']['rows']
            ));
        }

        if (($result['branch'] ?? null) !== null) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Rollback of %s from gamets %d to %d (%.2f in-game days) archived as timeline branch %s: %d event(s), %d memory(ies), %d row(s).',
                $signal->playthroughId,
                $result['branch']['to_gamets'],
                $result['branch']['from_gamets'],
                $result['branch']['days'],
                $result['branch']['branch_id'],
                $result['branch']['events'],
                $result['branch']['memories'],
                $result['branch']['rows']
            ));
        }

        if ($signal->type === SaveSignal::SAVE_CREATED) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Save at gamets %d of %s (session %s): %d NPC state(s) copied.',
                $signal->gamets,
                $signal->playthroughId,
                $signal->sessionId ?? 'not sent',
                $result['copied']
            ));

            return;
        }

        if (!$result['switched'] && !$result['known_point']) {
            Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
                'Load at gamets %d of %s is older than every kept save; NPCs keep their oldest available state.',
                $signal->gamets,
                $signal->playthroughId
            ));
        }
        Logger::log(Logger::INFO, self::LOG_CLASSIFIER, sprintf(
            'Load at gamets %d of %s (session %s): %d NPC(s) restored, %d deleted, %d message(s) cancelled, %d context event(s) discarded.',
            $signal->gamets,
            $signal->playthroughId,
            $signal->sessionId ?? 'not sent',
            $result['restored'],
            $result['deleted'],
            $result['messages_cancelled'],
            $result['events_discarded']
        ));
    }

    /**
     * Tells plugins about the save or load, queues playthrough.started for a playthrough seen for the first time, and
     * adds the plugins' NPC script triggers to a loaded playthrough (PluginScripts::sync()).
     */
    private function tellPlugins(string $hook, SaveSignal $signal, bool $switched, bool $started, ?string $branchId = null): void
    {
        $plugins = $this->plugins ?? PluginHost::shared();
        if ($started) {
            $plugins->defer(Hooks::PLAYTHROUGH_STARTED, new PlaythroughStartedEvent($signal->playthroughId, $signal->gamets));
        }
        $plugins->notify($hook, new SaveEvent($signal->playthroughId, $signal->gamets, $switched, $branchId));
        if ($this->plugins === null && ($hook === Hooks::SAVE_LOADED || $switched || $started)) {
            // A load, a new game or another playthrough gets the NPC script triggers enabled plugins ship; tests pass their own host and skip it.
            PluginScripts::sync();
        }
    }
}
