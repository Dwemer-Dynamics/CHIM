<?php

/**
 * Stores and reads the one journal-stat snapshot of the active playthrough's current load.
 *
 * A report is written only inside the active-playthrough lock, and only when
 * its session is the load that lock still names. A save or load, which updates
 * that row, waits for the lock, so a report from an earlier load cannot
 * replace the snapshot of the load now playing. A read uses the same lock and
 * returns counters only when the stored session is still that load.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\SkyrimStatSnapshotDAO;
use Chim\Managers\Skyrim\SkyrimStatsReport;
use DateTimeImmutable;
use DateTimeZone;

class SkyrimStatSnapshot
{
    /**
     * Replaces the playthrough's snapshot when the report's session is still the current load.
     *
     * inactive_playthrough: the named playthrough is not the one the server
     * follows. inactive_session: it is, but the load has moved on. Nothing is
     * written in either case.
     *
     * @return array{outcome: string, snapshot?: array{playthrough_id: string, captured_at: string, counters: array<string, int|string|null>}}
     */
    public static function record(SkyrimStatsReport $report, DateTimeImmutable $capturedAt): array
    {
        $outcome = Playthrough::withActivePlaythrough($report->playthroughId, static function () use ($report, $capturedAt): array {
            if (!Playthrough::companionCommentSessionMatches($report->playthroughId, $report->sessionId)) {
                return ['outcome' => 'inactive_session'];
            }
            SkyrimStatSnapshotDAO::replace($report->playthroughId, $report->sessionId, $report->counters, $capturedAt);

            return ['outcome' => Playthrough::ACCEPTED, 'snapshot' => self::view($report->playthroughId, $capturedAt, $report->counters)];
        });
        if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
            return ['outcome' => 'inactive_playthrough'];
        }

        return $outcome['result'];
    }

    /**
     * Returns the current load's snapshot, or empty counters when this playthrough is not that load.
     *
     * An inactive playthrough, a load with no session, and a snapshot taken
     * on an earlier load all answer the same empty shape. The requested id
     * is echoed either way.
     *
     * @return array{playthrough_id: string, captured_at: ?string, counters: array<string, int|string|null>}
     */
    public static function read(string $playthroughId): array
    {
        $empty = ['playthrough_id' => $playthroughId, 'captured_at' => null, 'counters' => []];
        $outcome = Playthrough::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $empty): array {
            $session = PlaythroughDAO::findCompanionCommentSession($playthroughId);
            if (!is_string($session)) {
                return $empty;
            }
            $row = SkyrimStatSnapshotDAO::findForSession($playthroughId, $session);
            if ($row === null) {
                return $empty;
            }

            return self::view($playthroughId, $row['captured_at'], $row['counters']);
        });
        if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
            return $empty;
        }

        return $outcome['result'];
    }

    /**
     * Builds the snapshot answer. captured_at is UTC with microseconds.
     *
     * @param array<string, int|string|null> $counters
     * @return array{playthrough_id: string, captured_at: string, counters: array<string, int|string|null>}
     */
    private static function view(string $playthroughId, DateTimeImmutable $capturedAt, array $counters): array
    {
        return [
            'playthrough_id' => $playthroughId,
            'captured_at' => $capturedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'counters' => $counters,
        ];
    }
}
