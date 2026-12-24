<?php

/**
 * Reads the active playthrough's dynamic Oghma appends and lets an author suppress, restore or add one.
 *
 * Appends are never edited: text and tags stay as written, and an author
 * only hides one (suppressed) or shows it again (active). A manual append is
 * written for the active playthrough at its current game time (addManual());
 * loading an earlier save keeps it, as it is the player's decision, not a game event.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\System\OghmaValues;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class OghmaUpdateDAO
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUPPRESSED = 'suppressed';
    // Appends merged into one article at most; older ones beyond this are not read for a prompt.
    private const MAX_PER_TOPIC = 20;
    // Gameplay knows edges read for one article at most: two levels of the largest name cap.
    private const MAX_KNOWS_PER_TOPIC = 512;
    private const MAX_LIST = 200;
    private const GAME_DAY = 10000000;
    // The active playthrough's current game time for an author's write (alias p): the later of its newest recorded
    // event and its last load, else its last save, else 0; see addManual().
    private const NOW_SQL = 'COALESCE(NULLIF(GREATEST((SELECT MAX(e.gamets) FROM core_context_event e WHERE e.playthrough_id = p.playthrough_id), '
        . 'p.last_loaded_gamets), 0), p.last_saved_gamets, 0)';
    // listActive() kind that lists who-knows-whom edges and facts together, leaving out rumor steps (folded into their fact).
    public const KIND_LEARNED = 'learned';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the active appends of the active playthrough for the given topics, oldest first per topic.
     *
     * "dated" says whether the append's game time is when it happened: true for a manual append and for one whose
     * milestone the game reported as it happened (live). A milestone first found by a load snapshot was reached
     * at some unknown earlier time, so its appends carry the load's time and are not dated.
     *
     * $quest takes the Quest Dynamic Oghma appends (rule, manual and model), $gameplay the Gameplay Dynamic Oghma
     * rows and the rumors an author wrote by hand (manual facts), so those reach prompts only while Gameplay Dynamic
     * Oghma does. A fact carries "audience": the tags of the readers it has reached, its own and those of its spread
     * and renew steps; any other append has none (null) and is read like the article. Spread and renew steps are
     * folded into their fact and never returned. A fact with a lifetime is left out once it has expired by $nowGamets
     * (default: the active playthrough's newest event), except, with $legendaryLore, a legendary rumor, which stays in its
     * articles as lore for good; one without a lifetime keeps the old behaviour. Gameplay knows edges (a
     * name tag, no text) are counted apart from the MAX_PER_TOPIC appends with text, so names never push facts out.
     *
     * @param list<string> $topics
     * @return array<string, list<array{basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string, gamets: int, dated: bool, audience: ?list<string>}>>
     */
    public static function activeFor(array $topics, bool $quest = true, bool $gameplay = false, ?int $nowGamets = null, bool $legendaryLore = true): array
    {
        if ($topics === [] || (!$quest && !$gameplay)) {
            return [];
        }
        $nowGamets ??= self::latestEventGamets() ?? 0;
        $rows = self::connection()->fetchAllAssociative(
            'SELECT topic, basic_text, basic_tags, advanced_text, advanced_tags, gamets, dated, audience FROM ('
            . 'SELECT u.topic, u.basic_text, u.basic_tags, u.advanced_text, u.advanced_tags, u.gamets, u.gametm, u.update_id, '
            . "(u.milestone_id IS NULL OR m.detected_by = 'live') AS dated, "
            . "CASE WHEN u.gameplay_kind = 'fact' THEN concat_ws(',', u.audience_tags, (SELECT string_agg(s.audience_tags, ',') "
            . "FROM core_oghma_update s WHERE s.parent_update_id = u.update_id AND s.gameplay_kind IN ('spread', 'renew') AND s.status = 'active')) END AS audience, "
            . "COALESCE(u.gameplay_kind = 'knows', false) AS knows, "
            . "row_number() OVER (PARTITION BY u.topic, COALESCE(u.gameplay_kind = 'knows', false) "
            . 'ORDER BY u.gamets DESC, u.gametm DESC, u.update_id DESC) AS newest '
            . 'FROM core_oghma_update u JOIN core_playthrough p ON p.playthrough_id = u.playthrough_id AND p.active '
            . 'LEFT JOIN core_game_milestone m ON m.milestone_id = u.milestone_id '
            . "WHERE u.status = 'active' AND u.topic IN (:topics) "
            . "AND ((u.gameplay_kind IS NULL AND :quest AND u.source IN ('rule', 'manual', 'model')) OR (u.gameplay_kind IS NOT NULL AND :gameplay)) "
            . "AND u.gameplay_kind IS DISTINCT FROM 'spread' AND u.gameplay_kind IS DISTINCT FROM 'renew' "
            . 'AND (' . OghmaGameplayDAO::liveSql('u', ':now') . ($legendaryLore ? " OR (u.gameplay_kind = 'fact' AND u.provenance ->> 'severity' = 'legendary')" : '') . ')) d '
            . 'WHERE d.newest <= CASE WHEN d.knows THEN ' . self::MAX_KNOWS_PER_TOPIC . ' ELSE ' . self::MAX_PER_TOPIC . ' END'
            . ' ORDER BY topic, gamets, gametm, update_id',
            ['topics' => $topics, 'quest' => $quest, 'gameplay' => $gameplay, 'now' => $nowGamets],
            ['topics' => ArrayParameterType::STRING, 'quest' => ParameterType::BOOLEAN, 'gameplay' => ParameterType::BOOLEAN]
        );
        $byTopic = [];
        foreach ($rows as $row) {
            $byTopic[(string) $row['topic']][] = [
                'basic_text' => self::text($row['basic_text']),
                'basic_tags' => self::text($row['basic_tags']),
                'advanced_text' => self::text($row['advanced_text']),
                'advanced_tags' => self::text($row['advanced_tags']),
                'gamets' => (int) $row['gamets'],
                'dated' => (bool) $row['dated'],
                'audience' => $row['audience'] === null ? null : OghmaValues::parseTags((string) $row['audience']),
            ];
        }

        return $byTopic;
    }

    /**
     * Returns the game time of the active playthrough's newest recorded event, or null when it has none.
     *
     * Used as "now" to word how long ago an append happened when the caller has no request game time.
     */
    public static function latestEventGamets(): ?int
    {
        $value = self::connection()->fetchOne(
            'SELECT MAX(e.gamets) FROM core_context_event e JOIN core_playthrough p ON p.playthrough_id = e.playthrough_id AND p.active'
        );

        return $value === null || $value === false ? null : (int) $value;
    }

    /**
     * Returns every topic with an active append in the active playthrough, sorted, for a read over the whole catalog.
     *
     * @return list<string>
     */
    public static function activeTopics(): array
    {
        return array_map('strval', self::connection()->fetchFirstColumn(
            "SELECT DISTINCT u.topic FROM core_oghma_update u JOIN core_playthrough p ON p.playthrough_id = u.playthrough_id AND p.active "
            . "WHERE u.status = 'active' ORDER BY u.topic"
        ));
    }

    /**
     * Lists the active playthrough's appends, newest first, with the milestone that caused each.
     *
     * $system narrows to Quest Dynamic Oghma ('quest': rule, manual and model appends) or Gameplay Dynamic Oghma
     * ('gameplay': every row with a kind, including the rumors an author wrote by hand); $kind to one kind (knows,
     * fact, spread, renew). Such a row also carries its kind, its audience tags, the fact a spread or renew step
     * widens, when it stops being told (its expiry or its latest renewal's; null without a lifetime), the rumor
     * judge's verdict, and why it was written (the rule and its counts, never text). $query matches the topic, the
     * text and the tags, ignoring case. "total" counts every matching row. Kind KIND_LEARNED lists knows and fact rows
     * together; each fact carries its rumor steps and renewals under "spread".
     *
     * @return array{playthrough_id: ?string, items: list<array<string, mixed>>, has_more: bool, total: int}
     */
    public static function listActive(?string $topic, ?string $status, int $limit, int $offset, ?string $system = null, ?string $kind = null, ?string $query = null): array
    {
        $limit = max(1, min(self::MAX_LIST, $limit));
        $connection = self::connection();
        $playthrough = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthrough)) {
            return ['playthrough_id' => null, 'items' => [], 'has_more' => false, 'total' => 0];
        }
        $where = 'u.playthrough_id = :playthrough';
        $parameters = ['playthrough' => $playthrough];
        if ($topic !== null) {
            $where .= ' AND u.topic = :topic';
            $parameters['topic'] = $topic;
        }
        if ($status !== null) {
            $where .= ' AND u.status = :status';
            $parameters['status'] = $status;
        }
        if ($system === 'quest') {
            $where .= ' AND u.gameplay_kind IS NULL';
        } elseif ($system === 'gameplay') {
            $where .= ' AND u.gameplay_kind IS NOT NULL';
        }
        if ($kind === self::KIND_LEARNED) {
            $where .= " AND u.gameplay_kind IN ('knows', 'fact')";
        } elseif ($kind !== null) {
            $where .= ' AND u.gameplay_kind = :kind';
            $parameters['kind'] = $kind;
        }
        if ($query !== null && trim($query) !== '') {
            $where .= " AND concat_ws(' ', u.topic, u.basic_text, u.advanced_text, u.basic_tags, u.advanced_tags, u.audience_tags) ILIKE :query";
            $parameters['query'] = '%' . addcslashes(trim($query), '%_\\') . '%';
        }
        $total = (int) $connection->fetchOne("SELECT COUNT(*) FROM core_oghma_update u WHERE {$where}", $parameters);
        $rows = $connection->fetchAllAssociative(
            'SELECT u.update_id, u.topic, u.basic_text, u.basic_tags, u.advanced_text, u.advanced_tags, u.source, u.rule_id, '
            . 'u.gameplay_kind, u.audience_tags, u.parent_update_id, u.provenance, '
            . "GREATEST(u.expires_gamets, (SELECT MAX(r.expires_gamets) FROM core_oghma_update r WHERE r.parent_update_id = u.update_id "
            . "AND r.gameplay_kind = 'renew' AND r.status = 'active')) AS lives_until, "
            . "CASE WHEN u.gameplay_kind = 'fact' THEN (SELECT json_agg(json_build_object('step', COALESCE(s.provenance ->> 'step', s.gameplay_kind), "
            . "'tags', s.audience_tags, 'gamets', s.gamets, 'status', s.status) ORDER BY s.gamets, s.update_id) FROM core_oghma_update s "
            . "WHERE s.parent_update_id = u.update_id AND s.gameplay_kind IN ('spread', 'renew')) END AS spread, "
            . 'u.status, u.gamets, m.kind, m.subject_plugin, m.subject_form_id, m.subject_editor_id, m.stage, m.log_entry, m.detected_by '
            . 'FROM core_oghma_update u LEFT JOIN core_game_milestone m ON m.milestone_id = u.milestone_id '
            . "WHERE {$where} ORDER BY u.gamets DESC, u.update_id DESC LIMIT " . ($limit + 1) . ' OFFSET ' . max(0, $offset),
            $parameters
        );
        $items = array_map(static fn (array $row): array => [
            'update_id' => (int) $row['update_id'],
            'topic' => (string) $row['topic'],
            'basic_text' => self::text($row['basic_text']),
            'basic_tags' => self::text($row['basic_tags']),
            'advanced_text' => self::text($row['advanced_text']),
            'advanced_tags' => self::text($row['advanced_tags']),
            'source' => (string) $row['source'],
            'rule_id' => self::text($row['rule_id']),
            'status' => (string) $row['status'],
            'gamets' => (int) $row['gamets'],
            'gameplay' => $row['gameplay_kind'] === null ? null : [
                'kind' => (string) $row['gameplay_kind'],
                'audience' => self::text($row['audience_tags']),
                'parent_update_id' => $row['parent_update_id'] === null ? null : (int) $row['parent_update_id'],
                'expires_gamets' => $row['lives_until'] === null ? null : (int) $row['lives_until'],
                'judge' => self::judgeVerdict($row['provenance']),
                'reason' => self::gameplayReason($row['provenance']),
                'spread' => self::spreadSteps($row['spread']),
            ],
            'milestone' => $row['kind'] === null ? null : [
                'kind' => (string) $row['kind'],
                'plugin' => (string) $row['subject_plugin'],
                'form_id' => (string) $row['subject_form_id'],
                'editor_id' => self::text($row['subject_editor_id']),
                'stage' => $row['stage'] === null ? null : (int) $row['stage'],
                'log_entry' => $row['log_entry'] === null ? null : (int) $row['log_entry'],
                'detected_by' => (string) $row['detected_by'],
            ],
        ], array_slice($rows, 0, $limit));

        return ['playthrough_id' => $playthrough, 'items' => $items, 'has_more' => count($rows) > $limit, 'total' => $total];
    }

    /**
     * Lists the active playthrough's rumors, one per happening, newest first, with a summary of every rumor.
     *
     * A rumor is a gameplay fact with a severity, or one written by hand. A happening is the rows that share an event
     * key (a death writes one on the victim's, the killer's and the place's article); its first row gives the text and
     * provenance. Its state is "live" while an active row is told, then "lore" (a legendary rumor, with $legendaryLore)
     * or "expired"; "pending" while it waits for the judge; "suppressed" when every row is. $states, $source (trigger,
     * or rule), $severity, $hold (a hold tag any of its rows' spread plans or its hand-written rumor names) and $query (topic, text or
     * tags, ignoring case) narrow the page. Each item carries its rows, witnesses (the rows' audiences) and its active
     * spread and renew steps; "plan" is the spread plan as written, before any severity cap. "summary" counts every
     * happening by state, and today's (the newest event's game day) by source.
     *
     * @param list<string> $states
     * @return array{playthrough_id: ?string, now_gamets: int, items: list<array<string, mixed>>, has_more: bool, total: int,
     *     summary: array{states: array<string, int>, today: array<string, int>, sources: list<string>}}
     */
    public static function listRumors(array $states, ?string $source, ?string $severity, ?string $hold, ?string $query, int $limit, int $offset, bool $legendaryLore): array
    {
        $limit = max(1, min(self::MAX_LIST, $limit));
        $connection = self::connection();
        $playthrough = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        $summary = ['states' => array_fill_keys(['live', 'pending', 'lore', 'suppressed', 'expired'], 0), 'today' => [], 'sources' => []];
        if (!is_string($playthrough)) {
            return ['playthrough_id' => null, 'now_gamets' => 0, 'items' => [], 'has_more' => false, 'total' => 0, 'summary' => $summary];
        }
        $now = self::latestEventGamets() ?? 0;
        $parameters = ['playthrough' => $playthrough, 'now' => $now, 'lore' => $legendaryLore];
        $types = ['lore' => ParameterType::BOOLEAN];
        $search = $query !== null && trim($query) !== '';
        // Every rumor row with its happening and how long it is told (its expiry or its latest renewal's by now), then
        // one line per happening with its state; with a search or a hold, whether any of its rows matches.
        $happenings = static fn (bool $search, bool $inHold): string => 'WITH rumors AS (SELECT f.update_id, COALESCE(f.provenance ->> \'event_key\', f.update_id::text) AS happening, f.topic, '
            . 'f.basic_text, f.audience_tags, f.status, f.gamets, f.source, f.provenance, '
            . "GREATEST(f.expires_gamets, (SELECT MAX(r.expires_gamets) FROM core_oghma_update r WHERE r.parent_update_id = f.update_id "
            . "AND r.gameplay_kind = 'renew' AND r.status = 'active' AND r.gamets <= :now)) AS lives_until "
            . "FROM core_oghma_update f WHERE f.playthrough_id = :playthrough AND f.gameplay_kind = 'fact' "
            . "AND (f.source = 'manual' OR jsonb_exists(f.provenance, 'severity'))), "
            . 'happenings AS (SELECT happening, MIN(gamets) AS gamets, MIN(update_id) AS first_id, '
            . 'array_agg(update_id ORDER BY update_id) AS ids, '
            . "json_agg(json_build_object('update_id', update_id, 'topic', topic, 'status', status) ORDER BY update_id) AS articles, "
            . '(array_agg(basic_text ORDER BY update_id))[1] AS text, (array_agg(provenance ORDER BY update_id))[1] AS provenance, '
            . "bool_or(source = 'manual') AS by_hand, string_agg(audience_tags, ',') AS audience, MAX(lives_until) AS lives_until, "
            . "CASE WHEN bool_or(status = 'active') THEN CASE WHEN bool_or(status = 'active' AND (lives_until IS NULL OR lives_until > :now)) THEN 'live' "
            . "WHEN :lore AND (array_agg(provenance ->> 'severity' ORDER BY update_id))[1] = 'legendary' THEN 'lore' ELSE 'expired' END "
            . "WHEN bool_or(status = 'pending') THEN 'pending' ELSE 'suppressed' END AS state, "
            . "COALESCE((array_agg(provenance ->> 'trigger' ORDER BY update_id))[1], (array_agg(provenance ->> 'rule' ORDER BY update_id))[1], '') AS source"
            . ($search ? ", bool_or(concat_ws(' ', topic, basic_text, audience_tags) ILIKE :query) AS matches" : '')
            . ($inHold ? ", bool_or(jsonb_exists(COALESCE(provenance -> 'spread' -> 'hold', '[]'::jsonb), :hold) OR provenance ->> 'where' = :hold) AS in_hold" : '')
            . ' FROM rumors GROUP BY happening) ';
        $where = ['TRUE'];
        if ($states !== []) {
            $where[] = 'h.state IN (:states)';
            $parameters['states'] = $states;
            $types['states'] = ArrayParameterType::STRING;
        }
        if ($source !== null) {
            $where[] = 'h.source = :source';
            $parameters['source'] = $source;
        }
        if ($severity !== null) {
            $where[] = "h.provenance ->> 'severity' = :severity";
            $parameters['severity'] = $severity;
        }
        if ($hold !== null) {
            $where[] = 'h.in_hold';
            $parameters['hold'] = $hold;
        }
        if ($search) {
            $where[] = 'h.matches';
            $parameters['query'] = '%' . addcslashes(trim($query), '%_\\') . '%';
        }
        // The page is cut before its steps are read, so only the shown happenings' spread and renew rows are visited.
        $rows = $connection->fetchAllAssociative(
            $happenings($search, $hold !== null) . 'SELECT p.*, array_to_json(p.ids) AS update_ids, '
            . "(SELECT json_agg(json_build_object('kind', s.gameplay_kind, 'step', s.provenance ->> 'step', 'tags', s.audience_tags, "
            . "'gamets', s.gamets, 'by', s.provenance ->> 'by') ORDER BY s.gamets, s.update_id) FROM core_oghma_update s "
            . "WHERE s.parent_update_id = ANY(p.ids) AND s.gameplay_kind IN ('spread', 'renew') AND s.status = 'active') AS steps "
            . 'FROM (SELECT h.*, COUNT(*) OVER () AS total FROM happenings h WHERE ' . implode(' AND ', $where)
            . ' ORDER BY h.gamets DESC, h.first_id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . max(0, $offset) . ') p '
            . 'ORDER BY p.gamets DESC, p.first_id DESC',
            $parameters,
            $types
        );
        $counts = $connection->fetchAllAssociative(
            $happenings(false, false) . 'SELECT state, source, gamets >= :today AS today, COUNT(*) AS n FROM happenings GROUP BY 1, 2, 3',
            ['playthrough' => $playthrough, 'now' => $now, 'lore' => $legendaryLore, 'today' => intdiv($now, self::GAME_DAY) * self::GAME_DAY],
            ['lore' => ParameterType::BOOLEAN]
        );
        foreach ($counts as $count) {
            $summary['states'][(string) $count['state']] = ($summary['states'][(string) $count['state']] ?? 0) + (int) $count['n'];
            $summary['sources'][(string) $count['source']] = true;
            if ($count['today'] === true) {
                $summary['today'][(string) $count['source']] = ($summary['today'][(string) $count['source']] ?? 0) + (int) $count['n'];
            }
        }
        $summary['sources'] = array_keys($summary['sources']);
        sort($summary['sources']);
        $items = array_map(static function (array $row): array {
            $provenance = json_decode((string) $row['provenance'], true);
            $steps = json_decode((string) ($row['steps'] ?? 'null'), true);

            return [
                'happening' => (string) $row['happening'],
                'update_ids' => array_map('intval', json_decode((string) $row['update_ids'], true) ?: []),
                'articles' => json_decode((string) $row['articles'], true) ?: [],
                'text' => (string) $row['text'],
                'source' => (string) $row['source'],
                'by_hand' => (bool) $row['by_hand'],
                'state' => (string) $row['state'],
                'gamets' => (int) $row['gamets'],
                'expires_gamets' => $row['lives_until'] === null ? null : (int) $row['lives_until'],
                'witnesses' => $row['audience'] === null ? [] : OghmaValues::parseTags((string) $row['audience']),
                'reason' => self::gameplayReason($row['provenance']),
                'judge' => self::judgeVerdict($row['provenance']),
                'plan' => is_array($provenance['spread'] ?? null) ? $provenance['spread'] : [],
                'steps' => is_array($steps) ? $steps : [],
            ];
        }, array_slice($rows, 0, $limit));

        return [
            'playthrough_id' => $playthrough,
            'now_gamets' => $now,
            'items' => $items,
            'has_more' => count($rows) > $limit,
            'total' => (int) ($rows[0]['total'] ?? 0),
            'summary' => $summary,
        ];
    }

    /**
     * Suppresses or restores one append of the active playthrough; returns false when there is no such append.
     *
     * A rumor still waiting for the judge (pending) can be suppressed, never made active: nobody has heard it yet.
     * Restoring it later makes it active (it then spreads after its verdict, as any witnessed rumor).
     */
    public static function setStatus(int $updateId, string $status): bool
    {
        if (!in_array($status, [self::STATUS_ACTIVE, self::STATUS_SUPPRESSED], true)) {
            throw new LogicException('Only active and suppressed can be set.');
        }

        return self::connection()->executeStatement(
            'UPDATE core_oghma_update u SET status = :status FROM core_playthrough p '
            . "WHERE u.update_id = :id AND p.playthrough_id = u.playthrough_id AND p.active "
            . "AND (u.status IN ('active', 'suppressed') OR (u.status = 'pending' AND :status = 'suppressed'))",
            ['status' => $status, 'id' => $updateId]
        ) === 1;
    }

    /**
     * Adds one rumor written by hand to the active playthrough at its current game time, heard at once by its audience
     * (a hold tag, or common for everyone) for $lifetimeDays game days; returns its ID, or null without a playthrough.
     *
     * It is a fact (source manual) on the hold's article, or Skyrim's, never judged and never spread. Its game time is
     * the one addManual() uses; loading an earlier save keeps it, as it is the author's decision, and it is told again
     * once the game reaches the time it was added.
     *
     * @param array<string, string> $provenance
     */
    public static function addRumor(string $topic, string $text, string $audience, int $lifetimeDays, array $provenance): ?int
    {
        $playthroughId = self::connection()->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthroughId)) {
            return null;
        }
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $topic, $text, $audience, $lifetimeDays, $provenance): ?int {
            $id = self::connection()->fetchOne(
                'INSERT INTO core_oghma_update (playthrough_id, gamets, gametm, topic, basic_text, audience_tags, source, gameplay_kind, '
                . "expires_gamets, provenance) SELECT p.playthrough_id, t.now, 0, :topic, :text, :audience, 'manual', 'fact', "
                . 't.now + :lifetime, CAST(:provenance AS jsonb) FROM core_playthrough p CROSS JOIN LATERAL (SELECT ' . self::NOW_SQL . ' AS now) t '
                . 'WHERE p.playthrough_id = :playthrough AND p.active RETURNING update_id',
                [
                    'playthrough' => $playthroughId, 'topic' => $topic, 'text' => $text, 'audience' => $audience,
                    'lifetime' => $lifetimeDays * self::GAME_DAY,
                    'provenance' => json_encode($provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]
            );

            return $id === false ? null : (int) $id;
        }, true);

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED ? $outcome['result'] : null;
    }

    /**
     * Extends one live rumor of the active playthrough: it is told $days more game days from now. Returns null when
     * there is no such rumor or it has expired, false when that changes nothing (it has no lifetime, already lives
     * longer, or was renewed earlier this game day, by an author or by a repeat), true when a renewal was written.
     *
     * The renewal is dated now, so loading a save from before it removes it.
     */
    public static function extend(int $updateId, int $days): ?bool
    {
        $playthroughId = self::connection()->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthroughId)) {
            return null;
        }
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $updateId, $days): ?bool {
            $row = self::connection()->fetchAssociative(
                'SELECT u.topic, ' . self::NOW_SQL . ' AS now, GREATEST(u.expires_gamets, (SELECT MAX(r.expires_gamets) FROM core_oghma_update r '
                . "WHERE r.parent_update_id = u.update_id AND r.gameplay_kind = 'renew' AND r.status = 'active')) AS lives_until "
                . 'FROM core_oghma_update u JOIN core_playthrough p ON p.playthrough_id = u.playthrough_id '
                . "WHERE u.update_id = :id AND u.playthrough_id = :playthrough AND u.gameplay_kind = 'fact' AND u.status IN ('active', 'pending')",
                ['id' => $updateId, 'playthrough' => $playthroughId]
            );
            if ($row === false || ($row['lives_until'] !== null && (int) $row['lives_until'] <= (int) $row['now'])) {
                return null;
            }
            $until = (int) $row['now'] + $days * self::GAME_DAY;
            if ($row['lives_until'] === null || (int) $row['lives_until'] >= $until) {
                return false;
            }

            return OghmaGameplayDAO::addRenew($playthroughId, $updateId, (string) $row['topic'], (int) $row['now'], $until, '', null, ['by' => 'author']);
        });

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED ? $outcome['result'] : null;
    }

    /**
     * Adds one manual append to the active playthrough at its current game time; returns its ID, or null without a playthrough.
     *
     * The current game time is the later of the playthrough's newest recorded event and its last load: a load
     * discards the events after it, so a save from an abandoned later branch never dates the append. A
     * playthrough with neither uses its last save, else 0. The insert holds the playthrough row like every
     * timeline write, so an append added while a save is loading cannot survive the rewind.
     *
     * @param array{topic: string, basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string} $append
     */
    public static function addManual(array $append): ?int
    {
        $playthroughId = self::connection()->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthroughId)) {
            return null;
        }
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $append): ?int {
            $id = self::connection()->fetchOne(
                'INSERT INTO core_oghma_update (playthrough_id, gamets, gametm, topic, basic_text, basic_tags, advanced_text, advanced_tags, source) '
                . 'SELECT p.playthrough_id, ' . self::NOW_SQL . ', 0, :topic, :basicText, :basicTags, '
                . ":advancedText, :advancedTags, 'manual' FROM core_playthrough p WHERE p.playthrough_id = :playthrough AND p.active RETURNING update_id",
                [
                    'playthrough' => $playthroughId,
                    'topic' => $append['topic'],
                    'basicText' => $append['basic_text'],
                    'basicTags' => $append['basic_tags'],
                    'advancedText' => $append['advanced_text'],
                    'advancedTags' => $append['advanced_tags'],
                ]
            );

            return $id === false ? null : (int) $id;
        }, true);

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED ? $outcome['result'] : null;
    }

    /**
     * Returns a fact's rumor steps as listActive() reads them: step, audience tags, game time and status, oldest first.
     *
     * @return list<array{step: string, tags: string, gamets: int, status: string}>
     */
    private static function spreadSteps(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_map(static fn (array $step): array => [
            'step' => (string) ($step['step'] ?? ''),
            'tags' => (string) ($step['tags'] ?? ''),
            'gamets' => (int) ($step['gamets'] ?? 0),
            'status' => (string) ($step['status'] ?? ''),
        ], array_filter($decoded, 'is_array')));
    }

    /**
     * Returns why a gameplay row was written, from its provenance: the rule and its scalar details, nothing else.
     *
     * @return array<string, int|string|bool|null>
     */
    private static function gameplayReason(mixed $provenance): array
    {
        $decoded = is_string($provenance) ? json_decode($provenance, true) : null;
        if (!is_array($decoded)) {
            return [];
        }
        $reason = [];
        foreach (['rule', 'days', 'step', 'death', 'crime', 'place', 'subject_topic', 'with', 'change_id', 'bounty_delta', 'severity', 'score',
            'trigger', 'renew_key', 'rumor_type', 'where'] as $key) {
            $value = $decoded[$key] ?? null;
            if (is_scalar($value)) {
                $reason[$key] = $value;
            }
        }

        return $reason;
    }

    /**
     * Returns the rumor judge's verdict from a row's provenance: spread or none, its confidence and where it came from
     * (the model, or a fallback by score); null while the rumor waits for the judge or was never judged.
     *
     * @return array{verdict: ?string, source: ?string, confidence: ?float}|null
     */
    private static function judgeVerdict(mixed $provenance): ?array
    {
        $decoded = is_string($provenance) ? json_decode($provenance, true) : null;
        $judge = is_array($decoded) ? ($decoded['judge'] ?? null) : null;
        if (!is_array($judge)) {
            return null;
        }

        return [
            'verdict' => is_string($judge['verdict'] ?? null) ? $judge['verdict'] : null,
            'source' => is_string($judge['source'] ?? null) ? $judge['source'] : null,
            'confidence' => is_int($judge['confidence'] ?? null) || is_float($judge['confidence'] ?? null) ? (float) $judge['confidence'] : null,
        ];
    }

    /**
     * Returns a stored text, or null.
     */
    private static function text(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
