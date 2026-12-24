<?php

/**
 * Creates, reports and cancels NPC plans for the assistant tools (npc_plan create, npc_plan status, npc_plan cancel).
 *
 * A plan runs in the active load only, for an NPC with exactly one placed actor. A player follower is refused by the
 * game at the plan's first moving step (player_teammate), which ends the plan: the server has no reliable list of
 * followers, since the party it knows is only the one the last game event saw near the player.
 * Creating or cancelling wakes the npc-plan worker, which does the game work. Every refusal is an
 * InvalidArgumentException written for the assistant to read and act on.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\PluginManager\Api\Core\CoreService;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\PluginManager\HostGameService;
use Chim\Workers\NpcPlan\NpcPlanWorker;
use Chim\Workers\Supervisor\WorkerWake;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class NpcPlans
{
    private NpcPlanStore $store;

    /** Uses the application connection. */
    public function __construct(private readonly Connection $connection)
    {
        $this->store = new NpcPlanStore($connection);
    }

    /** Builds the plans service on the application database. */
    public static function create(): self
    {
        Database::boot();

        return new self(Database::getEntityManager()->getConnection());
    }

    /**
     * Stores a new plan for the named NPC and wakes the worker. Returns the plan id, the NPC and one line per step.
     *
     * @return array{plan_id: string, npc: string, steps: list<string>, replaced: ?string}
     */
    public function start(mixed $npc, mixed $steps, bool $replace, string $origin): array
    {
        $session = Playthrough::findActiveSession() ?? throw new InvalidArgumentException('No game load is active. A plan runs only while the player is in a loaded game.');
        [$characterId, $name] = self::npc($npc);
        $core = new CoreService(NpcPlanRunner::PLUGIN_ID);
        $actors = (int) $this->connection->fetchOne(
            "SELECT count(*) FROM core_npc_actor WHERE character_id = ? AND plugin <> '' AND refid ~ '^00[0-9A-Fa-f]{6}$'", [$characterId]
        );
        if ($actors !== 1) {
            throw new InvalidArgumentException("{$name} is not one placed NPC of the game (spawned or duplicated NPCs cannot run plans).");
        }
        $normalized = (new NpcPlanValidator($this->connection))->normalize($steps, $session['playthrough_id']);
        $replaced = null;
        $planId = $this->store->create($session['playthrough_id'], $characterId, $normalized, (int) ($core->playthrough()['gamets'] ?? 0),
            $origin, $replace, $replaced);
        if ($replaced !== null) {
            // The replaced plan lets its game task go before the new plan's first step can take the NPC.
            $this->releaseNow($replaced['plan_id'], $session);
            CoreEvents::planFinished(['playthrough_id' => $session['playthrough_id'], 'plan_id' => $replaced['plan_id'], 'character_id' => $characterId,
                'status' => 'cancelled', 'reason' => 'replaced', 'origin' => $replaced['origin']]);
        }
        (new WorkerWake())->signal(NpcPlanWorker::NAME);
        Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_created plan={$planId} character={$characterId} steps=" . count($normalized) . " origin={$origin}");

        return ['plan_id' => $planId, 'npc' => $name, 'steps' => NpcPlanValidator::describe($normalized), 'replaced' => $replaced['plan_id'] ?? null];
    }

    /**
     * Reports one plan, by id or as the NPC's newest plan in the active playthrough.
     *
     * @return array<string, mixed>
     */
    public function report(mixed $planId, mixed $npc): array
    {
        $plan = $this->find($planId, $npc);
        $summaries = NpcPlanValidator::describe($plan['steps']);
        $steps = [];
        foreach ($plan['steps'] as $index => $step) {
            $steps[] = ['step' => $index + 1, 'does' => $summaries[$index], 'state' => $step['state'], 'attempt' => $step['attempt']]
                + ($step['reason'] === null ? [] : ['reason' => $step['reason']]);
        }

        return [
            'plan_id' => $plan['plan_id'],
            'npc' => Npc::findByCharacterId($plan['character_id'])?->getCanonicalName() ?? (string) $plan['character_id'],
            'status' => $plan['status'],
            'current_step' => $plan['status'] === NpcPlanStore::ACTIVE ? $plan['cursor'] + 1 : null,
            'reason' => $plan['reason'],
            'steps' => $steps,
        ];
    }

    /**
     * Cancels an active plan and lets its current game task go now when the game answers; the worker does it otherwise.
     *
     * @return array{plan_id: string, released: bool}
     */
    public function cancel(mixed $planId, mixed $npc): array
    {
        $plan = $this->find($planId, $npc);
        if (!$this->store->finish($plan['plan_id'], 'cancelled', 'cancelled')) {
            throw new InvalidArgumentException("That plan is already {$plan['status']}.");
        }
        $session = Playthrough::findActiveSession();
        $released = $session !== null && $session['playthrough_id'] === $plan['playthrough_id'] && $this->releaseNow($plan['plan_id'], $session);
        (new WorkerWake())->signal(NpcPlanWorker::NAME);
        Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_cancelled plan={$plan['plan_id']} released=" . ($released ? 'yes' : 'no'));
        CoreEvents::planFinished(['status' => 'cancelled', 'reason' => 'cancelled'] + $plan);

        return ['plan_id' => $plan['plan_id'], 'released' => $released];
    }

    /**
     * Lets an ended plan's held game task go now when the game answers. Otherwise the worker does it on its next run.
     *
     * @param array{playthrough_id: string, session_id: string} $session
     */
    private function releaseNow(string $planId, array $session): bool
    {
        $config = require __DIR__ . '/../../config/config.inc.php';
        $broker = ScheduleBroker::fromConfig($config);
        try {
            $scope = $broker->clock($session['playthrough_id'], $session['session_id'], 2000);
            $runner = new NpcPlanRunner($this->connection, $broker, GameRpcClient::fromConfig($config), $this->store,
                new HostGameService(NpcPlanRunner::PLUGIN_ID));

            return $runner->releaseNow($planId, $scope);
        } catch (GameRpcException) {
            return false;
        }
    }

    /**
     * Finds a plan by id, or the newest plan of the named NPC in the active playthrough.
     *
     * @return array<string, mixed>
     */
    private function find(mixed $planId, mixed $npc): array
    {
        if (is_string($planId) && $planId !== '') {
            $plan = $this->store->find(strtolower(trim($planId))) ?? throw new InvalidArgumentException('No plan has that plan_id.');
            if (($plan['kind'] ?? 'plan') === NpcPlanStore::SCRIPT) {
                throw new InvalidArgumentException('That id is an NPC script; use npc_script status or npc_script cancel.');
            }

            return $plan;
        }
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active.');
        [$characterId, $name] = self::npc($npc);

        return $this->store->findLatest($playthrough, $characterId) ?? throw new InvalidArgumentException("{$name} has no plan in this playthrough.");
    }

    /**
     * Resolves an NPC by character id or name: an exact name first, else the one name that contains the text.
     *
     * @return array{0: int, 1: string}
     */
    public static function npc(mixed $npc): array
    {
        if (is_int($npc) || (is_string($npc) && ctype_digit($npc))) {
            $found = Npc::findByCharacterId((int) $npc);
            if ($found !== null) {
                return [(int) $found->getCharacterId(), $found->getCanonicalName()];
            }
        }
        if (!is_string($npc) || trim($npc) === '') {
            throw new InvalidArgumentException('npc must name an NPC (or give its character id).');
        }
        $matches = Npc::findByName($npc);
        if (count($matches) !== 1) {
            $names = array_slice(array_map(static fn (Npc $match): string => $match->getCanonicalName() . ' (' . $match->getCharacterId() . ')', $matches), 0, 8);
            throw new InvalidArgumentException($matches === [] ? "No NPC CHIM knows is called \"{$npc}\"."
                : 'Several NPCs match: ' . implode(', ', $names) . '. Name one exactly or give its character id.');
        }

        return [(int) $matches[0]->getCharacterId(), $matches[0]->getCanonicalName()];
    }
}
