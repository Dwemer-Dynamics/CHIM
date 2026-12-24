<?php

/**
 * Writes a first biography for NPCs that have none, once they have spoken enough lines in the active playthrough.
 *
 * It is the automatic trigger of the guarded "Generate biography" action
 * (BiographyGenerator), not a second generator: every check of that action
 * still applies (a model from
 * biography.generation.connector_id, else llm.background.large_connector_id,
 * else llm.character_connector_id,
 * profile lock, actor link, no biography text, no matching template), the
 * same per-NPC lock keeps a manual click and this worker from paying twice,
 * and the conditional write never replaces authored text. It runs only while
 * biography.autofill.enabled is on for ordinary actors. Explicit object creation requests run without a line threshold.
 *
 * An NPC is due when, in the active playthrough, it was the speaker of at
 * least biography.autofill.min_lines spoken (or game-authored) dialogue and
 * menu_dialogue lines; the segments of one reply are one line. Nothing is
 * kept but the biography itself: once it is written the NPC is no longer
 * blank, so it is never due again. Locking the profile keeps an NPC out.
 * NPCs waiting to retry after a failure and NPCs a template matches are left
 * out before the batch is cut to its size, so they never hide later ones.
 *
 * The run captures the timeline control once and then reads one batch of
 * candidates with their counts. The model is asked with no transaction open,
 * and each biography is written only while the capture still holds, so a
 * save or load since the batch was read drops the answer and stops the run.
 */
declare(strict_types=1);

namespace Chim\Workers\BiographyAutofill;

use Chim\Core\Entities\System\NpcBiographyGeneration;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Lib\Logger;
use Chim\Managers\CharacterManager\BiographyGenerationRefused;
use Chim\Managers\CharacterManager\BiographyGenerator;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Workers\TextCompletion;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;
use Throwable;

final class BiographyAutofillWorker implements WorkerInterface
{
    public const NAME = 'biography-autofill';

    // NPCs read per run; the rest wait for the next run.
    private const MAX_CANDIDATES = 50;
    // The lines that count: what the NPC said to someone, not barks it shouted.
    private const LINE_TYPES = [ContextEventType::Dialogue->value, ContextEventType::MenuDialogue->value];

    /**
     * Uses the given completion, or else biography.generation.connector_id, else the large background model, else llm.character_connector_id.
     */
    public function __construct(
        private readonly ConfigManager $config = new ConfigManager(),
        private readonly ?TextCompletion $completion = null
    ) {
    }

    /**
     * Returns the worker's command-line name.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Describes the worker for "bin/worker.php list".
     */
    public function description(): string
    {
        return 'Writes a first biography for blank, unlocked NPCs that spoke enough lines in the playthrough (LLM); authored text is never replaced.';
    }

    /**
     * Counts the NPCs due now, without calling an LLM or writing anything.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();

        return $playthroughId === null || $this->idleReason() !== null ? 0 : count($this->candidates($playthroughId));
    }

    /**
     * Writes the biography of due NPCs, lowest ID first, until none is left or a limit is reached.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no active playthrough');
        }
        $idle = $this->idleReason();
        if ($idle !== null) {
            return WorkerReport::idle(self::NAME, $idle);
        }

        // One capture and one count per run: the batch is read after the capture, so a publication accepted under it
        // proves no save or load committed since, and its counts are of the current timeline.
        $capture = Playthrough::captureWorkerControl();
        if ($capture['playthrough_id'] !== $playthroughId) {
            return WorkerReport::idle(self::NAME, 'the active playthrough changed');
        }
        $candidates = $this->candidates($playthroughId);
        $generator = new BiographyGenerator($this->config, $this->completion);
        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        $left = count($candidates);
        foreach ($candidates as $candidate) {
            if ($limits->reached($attempted)) {
                break;
            }
            $left--;
            $characterId = $candidate['character_id'];
            $unitKey = "npc:{$characterId}";
            if (!WorkerUnit::tryLock(self::NAME, $characterId)) {
                $report->unitsSkipped++;
                continue;
            }
            $attempted++;
            $stale = false;
            try {
                $generator->generate($characterId, self::publisher($capture, $unitKey, $stale));
                $report->unitsDone++;
                Logger::log(Logger::INFO, 'BiographyAutofillWorker', "{$candidate['name']} ({$unitKey}) got a first biography after {$candidate['lines']} lines.");
            } catch (BiographyGenerationRefused $refusal) {
                // Not a failure: the NPC no longer qualifies, another request is writing it, or a save or load made the answer stale.
                $report->unitsSkipped++;
                if (in_array($refusal->reason, [BiographyGenerationRefused::HAS_BIOGRAPHY, BiographyGenerationRefused::TEMPLATE_AVAILABLE], true)) {
                    Playthrough::withCurrentWorkerCapture($capture, static fn () => NpcBiographyGeneration::retireObject($characterId));
                }
                if ($refusal->reason === BiographyGenerationRefused::CHANGED_MEANWHILE && $stale) {
                    break;
                }
            } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
                return $report->deferred();
            } catch (Throwable $exception) {
                $recorded = Playthrough::withCurrentWorkerCapture(
                    $capture,
                    static fn () => WorkerUnit::recordFailure(self::NAME, $unitKey, $exception->getMessage())
                );
                $report->addFailure($unitKey, $exception->getMessage());
                Logger::log(Logger::ERROR, 'BiographyAutofillWorker', "{$candidate['name']} ({$unitKey}) failed: {$exception->getMessage()}");
                if ($recorded['outcome'] !== Playthrough::ACCEPTED) {
                    break;
                }
            } finally {
                WorkerUnit::unlock(self::NAME, $characterId);
            }
        }

        // Counted again only after a change, so a run reads the playthrough at most twice.
        return $report->finish($report->unitsDone > 0 || $report->unitsFailed > 0 ? count($this->candidates($playthroughId)) : $left);
    }

    /**
     * Returns why the worker cannot do anything now, or null when it can.
     */
    private function idleReason(): ?string
    {
        // The generator's own choice: its connector, else the large background model, else Characters & World.
        if ($this->completion === null
            && ConfigManager::resolveTaskConnector(
                ConfigManager::BIOGRAPHY_GENERATION_CONNECTOR_ID,
                ConfigManager::LLM_BACKGROUND_LARGE,
                [ConfigManager::LLM_CHARACTER]
            )['connector_id'] === null) {
            return 'neither biography.generation.connector_id, llm.background.large_connector_id nor llm.character_connector_id is set';
        }

        return null;
    }

    /**
     * Returns the due NPCs that may get a biography and are not waiting to retry after a failure.
     *
     * Locked, written, actorless and template-matched NPCs, which the action
     * refuses, and NPCs waiting to retry are left out before the batch size
     * applies, so they never keep the worker busy or hide a later NPC.
     *
     * @return list<array{character_id: int, name: string, lines: int}>
     */
    private function candidates(string $playthroughId): array
    {
        $waiting = [];
        foreach (WorkerUnit::findWaitingKeys(self::NAME) as $key) {
            if (preg_match('/^npc:([0-9]{1,10})$/', (string) $key, $match) === 1) {
                $waiting[] = (int) $match[1];
            }
        }

        // Explicitly created objects do not depend on ambient actor autofill or a first spoken line.
        $objects = NpcBiographyGeneration::pendingObjects($waiting, self::MAX_CANDIDATES);
        if (count($objects) >= self::MAX_CANDIDATES || $this->config->get(ConfigManager::BIOGRAPHY_AUTOFILL_ENABLED) !== true) {
            return $objects;
        }
        return array_merge($objects, NpcBiographyGeneration::findAutofillCandidates(
            $playthroughId,
            self::LINE_TYPES,
            (int) $this->config->get(ConfigManager::BIOGRAPHY_AUTOFILL_MIN_LINES),
            self::MAX_CANDIDATES - count($objects),
            $waiting
        ));
    }

    /**
     * Returns the publication BiographyGenerator runs: the write, and clearing the unit's retry state, only while the capture holds.
     *
     * @param array<string, mixed> $capture
     * @return Closure(Closure(): bool): bool
     */
    private static function publisher(array $capture, string $unitKey, bool &$stale): Closure
    {
        return static function (Closure $write) use ($capture, $unitKey, &$stale): bool {
            $published = Playthrough::withCurrentWorkerCapture($capture, static function () use ($write, $unitKey): bool {
                if (!$write()) {
                    return false;
                }
                WorkerUnit::clear(self::NAME, $unitKey);

                return true;
            });
            $stale = $published['outcome'] !== Playthrough::ACCEPTED;

            return !$stale && $published['result'] === true;
        };
    }
}
