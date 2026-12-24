<?php

/**
 * Checks and answers the NPC schedule editor routes of /api/v1/edit/npc-schedules, apart from HTTP.
 *
 * Every route names its owner in the path: the playthrough UUID and the
 * character ID, never the active playthrough or a name. Writes are local and
 * same-origin only. IDs and revisions are BIGINTs, so they travel as decimal
 * text a browser cannot round. Occurrences are read only here, without
 * their tokens: no route claims, defers or marks one arrived.
 */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Dao\NpcScheduleDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcSchedule;
use Chim\Core\Entities\System\NpcScheduleOccurrence;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;
use JsonException;

final class ScheduleEditor
{
    // What a page of this server sends in X-Chim-Request with a change.
    public const MARKER = 'npc-schedules';
    public const MAX_BODY_BYTES = 4096;

    private const FIELDS = ['destination_location_id', 'arrive_minute', 'duration_minutes', 'enabled', 'kind', 'name', 'travel_minutes'];
    private const CHANGE_KEYS = ['expected_revision', 'rebind_key'];

    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const DECIMAL_PATTERN = '/\A[1-9][0-9]{0,18}\z/';
    private const MAX_BIGINT = '9223372036854775807';
    private const MAX_CHARACTER_ID = '2147483647';

    /**
     * Returns why a request is refused before any database work, or null when it may go on.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function refusal(array $server, string $method): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return $method !== 'GET' && !SameOriginRequest::check($server, self::MARKER) ? 'invalid_origin' : null;
    }

    /**
     * Reads the path after /edit/npc-schedules: {playthrough_id}/{character_id}, then nothing, a schedule ID or "occurrences".
     *
     * @param list<string> $segments
     * @return array{playthrough_id: string, character_id: int, schedule_id: int|null, occurrences: bool}|null Null for an unknown path.
     */
    public static function readPath(array $segments): ?array
    {
        if (count($segments) < 2 || count($segments) > 3
            || preg_match(self::UUID_PATTERN, $segments[0]) !== 1 || !self::isDecimal($segments[1], self::MAX_CHARACTER_ID)) {
            return null;
        }
        $third = $segments[2] ?? null;
        if ($third !== null && $third !== 'occurrences' && !self::isDecimal($third, self::MAX_BIGINT)) {
            return null;
        }

        return [
            'playthrough_id' => $segments[0],
            'character_id' => (int) $segments[1],
            'schedule_id' => $third === null || $third === 'occurrences' ? null : (int) $third,
            'occurrences' => $third === 'occurrences',
        ];
    }

    /**
     * Returns the methods a path accepts: list and create, read and replace, or read only for occurrences.
     *
     * @param array{schedule_id: int|null, occurrences: bool} $path
     * @return list<string>
     */
    public static function methods(array $path): array
    {
        return match (true) {
            $path['occurrences'] => ['GET'],
            $path['schedule_id'] === null => ['GET', 'POST'],
            default => ['GET', 'PUT'],
        };
    }

    /**
     * Checks a write body: a flat JSON object with the seven fields and optional recurrence and meeting, plus expected_revision and rebind_key for a change.
     *
     * destination_location_id and expected_revision are decimal text;
     * rebind_key is null or the key to move the schedule to. A create may
     * also give meet_partner_id (decimal text): the other NPC of a meetup.
     * The values themselves are checked by NpcScheduleDAO.
     *
     * @return array{fields: array<string, mixed>, expected_revision: int|null, rebind_key: string|null, meet_partner_id?: int}
     * @throws InvalidArgumentException When the body or one of its keys is not usable.
     */
    public static function readBody(string|false $body, bool $change): array
    {
        if ($body === false || $body === '' || strlen($body) > self::MAX_BODY_BYTES || !str_starts_with(ltrim($body), '{')) {
            throw new InvalidArgumentException('The request body must be a JSON object of at most ' . self::MAX_BODY_BYTES . ' bytes.');
        }
        try {
            // Depth 2 admits one object of plain values and nothing nested.
            $values = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The request body must be one flat JSON object.');
        }
        $expected = $change ? [...self::FIELDS, ...self::CHANGE_KEYS] : self::FIELDS;
        foreach ($change ? ['recurrence', 'meeting'] : ['recurrence', 'meeting', 'meet_partner_id'] as $optional) {
            if (is_array($values) && array_key_exists($optional, $values)) {
                $expected[] = $optional;
            }
        }
        sort($expected);
        $keys = is_array($values) ? array_map('strval', array_keys($values)) : [];
        sort($keys);
        if ($keys !== $expected) {
            throw new InvalidArgumentException('The request body must have exactly: ' . implode(', ', $expected) . '.');
        }
        if (!is_string($values['destination_location_id']) || !self::isDecimal($values['destination_location_id'], self::MAX_BIGINT)) {
            throw new InvalidArgumentException('The destination_location_id must be a location ID in decimal text.');
        }
        $fields = array_intersect_key($values, array_flip([...self::FIELDS, 'recurrence', 'meeting']));
        $fields['destination_location_id'] = (int) $values['destination_location_id'];
        if (!$change) {
            if (!array_key_exists('meet_partner_id', $values)) {
                return ['fields' => $fields, 'expected_revision' => null, 'rebind_key' => null];
            }
            if (!is_string($values['meet_partner_id']) || !self::isDecimal($values['meet_partner_id'], self::MAX_CHARACTER_ID)) {
                throw new InvalidArgumentException('The meet_partner_id must be a character ID in decimal text.');
            }

            return ['fields' => $fields, 'expected_revision' => null, 'rebind_key' => null, 'meet_partner_id' => (int) $values['meet_partner_id']];
        }
        if (!is_string($values['expected_revision']) || !self::isDecimal($values['expected_revision'], self::MAX_BIGINT)) {
            throw new InvalidArgumentException('The expected_revision must be the revision text the schedule was read with.');
        }
        if ($values['rebind_key'] !== null && (!is_string($values['rebind_key']) || $values['rebind_key'] === '')) {
            throw new InvalidArgumentException('The rebind_key must be null or the destination key to move the schedule to.');
        }

        return ['fields' => $fields, 'expected_revision' => (int) $values['expected_revision'], 'rebind_key' => $values['rebind_key']];
    }

    /**
     * Runs one checked request and returns its HTTP status and JSON body.
     *
     * Reads answer 200 (404 not_found for one schedule). A create answers
     * 201, a change 200, both with changed; not_found is 404 and every other
     * refusal 409 with its reason as error.
     *
     * @param array{playthrough_id: string, character_id: int, schedule_id: int|null, occurrences: bool} $path
     * @param array{fields: array<string, mixed>, expected_revision: int|null, rebind_key: string|null}|null $write
     * @return array{status: int, body: array<string, mixed>}
     * @throws InvalidArgumentException When NpcSchedule refuses a value.
     */
    public static function answer(array $path, ?array $write): array
    {
        $owner = ['playthrough_id' => $path['playthrough_id'], 'character_id' => $path['character_id']];
        if ($path['occurrences']) {
            $items = NpcScheduleOccurrence::listForCharacter($path['playthrough_id'], $path['character_id']);

            return ['status' => 200, 'body' => $owner + ['items' => array_map(self::occurrenceOut(...), $items)]];
        }
        if ($write === null && $path['schedule_id'] === null) {
            $items = NpcSchedule::listForCharacter($path['playthrough_id'], $path['character_id']);

            // Show the last observation for this revision. Do not expose operation tokens or old-load authority.
            $db = Database::getEntityManager()->getConnection();
            $latest = $db->fetchAllKeyValue(
                "SELECT DISTINCT ON (schedule_id) schedule_id, state FROM core_npc_schedule_occurrence o
                    JOIN core_npc_schedule s USING (playthrough_id, character_id, schedule_id, revision)
                    WHERE playthrough_id = ? AND character_id = ? AND state <> 'cancelled'
                    ORDER BY schedule_id, occurrence_id DESC",
                [$path['playthrough_id'], $path['character_id']]
            );
            $raw = $db->fetchOne(
                'SELECT execution FROM core_npc_schedule_execution e JOIN core_playthrough p USING (playthrough_id)
                    WHERE playthrough_id = ? AND character_id = ? AND p.active AND e.session_id = p.companion_comment_session',
                [$path['playthrough_id'], $path['character_id']]
            );
            $run = $raw === false ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $native = SkyrimRoutines::read($path['playthrough_id'], $path['character_id']);
            $rows = SkyrimRoutines::rows($native);
            $now = PlaythroughDAO::latestGamets([$path['playthrough_id']])[$path['playthrough_id']] ?? null;
            $today = $now === null ? null : WorldManager::calendarDay($now);
            $travel = new ScheduleTravel();
            $partners = array_values(array_filter(array_column($items, 'meet_partner_id'), 'is_int'));
            $partnerNames = $partners === [] ? [] : $db->fetchAllKeyValue('SELECT character_id, canonical_name FROM core_npc WHERE character_id IN (?)',
                [$partners], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
            foreach ($items as &$item) {
                // The other NPC of a meetup, by name, for the row's chip and status.
                $item['meet_partner'] = $item['meet_partner_id'] === null ? null
                    : ($partnerNames[$item['meet_partner_id']] ?? "NPC #{$item['meet_partner_id']}");
                $item['conflict'] = SkyrimRoutines::conflict($item, $rows);
                // The walk from the previous stop is shown, never written: the travel time stays the stored one.
                $route = $item['enabled'] ? $travel->fromPrevious($item, $items, $item['schedule_id']) : null;
                $item['route'] = $route === null ? null
                    : ['from_location_id' => (string) $route['from_location_id'], 'text' => ScheduleTravel::describe($route)] + $route;
                $id = $item['schedule_id'];
                $status = match ($latest[$id] ?? null) {
                    'arrived' => 'Completed',
                    'missed' => 'Missed',
                    'deferred', 'reserved', 'dispatched' => 'Deferred',
                    default => 'Upcoming',
                };
                if (($run['occurrence']['schedule_id'] ?? null) === $id && $run['occurrence']['revision'] === $item['revision']) {
                    $status = match (true) {
                        isset($run['reason']) => match ($run['reason']) {
                            'no_marker_candidate', 'target_not_found', 'target_unavailable' => 'Deferred · No usable destination marker',
                            'ambiguous_actor', 'actor_not_found' => 'Deferred · NPC could not be identified',
                            'player_teammate' => 'Deferred · Following the player',
                            'slot_held' => 'Deferred · All slots in use',
                            'in_other_quest_alias' => 'Deferred · Another quest controls this NPC',
                            default => 'Deferred · NPC or destination unavailable',
                        },
                        $run['present'] ?? false => 'At destination',
                        $run['phase'] === 'travel_active' => 'Travelling',
                        default => 'Awaiting confirmation',
                    };
                }
                if ($status === 'Upcoming' && $now !== null && str_starts_with($item['recurrence'], 'once:')
                    && ScheduleClock::occurrenceAt($item, $now, WorldManager::startOffset()) === null) {
                    $status = 'Expired';
                }
                // A decided meeting says what became of it, even after it was switched off.
                $other = $item['meet_partner'] ?? 'Player';
                $decided = match ($item['meeting_outcome']) {
                    'met' => $item['meet_partner'] === null ? 'Player came' : "Met {$other}",
                    'no_show' => "{$other} did not come",
                    'npc_missed' => 'Did not get there',
                    default => null,
                };
                if ($decided !== null) {
                    $item['runtime_status'] = $decided . ' · ' . ScheduleRule::describe($item['recurrence']);
                    continue;
                }
                $item['runtime_status'] = $item['enabled'] ? $status : 'Disabled';
                if ($item['recurrence'] !== 'daily') {
                    $item['runtime_status'] .= ' · ' . ScheduleRule::describe($item['recurrence']);
                }
            }
            unset($item);
            return ['status' => 200, 'body' => $owner + ['items' => array_map(self::scheduleOut(...), $items),
                'game_date' => $today === null ? null : WorldManager::dateForDay($today),
                'max' => NpcSchedule::MAX_PER_CHARACTER, 'skyrim' => $rows,
                'availability' => SkyrimRoutines::availability($items, $rows, !empty($native['truncated']), $today)]];
        }
        $result = match (true) {
            $write === null => NpcSchedule::read($path['playthrough_id'], $path['character_id'], $path['schedule_id']),
            $path['schedule_id'] === null && isset($write['meet_partner_id'])
                => self::createMeetup($path['playthrough_id'], $path['character_id'], $write['fields'], $write['meet_partner_id']),
            $path['schedule_id'] === null => NpcSchedule::create($path['playthrough_id'], $path['character_id'], $write['fields']),
            default => NpcSchedule::update(
                $path['playthrough_id'],
                $path['character_id'],
                $path['schedule_id'],
                $write['fields'],
                $write['expected_revision'],
                $write['rebind_key']
            ),
        };

        if ($result['outcome'] !== NpcSchedule::ACCEPTED) {
            $body = ['error' => $result['reason']];
            if (isset($result['schedule'])) {
                $body['item'] = self::scheduleOut($result['schedule']);
            }
            if (isset($result['destination'])) {
                $body['destination'] = ['location_id' => (string) $result['destination']['location_id']] + $result['destination'];
            }
            if (isset($result['conflict_schedule_id'])) {
                $body['conflict_schedule_id'] = (string) $result['conflict_schedule_id'];
            }
            // A meetup refusal names the NPC it belongs to: this one or the partner.
            if (isset($result['character_id'])) {
                $body['character_id'] = $result['character_id'];
            }

            return ['status' => $result['reason'] === 'not_found' ? 404 : 409, 'body' => $body];
        }
        $body = ['item' => self::scheduleOut($result['schedule'])];
        if ($write === null) {
            return ['status' => 200, 'body' => $body];
        }

        return ['status' => $path['schedule_id'] === null ? 201 : 200, 'body' => $body + ['changed' => $result['changed']]];
    }

    /**
     * Creates a meetup between this NPC and another from one editor form, as the player's own (origin author).
     *
     * Both halves get the form's place, arrival, duration and once: date.
     * This NPC keeps the form's name and travel; the partner is named
     * "Meet {this NPC}" and takes the walk from its previous stop when a known
     * route fits, else the form's travel. The answer is this NPC's row, or the
     * first refusal with the character_id it belongs to.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a value is refused, or the form also sets a meeting.
     */
    private static function createMeetup(string $playthroughId, int $characterId, array $fields, int $partnerId): array
    {
        if (($fields['meeting'] ?? null) !== null) {
            throw new InvalidArgumentException('A meetup with another NPC takes no meeting value.');
        }
        unset($fields['meeting']);
        $name = Npc::findByCharacterId($characterId)?->getCanonicalName();
        $partnerFields = ['name' => mb_substr('Meet ' . (is_string($name) && trim($name) !== '' ? trim($name) : "NPC #{$characterId}"), 0,
            NpcSchedule::NAME_MAX_LENGTH)] + $fields;
        $route = (new ScheduleTravel())->fromPrevious(['enabled' => true] + $fields, NpcSchedule::listForCharacter($playthroughId, $partnerId), null);
        if ($route !== null && $route['minutes'] !== null && $route['fits'] === true) {
            $partnerFields['travel_minutes'] = $route['minutes'];
        }
        $result = (new NpcScheduleDAO(Database::getEntityManager()->getConnection()))
            ->writeLinked($playthroughId, $characterId, $fields, $partnerId, $partnerFields, 'author');

        return $result['outcome'] === NpcSchedule::ACCEPTED
            ? ['outcome' => NpcSchedule::ACCEPTED, 'changed' => true, 'schedule' => $result['schedules'][$characterId]]
            : $result;
    }

    /**
     * Writes a schedule with its BIGINTs as decimal text.
     *
     * @param array<string, mixed> $schedule
     * @return array<string, mixed>
     */
    private static function scheduleOut(array $schedule): array
    {
        foreach (['schedule_id', 'revision', 'destination_location_id'] as $key) {
            $schedule[$key] = (string) $schedule[$key];
        }

        return $schedule;
    }

    /**
     * Writes an occurrence for the editor: without its token, and with its BIGINT IDs as decimal text; game times stay numbers, all below 2^53.
     *
     * The token is what commands to the game and reports back carry, so it
     * never leaves the server in an editor answer.
     *
     * @param array<string, mixed> $occurrence
     * @return array<string, mixed>
     */
    public static function occurrenceOut(array $occurrence): array
    {
        unset($occurrence['token']);
        foreach (['occurrence_id', 'schedule_id', 'revision', 'destination_location_id'] as $key) {
            $occurrence[$key] = (string) $occurrence[$key];
        }

        return $occurrence;
    }

    /**
     * Tells whether a text is a positive decimal number without sign or leading zero, at most $max.
     */
    private static function isDecimal(string $text, string $max): bool
    {
        return preg_match(self::DECIMAL_PATTERN, $text) === 1
            && (strlen($text) < strlen($max) || (strlen($text) === strlen($max) && strcmp($text, $max) <= 0));
    }
}
