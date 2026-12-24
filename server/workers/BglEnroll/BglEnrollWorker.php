<?php

/**
 * Adds NPCs to the Background Life roster once they share enough recorded events with the player in the active playthrough.
 *
 * Auto Observe enrolls and Auto Drive promotes. Neither calls a model. An NPC
 * is added when it is active, its own settings hold no bgl.enabled value at
 * all (on or off is the user's decision and is never changed), it was never
 * added automatically before, none of its actors is a known animal or summon
 * race, it said at least one spoken line to the player in the playthrough
 * (the donor's "delivered reply to the player" check), and it shares at
 * least bgl.auto_enroll.min_events spoken (or game-authored) events of the
 * playthrough with the player: dialogue, menu dialogue, actions, locations
 * and books. An event is shared when the player and the NPC are both in
 * characters_present, whatever their roles (an NPC nearby witnesses the
 * player's line or action), or the NPC is in the player's party. Lines
 * between NPCs with no player recorded, barks (ambient_dialogue), time skips
 * and Background Life's own thoughts do not count, and one line (the
 * segments of one reply) is one event.
 *
 * The run captures the timeline control once, then reads one bounded batch
 * of candidates with their counts. Adding an NPC writes bgl.enabled = true
 * and metadata.bgl_auto_enroll in one conditional statement that rechecks
 * the gates on the NPC row, published only while that capture still holds:
 * a save or load since the capture stops the run, so the batch's counts
 * always belong to the current timeline, and racing runs or a user's
 * decision always win and an NPC is added at most once. An optional drive_events count qualifies an automatic
 * NPC for Drive without overwriting a personal control setting. The roster's usual period and the player's
 * presence decide its first run, as for an NPC added by hand.
 */
declare(strict_types=1);

namespace Chim\Workers\BglEnroll;

use Chim\Core\Entities\System\BglEnrollment;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Throwable;

final class BglEnrollWorker implements WorkerInterface
{
    public const NAME = 'bgl-enroll';

    // NPCs read per run; the rest wait for the next run.
    private const MAX_CANDIDATES = 50;
    // What the NPC shared with the player. Barks, time skips, recalls and BGL's own thoughts are not shared experience.
    private const EVENT_TYPES = [
        ContextEventType::Dialogue->value,
        ContextEventType::MenuDialogue->value,
        ContextEventType::NpcAction->value,
        ContextEventType::PlayerAction->value,
        ContextEventType::Location->value,
        ContextEventType::BookRead->value,
    ];
    // Known animal and summon races, matched by word against the race with camel case split (WolfRace reads "wolf race").
    public const EXCLUDED_RACES = '\m(dog|wolf|wolves|horse|bear|sabre ?cat|saber ?cat|skeever|spider|chaurus|deer|elk|fox|goat|cow|'
        . 'chicken|hare|rabbit|mudcrab|slaughterfish|horker|mammoth|troll|boar|death ?hound|husky|'
        . 'atronach|familiar|spectral|conjured|summoned|wisp)s?\M';

    /**
     * Reads its settings from the given configuration.
     */
    public function __construct(private readonly ConfigManager $config = new ConfigManager())
    {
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
        return 'Adds NPCs to Observe and qualifies automatically enrolled NPCs for optional Drive after enough shared events.';
    }

    /**
     * Counts the NPCs that would be added now, without writing anything.
     */
    public function pendingUnits(): int
    {
        $playthroughId = Playthrough::findActiveId();

        return $playthroughId === null || !$this->enabled() ? 0 : count($this->candidates($playthroughId));
    }

    /**
     * Adds due NPCs, lowest ID first, until none is left or a limit is reached.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $playthroughId = Playthrough::findActiveId();
        if ($playthroughId === null) {
            return WorkerReport::idle(self::NAME, 'no active playthrough');
        }
        if (!$this->enabled()) {
            return WorkerReport::idle(self::NAME, 'Auto Observe and Auto Drive are off');
        }

        // One capture and one count per run: the batch is read after the capture, so a publication accepted under it
        // proves no save or load committed since, and its counts are of the current timeline.
        $capture = Playthrough::captureWorkerControl();
        if ($capture['playthrough_id'] !== $playthroughId) {
            return WorkerReport::idle(self::NAME, 'the active playthrough changed');
        }
        $candidates = $this->candidates($playthroughId);
        $gamets = BglPosition::findNewestGamets($playthroughId);
        $report = new WorkerReport(self::NAME);
        $attempted = 0;
        $added = false;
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
            try {
                $events = $candidate['events'];
                // Only the conditional write runs under the capture; it rechecks the opt-out and once-only gates on the row.
                $published = Playthrough::withCurrentWorkerCapture(
                    $capture,
                    static fn (): bool => BglEnrollment::enroll($characterId, $playthroughId, $gamets, $events, $candidate['promotion'], $candidate['drive'])
                );
                if ($published['outcome'] !== Playthrough::ACCEPTED) {
                    // A save or load since the capture: stop, the next run starts from the new timeline.
                    $report->unitsSkipped++;
                    break;
                }
                if ($published['result'] !== true) {
                    $report->unitsSkipped++;
                    continue;
                }
                $added = $added || !$candidate['promotion'];
                $report->unitsDone++;
                $change = $candidate['promotion'] ? 'qualified for Auto Drive' : 'added to Background Life';
                Logger::log(Logger::INFO, 'BglEnrollWorker', "{$candidate['name']} ({$unitKey}) {$change} after {$events} shared events.");
            } catch (Throwable $exception) {
                $report->addFailure($unitKey, $exception->getMessage());
                Logger::log(Logger::ERROR, 'BglEnrollWorker', "{$candidate['name']} ({$unitKey}) failed: {$exception->getMessage()}");
                break;
            } finally {
                WorkerUnit::unlock(self::NAME, $characterId);
            }
        }

        // Notify once after all writes and locks. Reconnect and the next tracking read also repair a missed notice.
        if ($added) {
            try {
                GameRpcClient::fromConfig(require __DIR__ . '/../../config/config.inc.php')->call('bgl.roster.sync', [], 2000);
            } catch (Throwable $exception) {
                Logger::log(Logger::WARN, 'BglEnrollWorker', 'Roster refresh deferred: ' . $exception->getMessage());
            }
        }

        // Counted again only after a change, so a run reads the playthrough at most twice.
        return $report->finish($report->unitsDone > 0 ? count($this->candidates($playthroughId)) : $left);
    }

    /**
     * Run for promotions even when new enrollments are paused.
     */
    private function enabled(): bool
    {
        return $this->config->get(ConfigManager::BGL_AUTO_ENROLL_ENABLED) === true
            || $this->config->get(ConfigManager::BGL_AUTO_DRIVE_ENABLED) === true;
    }

    /**
     * Read both transitions in one pass over the shared events. Drive always requires the Observe threshold.
     *
     * @return list<array{character_id: int, name: string, events: int, promotion: bool, drive: bool}>
     */
    private function candidates(string $playthroughId): array
    {
        $minimum = (int) $this->config->get(ConfigManager::BGL_AUTO_ENROLL_MIN_EVENTS);
        $driveMinimum = $this->config->get(ConfigManager::BGL_AUTO_DRIVE_ENABLED) === true
            ? max($minimum, (int) $this->config->get(ConfigManager::BGL_AUTO_DRIVE_MIN_EVENTS)) : null;
        return BglEnrollment::findCandidates(
            $playthroughId,
            self::EVENT_TYPES,
            $minimum,
            self::EXCLUDED_RACES,
            self::MAX_CANDIDATES,
            $this->config->get(ConfigManager::BGL_AUTO_ENROLL_ENABLED) === true,
            $driveMinimum
        );
    }
}
