<?php

/** Advances a bounded batch of NPC plans of the active load against one game clock reading. */
declare(strict_types=1);

namespace Chim\Workers\NpcPlan;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\NpcPlanManager\NpcPlanRunner;
use Chim\Managers\NpcPlanManager\NpcPlanStore;
use Chim\Managers\NpcPlanManager\NpcScriptTriggers;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\PluginManager\HostGameService;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;

final class NpcPlanWorker implements WorkerInterface
{
    public const NAME = 'npc-plan';
    // Plans looked at per run, and the wall time one run may spend on them.
    private const BATCH = 10;
    private const RUN_MILLISECONDS = 4000;
    // Of a run, how long the trigger pass may take; the plans get the rest.
    private const TRIGGER_MILLISECONDS = 2000;

    /** The supervisor uses the same name for wakeups and command-line runs. */
    public function name(): string
    {
        return self::NAME;
    }

    /** Explains what one run does in the worker list. */
    public function description(): string
    {
        return 'Advance NPC plans (multi-step errands) and scripts, and watch script triggers, for the active Skyrim load.';
    }

    /** Counts the active plans of the current load, finished ones still holding a game task, and active script triggers. */
    public function pendingUnits(): int
    {
        $session = Playthrough::findActiveSession();
        if ($session === null) {
            return 0;
        }
        $connection = Database::getEntityManager()->getConnection();

        return (new NpcPlanStore($connection))->countPending($session['playthrough_id'])
            + (new NpcScriptTriggers($connection))->countActive($session['playthrough_id']);
    }

    /**
     * Reads the game clock once (a closed game or the main menu does not answer, so nothing below runs then), ends the
     * runs the game closed on, lets the script triggers look for their events, then advances each pending plan.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $session = Playthrough::findActiveSession();
        if ($session === null || $limits->reached(0)) {
            return WorkerReport::idle(self::NAME, 'no_active_load');
        }
        $connection = Database::getEntityManager()->getConnection();
        $store = new NpcPlanStore($connection);
        $plans = $store->pending($session['playthrough_id'], self::BATCH);
        $triggers = (new NpcScriptTriggers($connection))->countActive($session['playthrough_id']);
        if ($plans === [] && $triggers === 0) {
            return WorkerReport::idle(self::NAME, 'no_plans');
        }
        $config = require __DIR__ . '/../../config/config.inc.php';
        $broker = ScheduleBroker::fromConfig($config);
        try {
            $scope = $broker->clock($session['playthrough_id'], $session['session_id'], 2000);
        } catch (GameRpcException) {
            return WorkerReport::idle(self::NAME, 'game_unavailable');
        }
        // Runs left active when the game closed end before the triggers look, so their caps are free again.
        foreach ($store->endStale($session['playthrough_id'], $session['session_id']) as $ended) {
            Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_ended plan={$ended['plan_id']} status=cancelled reason=" . NpcPlanStore::GAME_CLOSED);
            CoreEvents::planFinished($ended);
        }
        $game = GameRpcClient::fromConfig($config);
        if ($triggers > 0 && (new NpcScriptTriggers($connection, $game))->check($scope,
            static fn (): bool => $limits->elapsedMilliseconds() >= self::TRIGGER_MILLISECONDS) > 0) {
            // A trigger started a script: it runs in this pass.
            $plans = $store->pending($session['playthrough_id'], self::BATCH);
        }
        $runner = new NpcPlanRunner($connection, $broker, $game, $store, new HostGameService(NpcPlanRunner::PLUGIN_ID));
        $done = 0;
        foreach ($plans as $plan) {
            if ($limits->reached($done) || $limits->elapsedMilliseconds() >= self::RUN_MILLISECONDS) {
                break;
            }
            $result = $runner->advance($plan['plan_id'], $scope);
            Logger::log(Logger::DEBUG, 'NpcPlan', "npc_plan_tick plan={$plan['plan_id']} result={$result}");
            $done++;
            if ($result === 'game_unconfirmed') {
                break;
            }
        }

        // Plans wait on the game and triggers watch it, so keep polling while any is pending; they make no work for other workers.
        return WorkerReport::waiting(self::NAME, 0, $store->countPending($session['playthrough_id']) + $triggers);
    }
}
