<?php

/**
 * Lists where every scheduled NPC of a playthrough is going now, for the Background Life map.
 *
 * Each NPC with an enabled schedule gets its current trip (travelling to or
 * staying at a stop) or, failing that, its next one within UPCOMING_HOURS.
 * Everything comes from stored data: the time is the newest game time the
 * server has seen (PlaythroughDAO::latestGamets(), which can lag the game),
 * the trip comes from the schedule rules (ScheduleClock), the stop before it
 * from the schedule (ScheduleTravel::previousStop(), which is where the NPC
 * should have been, not a recorded position) and the route line from the
 * route cache only, and the seen position from the NPC's newest stored
 * position sample. Nothing here asks the game or runs a route search.
 * A stop the player has not discovered (as the map judges it, on any map) is
 * listed without its name, and its trip without a route line, so the list
 * never gives away a place the map hides.
 */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\Location;
use Chim\Lib\SoftFailure;
use Chim\Managers\BglManager\BglDrive;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\BglManager\BglMapRegistry;
use Chim\Managers\BglManager\BglRoutes;
use Chim\Managers\WorldManager\WorldManager;
use Doctrine\DBAL\Connection;
use Throwable;

final class ScheduleTrips
{
    // How far ahead, in game hours, a trip that has not started yet is still listed.
    public const UPCOMING_HOURS = 12;

    public function __construct(
        private readonly Connection $connection,
        private readonly BglDrive $drive = new BglDrive(),
        private readonly BglRoutes $routes = new BglRoutes(),
        private readonly ?BglManager $bgl = null,
    ) {
    }

    /**
     * Returns the time the list is for and one trip per scheduled NPC, current trips first, then by start time.
     *
     * A trip: character_id, name, schedule_id (decimal text), title, kind
     * (visit|stay), phase (upcoming|travel|activity), status (what the
     * schedule runner last saw, or null), to_location_id, to,
     * from_location_id and from (null when there is no stop before it),
     * to_discovered and from_discovered (false: the name is null and there
     * is no route), here (both stops in one town), starts, arrives and ends
     * ({date, time, gamets}), route ([[x, y], ...] from the cache, or null),
     * at, where the NPC was last seen on this trip ({map_id, x, y, interior,
     * confidence, date, time, gamets} from its newest position sample since
     * the trip set off), or null when there is none or it would show an undiscovered place,
     * and meeting ({with: 'player', outcome: null|'met'|'no_show'|'npc_missed'} for a meeting with the player,
     * {with: 'npc', partner_id, partner, outcome} for a meetup with another NPC, else null).
     *
     * @return array{as_of: array{date: string, time: string, gamets: int}|null, trips: list<array<string, mixed>>}
     */
    public function forPlaythrough(string $playthroughId): array
    {
        $now = PlaythroughDAO::latestGamets([$playthroughId])[$playthroughId] ?? null;
        if ($now === null) {
            return ['as_of' => null, 'trips' => []];
        }
        $rows = $this->connection->fetchAllAssociative(
            "SELECT s.schedule_id, s.character_id, s.revision, s.name, s.kind, s.destination_location_id, s.arrive_minute,
                    s.travel_minutes, s.duration_minutes, s.recurrence, s.meeting, s.meeting_outcome, s.meet_partner_id,
                    n.canonical_name AS npc_name, pn.canonical_name AS partner_name, l.name AS place_name,
                    o.state AS occurrence_state, e.execution->>'phase' AS run_phase, e.execution->>'reason' AS run_reason,
                    (e.execution->>'present')::boolean AS run_present
               FROM core_npc_schedule s
               JOIN core_playthrough p ON p.playthrough_id = s.playthrough_id
               LEFT JOIN core_npc n ON n.character_id = s.character_id
               LEFT JOIN core_npc pn ON pn.character_id = s.meet_partner_id
               LEFT JOIN core_location l ON l.location_id = s.destination_location_id
               LEFT JOIN core_npc_schedule_occurrence o ON o.playthrough_id = s.playthrough_id AND o.character_id = s.character_id
                    AND o.schedule_id = s.schedule_id AND o.revision = s.revision AND o.state IN ('reserved', 'deferred', 'dispatched')
               LEFT JOIN core_npc_schedule_execution e ON e.playthrough_id = s.playthrough_id AND e.character_id = s.character_id
                    AND p.active AND e.session_id = p.companion_comment_session
                    AND (e.execution->'occurrence'->>'schedule_id')::bigint = s.schedule_id
                    AND (e.execution->'occurrence'->>'revision')::bigint = s.revision
              WHERE s.playthrough_id = ? AND s.enabled
              ORDER BY s.character_id, s.arrive_minute, s.schedule_id",
            [$playthroughId]
        );
        $byNpc = [];
        foreach ($rows as $row) {
            $item = ['schedule_id' => (int) $row['schedule_id'], 'enabled' => true, 'kind' => $row['kind'],
                'destination_location_id' => (int) $row['destination_location_id'], 'arrive_minute' => (int) $row['arrive_minute'],
                'travel_minutes' => (int) $row['travel_minutes'], 'duration_minutes' => (int) $row['duration_minutes'],
                'recurrence' => $row['recurrence']];
            $byNpc[(int) $row['character_id']][] = ['item' => $item, 'row' => $row];
        }
        $offset = WorldManager::startOffset();
        $horizon = $now + self::UPCOMING_HOURS * WorldManager::GAMETS_PER_HOUR;
        $trips = [];
        foreach ($byNpc as $characterId => $entries) {
            $best = null;
            foreach ($entries as $entry) {
                $window = ScheduleClock::occurrenceAt($entry['item'], $now, $offset);
                if ($window === null || ($window['phase'] === ScheduleClock::PHASE_UPCOMING && $window['travel_starts_at'] > $horizon)) {
                    continue;
                }
                // A trip under way wins over one that has not started; among equals the earlier start wins.
                $rank = [$window['phase'] === ScheduleClock::PHASE_UPCOMING ? 1 : 0, $window['travel_starts_at']];
                if ($best === null || $rank < $best['rank']) {
                    $best = ['rank' => $rank, 'window' => $window] + $entry;
                }
            }
            if ($best !== null) {
                $trips[] = $this->trip($characterId, $best, array_column($entries, 'item'));
            }
        }
        // The NPC's newest position sample since the trip set off, where the map pins it; hideUndiscovered may drop it.
        $latest = BglPosition::findLatest($playthroughId, array_column($trips, 'character_id'));
        $skyrimMap = $latest === [] ? null : Location::findMapWorldspaceId(BglManager::SKYRIM_MAP_PLUGIN, BglManager::SKYRIM_MAP_BASEID);
        $maps = new BglMapRegistry();
        foreach ($trips as &$trip) {
            $sample = $latest[$trip['character_id']] ?? null;
            $map = $sample !== null && (int) $sample['gamets'] >= $trip['starts']['gamets'] ? BglManager::mapPosition($sample, $skyrimMap, $maps) : null;
            $trip['at'] = $map === null ? null : ['map_id' => $map['map_id'], 'x' => $map['x'], 'y' => $map['y'],
                'interior' => $map['interior'], 'confidence' => $map['confidence']] + self::time((int) $sample['gamets']);
            $trip['at_location_id'] = $map === null || $sample['location_id'] === null ? null : (int) $sample['location_id'];
        }
        unset($trip);
        $trips = $this->hideUndiscovered($playthroughId, $trips);
        usort($trips, static fn (array $a, array $b): int => [$a['phase'] === ScheduleClock::PHASE_UPCOMING, $a['starts']['gamets']]
            <=> [$b['phase'] === ScheduleClock::PHASE_UPCOMING, $b['starts']['gamets']]);

        return ['as_of' => self::time($now), 'trips' => $trips];
    }

    /**
     * Builds one trip from the chosen schedule entry, its window and the NPC's other entries.
     *
     * @param array{item: array<string, mixed>, row: array<string, mixed>, window: array<string, mixed>} $best
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function trip(int $characterId, array $best, array $items): array
    {
        $row = $best['row'];
        $toId = $best['item']['destination_location_id'];
        $previous = ScheduleTravel::previousStop($best['item'], $items, $best['item']['schedule_id']);
        $fromId = $previous === null ? null : (int) $previous['item']['destination_location_id'];
        $trip = ['character_id' => $characterId, 'name' => $row['npc_name'] ?? "NPC #{$characterId}",
            'schedule_id' => (string) $row['schedule_id'], 'title' => $row['name'], 'kind' => $row['kind'],
            'phase' => $best['window']['phase'], 'status' => self::status($row), 'to_location_id' => $toId,
            'to' => $row['place_name'], 'from_location_id' => $fromId, 'from' => null, 'here' => false,
            'starts' => self::time($best['window']['travel_starts_at']), 'arrives' => self::time($best['window']['arrives_at']),
            'ends' => self::time($best['window']['ends_at']), 'route' => null,
            'meeting' => match ($row['meeting']) {
                'player' => ['with' => 'player', 'outcome' => $row['meeting_outcome']],
                'npc' => ['with' => 'npc', 'partner_id' => $row['meet_partner_id'] === null ? null : (int) $row['meet_partner_id'],
                    'partner' => $row['partner_name'] ?? ($row['meet_partner_id'] === null ? null : "NPC #{$row['meet_partner_id']}"),
                    'outcome' => $row['meeting_outcome']],
                default => null,
            }];
        if ($fromId === null) {
            return $trip;
        }
        try {
            $trip['from'] = $this->drive->placeName($fromId);
            $town = $this->drive->townOf($toId);
            $trip['here'] = $fromId === $toId || ($town !== null && $this->drive->townOf($fromId) === $town);
            $trip['route'] = $trip['here'] ? null : $this->routes->cachedPoints($fromId, $toId);
        } catch (Throwable $exception) {
            SoftFailure::log('ScheduleTrips', 'Reading a scheduled trip', $exception);
        }

        return $trip;
    }

    /**
     * Blanks the names and route lines of stops the player has not discovered, with the map's own rule.
     *
     * A seen position (at) is dropped too when either stop or the place of the
     * sample is undiscovered, so a moving pin never shows the way to or from one.
     *
     * @param list<array<string, mixed>> $trips
     * @return list<array<string, mixed>>
     */
    private function hideUndiscovered(string $playthroughId, array $trips): array
    {
        $ids = array_values(array_unique(array_filter(array_merge(array_column($trips, 'to_location_id'), array_column($trips, 'from_location_id'),
            array_column($trips, 'at_location_id')), 'is_int')));
        $found = $ids === [] ? null : ($this->bgl ?? BglManager::createDefault())->discovered($playthroughId, $ids);
        foreach ($trips as &$trip) {
            $trip['to_discovered'] = $found === null || $found[$trip['to_location_id']];
            $trip['from_discovered'] = $found === null || $trip['from_location_id'] === null || $found[$trip['from_location_id']];
            if (!$trip['to_discovered']) {
                $trip['to'] = null;
            }
            if (!$trip['from_discovered']) {
                $trip['from'] = null;
            }
            if (!$trip['to_discovered'] || !$trip['from_discovered']) {
                $trip['route'] = null;
            }
            // A sample with no place (the wilderness) is shown only between two discovered stops.
            if (!$trip['to_discovered'] || !$trip['from_discovered'] || ($found !== null && $trip['at_location_id'] !== null && !$found[$trip['at_location_id']])) {
                $trip['at'] = null;
            }
            unset($trip['at_location_id']);
        }
        unset($trip);

        return $trips;
    }

    /**
     * Says what the schedule runner last saw of this entry in the current load, in words, or null when it has not started it.
     *
     * @param array<string, mixed> $row
     */
    private static function status(array $row): ?string
    {
        if ($row['run_reason'] !== null || $row['run_phase'] === 'travel_no_marker' || $row['run_phase'] === 'blocked') {
            return 'Waiting: the NPC or destination is unavailable';
        }
        if ($row['run_present'] === true) {
            return 'At the destination';
        }
        if ($row['run_phase'] !== null) {
            return str_starts_with($row['run_phase'], 'stay') ? 'Staying' : 'Travelling';
        }

        return $row['occurrence_state'] === 'deferred' ? 'Waiting to set off' : null;
    }

    /**
     * Returns a game time as {date, time, gamets}.
     *
     * @return array{date: string, time: string, gamets: int}
     */
    private static function time(int $gamets): array
    {
        $clock = WorldManager::clock($gamets);

        return ['date' => $clock['date'], 'time' => $clock['time'], 'gamets' => $gamets];
    }
}
