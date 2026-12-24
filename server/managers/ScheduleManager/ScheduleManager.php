<?php

/** One timetable and one revision-checked change path for all NPC commitments. */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Dao\NpcScheduleDAO;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final class ScheduleManager {
    public const ACTIONS = [
        'create_schedule' => 'Agree to visit or stay somewhere once or repeatedly, or meet the player once.',
        'update_schedule' => 'Change the time, duration, frequency or destination of one plan you manage.',
        'cancel_schedule' => 'Stop one of your own active plans.',
        'resume_schedule' => 'Restart one of your own disabled plans.',
    ];

    // What the timetable says after a meeting with the player was decided.
    private const MEETING_OUTCOME_TEXT = ['met' => ' (the player came)', 'no_show' => ' (the player never came)',
        'npc_missed' => ' (you did not get there)'];
    // The same after a meetup with another NPC was decided.
    private const MEETUP_OUTCOME_TEXT = ['met' => ' (you met)', 'no_show' => ' (they never came)',
        'npc_missed' => ' (you did not get there)'];

    /**
     * Freeze the speaker's revisions and short, turn-local choices. Never accept a database ID from the model.
     * $origin ('dialogue' or 'background') is who would apply a change: a live meetup whose partner does not let it
     * switch the partner's half off is shown locked.
     */
    public static function offer(string $play, int $npc, ConfigManager $config, ?array $snapshot = null, ?int $gamets = null,
        string $origin = 'dialogue'): array {
        $db = Database::getEntityManager()->getConnection();
        $items = (new NpcScheduleDAO($db))->listForCharacter($play, $npc);
        $allowed = $config->isOn(ConfigManager::SCHEDULE_AUTHOR, $npc);
        $rows = SkyrimRoutines::rows($snapshot);
        $choices = [];
        $lines = [];
        $travel = null;
        $today = $gamets === null ? null : WorldManager::calendarDay($gamets);
        if ($today !== null) {
            $lines[] = 'Today ' . WorldManager::dateForDay($today) . ' (' . ScheduleRule::WEEK[$today % 7] . '), tomorrow '
                . WorldManager::dateForDay($today + 1) . ' (' . ScheduleRule::WEEK[($today + 1) % 7] . ').';
        }
        $gates = array_fill_keys(array_keys(self::ACTIONS), false);
        $gates['create_schedule'] = count($items) < NpcScheduleDAO::MAX_PER_CHARACTER;
        $places = $items ? $db->fetchAllKeyValue(
            'SELECT location_id, name FROM core_location WHERE location_id IN (?)
             AND (playthrough_id IS NULL OR playthrough_id = ?)',
            [array_column($items, 'destination_location_id'), $play], [\Doctrine\DBAL\ArrayParameterType::INTEGER]
        ) : [];
        $partners = array_values(array_filter(array_column($items, 'meet_partner_id'), 'is_int'));
        $partnerNames = $partners ? $db->fetchAllKeyValue('SELECT character_id, canonical_name FROM core_npc WHERE character_id IN (?)',
            [$partners], [\Doctrine\DBAL\ArrayParameterType::INTEGER]) : [];
        foreach ($items as $i => $item) {
            $key = 'R' . ($i + 1);
            $editable = $allowed || $item['origin'] !== 'author';
            $place = $places[$item['destination_location_id']] ?? 'unavailable';
            $meeting = ($item['meeting'] ?? null) === NpcScheduleDAO::MEETING_PLAYER;
            // A meetup with another NPC: only cancelling it is offered, and that cancels it for both. Once decided or
            // off it may be updated into an ordinary schedule, freeing its slot (NpcScheduleDAO checks the other half).
            $meetup = ($item['meet_partner_id'] ?? null) !== null;
            $spent = $meetup && (($item['meeting_outcome'] ?? null) !== null || !$item['enabled']);
            if ($editable && $meetup && !$spent && !self::partnerAllows($play, $item, $origin, $config)) {
                $editable = false;
            }
            $partner = $meetup ? ($partnerNames[$item['meet_partner_id']] ?? 'someone') : null;
            $generated = $item['name'] === match (true) {
                $meeting => self::meetingName($place),
                $meetup => mb_substr('Meet ' . $partner, 0, NpcScheduleDAO::NAME_MAX_LENGTH),
                default => ucfirst($item['kind']) . ' at ' . $place,
            };
            if ($editable) {
                $choices[$key] = $item + ['generated_name' => $generated];
                $gates['update_schedule'] = $gates['update_schedule'] || !$meetup || $spent;
                if ($item['enabled'] || !$meetup) {
                    $gates[$item['enabled'] ? 'cancel_schedule' : 'resume_schedule'] = true;
                }
            }
            $frequency = ScheduleRule::describe($item['recurrence']);
            if ($gamets !== null && $item['recurrence'] !== 'daily') {
                $window = ScheduleClock::occurrenceAt($item, $gamets, WorldManager::startOffset());
                if ($window === null) {
                    $frequency .= ' EXPIRED (inactive)';
                    if ($editable) {
                        $choices[$key]['expired'] = true;
                        $frequency .= ' (use update_schedule with a new date to reuse)';
                    }
                } elseif ($item['enabled']) {
                    $frequency .= ' (arrival ' . ScheduleRule::WEEK[$window['day'] % 7] . ' '
                        . WorldManager::dateForDay($window['day']) . ')';
                }
            }
            // The walk from the previous stop, so the speaker can explain a plan that does not fit.
            $route = $item['enabled'] && count($items) > 1
                ? ($travel ??= new ScheduleTravel())->fromPrevious($item, $items, $item['schedule_id']) : null;
            $minute = $item['arrive_minute'];
            $purpose = $generated ? '' : $item['name'] . ' — ';
            $end = $minute + $item['duration_minutes'];
            $lines[] = sprintf('CHIM %s %s %s%s at %s, starts %02d:%02d (%d:%02d %s), ends %02d:%02d%s (%d min%s, allow %d min travel%s)%s%s', $key,
                $item['enabled'] ? $frequency : 'CANCELLED (inactive) ' . $frequency, $purpose,
                match (true) {
                    $meeting => 'meet ' . PlayerName::forDisplay(),
                    $meetup => 'meet ' . $partner,
                    default => $item['kind'],
                }, $place,
                intdiv($minute, 60), $minute % 60, intdiv($minute, 60) % 12 ?: 12, $minute % 60,
                $minute < 720 ? 'AM' : 'PM', intdiv($end % 1440, 60), $end % 60, $end >= 1440 ? ' next day' : '',
                $item['duration_minutes'], $item['kind'] === 'visit' ? ' arrival window' : '',
                $item['travel_minutes'], $route === null ? '' : '; ' . rtrim(ScheduleTravel::describe($route), '.'),
                $editable ? ($meetup ? ' agreed with ' . $partner . ($spent ? ', over (update_schedule reuses it)' : ', cancel only') : '') : ' locked',
                match (true) {
                    $meeting => self::MEETING_OUTCOME_TEXT[$item['meeting_outcome'] ?? ''] ?? '',
                    $meetup => self::MEETUP_OUTCOME_TEXT[$item['meeting_outcome'] ?? ''] ?? '',
                    default => '',
                });
        }
        if ($items) {
            array_unshift($lines, 'These are your actual commitments. The times and status below supersede earlier dialogue, thoughts, '
                . 'diaries and goals. Recall the purpose, place and exact hours when asked, even at home or work. '
                . 'Inactive plans are no longer due. Do not assume who arranged a plan. Keep internal labels out of speech.');
        }
        $availability = SkyrimRoutines::availability($items, $rows, !empty($snapshot['truncated']), $today);
        // Active and timed packages take precedence when the prompt budget is smaller than the actor's list.
        $ordered = $rows;
        usort($ordered, static fn (array $a, array $b): int => $b['active'] <=> $a['active']);
        if ($rows) {
            $lines[] = 'Skyrim routines are read-only. Conditional packages may change. Respect sleep, meals, work and quests. '
                . 'Suggest a different time for conflicts. Sandbox is flexible. Unknown time does not mean free.';
            foreach (array_slice($ordered, 0, 10) as $row) {
                $lines[] = 'Skyrim ' . $row['label'] . ' · ' . $row['detail'];
            }
        }
        $lines[] = $availability;
        return ['gamets' => $gamets, 'choices' => $choices, 'gates' => $gates, 'lines' => $lines, 'items' => $items, 'skyrim' => $rows];
    }

    /**
     * Tells whether a meetup's partner lets $origin switch its enabled half off along with this one: its switch for
     * $origin, and its switch for player-made schedules when its half is one. No enabled half leaves nothing to switch.
     *
     * @param array<string, mixed> $schedule A meetup row as NpcScheduleDAO returns it.
     */
    private static function partnerAllows(string $play, array $schedule, string $origin, ConfigManager $config): bool {
        $partner = (int) $schedule['meet_partner_id'];
        $half = Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT origin FROM core_npc_schedule WHERE playthrough_id = ? AND character_id = ? AND meet_link = ? AND enabled LIMIT 1',
            [$play, $partner, $schedule['meet_link']]
        );
        if ($half === false) {
            return true;
        }
        $switch = $origin === 'background' ? ConfigManager::SCHEDULE_BACKGROUND : ConfigManager::SCHEDULE_DIALOGUE;
        $permissions = $config->valuesForCharacterNow($partner, ConfigManager::SCHEDULE_AUTHOR, $switch);
        return $permissions[$switch] && ($half !== 'author' || $permissions[ConfigManager::SCHEDULE_AUTHOR]);
    }

    /** The name a meeting with the player gets when the speaker gives no purpose; offer() recognises it as generated. */
    private static function meetingName(string $place): string {
        return mb_substr('Meet ' . PlayerName::forDisplay() . ' at ' . $place, 0, NpcScheduleDAO::NAME_MAX_LENGTH);
    }

    /** Only one matching named place is safe. The DAO separately validates its marker and stable identity. */
    private static function place(string $play, string $name): ?int {
        $ids = Database::getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT location_id FROM core_location WHERE regexp_replace(lower(name), '^the ', '') = regexp_replace(lower(?), '^the ', '')
             AND (kind IN ('game','curated') AND playthrough_id IS NULL OR kind = 'player' AND playthrough_id = ?) LIMIT 2",
            [$name, $play]
        );
        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /** Bind a candidate to an offered routine and validate its full travel and activity window. */
    public static function propose(string $action, ?string $item, array $offer, string $play): ?array {
        if (in_array($action, ['cancel_schedule', 'resume_schedule'], true) && trim($item ?? '') === ''
            && count($offer['items']) === 1 && isset($offer['choices']['R1'])) {
            $item = 'R1';
        }
        if (!isset(self::ACTIONS[$action]) || !($offer['gates'][$action] ?? false) || $item === null || strlen($item) > 320 || preg_match('/[\x00-\x1F\x7F]/', $item)) {
            return null;
        }
        $parts = array_map('trim', explode('|', $item));
        $key = strtoupper($parts[0]);
        $old = $offer['choices'][$key] ?? null;
        $create = $action === 'create_schedule';
        if ($create ? $key !== 'NEW' : !$old) {
            return null;
        }
        // A meetup with another NPC is agreed by both: it is only ever cancelled here, which cancels it for both (NpcScheduleDAO),
        // or, once decided or off, updated into an ordinary schedule.
        $reuse = ($old['meet_link'] ?? null) !== null && $action === 'update_schedule'
            && (($old['meeting_outcome'] ?? null) !== null || !$old['enabled']);
        if (($old['meet_link'] ?? null) !== null && $action !== 'cancel_schedule' && !$reuse) {
            return null;
        }
        $fields = $old ? array_intersect_key($old, array_flip(['name','kind','destination_location_id','arrive_minute',
            'duration_minutes','travel_minutes','enabled','recurrence','meeting'])) : [];
        if ($create || $action === 'update_schedule') {
            if (!in_array(count($parts), [5, 6, 7], true) || !in_array($parts[1], ['stay', 'visit', 'meet'], true)
                || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $parts[3], $time)
                || !preg_match('/^[1-9]\d{0,3}$/D', $parts[4]) || (int) $parts[4] > 1440
                || !($place = self::place($play, $parts[2]))) {
                return null;
            }
            // A misplaced frequency must not silently create a daily appointment.
            if (count($parts) === 6 && in_array(strtolower($parts[5]), ['once', 'today', 'tomorrow', 'weekly', 'monthly'], true)) {
                return null;
            }
            $rule = isset($parts[6]) ? strtolower($parts[6]) : ($old['recurrence'] ?? 'daily');
            // Resolve relative dates when the promise is made, never when the receipt is replayed.
            if (isset($offer['gamets'])) {
                $today = WorldManager::calendarDay($offer['gamets']);
                if (in_array($rule, ['once:today', 'once:tomorrow'], true)) {
                    $rule = 'once:' . WorldManager::dateForDay($today + (int) ($rule === 'once:tomorrow'));
                } elseif (preg_match('/^every:[1-9]\d{0,2}$/D', $rule)) {
                    $rule .= ':' . WorldManager::dateForDay($today);
                }
            }
            try {
                ScheduleRule::parse($rule);
            } catch (InvalidArgumentException) {
                return null;
            }
            // A meeting with the player, new or kept from the plan it changes, is always a Stay on one date.
            $meeting = $parts[1] === 'meet' || ($old['meeting'] ?? null) === NpcScheduleDAO::MEETING_PLAYER;
            if ($meeting && !str_starts_with($rule, 'once:')) {
                return null;
            }
            // The activity stays with the commitment when only its time or destination changes.
            $purpose = $parts[5] ?? '';
            if ($purpose !== '' && preg_match('/\A[\p{L}\p{M}\p{N} \x27’&,-]{1,80}\z/u', $purpose) !== 1) {
                return null;
            }
            if ($old && empty($old['generated_name']) && ($purpose === '' || empty($old['expired']))) {
                $purpose = $old['name'];
            }
            $fields = [
                'name' => $purpose !== '' ? $purpose
                    : ($meeting ? self::meetingName($parts[2]) : mb_substr(ucfirst($parts[1]) . ' at ' . $parts[2], 0, NpcScheduleDAO::NAME_MAX_LENGTH)),
                'kind' => $meeting ? 'stay' : $parts[1], 'destination_location_id' => $place,
                'arrive_minute' => (int) $time[1] * 60 + (int) $time[2],
                'duration_minutes' => (int) $parts[4], 'travel_minutes' => $old['travel_minutes'] ?? 30,
                'recurrence' => $rule, 'enabled' => $old['enabled'] ?? true,
            ];
            if ($meeting) {
                $fields['meeting'] = NpcScheduleDAO::MEETING_PLAYER;
            } elseif ($reuse) {
                $fields['meeting'] = null;
            }
        } else {
            $enable = $action === 'resume_schedule';
            if ($old['enabled'] === $enable) {
                return null;
            }
            // Decisions may select resume while the speaker repeats the full plan. Never apply edits as a restart.
            if (count($parts) !== 1) {
                $minute = $old['arrive_minute'];
                $kind = $parts[1] === 'meet' && ($old['meeting'] ?? null) === NpcScheduleDAO::MEETING_PLAYER ? 'stay' : $parts[1];
                if (!$enable || !in_array(count($parts), [5, 6], true) || $kind !== $old['kind']
                    || $parts[3] !== sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60)
                    || $parts[4] !== (string) $old['duration_minutes'] || ($parts[5] ?? $old['name']) !== $old['name']
                    || self::place($play, $parts[2]) !== $old['destination_location_id']) {
                    return null;
                }
            }
            $fields['enabled'] = $enable;
        }
        if ($fields['enabled'] && isset($offer['gamets']) && str_starts_with($fields['recurrence'] ?? '', 'once:')
            && ScheduleClock::occurrenceAt($fields, $offer['gamets'], WorldManager::startOffset()) === null) {
            return null;
        }
        // NPC-authored travel follows the walk from the previous stop. A trip that cannot fit is not agreed to.
        // Without a known route the stored travel time stays; it is never stored from the route on its own.
        // A known walk on to the next stop must also still fit after this one ends.
        if ($fields['enabled'] && $action !== 'cancel_schedule') {
            $travel = new ScheduleTravel();
            $route = $travel->fromPrevious($fields, $offer['items'], $old['schedule_id'] ?? null);
            if ($route !== null && $route['minutes'] !== null) {
                if (!$route['fits']) {
                    return null;
                }
                $fields['travel_minutes'] = $route['minutes'];
            }
            if (($travel->toNext($fields, $offer['items'], $old['schedule_id'] ?? null)['fits'] ?? null) === false) {
                return null;
            }
        }
        foreach ($offer['items'] as $other) {
            if ($fields['enabled'] && $other['enabled'] && $other['schedule_id'] !== ($old['schedule_id'] ?? null)
                && ScheduleClock::overlaps($fields, $other)) {
                return null;
            }
        }
        $dao = new NpcScheduleDAO(Database::getEntityManager()->getConnection());
        $destination = $dao->destination($play, $fields['destination_location_id']);
        if ($action !== 'cancel_schedule' && $destination === null) {
            return null;
        }
        if ($fields['travel_minutes'] + $fields['duration_minutes'] > 1440
            || SkyrimRoutines::conflict($fields, $offer['skyrim'], true) !== '') {
            return null;
        }
        return ['id' => $old['schedule_id'] ?? null, 'revision' => $old['revision'] ?? null,
            'destination_key' => $destination['key'] ?? null, 'fields' => $fields];
    }

    /**
     * Both entry points hold a current playthrough fence before taking the character lock. Cancelling a meetup with
     * another NPC also takes the partner's lock, lowest ID first, and switches the partner's half off too.
     */
    public static function apply(string $play, int $npc, array $proposal, string $origin, ConfigManager $config): void {
        $dao = new NpcScheduleDAO(Database::getEntityManager()->getConnection());
        if (!in_array($origin, ['dialogue', 'background'], true)) {
            return;
        }
        $dao->lockForChange($play, $npc, $proposal['id']);
        $permissions = $config->valuesForCharacterNow($npc, ConfigManager::SCHEDULE_AUTHOR, ConfigManager::SCHEDULE_DIALOGUE,
            ConfigManager::SCHEDULE_BACKGROUND);
        if (!$permissions[$origin === 'dialogue' ? ConfigManager::SCHEDULE_DIALOGUE : ConfigManager::SCHEDULE_BACKGROUND]) {
            return;
        }
        $id = $proposal['id'];
        if ($id !== null) {
            $current = $dao->read($play, $npc, $id)['schedule'] ?? null;
            if (!$current || ($current['origin'] === 'author' && !$permissions[ConfigManager::SCHEDULE_AUTHOR])) {
                return;
            }
            // Switching a meetup off switches the partner's half off too (NpcScheduleDAO): the partner must allow it.
            if ($current['enabled'] && !$proposal['fields']['enabled'] && ($current['meet_link'] ?? null) !== null
                && !self::partnerAllows($play, $current, $origin, $config)) {
                return;
            }
        }
        if ($proposal['fields']['enabled'] || $proposal['destination_key'] !== null) {
            $destination = $dao->destination($play, $proposal['fields']['destination_location_id']);
            if (!$destination || $destination['key'] !== ($proposal['destination_key'] ?? null)) {
                return;
            }
        }
        $dao->write($play, $npc, $id, $proposal['fields'], $proposal['revision'], null, $origin);
    }
}
