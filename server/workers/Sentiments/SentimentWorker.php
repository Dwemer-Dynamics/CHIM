<?php

/**
 * Learns the sentiments of NPCs toward the player in the background (trial, Phase 1).
 *
 * A unit is one NPC with sentiments.enabled that talked with the player (or already has a snapshot)
 * and has events or diary entries after its last snapshot. The unit reads its newest snapshot and the next events
 * and diaries in one short worker-control capture, evaluates them with the decision model outside any
 * transaction (SentimentEngine, at most sentiments.evaluations_per_pass model requests per unit), and
 * appends the new snapshot only while the capture still holds: a save or load meanwhile drops the result, and the
 * next run starts again from the newest surviving snapshot, where the reply cache makes the repeated questions free.
 * An NPC that was never evaluated starts where sentiments.backfill says (its whole history, the last
 * days, or now); a start other than the beginning is stored at once as a snapshot, so it does not move.
 *
 * Recalculations (core_npc_sentiment_recalculation) run first: each pass advances a job's own state the same way
 * and, once it has caught up, replaces the pair's snapshots with it and deletes the job. While a job waits, its
 * NPC is not evaluated the ordinary way. All model requests share sentiments.requests_per_hour
 * (counted in core_llm_request_log); when it is used up the worker stays idle. Without a decision connector the
 * worker stays idle.
 */
declare(strict_types=1);

namespace Chim\Workers\Sentiments;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\LlmRequestLogDAO;
use Chim\Core\DbManager\Dao\NpcSentimentRecalculationDAO;
use Chim\Core\DbManager\Dao\RequestedDiaryDAO;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcSentiment;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\ModelDeferred;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\SentimentManager\SentimentEngine;
use Chim\Managers\SentimentManager\SentimentEvaluator;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Managers\SentimentManager\SentimentParameters;
use Chim\Managers\SentimentManager\SentimentSources;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;
use Throwable;

final class SentimentWorker implements WorkerInterface
{
    public const NAME = 'sentiments';

    // Model requests of one NPC per run when the setting is unreadable; the rest waits for the next run.
    public const MAX_EVALUATIONS = 20;
    // Evaluations of one unit per run even when every answer is cached, so a pass stays short.
    private const MAX_CACHED_EVALUATIONS = 400;
    private const EVENT_BATCH = 300;
    private const DIARY_BATCH = 40;
    // Newest dialogue lines scanned for the NPCs that talked with the player.
    private const CANDIDATE_SCAN = 3000;

    /**
     * Uses the stored decision connector by default; tests pass a driver factory, a configuration and a clock.
     *
     * @param (Closure(int): DecisionModelDriver)|null $driverFor
     * @param (Closure(): int)|null $clock Unix time, for the settle delay of a chain.
     */
    public function __construct(
        private readonly ?Closure $driverFor = null,
        private readonly ?ConfigManager $config = null,
        private readonly ?Closure $clock = null,
        private readonly bool $cache = true,
    ) {
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Learns the sentiments of enabled NPCs toward the player from their dialogue, diaries, thoughts, fights and trades.';
    }

    /**
     * Counts the enabled NPCs with new events or diaries; nothing is claimed and no model is asked.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();

        if ($playthroughId === null) {
            return 0;
        }
        $config = $this->config ?? new ConfigManager();
        $jobs = self::enabledJobs($playthroughId, $config);

        return count($jobs) + count($this->pending($playthroughId, $config, $jobs));
    }

    /**
     * Pending recalculations of NPCs that still have Sentiments on. A job of an NPC switched off waits,
     * spending nothing, and resumes when it is switched on again.
     *
     * @return list<int>
     */
    private static function enabledJobs(string $playthroughId, ConfigManager $config): array
    {
        return array_values(array_filter(
            NpcSentimentRecalculationDAO::pendingTowardPlayer($playthroughId),
            static fn (int $characterId): bool => SentimentManager::enabledFor($config, $characterId)
        ));
    }

    /**
     * Evaluates pending NPCs, one at a time, until none is left or a limit is reached.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no_active_playthrough');
        }
        $config = $this->config ?? new ConfigManager();
        $jobs = self::enabledJobs($playthroughId, $config);
        $pending = $this->pending($playthroughId, $config, $jobs);
        if ($pending === [] && $jobs === []) {
            return (new WorkerReport(self::NAME))->finish(0);
        }
        $budget = self::remainingBudget($config);
        if ($budget === 0) {
            return WorkerReport::idle(self::NAME, 'hourly_request_budget_used');
        }
        $perPass = self::evaluationsPerPass($config);
        $connectorId = self::connectorId($config);
        if ($connectorId === null) {
            return WorkerReport::idle(self::NAME, 'no_decision_connector');
        }
        try {
            $driver = ($this->driverFor ?? static fn (int $id): DecisionModelDriver => LLMWrapper::forDecisionConnectorId($id))($connectorId);
        } catch (DriverConfigurationException) {
            return WorkerReport::failed(self::NAME, 'decision_connector_unusable');
        }
        $evaluator = new SentimentEvaluator($driver, $this->cache);
        $report = new WorkerReport(self::NAME);
        $waiting = array_map('intval', WorkerUnit::findWaitingKeys(self::NAME));
        $attempted = 0;
        $units = [...array_map(static fn (int $id): array => [$id, true], $jobs), ...array_map(static fn (int $id): array => [$id, false], $pending)];
        foreach ($units as [$characterId, $isJob]) {
            if ($limits->reached($attempted) || $limits->stopRequested()) {
                break;
            }
            // Read again for each NPC: the request log counts every process's requests (this run's included) as they
            // start, so a report from the editor or another run spends from the same hourly budget.
            $remaining = $budget === null ? null : self::remainingBudget($config);
            $limit = $remaining === null ? $perPass : min($perPass, $remaining);
            if ($limit <= 0) {
                break;
            }
            if (in_array($characterId, $waiting, true) || !WorkerUnit::tryLock(self::NAME, $characterId)) {
                $report->unitsSkipped++;
                continue;
            }
            try {
                $attempted++;
                $done = $isJob
                    ? $this->runJob($playthroughId, $characterId, $evaluator, $config, $limit)
                    : $this->runUnit($playthroughId, $characterId, $evaluator, $config, $limit);
                if ($done) {
                    $report->unitsDone++;
                } else {
                    $report->unitsSkipped++;
                }
                WorkerUnit::clear(self::NAME, (string) $characterId);
            } catch (ModelDeferred) {
                return $report->deferred();
            } catch (Throwable $exception) {
                // Only the class is kept: a provider or database message could repeat a line.
                WorkerUnit::recordFailure(self::NAME, (string) $characterId, $exception::class);
                $report->addFailure('npc #' . $characterId, $exception::class);
            } finally {
                WorkerUnit::unlock(self::NAME, $characterId);
            }
        }

        $jobs = NpcSentimentRecalculationDAO::pendingTowardPlayer($playthroughId);

        return $report->finish(max(0, count($jobs) + count($this->pending($playthroughId, $config, $jobs)) - count($waiting)));
    }

    /**
     * Returns the model requests still allowed this hour, or null without a limit.
     */
    public static function remainingBudget(ConfigManager $config): ?int
    {
        $perHour = $config->get(ConfigManager::SENTIMENTS_REQUESTS_PER_HOUR);
        if (!is_int($perHour) || $perHour <= 0) {
            return null;
        }

        return max(0, $perHour - LlmRequestLogDAO::countRecent(SentimentEvaluator::LOG_PURPOSE, 3600));
    }

    /**
     * Returns the model requests one NPC may use in one run.
     */
    public static function evaluationsPerPass(ConfigManager $config): int
    {
        $value = $config->get(ConfigManager::SENTIMENTS_EVALUATIONS_PER_PASS);

        return is_int($value) && $value > 0 ? $value : self::MAX_EVALUATIONS;
    }

    /**
     * Applies items to a state until they run out or the unit has used its model requests.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $state
     * @param bool|null $complete Set to whether every item was applied.
     * @return array<string, mixed>
     */
    public static function evaluate(SentimentEngine $engine, SentimentEvaluator $evaluator, array $state, array $items, string $npcName, string $playerName, int $limit, ?bool &$complete = null): array
    {
        $before = $evaluator->requests;
        $complete = true;
        foreach ($items as $item) {
            $costly = in_array($item['kind'], ['chain', 'reflection', 'combat'], true);
            if ($costly && ($evaluator->requests - $before >= $limit || $engine->evaluations >= self::MAX_CACHED_EVALUATIONS)) {
                $complete = false;
                break;
            }
            $state = $engine->apply($state, $item, $npcName, $playerName);
        }

        return $state;
    }

    /**
     * Returns the decision connector of the worker: its own setting, else the Decisions connector; never a chat one.
     */
    public static function connectorId(ConfigManager $config): ?int
    {
        return ConfigManager::usableDecisionConnectorId($config->decisionConnectorId(ConfigManager::SENTIMENTS_CONNECTOR_ID));
    }

    /**
     * Evaluates the next items of one NPC and appends its snapshot; false when nothing could be stored yet.
     */
    private function runUnit(string $playthroughId, int $characterId, SentimentEvaluator $evaluator, ConfigManager $config, int $limit): bool
    {
        $captured = Playthrough::captureWorkerControl(static function (array $control) use ($playthroughId, $characterId, $config): ?array {
            if ($control['playthrough_id'] !== $playthroughId) {
                return null;
            }
            $snapshot = NpcSentiment::latestTowardPlayer($playthroughId, $characterId);
            $fresh = $snapshot === null;
            $state = $snapshot['state'] ?? SentimentEngine::initialState(SentimentManager::backfillStart($config, $playthroughId));

            return ['state' => $state, 'fresh' => $fresh] + self::inputsAfter($playthroughId, $characterId, $state['cursor']);
        });
        $input = $captured['input'] ?? null;
        if (!is_array($input)) {
            return false;
        }
        $parameters = SentimentParameters::forCharacter($config, $characterId);
        $state = $input['state'];
        $items = $this->itemsOf($playthroughId, $characterId, $input, $names);
        // A backfill start is stored even with nothing to read yet, so "from now on" stays where it was set.
        if ($items === [] && !($input['fresh'] && is_array($state['start'] ?? null))) {
            return false;
        }
        $state = self::evaluate(new SentimentEngine($evaluator, $parameters), $evaluator, $state, $items, $names['npc'], $names['player'], $limit);
        $snapshot = self::snapshotOf($playthroughId, $characterId, $state, $parameters);
        $published = Playthrough::withCurrentWorkerCapture($captured, static fn (): int => NpcSentiment::append($snapshot));

        return ($published['outcome'] ?? null) === 'accepted';
    }

    /**
     * Advances the recalculation of one NPC; when it has caught up, replaces the NPC's snapshots and ends the job.
     */
    private function runJob(string $playthroughId, int $characterId, SentimentEvaluator $evaluator, ConfigManager $config, int $limit): bool
    {
        $captured = Playthrough::captureWorkerControl(static function (array $control) use ($playthroughId, $characterId): ?array {
            if ($control['playthrough_id'] !== $playthroughId) {
                return null;
            }
            $job = NpcSentimentRecalculationDAO::find($playthroughId, $characterId);
            if ($job === null) {
                return null;
            }
            $state = $job['state'];
            $cursor = $state['cursor'] ?? null;
            // A load removed the rows the job had read up to: start it over from where its history begins.
            $lost = !is_array($cursor)
                || ((int) ($cursor['event']['id'] ?? 0) > 0 && $job['cursor_event_id'] === null)
                || ((int) ($cursor['diary']['id'] ?? 0) > 0 && $job['cursor_diary_id'] === null);
            if ($lost) {
                $start = is_array($state['start'] ?? null) ? ContextEventDAO::findLatestEventAtOrBefore($playthroughId, (int) $state['start']['gamets']) : null;
                $state = SentimentEngine::initialState($start);
            }

            return ['job' => $job['id'], 'state' => $state] + self::inputsAfter($playthroughId, $characterId, $state['cursor']);
        });
        $input = $captured['input'] ?? null;
        if (!is_array($input)) {
            return false;
        }
        $parameters = SentimentParameters::forCharacter($config, $characterId);
        $state = $input['state'];
        $items = $this->itemsOf($playthroughId, $characterId, $input, $names);
        $requests = $evaluator->requests;
        $engine = new SentimentEngine($evaluator, $parameters);
        $state = self::evaluate($engine, $evaluator, $state, $items, $names['npc'], $names['player'], $limit, $complete);
        // Caught up: nothing was left to read, or every item was applied and neither batch was full.
        $caughtUp = $items === [] || ($complete && count($input['events']) < self::EVENT_BATCH && count($input['diaries']) < self::DIARY_BATCH);
        $jobId = (int) $input['job'];
        $cursor = $state['cursor'];
        $eventId = $cursor['event']['id'] > 0 ? (int) $cursor['event']['id'] : null;
        $diaryId = $cursor['diary']['id'] > 0 ? (int) $cursor['diary']['id'] : null;
        if ($caughtUp) {
            $snapshot = $eventId === null && $diaryId === null ? null : self::snapshotOf($playthroughId, $characterId, $state, $parameters);
            $published = Playthrough::withCurrentWorkerCapture($captured, static fn (): bool => NpcSentimentRecalculationDAO::finish($jobId, $snapshot));
        } else {
            $spent = $evaluator->requests - $requests;
            $published = Playthrough::withCurrentWorkerCapture($captured, static fn (): bool => NpcSentimentRecalculationDAO::advance($jobId, $state, $eventId, $diaryId, $engine->evaluations, $spent));
        }

        return ($published['outcome'] ?? null) === 'accepted';
    }

    /**
     * Turns the captured events and diaries of one NPC into engine items, and returns the names used.
     *
     * @param array<string, mixed> $input
     * @param array{npc: string, player: string}|null $names Set to the NPC's and the player's display names.
     * @return list<array<string, mixed>>
     */
    private function itemsOf(string $playthroughId, int $characterId, array $input, ?array &$names): array
    {
        $npcName = Npc::findByCharacterId($characterId)?->getCanonicalName() ?: "NPC #{$characterId}";
        $player = SentimentManager::playerNamesFor($playthroughId);
        $names = ['npc' => $npcName, 'player' => $player['display']];

        return (new SentimentSources($characterId, $npcName, $player['display'], $player['match']))
            ->items($input['events'], $input['diaries'], ($this->clock ?? time(...))());
    }

    /**
     * Returns the snapshot row of a state toward the player, with the vector and labels at its cursor's time.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function snapshotOf(string $playthroughId, int $characterId, array $state, ?SentimentParameters $parameters = null): array
    {
        $cursor = $state['cursor'];
        $last = [$cursor['event']['gamets'], $cursor['event']['gametm']] >= [$cursor['diary']['gamets'], $cursor['diary']['gametm']]
            ? $cursor['event'] : $cursor['diary'];

        return [
            'playthrough_id' => $playthroughId,
            'source_character_id' => $characterId,
            'target_character_id' => null,
            'cursor_gamets' => (int) $last['gamets'],
            'cursor_gametm' => (int) $last['gametm'],
            'cursor_event_id' => $cursor['event']['id'] > 0 ? (int) $cursor['event']['id'] : null,
            'cursor_diary_id' => $cursor['diary']['id'] > 0 ? (int) $cursor['diary']['id'] : null,
            'state' => $state,
            'vector' => SentimentEngine::vectorAt($state, (int) $last['gamets'], $parameters),
            'labels' => SentimentEngine::labelsAt($state, (int) $last['gamets'], (int) $last['gametm'], $parameters),
            'evaluations' => (int) $state['interactions'],
        ];
    }

    /**
     * Reads the events and diary entries of one NPC in one playthrough after a cursor; a full batch of one kind limits the other to its time,
     * so nothing is evaluated ahead of a row not read yet.
     *
     * @param array<string, array{id: int, gamets: int, gametm: int}> $cursor
     * @return array{events: list<array<string, mixed>>, diaries: list<array<string, mixed>>}
     */
    public static function inputsAfter(string $playthroughId, int $characterId, array $cursor): array
    {
        $event = $cursor['event'];
        $diary = $cursor['diary'];
        $events = ContextEventDAO::findSentimentSources($playthroughId, $characterId, (int) $event['gamets'], (int) $event['gametm'], (int) $event['id'], self::EVENT_BATCH);
        $diaries = RequestedDiaryDAO::findWrittenAfter($playthroughId, $characterId, (int) $diary['gamets'], (int) $diary['gametm'], (int) $diary['id'], self::DIARY_BATCH);
        $until = static fn (array $rows, array $limit): array => array_values(array_filter(
            $rows,
            static fn (array $row): bool => [$row['gamets'], $row['gametm']] <= [$limit['gamets'], $limit['gametm']]
        ));
        if (count($events) === self::EVENT_BATCH) {
            $diaries = $until($diaries, $events[array_key_last($events)]);
        }
        if (count($diaries) === self::DIARY_BATCH) {
            $events = $until($events, $diaries[array_key_last($diaries)]);
        }

        return ['events' => $events, 'diaries' => $diaries];
    }

    /**
     * Returns the enabled NPCs with something new to read, in the active playthrough, least recently advanced first.
     *
     * @return list<int>
     */
    /**
     * @param list<int> $skip NPCs with a pending recalculation.
     */
    private function pending(string $playthroughId, ConfigManager $config, array $skip = []): array
    {
        $candidates = array_values(array_unique([
            ...ContextEventDAO::findPlayerConversationPartners($playthroughId, self::CANDIDATE_SCAN),
            ...NpcSentiment::sourcesTowardPlayer($playthroughId),
        ]));
        $pending = [];
        foreach ($candidates as $characterId) {
            if (in_array($characterId, $skip, true) || !SentimentManager::enabledFor($config, $characterId)) {
                continue;
            }
            $latest = NpcSentiment::latestTowardPlayer($playthroughId, $characterId);
            $state = $latest['state'] ?? SentimentEngine::initialState();
            $event = $state['cursor']['event'];
            $diary = $state['cursor']['diary'];
            if (ContextEventDAO::findSentimentSources($playthroughId, $characterId, (int) $event['gamets'], (int) $event['gametm'], (int) $event['id'], 1) !== []
                || RequestedDiaryDAO::findWrittenAfter($playthroughId, $characterId, (int) $diary['gamets'], (int) $diary['gametm'], (int) $diary['id'], 1) !== []) {
                $pending[$characterId] = (int) ($latest['id'] ?? 0);
            }
        }
        // Least recently advanced first (an NPC without a snapshot before all), so a long backlog of one NPC does not
        // keep the others waiting while the supervisor runs one unit at a time.
        uksort($pending, static fn (int $a, int $b): int => [$pending[$a], $a] <=> [$pending[$b], $b]);

        return array_keys($pending);
    }
}
