<?php

/**
 * Judges new Dynamic Oghma rumors with the Decisions model: would people in Skyrim spread this, and how big is it.
 *
 * A rumor waits for the judge while it is pending (nobody heard it yet) or
 * active with a severity and no verdict (its witnesses already know). Each
 * unit reads up to HAPPENINGS_PER_CALL happenings (the rows that share an
 * event key) with the timeline control values in one short read
 * (PlaythroughDAO::captureWorkerControl()), asks the Decisions model two
 * closed questions per happening in one call with no transaction open, and
 * writes the verdicts inside PlaythroughDAO::withCurrentWorkerCapture(), so a
 * save or load meanwhile drops them (OghmaGameplayDAO::judgeHappening()).
 *
 * - spread: the judged severity sets how far it travels and how long it lives;
 * - none: a pending rumor is suppressed, an active one stays with its witnesses
 *   (minor);
 * - an unsure answer (below the confidence floor) keeps the rule severity.
 * The global decision model can fall back to Small background.
 * With the judge or Decisions off, no usable connector, or
 * rumors not spreading (oghma.gameplay.rumors.enabled off, so no verdict would
 * be used), every rumor is published at once by its score (judge source
 * "score"). A failed
 * call leaves the rumors undecided for the next run; one still undecided after
 * RETRY_SECONDS of real time is published by its score.
 */
declare(strict_types=1);

namespace Chim\Workers\RumorJudge;

use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Managers\DecisionManager\DecisionBatch;
use Chim\Lib\Logger;
use Chim\Lib\PlayerName;
use Chim\Managers\ActionsManager\GroupDecisionBatch;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\OghmaManager\OghmaGameplayRules;
use Chim\Managers\OghmaManager\OghmaGameplaySettings;
use Chim\Managers\OghmaManager\RumorSeverity;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Closure;
use Throwable;

final class RumorJudgeWorker implements WorkerInterface
{
    public const NAME = 'rumor-judge';
    // Two questions each; six keep a call well under the 16 KB decision body.
    private const HAPPENINGS_PER_CALL = 6;
    private const TIMEOUT_SECONDS = 8.0;
    private const MAX_RESPONSE_BYTES = 16384;
    // Real time a rumor may wait for a model that keeps failing before it is published by its score.
    private const RETRY_SECONDS = 600;
    private const CONFIDENCE_FLOOR = 0.5;
    private const MAX_TEXT = 400;
    private const PENDING_CAP = 1000;
    private const SPREAD = 'spread';
    private const NONE = 'none';

    /**
     * Takes the decision call to make; null asks the configured decision connector. Tests and simulations pass their own:
     * fn (string $stateJson, array $questions, float $seconds): array<string, array<string, float>>.
     */
    public function __construct(private readonly ?Closure $decide = null)
    {
    }

    /**
     * Exposes the stable CLI name.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Describes the worker in one line.
     */
    public function description(): string
    {
        return 'Asks the Decisions model whether new Dynamic Oghma rumors would spread and how big they are.';
    }

    /**
     * Counts the undecided rumor rows of the active playthrough; 0 while Gameplay Dynamic Oghma is off.
     */
    public function pendingUnits(): int
    {
        if (!OghmaGameplaySettings::load()->enabled) {
            return 0;
        }
        $playthroughId = PlaythroughDAO::findActiveId();

        return $playthroughId === null ? 0 : OghmaGameplayDAO::unjudgedCount($playthroughId, self::PENDING_CAP);
    }

    /**
     * Judges units of happenings until none is left, a limit is reached or a call fails.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $settings = OghmaGameplaySettings::load();
        if (!$settings->enabled) {
            return WorkerReport::idle(self::NAME, 'disabled');
        }
        $activeId = PlaythroughDAO::findActiveId();
        if ($activeId === null) {
            return WorkerReport::idle(self::NAME, 'no_active_playthrough');
        }
        $decide = $settings->rumors ? $this->decider() : null;
        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        while (!$limits->reached($attempted)) {
            $attempted++;
            $captured = PlaythroughDAO::captureWorkerControl(static fn (array $control): array => $control['playthrough_id'] === null ? []
                : OghmaGameplayDAO::unjudgedHappenings($control['playthrough_id'], self::HAPPENINGS_PER_CALL));
            $happenings = $captured['input'];
            if ($captured['playthrough_id'] !== $activeId || $happenings === []) {
                break;
            }
            $verdicts = [];
            $ask = [];
            foreach ($happenings as $happening) {
                if ($decide === null) {
                    $verdicts[$happening['event_key']] = self::byScore($happening, 'off');
                } elseif ($happening['age_seconds'] >= self::RETRY_SECONDS) {
                    $verdicts[$happening['event_key']] = self::byScore($happening, 'retry_window');
                } else {
                    $ask[] = $happening;
                }
            }
            $failed = false;
            if ($ask !== []) {
                try {
                    $verdicts += self::fromAnswers($ask, $decide(...self::questions($ask)));
                } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
                    return $report->deferred();
                } catch (Throwable $exception) {
                    // The rumors stay undecided and are asked again on the next run, until the retry window ends.
                    Logger::log(Logger::WARN, 'RumorJudgeWorker', 'The rumor judge could not be asked (' . $exception::class . '); retrying later.');
                    $report->addFailure('judge', 'decision_failed');
                    $failed = true;
                }
            }
            if ($verdicts !== []) {
                $severity = $settings->severity;
                $outcome = PlaythroughDAO::withCurrentWorkerCapture($captured, static function () use ($activeId, $happenings, $verdicts, $severity): bool {
                    foreach ($happenings as $happening) {
                        $verdict = $verdicts[$happening['event_key']] ?? null;
                        if ($verdict !== null) {
                            OghmaGameplayDAO::judgeHappening($activeId, $happening['event_key'], $verdict['keep'], $verdict['severity'],
                                $severity->lifetime($verdict['severity']), $verdict['judge']);
                        }
                    }

                    return true;
                });
                if ($outcome['outcome'] !== PlaythroughDAO::ACCEPTED) {
                    break;
                }
                $report->unitsDone++;
            }
            if ($failed) {
                break;
            }
        }

        return $report->finish($this->pendingUnits());
    }

    /**
     * Returns the decision call, or null when rumors are published by score: the judge or Decisions are off, or no
     * usable decision connector is assigned.
     */
    private function decider(): ?Closure
    {
        $config = new ConfigManager();
        $connectorId = $config->isOn(ConfigManager::OGHMA_GAMEPLAY_RUMORS_JUDGE) ? $config->decisionConnectorId() : null;
        if ($connectorId === null) {
            return null;
        }

        return $this->decide ?? static fn (string $stateJson, array $questions, float $seconds): array => DecisionBatch::chooseMany($connectorId, $stateJson, $questions, $seconds, self::MAX_RESPONSE_BYTES, purpose: 'worker.rumors');
    }

    /**
     * Builds the decision call for some happenings: the state (each happening's news, kind and witnesses) and two
     * questions per happening, keyed h<n>_spread and h<n>_size.
     *
     * @param list<array<string, mixed>> $happenings
     * @return array{0: string, 1: array<string, array{instructions: string, criteria: array<string, string>}>, 2: float}
     */
    private static function questions(array $happenings): array
    {
        $news = [];
        $questions = [];
        foreach ($happenings as $index => $happening) {
            $id = 'h' . ($index + 1);
            $text = str_replace(OghmaGameplayRules::PLAYER, PlayerName::forDisplay(), $happening['text']);
            $news[] = [
                'id' => $id,
                'news' => mb_substr($text, 0, self::MAX_TEXT, 'UTF-8'),
                'kind' => (string) ($happening['provenance']['trigger'] ?? 'other'),
                'place' => is_string($happening['provenance']['place'] ?? null) ? $happening['provenance']['place'] : null,
                'witnesses' => count(array_filter(explode(',', $happening['audience']))),
            ];
            $questions[$id . '_spread'] = [
                'instructions' => "News {$id}: would ordinary people in Skyrim pass this on to others?",
                'criteria' => [
                    self::SPREAD => 'Remarkable enough that people who hear of it tell others: a killing, a crime against someone known, a feat, a disaster or a scandal.',
                    self::NONE => 'Not worth repeating: routine, private, unremarkable or unbelievable.',
                ],
            ];
            $questions[$id . '_size'] = [
                'instructions' => "News {$id}: how far and how long would word of it travel?",
                'criteria' => [
                    RumorSeverity::MINOR => 'Only those who saw it care; forgotten in a day or two.',
                    RumorSeverity::NOTABLE => 'The talk of the town and its hold for about a week.',
                    RumorSeverity::MAJOR => 'Talked about in the neighbouring holds for about a month.',
                    RumorSeverity::LEGENDARY => "Known across all of Skyrim for months, such as a Jarl's death or a dragon slain.",
                ],
            ];
        }
        $state = json_encode(['setting' => 'Skyrim', 'news' => $news], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [$state, $questions, self::TIMEOUT_SECONDS];
    }

    /**
     * Turns the model's answers into one verdict per happening. An unsure answer keeps the rule severity.
     *
     * @param list<array<string, mixed>> $happenings
     * @param array<string, array<string, float>> $answers
     * @return array<string, array{keep: bool, severity: string, judge: array<string, mixed>}>
     */
    private static function fromAnswers(array $happenings, array $answers): array
    {
        $verdicts = [];
        foreach ($happenings as $index => $happening) {
            $id = 'h' . ($index + 1);
            $spread = $answers[$id . '_spread'] ?? [];
            $size = $answers[$id . '_size'] ?? [];
            $rule = self::ruleSeverity($happening);
            $chosen = GroupDecisionBatch::winner($spread, self::CONFIDENCE_FLOOR);
            $sized = GroupDecisionBatch::winner($size, self::CONFIDENCE_FLOOR);
            $total = array_sum($spread);
            $judge = [
                'source' => 'model',
                'verdict' => $chosen ?? 'unsure',
                'confidence' => $chosen === null || $total <= 0 ? null : round($spread[$chosen] / $total, 3),
                'size' => $sized,
            ];
            $verdicts[$happening['event_key']] = match ($chosen) {
                self::NONE => ['keep' => false, 'severity' => RumorSeverity::MINOR, 'judge' => $judge],
                self::SPREAD => ['keep' => true, 'severity' => RumorSeverity::isSeverity($sized) ? $sized : $rule, 'judge' => $judge],
                default => ['keep' => true, 'severity' => $rule, 'judge' => $judge],
            };
        }

        return $verdicts;
    }

    /**
     * Returns the verdict that publishes a happening by its score (the rule severity), and why.
     *
     * @param array<string, mixed> $happening
     * @return array{keep: bool, severity: string, judge: array<string, mixed>}
     */
    private static function byScore(array $happening, string $reason): array
    {
        return ['keep' => true, 'severity' => self::ruleSeverity($happening), 'judge' => ['source' => 'score', 'reason' => $reason]];
    }

    /**
     * Returns the severity a happening's trigger gave it.
     *
     * @param array<string, mixed> $happening
     */
    private static function ruleSeverity(array $happening): string
    {
        $severity = $happening['provenance']['severity'] ?? null;

        return RumorSeverity::isSeverity($severity) ? $severity : RumorSeverity::MINOR;
    }
}
