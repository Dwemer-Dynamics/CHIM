<?php

/**
 * Reads the game record Gameplay Dynamic Oghma learns from, and writes its rows, contact days and cursors.
 *
 * Gameplay rows live in core_oghma_update with source 'gameplay' and a kind
 * (knows, fact, spread or renew). Every write here is a plain insert or a cursor move;
 * the worker runs a batch of them inside one short database-only transaction
 * that holds the active playthrough (PlaythroughDAO::withActivePlaythrough()),
 * so a load cannot rewind in the middle of it. Rows are never edited, with
 * two exceptions: a suppression, and the rumor judge's one verdict
 * (judgeHappening()), which sets a rumor's status, expiry, severity and
 * verdict once.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class OghmaGameplayDAO
{
    public const KIND_KNOWS = 'knows';
    public const KIND_FACT = 'fact';
    public const KIND_SPREAD = 'spread';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PENDING = 'pending';
    private const GAME_DAY = 10000000;
    // The SQL condition of a rumor the judge has not decided yet; it matches core_oghma_update_unjudged_idx.
    private const UNJUDGED = "f.gameplay_kind = 'fact' AND f.status IN ('pending', 'active') AND jsonb_exists(f.provenance, 'severity') "
        . "AND NOT jsonb_exists(f.provenance, 'judge')";

    // The event types the rules read; any other event is read only for its party.
    public const EVENT_TYPES = ['dialogue', 'menu_dialogue', 'bgl.conversation', 'npc.action', 'player.action', 'location', 'book.read'];
    // A line still waiting to be spoken holds the cursor this long (real time); an older one is passed over.
    private const PENDING_HOLD_SECONDS = 600;

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the playthrough's cursors, creating them at zero, and locks them until the transaction ends.
     *
     * @return array{last_event_id: int, last_milestone_id: int, last_bgl_encounter_id: int,
     *     last_bgl_letter_id: int, last_party: list<int>}
     */
    public static function lockState(string $playthroughId): array
    {
        $connection = self::connection();
        $connection->executeStatement(
            'INSERT INTO core_oghma_gameplay_state (playthrough_id) VALUES (:playthrough) ON CONFLICT (playthrough_id) DO NOTHING',
            ['playthrough' => $playthroughId]
        );
        $row = $connection->fetchAssociative(
            'SELECT last_event_id, last_milestone_id, last_bgl_encounter_id, last_bgl_letter_id, last_party '
            . 'FROM core_oghma_gameplay_state WHERE playthrough_id = :playthrough FOR UPDATE',
            ['playthrough' => $playthroughId]
        );

        return [
            'last_event_id' => (int) ($row['last_event_id'] ?? 0),
            'last_milestone_id' => (int) ($row['last_milestone_id'] ?? 0),
            'last_bgl_encounter_id' => (int) ($row['last_bgl_encounter_id'] ?? 0),
            'last_bgl_letter_id' => (int) ($row['last_bgl_letter_id'] ?? 0),
            'last_party' => array_values(array_filter(array_map('intval', self::jsonIds($row['last_party'] ?? null)), static fn (int $id): bool => $id > 0)),
        ];
    }

    /**
     * Moves the playthrough's cursors.
     *
     * @param array{last_event_id: int, last_milestone_id: int, last_bgl_encounter_id: int,
     *     last_bgl_letter_id: int, last_party: list<int>} $state
     */
    public static function saveState(string $playthroughId, array $state): void
    {
        self::connection()->executeStatement(
            'UPDATE core_oghma_gameplay_state SET last_event_id = :event, last_milestone_id = :milestone, '
            . 'last_bgl_encounter_id = :encounter, last_bgl_letter_id = :letter, '
            . 'last_party = CAST(:party AS jsonb), updated_at = CURRENT_TIMESTAMP WHERE playthrough_id = :playthrough',
            [
                'playthrough' => $playthroughId,
                'event' => $state['last_event_id'],
                'milestone' => $state['last_milestone_id'],
                'encounter' => $state['last_bgl_encounter_id'],
                'letter' => $state['last_bgl_letter_id'],
                'party' => json_encode(array_values($state['last_party']), JSON_THROW_ON_ERROR),
            ]
        );
    }

    /**
     * Moves the playthrough's cursors past everything recorded so far, so play while Gameplay Dynamic Oghma is off is never learned later.
     *
     * The remembered party becomes the one of the latest event the worker reads, so a follower who joined or left meanwhile is
     * not reported later. Cursors only move forward, and an unchanged row is not rewritten.
     */
    public static function skipToLatest(string $playthroughId): void
    {
        self::connection()->executeStatement(
            'INSERT INTO core_oghma_gameplay_state AS s (playthrough_id, last_event_id, last_milestone_id, '
            . 'last_bgl_encounter_id, last_bgl_letter_id, last_party) SELECT :playthrough, '
            . '(SELECT COALESCE(MAX(id), 0) FROM core_context_event WHERE playthrough_id = :playthrough), '
            . '(SELECT COALESCE(MAX(milestone_id), 0) FROM core_game_milestone WHERE playthrough_id = :playthrough), '
            . '(SELECT COALESCE(MAX(encounter_id), 0) FROM core_bgl_encounter WHERE playthrough_id = :playthrough), '
            . '(SELECT COALESCE(MAX(id), 0) FROM core_bgl_letter WHERE playthrough_id = :playthrough), '
            . "(SELECT COALESCE(jsonb_agg(DISTINCT (m.value->>'character_id')::int ORDER BY (m.value->>'character_id')::int), '[]'::jsonb) "
            . 'FROM (SELECT e.party FROM core_context_event e WHERE e.playthrough_id = :playthrough '
            . "AND e.event_type NOT LIKE 'bgl.%' AND " . self::eventFilter('e') . ' ORDER BY e.id DESC LIMIT 1) latest '
            . "CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(latest.party) = 'array' THEN latest.party ELSE '[]'::jsonb END) m "
            . "WHERE jsonb_typeof(m.value->'character_id') = 'number' AND (m.value->>'character_id')::int > 0 "
            . "AND COALESCE(m.value->>'player', 'false') <> 'true') "
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET last_party = EXCLUDED.last_party, '
            . 'last_event_id = GREATEST(s.last_event_id, EXCLUDED.last_event_id), '
            . 'last_milestone_id = GREATEST(s.last_milestone_id, EXCLUDED.last_milestone_id), '
            . 'last_bgl_encounter_id = GREATEST(s.last_bgl_encounter_id, EXCLUDED.last_bgl_encounter_id), '
            . 'last_bgl_letter_id = GREATEST(s.last_bgl_letter_id, EXCLUDED.last_bgl_letter_id), updated_at = CURRENT_TIMESTAMP '
            . 'WHERE s.last_event_id < EXCLUDED.last_event_id OR s.last_milestone_id < EXCLUDED.last_milestone_id '
            . 'OR s.last_bgl_encounter_id < EXCLUDED.last_bgl_encounter_id OR s.last_bgl_letter_id < EXCLUDED.last_bgl_letter_id '
            . 'OR s.last_party IS DISTINCT FROM EXCLUDED.last_party',
            ['playthrough' => $playthroughId]
        );
    }

    /**
     * Returns the Background Life fights after $afterId, oldest first, stopping before one still being resolved.
     *
     * A fight still pending holds the cursor until it is two game days older than $nowGamets; then it is passed over.
     * A failed fight is returned as such and only moves the cursor.
     *
     * @return list<array{id: int, gamets: int, state: string, result: ?string, winning_side: ?string, initiator: int, target: int,
     *     participants: list<array{character_id: int, side: string, outcome: ?string}>}>
     */
    public static function fightsAfter(string $playthroughId, int $afterId, int $nowGamets, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT e.encounter_id, e.gamets, e.state, e.result, e.winning_side, e.initiator_character_id, e.target_character_id, '
            . "(SELECT json_agg(json_build_object('character_id', p.character_id, 'side', p.side, 'outcome', p.applied_outcome) ORDER BY p.participant_id) "
            . 'FROM core_bgl_encounter_participant p WHERE p.encounter_id = e.encounter_id) AS participants '
            . 'FROM core_bgl_encounter e WHERE e.playthrough_id = :playthrough AND e.encounter_id > :after ORDER BY e.encounter_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'after' => $afterId, 'limit' => $limit]
        );
        $fights = [];
        foreach ($rows as $row) {
            $state = (string) $row['state'];
            $final = in_array($state, ['applied', 'loot_pending', 'complete', 'failed'], true);
            if (!$final && (int) $row['gamets'] > $nowGamets - 2 * self::GAME_DAY) {
                break;
            }
            $participants = [];
            foreach (self::jsonList($row['participants']) as $participant) {
                $participants[] = [
                    'character_id' => (int) ($participant['character_id'] ?? 0),
                    'side' => (string) ($participant['side'] ?? ''),
                    'outcome' => isset($participant['outcome']) ? (string) $participant['outcome'] : null,
                ];
            }
            $fights[] = [
                'id' => (int) $row['encounter_id'],
                'gamets' => (int) $row['gamets'],
                'state' => $final ? $state : 'abandoned',
                'result' => $row['result'] === null ? null : (string) $row['result'],
                'winning_side' => $row['winning_side'] === null ? null : (string) $row['winning_side'],
                'initiator' => (int) $row['initiator_character_id'],
                'target' => (int) $row['target_character_id'],
                'participants' => $participants,
            ];
        }

        return $fights;
    }

    /**
     * Returns the Background Life letters after $afterId between two NPCs, oldest first, stopping before one not yet delivered.
     *
     * A letter still stored holds the cursor until it is two game days older than $nowGamets; then it is passed over.
     *
     * @return list<array{id: int, gamets: int, author: ?int, recipient: ?int, delivered: bool}>
     */
    public static function lettersAfter(string $playthroughId, int $afterId, int $nowGamets, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT id, gamets, author_character_id, recipient_character_id, delivery FROM core_bgl_letter '
            . 'WHERE playthrough_id = :playthrough AND id > :after ORDER BY id LIMIT :limit',
            ['playthrough' => $playthroughId, 'after' => $afterId, 'limit' => $limit]
        );
        $letters = [];
        foreach ($rows as $row) {
            $delivered = (string) $row['delivery'] !== 'stored';
            if (!$delivered && (int) $row['gamets'] > $nowGamets - 2 * self::GAME_DAY) {
                break;
            }
            $letters[] = [
                'id' => (int) $row['id'],
                'gamets' => (int) $row['gamets'],
                'author' => $row['author_character_id'] === null ? null : (int) $row['author_character_id'],
                'recipient' => $row['recipient_character_id'] === null ? null : (int) $row['recipient_character_id'],
                'delivered' => $delivered,
            ];
        }

        return $letters;
    }

    /**
     * Returns a stored book's title and text, or null when there is no such book.
     *
     * @return array{title: string, content: string}|null
     */
    public static function book(int $bookId): ?array
    {
        $row = self::connection()->fetchAssociative('SELECT title, content FROM core_book WHERE id = :id', ['id' => $bookId]);

        return $row === false ? null : ['title' => (string) $row['title'], 'content' => (string) $row['content']];
    }

    /**
     * Tells whether the playthrough had an event at this location before the given event.
     */
    public static function visitedBefore(string $playthroughId, int $locationId, int $eventId): bool
    {
        return self::connection()->fetchOne(
            'SELECT 1 FROM core_context_event WHERE playthrough_id = :playthrough AND location_id = :location AND id < :event LIMIT 1',
            ['playthrough' => $playthroughId, 'location' => $locationId, 'event' => $eventId]
        ) !== false;
    }

    /**
     * Counts, up to $cap, the events and deaths after the playthrough's cursors.
     */
    public static function pendingCount(string $playthroughId, int $cap): int
    {
        $value = self::connection()->fetchOne(
            'SELECT (SELECT COUNT(*) FROM (SELECT 1 FROM core_context_event e WHERE e.playthrough_id = :playthrough '
            . 'AND e.id > COALESCE(s.last_event_id, 0) AND ' . self::eventFilter('e') . ' LIMIT :cap) a) '
            . "+ (SELECT COUNT(*) FROM (SELECT 1 FROM core_game_milestone m WHERE m.playthrough_id = :playthrough AND m.kind IN ('actor_death', 'hold_jarl', 'hold_owner') "
            . 'AND m.milestone_id > COALESCE(s.last_milestone_id, 0) LIMIT :cap) b) '
            . 'FROM (SELECT 1) one LEFT JOIN core_oghma_gameplay_state s ON s.playthrough_id = :playthrough',
            ['playthrough' => $playthroughId, 'cap' => $cap]
        );

        return min($cap, (int) $value);
    }

    /**
     * Returns the events after $afterId the rules read, oldest first, stopping before a line still waiting to be spoken.
     *
     * Lines that were cancelled are returned too, so the cursor passes them; the worker skips them.
     *
     * @return list<array{id: int, event_type: string, gamets: int, gametm: int, dialogue_status: ?string,
     *     characters_present: list<array<string, mixed>>, party: list<array<string, mixed>>, location_id: ?int,
     *     payload: array<string, mixed>}>
     */
    public static function eventsAfter(string $playthroughId, int $afterId, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT e.id, e.event_type, e.gamets, e.gametm, e.dialogue_status, e.characters_present, e.party, e.location_id, e.payload, '
            . "(e.dialogue_status = 'pending' AND e.recorded_at > CURRENT_TIMESTAMP - make_interval(secs => :hold)) AS waiting "
            . 'FROM core_context_event e WHERE e.playthrough_id = :playthrough AND e.id > :after AND ' . self::eventFilter('e')
            . ' ORDER BY e.id LIMIT :limit',
            ['playthrough' => $playthroughId, 'after' => $afterId, 'limit' => $limit, 'hold' => self::PENDING_HOLD_SECONDS]
        );
        $events = [];
        foreach ($rows as $row) {
            if ((bool) $row['waiting']) {
                break;
            }
            $events[] = [
                'id' => (int) $row['id'],
                'event_type' => (string) $row['event_type'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'dialogue_status' => $row['dialogue_status'] === null ? null : (string) $row['dialogue_status'],
                'characters_present' => self::jsonList($row['characters_present']),
                'party' => self::jsonList($row['party']),
                'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'],
                'payload' => self::jsonObject($row['payload']),
            ];
        }

        return $events;
    }

    /**
     * Returns the milestones after $afterId the rules read, oldest first: reported deaths, with the topic of the
     * victim's article, and the changes of a hold's Jarl or side.
     *
     * A death of a base record without an article has topic null. A Jarl or side change carries its hold (plugin,
     * form ID, editor ID), the side (stage) or the Jarl (aliases), whether the game reported it as it happened (live)
     * or found it in a load snapshot, and the hold's previous record of the same kind (null for its first).
     *
     * @return list<array{milestone_id: int, kind: string, gamets: int, gametm: int, topic: ?string, live: bool, plugin: string,
     *     form_id: string, editor_id: ?string, stage: ?int, aliases: array<string, mixed>, previous: ?array{stage: ?int, aliases: array<string, mixed>}}>
     */
    public static function milestonesAfter(string $playthroughId, int $afterId, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT m.milestone_id, m.kind, m.gamets, m.gametm, m.detected_by, m.subject_plugin, m.subject_form_id, m.subject_editor_id, m.stage, m.aliases, '
            . "CASE WHEN m.kind = 'actor_death' THEN (SELECT s.topic FROM core_game_files p "
            . 'JOIN core_oghma_subject s ON s.plugin = p.canonical_name AND right(upper(s.formid), 6) = m.subject_form_id '
            . 'WHERE lower(p.reported_name) = lower(m.subject_plugin) ORDER BY s.topic LIMIT 1) END AS topic, '
            . 'b.milestone_id AS previous_id, b.stage AS previous_stage, b.aliases AS previous_aliases '
            . 'FROM core_game_milestone m LEFT JOIN LATERAL (SELECT o.milestone_id, o.stage, o.aliases FROM core_game_milestone o '
            . "WHERE m.kind <> 'actor_death' AND o.playthrough_id = m.playthrough_id AND o.kind = m.kind AND lower(o.subject_plugin) = lower(m.subject_plugin) "
            . 'AND o.subject_form_id = m.subject_form_id AND o.milestone_id < m.milestone_id ORDER BY o.milestone_id DESC LIMIT 1) b ON true '
            . "WHERE m.playthrough_id = :playthrough AND m.kind IN ('actor_death', 'hold_jarl', 'hold_owner') "
            . 'AND m.milestone_id > :after ORDER BY m.milestone_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'after' => $afterId, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => [
            'milestone_id' => (int) $row['milestone_id'],
            'kind' => (string) $row['kind'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'topic' => $row['topic'] === null ? null : (string) $row['topic'],
            'live' => $row['detected_by'] === 'live',
            'plugin' => (string) $row['subject_plugin'],
            'form_id' => (string) $row['subject_form_id'],
            'editor_id' => $row['subject_editor_id'] === null ? null : (string) $row['subject_editor_id'],
            'stage' => $row['stage'] === null ? null : (int) $row['stage'],
            'aliases' => self::jsonObject($row['aliases']),
            'previous' => $row['previous_id'] === null ? null : [
                'stage' => $row['previous_stage'] === null ? null : (int) $row['previous_stage'],
                'aliases' => self::jsonObject($row['previous_aliases']),
            ],
        ], $rows);
    }

    /**
     * Tells whether a rumor with this renew key was written since a game time, whatever its status.
     */
    public static function hasRumorSince(string $playthroughId, string $renewKey, int $sinceGamets): bool
    {
        return self::connection()->fetchOne(
            "SELECT 1 FROM core_oghma_update f WHERE f.playthrough_id = :playthrough AND f.gameplay_kind = 'fact' AND jsonb_exists(f.provenance, 'renew_key') "
            . "AND (f.provenance ->> 'renew_key') = :key AND f.gamets >= :since LIMIT 1",
            ['playthrough' => $playthroughId, 'key' => $renewKey, 'since' => $sinceGamets]
        ) !== false;
    }

    /**
     * Returns the deaths (killed or died events) at one place between a game time and an event, oldest first, at most
     * $limit: each with its event ID and whether the player killed.
     *
     * @return list<array{id: int, by_player: bool}>
     */
    public static function deathsAt(string $playthroughId, int $locationId, int $fromGamets, int $toEventId, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT e.id, e.event_type = 'player.action' AND e.payload ->> 'action' = 'killed' AS by_player FROM core_context_event e "
            . "WHERE e.playthrough_id = :playthrough AND e.location_id = :location AND e.event_type IN ('player.action', 'npc.action') "
            . "AND e.payload ->> 'action' IN ('killed', 'died') AND e.gamets >= :from AND e.id <= :to ORDER BY e.id LIMIT :limit",
            ['playthrough' => $playthroughId, 'location' => $locationId, 'from' => $fromGamets, 'to' => $toEventId, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'by_player' => (bool) $row['by_player']], $rows);
    }

    /**
     * Returns each NPC's stored name and the topics of its own articles (sorted), by character ID.
     *
     * @param list<int> $characterIds
     * @return array<int, array{name: string, topics: list<string>}>
     */
    public static function npcs(array $characterIds): array
    {
        $characterIds = array_values(array_unique(array_filter($characterIds, static fn (int $id): bool => $id > 0)));
        if ($characterIds === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT n.character_id, n.canonical_name, (SELECT string_agg(DISTINCT s.topic, \',\' ORDER BY s.topic) FROM core_npc_actor a '
            . 'JOIN core_oghma_subject s ON s.plugin = a.base_plugin AND s.formid = a.base_formid WHERE a.character_id = n.character_id) AS topics '
            . 'FROM core_npc n WHERE n.character_id IN (:ids)',
            ['ids' => $characterIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $npcs = [];
        foreach ($rows as $row) {
            $npcs[(int) $row['character_id']] = [
                'name' => (string) $row['canonical_name'],
                'topics' => $row['topics'] === null ? [] : explode(',', (string) $row['topics']),
            ];
        }

        return $npcs;
    }

    /**
     * Returns the characters whose base records an article is about, by topic.
     *
     * @param list<string> $topics
     * @return array<string, list<int>>
     */
    public static function charactersForTopics(array $topics): array
    {
        if ($topics === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT DISTINCT s.topic, a.character_id FROM core_oghma_subject s '
            . 'JOIN core_npc_actor a ON a.base_plugin = s.plugin AND a.base_formid = s.formid WHERE s.topic IN (:topics) ORDER BY 1, 2',
            ['topics' => array_values(array_unique($topics))],
            ['topics' => ArrayParameterType::STRING]
        );
        $byTopic = [];
        foreach ($rows as $row) {
            $byTopic[(string) $row['topic']][] = (int) $row['character_id'];
        }

        return $byTopic;
    }

    /**
     * Returns each location's name and its hold's name (null outside a hold), by location ID.
     *
     * @param list<int> $locationIds
     * @return array<int, array{name: string, hold: ?string}>
     */
    public static function places(array $locationIds): array
    {
        $locationIds = array_values(array_unique($locationIds));
        if ($locationIds === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT l.location_id, l.name, h.name AS hold FROM core_location l '
            . 'LEFT JOIN core_location h ON h.location_id = l.hold_location_id WHERE l.location_id IN (:ids)',
            ['ids' => $locationIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $places = [];
        foreach ($rows as $row) {
            $places[(int) $row['location_id']] = ['name' => (string) $row['name'], 'hold' => $row['hold'] === null ? null : (string) $row['hold']];
        }

        return $places;
    }

    /**
     * Records that two NPCs had a contact of this kind on this game day; true when the day is new.
     */
    public static function addContact(string $playthroughId, int $a, int $b, string $kind, int $gameDay, int $eventId): bool
    {
        return self::connection()->executeStatement(
            'INSERT INTO core_oghma_gameplay_contact (playthrough_id, a_character_id, b_character_id, kind, game_day, source_event_id) '
            . 'VALUES (:playthrough, :a, :b, :kind, :day, :event) ON CONFLICT DO NOTHING',
            ['playthrough' => $playthroughId, 'a' => min($a, $b), 'b' => max($a, $b), 'kind' => $kind, 'day' => $gameDay, 'event' => $eventId]
        ) === 1;
    }

    /**
     * Counts the game days on which two NPCs had a contact of this kind.
     */
    public static function contactDays(string $playthroughId, int $a, int $b, string $kind): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT COUNT(*) FROM core_oghma_gameplay_contact WHERE playthrough_id = :playthrough AND a_character_id = :a '
            . 'AND b_character_id = :b AND kind = :kind',
            ['playthrough' => $playthroughId, 'a' => min($a, $b), 'b' => max($a, $b), 'kind' => $kind]
        );
    }

    /**
     * Returns the gameplay name tags already on each level of an article, active or suppressed.
     *
     * @return array{basic: list<string>, advanced: list<string>}
     */
    public static function knownTags(string $playthroughId, string $topic): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT basic_tags, advanced_tags FROM core_oghma_update WHERE playthrough_id = :playthrough AND gameplay_kind = 'knows' "
            . 'AND topic = :topic',
            ['playthrough' => $playthroughId, 'topic' => $topic]
        );
        $tags = ['basic' => [], 'advanced' => []];
        foreach ($rows as $row) {
            foreach (['basic', 'advanced'] as $level) {
                if ($row[$level . '_tags'] !== null) {
                    $tags[$level][] = (string) $row[$level . '_tags'];
                }
            }
        }

        return $tags;
    }

    /**
     * Adds one knows edge: a name tag on one level of an article; false when the edge is already stored.
     *
     * @param array<string, mixed> $provenance
     */
    public static function addKnows(string $playthroughId, string $topic, string $level, string $tag, int $gamets, int $gametm, ?int $eventId, array $provenance): bool
    {
        if (!in_array($level, ['basic', 'advanced'], true)) {
            throw new LogicException('A knows edge is basic or advanced.');
        }

        return self::connection()->executeStatement(
            'INSERT INTO core_oghma_update (playthrough_id, gamets, gametm, topic, ' . $level . '_tags, source, gameplay_kind, '
            . "source_event_id, provenance) VALUES (:playthrough, :gamets, :gametm, :topic, :tag, 'gameplay', 'knows', :event, CAST(:provenance AS jsonb)) "
            . 'ON CONFLICT DO NOTHING',
            [
                'playthrough' => $playthroughId, 'gamets' => $gamets, 'gametm' => $gametm, 'topic' => $topic, 'tag' => $tag,
                'event' => $eventId, 'provenance' => json_encode($provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]
        ) === 1;
    }

    /**
     * Adds one fact at the basic level of an article, readable by its audience tags; returns its ID.
     *
     * A rumor carries its expiry; any other fact has none and is read for rumors.max_age_days. A rumor nobody has
     * heard yet waits for the judge as pending.
     *
     * @param array<string, mixed> $provenance
     */
    public static function addFact(
        string $playthroughId,
        string $topic,
        string $text,
        string $audience,
        int $gamets,
        int $gametm,
        ?int $eventId,
        ?int $milestoneId,
        array $provenance,
        ?int $expiresGamets = null,
        string $status = self::STATUS_ACTIVE
    ): int {
        return (int) self::connection()->fetchOne(
            'INSERT INTO core_oghma_update (playthrough_id, milestone_id, gamets, gametm, topic, basic_text, audience_tags, source, '
            . "gameplay_kind, source_event_id, expires_gamets, status, provenance) VALUES (:playthrough, :milestone, :gamets, :gametm, :topic, :text, "
            . ":audience, 'gameplay', 'fact', :event, :expires, :status, CAST(:provenance AS jsonb)) RETURNING update_id",
            [
                'playthrough' => $playthroughId, 'milestone' => $milestoneId, 'gamets' => $gamets, 'gametm' => $gametm, 'topic' => $topic,
                'text' => $text, 'audience' => $audience, 'event' => $eventId, 'expires' => $expiresGamets, 'status' => $status,
                'provenance' => json_encode($provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]
        );
    }

    /**
     * Counts the active gameplay facts written on an article between two game times (one game day); a group rumor that
     * bypasses the daily cap does not count toward it.
     */
    public static function factsBetween(string $playthroughId, string $topic, int $fromGamets, int $toGamets): int
    {
        return (int) self::connection()->fetchOne(
            "SELECT COUNT(*) FROM core_oghma_update WHERE playthrough_id = :playthrough AND gameplay_kind = 'fact' AND topic = :topic "
            . "AND status = 'active' AND gamets >= :from AND gamets < :to AND (provenance -> 'cap_bypass') IS DISTINCT FROM 'true'::jsonb",
            ['playthrough' => $playthroughId, 'topic' => $topic, 'from' => $fromGamets, 'to' => $toGamets]
        );
    }

    /**
     * Returns the death facts about one person, whatever their status, oldest first: the update, its kind of death and
     * its event key. A death an author suppressed or that waits for the judge is still recorded, so it is never written twice.
     *
     * @return list<array{update_id: int, topic: string, death: string, event_key: string}>
     */
    public static function deathFacts(string $playthroughId, string $victimTopic): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT update_id, topic, provenance ->> 'death' AS death, provenance ->> 'event_key' AS event_key FROM core_oghma_update "
            . "WHERE playthrough_id = :playthrough AND gameplay_kind = 'fact' AND provenance ->> 'rule' = 'death' "
            . "AND provenance ->> 'subject_topic' = :victim ORDER BY update_id",
            ['playthrough' => $playthroughId, 'victim' => $victimTopic]
        );

        return array_map(static fn (array $row): array => [
            'update_id' => (int) $row['update_id'],
            'topic' => (string) $row['topic'],
            'death' => (string) $row['death'],
            'event_key' => (string) $row['event_key'],
        ], $rows);
    }

    /**
     * Tells whether the quest rules already wrote the plain death line of an NPC (rule subject-death, before deaths moved here).
     */
    public static function hasQuestDeathLine(string $playthroughId, string $victimTopic): bool
    {
        return self::connection()->fetchOne(
            "SELECT 1 FROM core_oghma_update WHERE playthrough_id = :playthrough AND source = 'rule' AND rule_id = 'subject-death' "
            . "AND topic = :topic AND status = 'active' LIMIT 1",
            ['playthrough' => $playthroughId, 'topic' => $victimTopic]
        ) !== false;
    }

    /**
     * Suppresses active or pending gameplay rows, such as a plain death line a fuller one replaces.
     *
     * @param list<int> $updateIds
     */
    public static function suppress(string $playthroughId, array $updateIds): void
    {
        if ($updateIds === []) {
            return;
        }
        self::connection()->executeStatement(
            "UPDATE core_oghma_update SET status = 'suppressed' WHERE playthrough_id = :playthrough AND source = 'gameplay' "
            . "AND status IN ('active', 'pending') AND update_id IN (:ids)",
            ['playthrough' => $playthroughId, 'ids' => $updateIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
    }

    /**
     * Returns the active, live facts written since $sinceGamets that have spread steps still to come, oldest first.
     *
     * A rumor with a severity spreads only once the judge has decided it; an expired one stops spreading.
     *
     * @return list<array{update_id: int, topic: string, gamets: int, source_event_id: ?int, milestone_id: ?int,
     *     provenance: array<string, mixed>, steps: list<string>}>
     */
    public static function factsToSpread(string $playthroughId, int $sinceGamets, int $nowGamets, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT f.update_id, f.topic, f.gamets, f.source_event_id, f.milestone_id, f.provenance, '
            . "(SELECT string_agg(s.provenance ->> 'step', ',') FROM core_oghma_update s WHERE s.parent_update_id = f.update_id "
            . "AND s.gameplay_kind = 'spread') AS steps FROM core_oghma_update f WHERE f.playthrough_id = :playthrough "
            . "AND f.gameplay_kind = 'fact' AND f.status = 'active' AND f.gamets >= :since AND jsonb_exists(f.provenance, 'spread') "
            . "AND (NOT jsonb_exists(f.provenance, 'severity') OR jsonb_exists(f.provenance, 'judge')) AND " . self::liveSql('f', ':now')
            . ' ORDER BY f.gamets, f.update_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'since' => $sinceGamets, 'now' => $nowGamets, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => [
            'update_id' => (int) $row['update_id'],
            'topic' => (string) $row['topic'],
            'gamets' => (int) $row['gamets'],
            'source_event_id' => $row['source_event_id'] === null ? null : (int) $row['source_event_id'],
            'milestone_id' => $row['milestone_id'] === null ? null : (int) $row['milestone_id'],
            'provenance' => self::jsonObject($row['provenance']),
            'steps' => $row['steps'] === null ? [] : explode(',', (string) $row['steps']),
        ], $rows);
    }

    /**
     * Adds one spread step to a fact: more audience tags from a game time on; false when that step is already stored.
     */
    public static function addSpread(
        string $playthroughId,
        int $parentId,
        string $topic,
        string $tags,
        int $gamets,
        ?int $eventId,
        ?int $milestoneId,
        string $step
    ): bool {
        return self::connection()->executeStatement(
            'INSERT INTO core_oghma_update (playthrough_id, milestone_id, gamets, gametm, topic, audience_tags, source, gameplay_kind, '
            . "parent_update_id, source_event_id, provenance) VALUES (:playthrough, :milestone, :gamets, 0, :topic, :tags, 'gameplay', 'spread', "
            . ':parent, :event, CAST(:provenance AS jsonb)) ON CONFLICT DO NOTHING',
            [
                'playthrough' => $playthroughId, 'milestone' => $milestoneId, 'gamets' => $gamets, 'topic' => $topic, 'tags' => $tags,
                'parent' => $parentId, 'event' => $eventId,
                'provenance' => json_encode(['rule' => 'spread', 'step' => $step], JSON_THROW_ON_ERROR),
            ]
        ) === 1;
    }

    /**
     * Describes the active playthrough's Gameplay Dynamic Oghma for its admin page: rows by kind and status, and how
     * far the worker has read; null without an active playthrough.
     *
     * @return array{playthrough_id: string, rows: array<string, array<string, int>>, contact_days: int,
     *     last_event_id: int, latest_event_id: int, latest_gamets: int, updated_at: ?string}|null
     */
    public static function status(): ?array
    {
        $connection = self::connection();
        $playthrough = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthrough)) {
            return null;
        }
        $rows = [];
        foreach ($connection->fetchAllAssociative(
            "SELECT gameplay_kind, status, COUNT(*) AS n FROM core_oghma_update WHERE playthrough_id = :p AND source = 'gameplay' GROUP BY 1, 2",
            ['p' => $playthrough]
        ) as $row) {
            $rows[(string) $row['gameplay_kind']][(string) $row['status']] = (int) $row['n'];
        }
        $state = $connection->fetchAssociative(
            'SELECT last_event_id, updated_at FROM core_oghma_gameplay_state WHERE playthrough_id = :p',
            ['p' => $playthrough]
        );

        return [
            'playthrough_id' => $playthrough,
            'rows' => $rows,
            'contact_days' => (int) $connection->fetchOne('SELECT COUNT(*) FROM core_oghma_gameplay_contact WHERE playthrough_id = :p', ['p' => $playthrough]),
            'last_event_id' => (int) ($state['last_event_id'] ?? 0),
            'latest_event_id' => (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM core_context_event WHERE playthrough_id = :p', ['p' => $playthrough]),
            'latest_gamets' => (int) $connection->fetchOne('SELECT COALESCE(MAX(gamets), 0) FROM core_context_event WHERE playthrough_id = :p', ['p' => $playthrough]),
            'updated_at' => is_string($state['updated_at'] ?? null) ? $state['updated_at'] : null,
        ];
    }

    /**
     * Returns the game time of the playthrough's newest event, or null when it has none.
     */
    public static function latestGamets(string $playthroughId): ?int
    {
        $value = self::connection()->fetchOne(
            'SELECT MAX(gamets) FROM core_context_event WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return $value === null || $value === false ? null : (int) $value;
    }

    /**
     * Returns the newest facts of the active playthrough an NPC with these tags may read, one per happening.
     *
     * A fact is readable when its audience (its own tags and those of its spread steps and renewals) names one of the
     * tags, or names common, it is active, it happened by $nowGamets and it has not expired: a fact with a lifetime
     * lives until its expiry or its latest renewal's, one without for $maxAgeDays. Facts on the excluded topics, about
     * them, or about a killing one of them did are left out. One happening (a death) writes facts on several articles;
     * only its first is returned.
     *
     * @param list<string> $tags
     * @param list<string> $excludedTopics
     * @return list<array{update_id: int, topic: string, text: string, gamets: int}>
     */
    public static function readableFacts(array $tags, int $nowGamets, int $maxAgeDays, array $excludedTopics, int $limit): array
    {
        $tags = array_values(array_unique([...$tags, 'common']));
        $params = [
            'now' => $nowGamets,
            'since' => max(0, $nowGamets - $maxAgeDays * self::GAME_DAY),
            'tags' => '{' . implode(',', $tags) . '}',
            'limit' => $limit,
        ];
        $types = [];
        $exclude = '';
        if ($excludedTopics !== []) {
            $exclude = 'AND f.topic NOT IN (:excluded) '
                . "AND COALESCE(f.provenance ->> 'subject_topic', '') NOT IN (:excluded) "
                . "AND COALESCE(f.provenance ->> 'killer_topic', '') NOT IN (:excluded) ";
            $params['excluded'] = array_values($excludedTopics);
            $types['excluded'] = ArrayParameterType::STRING;
        }
        $overlaps = static fn (string $column): string => "string_to_array(replace(COALESCE({$column}, ''), ' ', ''), ',') && CAST(:tags AS text[])";
        // Indexed branches: facts without a lifetime from the last $maxAgeDays, facts whose own expiry is ahead, and
        // facts a live renewal keeps; an expired fact is never read again.
        $branch = static fn (string $when): string => 'SELECT f.update_id, f.topic, f.basic_text, f.gamets, f.provenance, f.audience_tags '
            . 'FROM core_oghma_update f JOIN core_playthrough p ON p.playthrough_id = f.playthrough_id AND p.active '
            . "WHERE f.gameplay_kind = 'fact' AND f.status = 'active' AND f.gamets <= :now AND {$when}";
        $rows = self::connection()->fetchAllAssociative(
            'WITH candidates AS (' . $branch('f.expires_gamets IS NULL AND f.gamets >= :since')
            . ' UNION ALL ' . $branch('f.expires_gamets > :now')
            . ' UNION ALL ' . $branch('f.expires_gamets <= :now AND f.update_id IN (SELECT r.parent_update_id FROM core_oghma_update r '
                . "WHERE r.playthrough_id = (SELECT playthrough_id FROM core_playthrough WHERE active) AND r.gameplay_kind = 'renew' "
                . "AND r.status = 'active' AND r.expires_gamets > :now AND r.gamets <= :now)") . ') '
            . 'SELECT update_id, topic, basic_text, gamets FROM (SELECT DISTINCT ON (COALESCE(f.provenance ->> \'event_key\', f.update_id::text)) '
            . 'f.update_id, f.topic, f.basic_text, f.gamets FROM candidates f '
            . 'WHERE (' . $overlaps('f.audience_tags') . ' '
            . "OR EXISTS (SELECT 1 FROM core_oghma_update s WHERE s.parent_update_id = f.update_id AND s.gameplay_kind IN ('spread', 'renew') "
            . "AND s.status = 'active' AND s.gamets <= :now AND " . $overlaps('s.audience_tags') . ')) '
            . $exclude
            . 'ORDER BY COALESCE(f.provenance ->> \'event_key\', f.update_id::text), f.update_id) d '
            . 'ORDER BY gamets DESC, update_id DESC LIMIT :limit',
            $params,
            $types
        );

        return array_map(static fn (array $row): array => [
            'update_id' => (int) $row['update_id'],
            'topic' => (string) $row['topic'],
            'text' => (string) $row['basic_text'],
            'gamets' => (int) $row['gamets'],
        ], $rows);
    }

    /**
     * Returns, per topic, the newest thing an NPC with these tags gained from play in the active playthrough: a knows
     * edge naming one of the tags, or (with $facts) a live fact whose audience, its spread and renew steps included,
     * names one of them or common. $legendaryLore keeps an expired legendary rumor, as prompts do.
     *
     * @param list<string> $tags
     * @return array<string, array{kind: string, gamets: int}>
     */
    public static function gainsFor(array $tags, bool $facts, int $nowGamets, bool $legendaryLore): array
    {
        $overlaps = static fn (string $column): string => "string_to_array(replace(COALESCE({$column}, ''), ' ', ''), ',') && CAST(:audience AS text[])";
        $live = self::liveSql('u', ':now') . ($legendaryLore ? " OR u.provenance ->> 'severity' = 'legendary'" : '');
        $rows = self::connection()->fetchAllAssociative(
            'SELECT DISTINCT ON (u.topic) u.topic, u.gameplay_kind, u.gamets '
            . 'FROM core_oghma_update u JOIN core_playthrough p ON p.playthrough_id = u.playthrough_id AND p.active '
            // A knows edge is never tagged common (validTag()), so the audience list serves both.
            . "WHERE u.status = 'active' AND ((u.gameplay_kind = 'knows' AND " . $overlaps("concat_ws(',', u.basic_tags, u.advanced_tags)")
            . ") OR (:facts AND u.gameplay_kind = 'fact' AND ({$live}) AND (" . $overlaps('u.audience_tags')
            . " OR EXISTS (SELECT 1 FROM core_oghma_update s WHERE s.parent_update_id = u.update_id AND s.gameplay_kind IN ('spread', 'renew') "
            . "AND s.status = 'active' AND " . $overlaps('s.audience_tags') . ')))) '
            . 'ORDER BY u.topic, u.gamets DESC, u.update_id DESC',
            [
                'audience' => '{' . implode(',', array_values(array_unique([...$tags, 'common']))) . '}',
                'facts' => $facts,
                'now' => $nowGamets,
            ],
            ['facts' => ParameterType::BOOLEAN]
        );
        $gains = [];
        foreach ($rows as $row) {
            $gains[(string) $row['topic']] = ['kind' => (string) $row['gameplay_kind'], 'gamets' => (int) $row['gamets']];
        }

        return $gains;
    }

    /**
     * Returns the SQL condition "this fact has not expired by $now": no lifetime, or its expiry or its latest renewal's
     * (by $now) is still ahead. $now is an SQL expression, such as a bound parameter.
     */
    public static function liveSql(string $alias, string $now): string
    {
        return "({$alias}.expires_gamets IS NULL OR GREATEST({$alias}.expires_gamets, (SELECT MAX(r.expires_gamets) FROM core_oghma_update r "
            . "WHERE r.parent_update_id = {$alias}.update_id AND r.gameplay_kind = 'renew' AND r.status = 'active' AND r.gamets <= {$now})) > {$now})";
    }

    /**
     * Deletes at most $limit of a playthrough's gameplay rumors that stopped being told more than $afterDays game days
     * before $nowGamets, with their spread and renew steps (they cascade); returns how many rows it deleted.
     *
     * With $keepLegendary, legendary rumors stay (they are lore for good). Facts without a lifetime and rumors written
     * by hand always stay.
     */
    public static function retireExpired(string $playthroughId, int $nowGamets, int $afterDays, int $limit, bool $keepLegendary = true): int
    {
        return self::connection()->executeStatement(
            'DELETE FROM core_oghma_update WHERE update_id IN (SELECT f.update_id FROM core_oghma_update f '
            . "WHERE f.playthrough_id = :playthrough AND f.gameplay_kind = 'fact' AND f.source = 'gameplay' AND f.expires_gamets IS NOT NULL "
            . ($keepLegendary ? "AND f.provenance ->> 'severity' IS DISTINCT FROM 'legendary' " : '')
            . "AND GREATEST(f.expires_gamets, (SELECT MAX(r.expires_gamets) FROM core_oghma_update r WHERE r.parent_update_id = f.update_id "
            . "AND r.gameplay_kind = 'renew')) < :cutoff ORDER BY f.update_id LIMIT :limit)",
            ['playthrough' => $playthroughId, 'cutoff' => $nowGamets - $afterDays * self::GAME_DAY, 'limit' => max(1, $limit)]
        );
    }

    /**
     * Returns the live rumor a repeat renews: every active or pending row of the newest happening with this renew key
     * that has not expired by $nowGamets, with its severity; empty when there is none.
     *
     * @return list<array{update_id: int, topic: string, severity: ?string}>
     */
    public static function findRenewable(string $playthroughId, string $renewKey, int $nowGamets): array
    {
        return self::liveHappening($playthroughId, "jsonb_exists(f.provenance, 'renew_key') AND (f.provenance ->> 'renew_key') = :key", ['key' => $renewKey], $nowGamets);
    }

    /**
     * Returns every live (active or pending, unexpired) row of the happening one rumor (a fact with a lifetime)
     * belongs to, with its severity; empty when that rumor is gone or has expired. The daily scanner renews a rumor
     * it is told again this way.
     *
     * @return list<array{update_id: int, topic: string, severity: ?string}>
     */
    public static function happeningOf(string $playthroughId, int $updateId, int $nowGamets): array
    {
        return self::liveHappening($playthroughId, "f.expires_gamets IS NOT NULL AND COALESCE(f.provenance ->> 'event_key', f.update_id::text) = (SELECT COALESCE(o.provenance ->> 'event_key', "
            . "o.update_id::text) FROM core_oghma_update o WHERE o.update_id = :id AND o.playthrough_id = :playthrough AND o.gameplay_kind = 'fact')",
            ['id' => $updateId], $nowGamets);
    }

    /**
     * Returns the live rows matching a condition (alias f) of the newest happening among them, for a renewal.
     *
     * @param array<string, mixed> $parameters
     * @return list<array{update_id: int, topic: string, severity: ?string}>
     */
    private static function liveHappening(string $playthroughId, string $condition, array $parameters, int $nowGamets): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT f.update_id, f.topic, f.provenance ->> 'severity' AS severity, COALESCE(f.provenance ->> 'event_key', f.update_id::text) AS event_key "
            . "FROM core_oghma_update f WHERE f.playthrough_id = :playthrough AND f.gameplay_kind = 'fact' AND {$condition} "
            . "AND f.status IN ('active', 'pending') AND f.gamets <= :now AND " . self::liveSql('f', ':now')
            . ' ORDER BY f.gamets DESC, f.update_id',
            ['playthrough' => $playthroughId, 'now' => $nowGamets] + $parameters
        );
        $happening = $rows[0]['event_key'] ?? null;

        return array_values(array_map(static fn (array $row): array => [
            'update_id' => (int) $row['update_id'],
            'topic' => (string) $row['topic'],
            'severity' => $row['severity'] === null ? null : (string) $row['severity'],
        ], array_filter($rows, static fn (array $row): bool => $row['event_key'] === $happening)));
    }

    /**
     * Renews a fact: from this game time it lives until $expiresGamets, and new witnesses join its audience.
     *
     * One renewal per fact and game day is kept; false when that day's is already stored. A renewal goes with the event
     * that caused it on a rewind (its game time, and its source event when it has one).
     *
     * @param array<string, mixed> $provenance
     */
    public static function addRenew(
        string $playthroughId,
        int $parentId,
        string $topic,
        int $gamets,
        int $expiresGamets,
        string $audience,
        ?int $eventId,
        array $provenance
    ): bool {
        return self::connection()->executeStatement(
            'INSERT INTO core_oghma_update (playthrough_id, gamets, gametm, topic, audience_tags, source, gameplay_kind, parent_update_id, '
            . "source_event_id, expires_gamets, provenance) VALUES (:playthrough, :gamets, 0, :topic, :audience, 'gameplay', 'renew', :parent, "
            . ':event, :expires, CAST(:provenance AS jsonb)) ON CONFLICT DO NOTHING',
            [
                'playthrough' => $playthroughId, 'gamets' => $gamets, 'topic' => $topic, 'audience' => $audience === '' ? null : $audience,
                'parent' => $parentId, 'event' => $eventId, 'expires' => $expiresGamets,
                'provenance' => json_encode(['rule' => 'renew'] + $provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]
        ) === 1;
    }

    /**
     * Returns the oldest happenings of a playthrough the rumor judge has not decided yet, at most $limit.
     *
     * A happening is the rows that share an event key (a death writes one on the victim's, the killer's and the
     * place's article); its first row stands for it. "age_seconds" is the real time since it was written, for the
     * retry window.
     *
     * @return list<array{event_key: string, update_ids: list<int>, text: string, topic: string, gamets: int, status: string,
     *     audience: string, provenance: array<string, mixed>, age_seconds: int}>
     */
    public static function unjudgedHappenings(string $playthroughId, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            "SELECT f.update_id, COALESCE(f.provenance ->> 'event_key', f.update_id::text) AS event_key, f.topic, f.basic_text, f.gamets, f.status, "
            . "COALESCE(f.audience_tags, '') AS audience, f.provenance, "
            . 'CAST(EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - f.created_at)) AS BIGINT) AS age_seconds FROM core_oghma_update f '
            . 'WHERE f.playthrough_id = :playthrough AND ' . self::UNJUDGED . ' ORDER BY f.update_id LIMIT :limit',
            ['playthrough' => $playthroughId, 'limit' => $limit * 4]
        );
        $happenings = [];
        foreach ($rows as $row) {
            $key = (string) $row['event_key'];
            if (!isset($happenings[$key])) {
                if (count($happenings) >= $limit) {
                    continue;
                }
                $happenings[$key] = [
                    'event_key' => $key, 'update_ids' => [], 'text' => (string) $row['basic_text'], 'topic' => (string) $row['topic'],
                    'gamets' => (int) $row['gamets'], 'status' => (string) $row['status'], 'audience' => (string) $row['audience'],
                    'provenance' => self::jsonObject($row['provenance']), 'age_seconds' => max(0, (int) $row['age_seconds']),
                ];
            }
            $happenings[$key]['update_ids'][] = (int) $row['update_id'];
        }

        return array_values($happenings);
    }

    /**
     * Counts, up to $cap, the rumor rows of a playthrough the judge has not decided yet.
     */
    public static function unjudgedCount(string $playthroughId, int $cap): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT COUNT(*) FROM (SELECT 1 FROM core_oghma_update f WHERE f.playthrough_id = :playthrough AND ' . self::UNJUDGED . ' LIMIT :cap) n',
            ['playthrough' => $playthroughId, 'cap' => $cap]
        );
    }

    /**
     * Writes the rumor judge's verdict on every undecided row of one happening; returns the rows changed.
     *
     * Besides a suppression this is the only edit of a rumor: once, it sets the severity, the expiry (the fact's game
     * time plus the severity's lifetime) and the verdict. A row the judge keeps becomes active; a pending row the judge
     * drops becomes suppressed, an active one stays with its witnesses. A row decided, suppressed or removed meanwhile
     * is left alone. A renewal a repeat wrote before the verdict is cut to the judged lifetime from its own game
     * time, so a repeat never outlives the judge's severity; an author's Extend is kept. The caller runs both statements in one transaction.
     *
     * @param array<string, mixed> $verdict
     */
    public static function judgeHappening(string $playthroughId, string $eventKey, bool $keep, string $severity, int $lifetimeDays, array $verdict): int
    {
        $judged = self::connection()->fetchFirstColumn(
            "UPDATE core_oghma_update f SET status = CASE WHEN :keep OR f.status = 'active' THEN 'active' ELSE 'suppressed' END, "
            . 'expires_gamets = f.gamets + :lifetime, provenance = f.provenance || CAST(:patch AS jsonb) '
            . "WHERE f.playthrough_id = :playthrough AND COALESCE(f.provenance ->> 'event_key', f.update_id::text) = :key AND " . self::UNJUDGED
            . ' RETURNING f.update_id',
            [
                'playthrough' => $playthroughId, 'key' => $eventKey, 'keep' => $keep, 'lifetime' => $lifetimeDays * self::GAME_DAY,
                'patch' => json_encode(['severity' => $severity, 'judge' => $verdict], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ],
            ['keep' => ParameterType::BOOLEAN]
        );
        if ($judged !== []) {
            self::connection()->executeStatement(
                'UPDATE core_oghma_update SET expires_gamets = LEAST(expires_gamets, gamets + :lifetime) '
                . "WHERE playthrough_id = :playthrough AND gameplay_kind = 'renew' AND parent_update_id IN (:ids) "
                . "AND (provenance ->> 'by') IS DISTINCT FROM 'author'",
                ['playthrough' => $playthroughId, 'lifetime' => $lifetimeDays * self::GAME_DAY, 'ids' => array_map('intval', $judged)],
                ['ids' => ArrayParameterType::INTEGER]
            );
        }

        return count($judged);
    }

    /**
     * Returns the SQL condition for the events the worker reads: the rule types, or any event with two or more in the party.
     */
    private static function eventFilter(string $alias): string
    {
        return "({$alias}.event_type IN ('" . implode("', '", self::EVENT_TYPES) . "') "
            . "OR (jsonb_typeof({$alias}.party) = 'array' AND jsonb_array_length({$alias}.party) >= 2))";
    }

    /**
     * Decodes a JSON list column; anything else is an empty list.
     *
     * @return list<array<string, mixed>>
     */
    private static function jsonList(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) && array_is_list($decoded)
            ? array_values(array_filter($decoded, 'is_array'))
            : [];
    }

    /**
     * Decodes a JSON list of IDs; anything else is an empty list.
     *
     * @return list<mixed>
     */
    private static function jsonIds(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }

    /**
     * Decodes a JSON object column; anything else is an empty array.
     *
     * @return array<string, mixed>
     */
    private static function jsonObject(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
