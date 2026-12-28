<?php

/**
 * Makes Auto NPC Portraits: one styled copy of an NPC's game headshot per unit, with the configured gallery tool.
 *
 * A unit is one NPC whose portrait is still the game's headshot and whose headshot has no styled-portrait row
 * (SoulgazeImageDAO::autoPortraitCandidates()), favourites first. Progress comes from that row, so a headshot is
 * styled at most once; a deleted styled copy keeps its row and is never redrawn. Each run styles one NPC at most,
 * shares the gallery tools' lock with the Soulgaze page and is held to vision.auto_portrait.per_hour. A tool failure
 * waits 1, 2, 4… minutes. With the mode off, no tool or no key the run does nothing. NPC portraits belong to no
 * playthrough, so a save or load changes nothing here.
 */
declare(strict_types=1);

namespace Chim\Workers\AutoPortraits;

use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Drivers\Stt\OpenMicRateLimit;
use Chim\Lib\Logger;
use Chim\Managers\VisionManager\AutoPortraits;
use Chim\Managers\VisionManager\Gallery;
use Chim\Managers\VisionManager\GalleryTools;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class AutoPortraitsWorker implements WorkerInterface
{
    public const NAME = 'auto-portraits';

    private const WINDOW_SECONDS = 3600;
    private const CANDIDATES_PER_RUN = 20;

    public function __construct(private readonly AutoPortraits $settings = new AutoPortraits())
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
        return 'Draws Auto NPC Portraits, styled copies of the NPC portraits the game takes.';
    }

    /**
     * Counts the NPCs waiting for a styled portrait, without those waiting to retry.
     */
    public function pendingUnits(): int
    {
        if ($this->settings->mode() === AutoPortraits::MODE_OFF || $this->settings->tool() === AutoPortraits::NO_TOOL) {
            return 0;
        }

        return max(0, SoulgazeImageDAO::countAutoPortraitCandidates($this->settings->favoritesOnly()) - count(WorkerUnit::findWaitingKeys(self::NAME)));
    }

    /**
     * Styles the next waiting NPC's headshot, within the hourly limit and the run's limits.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $tool = $this->settings->tool();
        if ($this->settings->mode() === AutoPortraits::MODE_OFF) {
            return WorkerReport::idle(self::NAME, 'disabled');
        }
        if ($tool === AutoPortraits::NO_TOOL || !isset(GalleryTools::TOOLS[$tool])) {
            return WorkerReport::idle(self::NAME, 'no_tool');
        }
        if ((GalleryTools::availability()[$tool] ?? false) !== true) {
            return WorkerReport::idle(self::NAME, 'no_key');
        }
        if (!WorkerUnit::tryLock(self::NAME, 0)) {
            return WorkerReport::idle(self::NAME, 'locked');
        }
        $report = new WorkerReport(self::NAME);
        $favoritesOnly = $this->settings->favoritesOnly();
        $waiting = WorkerUnit::findWaitingKeys(self::NAME);
        $attempted = 0;
        try {
            foreach (SoulgazeImageDAO::autoPortraitCandidates($favoritesOnly, self::CANDIDATES_PER_RUN + count($waiting)) as $npc) {
                $unit = (string) $npc['character_id'];
                if (in_array($unit, $waiting, true)) {
                    continue;
                }
                if ($limits->reached($attempted)) {
                    break;
                }
                $attempted++;
                $outcome = $this->styleOne($tool, $npc);
                if ($outcome === 'busy') {
                    return $report->deferred();
                }
                if ($outcome === 'hourly_cap') {
                    return WorkerReport::idle(self::NAME, 'hourly_cap');
                }
                if ($outcome === 'stored') {
                    WorkerUnit::clear(self::NAME, $unit);
                    $report->unitsDone++;
                } elseif ($outcome === 'changed') {
                    $report->unitsSkipped++;
                } else {
                    WorkerUnit::recordFailure(self::NAME, $unit, $outcome);
                    $report->addFailure($npc['name'], $outcome);
                }
            }
        } finally {
            WorkerUnit::unlock(self::NAME, 0);
        }

        return $report->finish($this->pendingUnits());
    }

    /**
     * Draws and links one styled portrait; returns stored, changed (the NPC's portrait changed meanwhile), busy,
     * hourly_cap or the failure text.
     *
     * @param array{character_id: int, image_id: string, name: string} $npc
     */
    private function styleOne(string $tool, array $npc): string
    {
        $file = Gallery::file($npc['image_id']);
        $bytes = $file === null ? false : @file_get_contents($file['path']);
        if (!is_string($bytes)) {
            return 'The game portrait file is missing.';
        }
        // The Soulgaze page and this worker never run two tools at once.
        $lock = @fopen(__DIR__ . '/../../cache/gallery-tool.lock', 'c');
        if ($lock === false) {
            return 'The gallery tools are unavailable.';
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return 'busy';
            }
            $hourlyLimit = new OpenMicRateLimit(__DIR__ . '/../../cache/vision-auto-portraits.json', self::WINDOW_SECONDS);
            if (!$hourlyLimit->admit($this->settings->perHour())) {
                return 'hourly_cap';
            }
            $style = $this->settings->style();
            try {
                $result = GalleryTools::run($tool, $bytes, $file['mime'], '', ['subject_name' => $npc['name']], $this->settings->prompt());
                $styled = Gallery::store($result['bytes'], 'reimagine', [
                    'subject_kind' => 'npc', 'subject_id' => $npc['character_id'], 'subject_name' => $npc['name'],
                    'prompt' => $result['prompt'], 'parent_image_id' => $npc['image_id'],
                ]);
            } catch (InvalidArgumentException|RuntimeException|JsonException $error) {
                Logger::log(Logger::WARN, 'AutoPortraits', sprintf('npc=%d tool=%s failed: %s', $npc['character_id'], $tool, $error->getMessage()));

                return $error->getMessage();
            }
        } finally {
            fclose($lock);
        }
        if (!SoulgazeImageDAO::linkStyledPortrait($npc['image_id'], $npc['character_id'], $styled, $style)) {
            Gallery::delete($styled);

            return 'changed';
        }
        Logger::log(Logger::INFO, 'AutoPortraits', sprintf('npc=%d tool=%s style=%s stored', $npc['character_id'], $tool, $style));

        return 'stored';
    }
}
