<?php

/**
 * Reads and writes long-term memories (core_memory) with the SQL their workers and the dialogue need.
 *
 * Writes never duplicate a memory: every insert names the source that
 * produced it, and the unique (playthrough_id, source_type, source_key,
 * episode) index turns a second insert of the same source into nothing.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractMemory;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\PluginManager\PluginState;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use LogicException;
use UnexpectedValueException;

final class MemoryDAO
{
    public const SOURCE_CONTEXT = 'context';
    // One NPC's own summaries, written only while that NPC's individual memory bank is on.
    public const SOURCE_INDIVIDUAL = 'individual';
    public const INDIVIDUAL_MEMORY_KEY = 'individual_memory_enabled';
    // What a memory gets when nothing says how much it mattered or what kind of event it was; the column defaults.
    public const DEFAULT_IMPORTANCE = 0.5;
    public const DEFAULT_TYPE = 'experience';
    // The installed MiniMe /embed model. Stored vectors keep the name minime-384 so rows already written stay usable.
    public const EMBEDDING_DIMENSIONS = 384;
    public const EMBEDDING_MODEL = 'minime-384';

    // Middle-term keys are the gamets of the last memory they include; anything else in that object is ignored.
    private const MIDDLE_TERM_CURSOR_SQL = "COALESCE((SELECT MAX(k::bigint) FROM jsonb_object_keys("
        . "CASE WHEN jsonb_typeof(n.extended_data->'middle_term_memory') = 'object' "
        . "THEN n.extended_data->'middle_term_memory' ELSE '{}'::jsonb END) k WHERE k ~ '^[0-9]+$'), -1)";

    // The tags of a memory holding the quest lines of a window as the game worded them. Only the followers who
    // learned them remember it, and it is never the reference of a later window, whose people may differ.
    public const QUEST_PROGRESS_TAGS = 'quest-progress';
    private const STATUS_ACTIVE = 'active';
    // The status of the row that marks a context window with no dialogue as done: no text, nobody remembers it.
    public const STATUS_SKIPPED = 'skipped';
    private const INSERT_SQL = 'INSERT INTO core_memory (playthrough_id, gamets, gametm, from_gamets, source_type, source_key, '
        . 'source_id_from, source_id_to, episode, owner_character_id, character_ids, location_id, text, tags, '
        . 'emotion, importance, memory_type, status, plugin_id, reinforces_id, created_at) '
        . 'VALUES (:playthrough, :gamets, :gametm, :fromGamets, :sourceType, :sourceKey, :sourceIdFrom, :sourceIdTo, '
        . ':episode, :owner, CAST(:characters AS jsonb), :location, :text, :tags, :emotion, :importance, :memoryType, :status, '
        . ':plugin, :reinforces, NOW()) '
        . 'ON CONFLICT (playthrough_id, source_type, source_key, episode) DO NOTHING';

    private static ?self $instance = null;

    /**
     * Creates a DAO connected to the shared EntityManager.
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Reads, and locks, what one context window's summary is built from, in the worker's shared-control capture.
     *
     * Transaction-neutral. Locks the named characters' rows, then the
     * window's events, each in ID order (shared), and returns a fingerprint
     * of every event's raw stored values (type, times, status, location,
     * payload, characters present, party), or null when an event is gone or
     * belongs elsewhere; the characters' names as stored (null when missing);
     * the last window boundary and recent reference episodes.
     * commitContextWork() compares these inputs again before publishing.
     *
     * @param array<int, int> $eventIds
     * @param array<int, int> $characterIds Characters whose names the summary's prompt uses.
     * @return array{fingerprint: ?string, names: array<int, ?string>, end: ?array,
     *     previous: list<array{id: int, text: string, owner: ?int, characters: list<int>}>}
     */
    public static function captureContextWork(string $playthroughId, array $eventIds, array $characterIds): array
    {
        $connection = self::getInstance()->connection();
        $eventIds = array_values(array_unique($eventIds));
        sort($eventIds);
        $characterIds = array_values(array_unique($characterIds));
        sort($characterIds);
        $names = array_fill_keys($characterIds, null);
        if ($characterIds !== []) {
            foreach ($connection->fetchAllAssociative(
                'SELECT character_id, canonical_name FROM core_npc WHERE character_id IN (:ids) ORDER BY character_id FOR SHARE',
                ['ids' => $characterIds],
                ['ids' => ArrayParameterType::INTEGER]
            ) as $row) {
                $names[(int) $row['character_id']] = (string) $row['canonical_name'];
            }
        }
        $events = $eventIds === [] ? [] : $connection->fetchAllAssociative(
            'SELECT id, event_type, gamets, gametm, dialogue_status, location_id, payload::text AS payload, '
            . 'characters_present::text AS present, party::text AS party FROM core_context_event '
            . 'WHERE playthrough_id = :playthrough AND id IN (:ids) ORDER BY id FOR SHARE',
            ['playthrough' => $playthroughId, 'ids' => $eventIds],
            ['ids' => ArrayParameterType::INTEGER]
        );

        // The last stored window is read under row locks too, so it cannot be edited or deleted between the check and the insert.
        // It may be the marker of a window with no dialogue; that one only says where the summaries continue.
        $endRow = $connection->fetchAssociative(
            'SELECT gamets, gametm, source_id_to FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :context '
            . 'ORDER BY gamets DESC, gametm DESC, source_id_to DESC LIMIT 1 FOR SHARE',
            ['playthrough' => $playthroughId, 'context' => self::SOURCE_CONTEXT]
        );
        $end = $endRow === false ? null
            : ['gamets' => (int) $endRow['gamets'], 'gametm' => (int) $endRow['gametm'], 'event_id' => (int) $endRow['source_id_to']];
        // Keep a bounded history of active episodes. Group visibility and the prompt budget
        // are applied before an excerpt can become reinforcement evidence.
        $previousRows = $connection->fetchAllAssociative(
            'SELECT id, episode, text, tags, owner_character_id, character_ids::text AS characters FROM core_memory '
            . "WHERE playthrough_id = :playthrough AND source_type = :context AND status = 'active' "
            . 'AND (owner_character_id IS NULL OR owner_character_id IN (:owners)) '
            . 'ORDER BY gamets DESC, gametm DESC, source_id_to DESC, episode, id LIMIT 96 FOR SHARE',
            ['playthrough' => $playthroughId, 'context' => self::SOURCE_CONTEXT, 'owners' => $characterIds ?: [0]],
            ['owners' => ArrayParameterType::INTEGER]
        );

        return [
            'fingerprint' => count($events) === count($eventIds) ? hash('sha256', json_encode($events, JSON_THROW_ON_ERROR)) : null,
            'names' => $names,
            'end' => $end,
            'previous' => array_values(array_map(
                static fn (array $row): array => [
                    'id' => (int) $row['id'],
                    'text' => (string) $row['text'],
                    'owner' => $row['owner_character_id'] === null ? null : (int) $row['owner_character_id'],
                    'characters' => self::characterIds((string) $row['characters']),
                ],
                array_filter($previousRows, static fn (array $row): bool => $row['tags'] !== self::QUEST_PROGRESS_TAGS)
            )),
        ];
    }

    /**
     * Stores a captured context window's episodes in the worker's guarded publication, all or none.
     *
     * Transaction-neutral: runs in Playthrough::withCurrentWorkerCapture()'s
     * transaction. Returns false, writing nothing, when the window's events,
     * the names used, the last stored window or its episodes differ from the
     * capture. When another run already stored the window it throws
     * UnexpectedValueException, so the caller's whole transaction rolls back;
     * catch it outside that transaction, never inside.
     *
     * @param array{event_ids: array<int, int>, name_ids: array<int, int>, fingerprint: ?string, names: array<int, ?string>,
     *     end: ?array, previous: list<array{id: int, text: string, owner: ?int, characters: list<int>}>, first_id: int, last_id: int,
     *     from_gamets: int, gamets: int, gametm: int,
     *     character_ids: array<int, int>, location_id: ?int} $work
     * @param array<int, array{text: string, tags: string, emotion?: string, importance?: float, type?: string}> $episodes
     * @throws UnexpectedValueException When the window is already stored.
     */
    public static function commitContextWork(string $playthroughId, array $work, array $episodes): bool
    {
        $current = self::captureContextWork($playthroughId, $work['event_ids'], $work['name_ids']);
        if ($current['fingerprint'] === null) {
            return false;
        }
        foreach ($current as $field => $value) {
            if ($work[$field] !== $value) {
                return false;
            }
        }
        self::insertContextEpisodes(
            self::getInstance()->connection(),
            $playthroughId,
            $work['first_id'],
            $work['last_id'],
            $work['from_gamets'],
            $work['gamets'],
            $work['gametm'],
            $work['character_ids'],
            $work['location_id'],
            $episodes
        );

        return true;
    }

    /**
     * Inserts one context window's episodes in the caller's transaction; throws when any is already stored.
     *
     * An episode without an emotion, importance or type gets the neutral defaults.
     * One that names its own character_ids lists those instead of the window's,
     * and one with an owner is remembered by that NPC alone.
     *
     * @param array<int, int> $characterIds
     * @param array<int, array{text: string, tags: string, emotion?: string, importance?: float, type?: string,
     *     character_ids?: list<int>, owner?: int}> $episodes
     * @throws UnexpectedValueException When another run stored this window first; the caller's transaction must roll back.
     */
    private static function insertContextEpisodes(
        Connection $connection,
        string $playthroughId,
        int $firstEventId,
        int $lastEventId,
        int $fromGamets,
        int $gamets,
        int $gametm,
        array $characterIds,
        ?int $locationId,
        array $episodes
    ): void {
        foreach (array_values($episodes) as $index => $episode) {
            $inserted = $connection->executeStatement(self::INSERT_SQL, [
                'playthrough' => $playthroughId,
                'gamets' => $gamets,
                'gametm' => $gametm,
                'fromGamets' => $fromGamets,
                'sourceType' => self::SOURCE_CONTEXT,
                'sourceKey' => "{$firstEventId}-{$lastEventId}",
                'sourceIdFrom' => $firstEventId,
                'sourceIdTo' => $lastEventId,
                'reinforces' => $episode['reinforces_id'] ?? null,
                'episode' => $index + 1,
                'owner' => $episode['owner'] ?? null,
                'characters' => json_encode(array_values($episode['character_ids'] ?? $characterIds), JSON_THROW_ON_ERROR),
                'location' => $episode['location_id'] ?? $locationId,
                'text' => $episode['text'],
                'tags' => $episode['tags'],
                'emotion' => $episode['emotion'] ?? '',
                'importance' => $episode['importance'] ?? self::DEFAULT_IMPORTANCE,
                'memoryType' => $episode['type'] ?? self::DEFAULT_TYPE,
                'status' => $episode['status'] ?? self::STATUS_ACTIVE,
                'plugin' => null,
            ]);
            if ($inserted === 0) {
                // Another run stored this window first: undo our episodes and keep its version.
                throw new UnexpectedValueException('The context window is already stored.');
            }
        }
    }

    /**
     * Stores entries copied from a source table, skipping the ones already stored, and returns how many were added.
     *
     * A copied entry gets no emotion and the default importance and type: no LLM read it to judge them.
     *
     * @param array<int, array{playthrough_id: string, gamets: int, gametm: int, source_type: string, source_key: string,
     *     source_id: int|null, owner_character_id: int|null, character_ids: array<int, int>, location_id: int|null,
     *     text: string, tags: string, plugin_id?: string|null}> $entries
     */
    public static function addCopies(array $entries): int
    {
        $connection = self::getInstance()->connection();
        $added = 0;
        foreach ($entries as $entry) {
            $added += $connection->executeStatement(self::INSERT_SQL, [
                'playthrough' => $entry['playthrough_id'],
                'gamets' => $entry['gamets'],
                'gametm' => $entry['gametm'],
                'fromGamets' => $entry['gamets'],
                'sourceType' => $entry['source_type'],
                'sourceKey' => $entry['source_key'],
                'sourceIdFrom' => $entry['source_id'],
                'sourceIdTo' => $entry['source_id'],
                'reinforces' => null,
                'episode' => 1,
                'owner' => $entry['owner_character_id'],
                'characters' => json_encode(array_values($entry['character_ids']), JSON_THROW_ON_ERROR),
                'location' => $entry['location_id'],
                'text' => $entry['text'],
                'tags' => $entry['tags'],
                'emotion' => '',
                'importance' => self::DEFAULT_IMPORTANCE,
                'memoryType' => self::DEFAULT_TYPE,
                'status' => self::STATUS_ACTIVE,
                'plugin' => $entry['plugin_id'] ?? null,
            ]);
        }

        return $added;
    }

    /**
     * Returns where the last summarized context window ends, or null when no window was summarized yet.
     *
     * @return array{gamets: int, gametm: int, event_id: int}|null
     */
    public static function findLastContextEnd(string $playthroughId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT gamets, gametm, source_id_to FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :context '
            . 'ORDER BY gamets DESC, gametm DESC, source_id_to DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'context' => self::SOURCE_CONTEXT]
        );

        return $row === false ? null : [
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'event_id' => (int) $row['source_id_to'],
        ];
    }

    /**
     * Returns the stored memories of some batches of one source, oldest first, for the memory.recorded hook.
     *
     * The marker row of a window without dialogue is left out. Texts are cut to $maxCharacters.
     *
     * @param list<string> $sourceKeys
     * @return list<array{id: int, owner_character_id: int|null, character_ids: list<int>, type: string, text: string, gamets: int, source_key: string}>
     */
    public static function findStoredBatches(string $playthroughId, string $sourceType, array $sourceKeys, int $maxCharacters, int $limit): array
    {
        if ($sourceKeys === []) {
            return [];
        }
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT id, owner_character_id, character_ids, memory_type, LEFT(text, :characters) AS text, gamets, source_key FROM core_memory '
            . 'WHERE playthrough_id = :playthrough AND source_type = :source AND source_key IN (:keys) AND status <> :skipped '
            . 'ORDER BY id LIMIT ' . max(1, $limit),
            ['characters' => $maxCharacters, 'playthrough' => $playthroughId, 'source' => $sourceType, 'keys' => $sourceKeys,
                'skipped' => self::STATUS_SKIPPED],
            ['keys' => ArrayParameterType::STRING]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'owner_character_id' => $row['owner_character_id'] === null ? null : (int) $row['owner_character_id'],
            'character_ids' => array_values(array_map('intval', json_decode((string) $row['character_ids'], true) ?: [])),
            'type' => (string) $row['memory_type'],
            'text' => (string) $row['text'],
            'gamets' => (int) $row['gamets'],
            'source_key' => (string) $row['source_key'],
        ], $rows);
    }

    /**
     * Returns the episodes of the last summarized context window, in order.
     *
     * @return array<int, string>
     */
    public static function findLastContextTexts(string $playthroughId): array
    {
        return self::getInstance()->connection()->fetchFirstColumn(
            // The newest window stays the reference point even when forgotten; only its remembered episodes are given.
            "SELECT text FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :context AND status = 'active' AND source_key = ("
            . 'SELECT source_key FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :context AND status <> :skipped '
            . 'ORDER BY gamets DESC, gametm DESC, source_id_to DESC LIMIT 1) ORDER BY episode',
            ['playthrough' => $playthroughId, 'context' => self::SOURCE_CONTEXT, 'skipped' => self::STATUS_SKIPPED]
        );
    }

    /**
     * Returns the memories a character remembers after a game time, oldest first.
     *
     * A character remembers the shared memories that list it, and its own
     * private memories; other characters' private memories are left out.
     * Individual-bank rows are left out. With $individualBank, shared context
     * summaries are left out while that NPC's bank is on and used while it is off.
     *
     * @return array<int, AbstractMemory>
     */
    public static function findRememberedAfter(
        string $playthroughId,
        int $characterId,
        int $afterGamets,
        int $limit,
        bool $individualBank = false
    ): array {
        $dao = self::getInstance();
        $visible = $individualBank
            ? self::bankRecallSql('CAST(:character AS integer)')
            : self::rememberedBy('CAST(:character AS integer)') . " AND m.source_type <> '" . self::SOURCE_INDIVIDUAL . "'";
        $ids = $dao->connection()->fetchFirstColumn(
            'SELECT m.id FROM core_memory m WHERE m.playthrough_id = :playthrough AND m.gamets > :after AND ' . $visible
            . ' ORDER BY m.gamets, m.gametm, m.id LIMIT :limit',
            ['playthrough' => $playthroughId, 'after' => $afterGamets, 'character' => $characterId, 'limit' => $limit]
        );
        if ($ids === []) {
            return [];
        }

        return $dao->entityManager->createQueryBuilder()
            ->select('m')
            ->from(AbstractMemory::class, 'm')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', array_map('intval', $ids), ArrayParameterType::INTEGER)
            ->orderBy('m.gamets', 'ASC')
            ->addOrderBy('m.gametm', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Reads recent scene episodes whose entire recorded source window the NPC could see.
     * Window membership alone is insufficient: a window can contain dialogue with different audiences.
     *
     * @param list<string> $visibleTypes
     * @param list<string> $partyTypes
     * @param list<string> $everyoneTypes
     * @param list<int> $historyIds
     * @param list<int> $recalledIds
     * @param int $limit Most summaries returned, newest first; clamped to 1..50.
     * @return list<string>
     */
    public static function findCompactSceneHistory(
        string $playthroughId,
        int $characterId,
        int $historyFloor,
        int $digestEnd,
        array $visibleTypes,
        array $partyTypes,
        array $everyoneTypes,
        array $historyIds,
        array $recalledIds,
        int $limit = 10
    ): array {
        return array_column(self::findSceneEpisodes(
            $playthroughId, $characterId, $historyFloor, $digestEnd, $visibleTypes, $partyTypes, $everyoneTypes, $historyIds, $recalledIds, $limit
        ), 'text');
    }

    /**
     * Reads the same scene episodes as findCompactSceneHistory(), oldest first, each with its ID and game time.
     *
     * @param list<string> $visibleTypes
     * @param list<string> $partyTypes
     * @param list<string> $everyoneTypes
     * @param list<int> $historyIds
     * @param list<int> $recalledIds
     * @param int $limit Most episodes returned, the newest ones; clamped to 1..50.
     * @return list<array{id: int, text: string, gamets: int}>
     */
    public static function findSceneEpisodes(
        string $playthroughId,
        int $characterId,
        int $historyFloor,
        int $digestEnd,
        array $visibleTypes,
        array $partyTypes,
        array $everyoneTypes,
        array $historyIds,
        array $recalledIds,
        int $limit = 10
    ): array {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'WITH flag AS (SELECT ' . self::individualEnabledSql('CAST(:character AS integer)') . ' AS enabled) '
            . 'SELECT id, text, gamets FROM ('
            . 'SELECT LEFT(m.text, 1024) AS text, m.gamets, m.gametm, m.id FROM core_memory m, flag '
            . "WHERE flag.enabled AND m.status = 'active' AND m.playthrough_id = :playthrough AND m.source_type = :individual "
            . 'AND m.owner_character_id = :character AND m.gamets > :digestEnd AND m.gamets < :historyFloor '
            . "AND btrim(m.text) <> '' AND m.id NOT IN (:recalledIds) "
            . 'UNION ALL '
            . 'SELECT LEFT(m.text, 1024) AS text, m.gamets, m.gametm, m.id FROM core_memory m '
            . 'JOIN core_context_event f ON f.id = m.source_id_from AND f.playthrough_id = m.playthrough_id '
            . 'JOIN core_context_event l ON l.id = m.source_id_to AND l.playthrough_id = m.playthrough_id '
            . 'WHERE m.playthrough_id = :playthrough AND m.source_type = :source '
            . 'AND m.gamets > :digestEnd AND m.gamets < :historyFloor '
            . 'AND f.gamets > :digestEnd AND l.gamets = m.gamets AND l.gametm = m.gametm '
            . 'AND (f.gamets, f.gametm, f.id) <= (l.gamets, l.gametm, l.id) '
            . "AND btrim(m.text) <> '' AND m.id NOT IN (:recalledIds) AND NOT (SELECT enabled FROM flag) AND "
            . self::rememberedBy('CAST(:character AS integer)')
            . ' AND NOT EXISTS (SELECT 1 FROM core_context_event e WHERE e.playthrough_id = m.playthrough_id '
            . 'AND (e.gamets, e.gametm, e.id) BETWEEN (f.gamets, f.gametm, f.id) AND (l.gamets, l.gametm, l.id) '
            . 'AND (e.id IN (:historyIds) OR (e.expires_gamets IS NULL '
            . "AND (e.dialogue_status IS NULL OR e.dialogue_status = 'spoken') "
            . 'AND e.event_type NOT IN (:neverSummarizedTypes) '
            . 'AND (e.event_type NOT IN (:visibleTypes) OR NOT COALESCE(('
            . 'e.characters_present @> CAST(:audience AS jsonb) '
            . 'OR (e.event_type IN (:partyTypes) AND e.party @> CAST(:audience AS jsonb)) '
            . 'OR e.event_type IN (:everyoneTypes)), false))))) '
            . ') AS scene ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . max(1, min(50, $limit)),
            [
                'playthrough' => $playthroughId,
                'source' => self::SOURCE_CONTEXT,
                'individual' => self::SOURCE_INDIVIDUAL,
                'historyFloor' => $historyFloor,
                'digestEnd' => $digestEnd,
                'character' => $characterId,
                'audience' => json_encode([['character_id' => $characterId]], JSON_THROW_ON_ERROR),
                'visibleTypes' => $visibleTypes ?: [''],
                'partyTypes' => $partyTypes ?: [''],
                'everyoneTypes' => $everyoneTypes ?: [''],
                'historyIds' => $historyIds ?: [0],
                'recalledIds' => $recalledIds ?: [0],
                'neverSummarizedTypes' => array_map(
                    static fn (ContextEventType $type): string => $type->value,
                    ContextEventType::NEVER_SUMMARIZED
                ),
            ],
            [
                'visibleTypes' => ArrayParameterType::STRING,
                'partyTypes' => ArrayParameterType::STRING,
                'everyoneTypes' => ArrayParameterType::STRING,
                'historyIds' => ArrayParameterType::INTEGER,
                'recalledIds' => ArrayParameterType::INTEGER,
                'neverSummarizedTypes' => ArrayParameterType::STRING,
            ]
        );

        return array_reverse(array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'text' => (string) $row['text'], 'gamets' => (int) $row['gamets']],
            $rows
        ));
    }

    /**
     * Returns the NPCs whose middle-term memory is due for an update, the one waiting longest first.
     *
     * An NPC qualifies when it is active, middle-term memory is enabled for
     * it (the memory.middle_term.enabled override in its own
     * metadata.settings, else in its profile's, else in the NPC defaults
     * profile's, else $globalEnabled, as
     * ConfigManager resolves it), and it remembers
     * enough memories newer than its last summary: $minNew, or $minFirst
     * when it has no summary yet. It must also hold a current actor link
     * (see middleTermEligibleSql()). $control is the worker's captured
     * control; the candidates do not depend on it.
     *
     * @param array<string, mixed>|null $control
     * @return array<int, array{character_id: int, name: string, cursor: int, pending: int}>
     */
    public static function findMiddleTermCandidates(
        string $playthroughId,
        bool $globalEnabled,
        int $minNew,
        int $minFirst,
        int $limit,
        ?array $control = null
    ): array {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'WITH npc AS ('
            . 'SELECT n.character_id, n.canonical_name, ' . self::MIDDLE_TERM_CURSOR_SQL . ' AS cursor FROM core_npc n '
            . 'LEFT JOIN core_profiles p ON p.id = n.profile_id '
            . 'WHERE ' . self::middleTermEligibleSql()
            . ') SELECT npc.character_id, npc.canonical_name, npc.cursor, COUNT(m.id) AS pending FROM npc '
            . 'JOIN core_memory m ON m.playthrough_id = :playthrough AND m.gamets > npc.cursor AND '
            . self::bankRecallSql('npc.character_id')
            . ' GROUP BY npc.character_id, npc.canonical_name, npc.cursor '
            . 'HAVING COUNT(m.id) >= CASE WHEN npc.cursor < 0 THEN CAST(:minFirst AS integer) ELSE CAST(:minNew AS integer) END '
            . 'ORDER BY MIN(m.gamets), npc.character_id LIMIT :limit',
            [
                'playthrough' => $playthroughId,
                'globalEnabled' => $globalEnabled ? 'true' : 'false',
                'minNew' => $minNew,
                'minFirst' => $minFirst,
                'limit' => $limit,
            ]
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'name' => (string) $row['canonical_name'],
            'cursor' => (int) $row['cursor'],
            'pending' => (int) $row['pending'],
        ], $rows);
    }

    /**
     * Finds the memories of a character that best match a text, by vector distance and by full-text rank.
     *
     * The candidates are the best $perSignal by vector distance (when an
     * embedding is given) plus the best $perSignal by full-text rank, among
     * the memories the character remembers up to $newestGamets, leaving out
     * $excludeIds. Vector distance uses only embedding_384 rows named
     * minime-384. A memory with no vector, or a vector named for another
     * model, can still be found by full-text rank; its similarity is null,
     * and its stored vector is not compared and not rewritten.
     * Up to five major episodes per signal can also compete with the ordinary candidates.
     * Each candidate comes with both signals so the caller can score it:
     * similarity is the cosine similarity (null without a comparable vector)
     * and text_rank is ts_rank_cd normalized to 0..1. Each also says where
     * and with whom the memory happened, how it felt, how much it mattered
     * and its type, which the caller uses to order what passed.
     *
     * @param array<int, float>|null $embedding The text as a vector of $dimensions numbers.
     * @param string $textQuery A to_tsquery() expression; '' searches by vector only.
     * @param array<int, int> $excludeIds
     * @return array<int, array{id: int, text: string, gamets: int, reinforced_at: int|null, strength: int, similarity: float|null, text_rank: float,
     *     location_id: int|null, location_name: string, tags: string, character_ids: array<int, int>, emotion: string, importance: float, memory_type: string}>
     */
    public static function search(
        string $playthroughId,
        int $characterId,
        int $newestGamets,
        ?array $embedding,
        int $dimensions,
        string $textQuery,
        array $excludeIds,
        int $perSignal,
        bool $english = false
    ): array {
        if ($embedding === null && $textQuery === '') {
            return [];
        }
        $column = self::embeddingColumn($dimensions);
        $parameters = [
            'playthrough' => $playthroughId,
            'character' => $characterId,
            'newest' => $newestGamets,
            'excluded' => array_values($excludeIds) === [] ? [0] : array_values($excludeIds),
            'query' => $textQuery,
            'vector' => $embedding === null ? null : self::vectorLiteral($embedding),
            'perSignal' => $perSignal,
        ];
        if ($embedding !== null) {
            $parameters['model'] = self::EMBEDDING_MODEL;
        }
        // A missing vector and a vector from another model both yield null similarity, so full-text scoring applies.
        $similarity = $embedding === null
            ? 'CAST(NULL AS double precision)'
            : "CASE WHEN m.embedding_model = :model AND m.{$column} IS NOT NULL "
                . "THEN 1 - (m.{$column} <=> CAST(:vector AS vector)) END";
        $byVector = $embedding === null ? '' : "SELECT m.id FROM scope m WHERE m.{$column} IS NOT NULL AND m.embedding_model = :model "
            . "ORDER BY m.{$column} <=> CAST(:vector AS vector) LIMIT :perSignal";
        // Match the query and document configuration. Keep the indexed expression identical to the migration.
        $config = $english ? 'english' : 'simple';
        $document = $english
            ? "(setweight(to_tsvector('english', coalesce(m.text, '')), 'A') || setweight(to_tsvector('english', coalesce(m.tags, '')), 'B'))"
            : 'm.search_fts';
        $byText = $textQuery === '' ? '' : 'SELECT id FROM hits ORDER BY text_rank DESC LIMIT :perSignal';
        // Give major events a second chance within the same visibility scope and query.
        // UNION removes duplicates. The manager still requires a relevant match.
        $major = $embedding === null ? '' : "SELECT m.id FROM scope m WHERE m.importance >= 0.8 "
            . "AND m.{$column} IS NOT NULL AND m.embedding_model = :model "
            . "ORDER BY m.{$column} <=> CAST(:vector AS vector) LIMIT 5";
        $majorText = $textQuery === '' ? '' : 'SELECT id FROM hits WHERE importance >= 0.8 ORDER BY text_rank DESC LIMIT 5';
        $candidates = implode(' UNION ', array_map(
            static fn (string $sql): string => "({$sql})",
            array_filter([$byVector, $byText, $major, $majorText])
        ));

        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "WITH q AS (SELECT CASE WHEN :query = '' THEN NULL ELSE to_tsquery('{$config}', :query) END AS query), "
            . "scope AS (SELECT m.id, m.text, m.tags, m.gamets, m.{$column}, m.embedding_model, m.location_id, "
            . 'm.character_ids::text AS character_ids, m.emotion, m.importance, m.memory_type FROM core_memory m '
            . 'WHERE m.playthrough_id = :playthrough AND m.gamets <= :newest AND m.id NOT IN (:excluded) AND '
            . self::bankRecallSql('CAST(:character AS integer)') . ') '
            . ", hits AS (SELECT m.id, m.importance, ts_rank_cd({$document}, q.query, 32) AS text_rank "
            . "FROM core_memory m CROSS JOIN q WHERE {$document} @@ q.query AND m.id IN (SELECT id FROM scope)) "
            . "SELECT m.id, m.text, m.gamets, {$similarity} AS similarity, "
            . 'COALESCE(h.text_rank, 0) AS text_rank, '
            . 'm.location_id, loc.name AS location_name, m.tags, m.character_ids, m.emotion, m.importance, m.memory_type, '
            . 'followups.reinforced_at, followups.strength '
            . 'FROM scope m LEFT JOIN hits h ON h.id = m.id LEFT JOIN core_location loc ON loc.location_id = m.location_id CROSS JOIN LATERAL ('
            // Count distinct windows, never multiple episodes from a single follow-up.
            . 'SELECT MAX(f.gamets) AS reinforced_at, COUNT(DISTINCT f.source_key) AS strength FROM core_memory f '
            . 'WHERE f.reinforces_id = m.id AND f.playthrough_id = :playthrough '
            . "AND f.owner_character_id = :character AND f.status = 'active' AND f.gamets <= :newest"
            . ") followups WHERE m.id IN ({$candidates})",
            $parameters,
            ['excluded' => ArrayParameterType::INTEGER]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'text' => (string) $row['text'],
            'gamets' => (int) $row['gamets'],
            'strength' => (int) $row['strength'],
            'reinforced_at' => $row['reinforced_at'] === null ? null : (int) $row['reinforced_at'],
            'similarity' => $row['similarity'] === null ? null : (float) $row['similarity'],
            'text_rank' => (float) $row['text_rank'],
            'location_name' => (string) $row['location_name'],
            'tags' => (string) $row['tags'],
            'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'],
            'character_ids' => self::characterIds((string) $row['character_ids']),
            'emotion' => (string) $row['emotion'],
            'importance' => (float) $row['importance'],
            'memory_type' => (string) $row['memory_type'],
        ], $rows);
    }

    /**
     * Returns a page of the memories this NPC can recall now, newest first, for core()->memories()->list().
     *
     * The same rule as search() decides what the NPC recalls (bankRecallSql(), so a memory a plugin added is
     * listed only while that plugin is enabled) and nothing after $newestGamets is listed. $fromGamets and
     * $toGamets bound the memory's game time, both included. $pluginId keeps only the memories that plugin
     * added. With $withEmbedding each row carries its stored minime-384 vector, or null before it is embedded.
     *
     * @return list<array{id: int, text: string, gamets: int, gametm: int, source_type: string, owner_character_id: int|null,
     *     character_ids: array<int, int>, location_id: int|null, tags: string, emotion: string, importance: float,
     *     memory_type: string, plugin_id: string|null, embedding?: list<float>|null}>
     */
    public static function listRecalled(
        string $playthroughId,
        int $characterId,
        int $newestGamets,
        ?int $fromGamets,
        ?int $toGamets,
        ?string $pluginId,
        bool $withEmbedding,
        int $limit,
        int $offset
    ): array {
        $parameters = ['playthrough' => $playthroughId, 'character' => $characterId, 'newest' => $newestGamets, 'limit' => $limit, 'offset' => $offset];
        $where = 'm.playthrough_id = :playthrough AND m.gamets <= :newest AND ' . self::bankRecallSql('CAST(:character AS integer)');
        if ($fromGamets !== null) {
            $where .= ' AND m.gamets >= :from';
            $parameters['from'] = $fromGamets;
        }
        if ($toGamets !== null) {
            $where .= ' AND m.gamets <= :to';
            $parameters['to'] = $toGamets;
        }
        if ($pluginId !== null) {
            $where .= ' AND m.plugin_id = :plugin';
            $parameters['plugin'] = $pluginId;
        }
        // Only a vector of the installed model is handed out; one from another model is as good as none.
        $embedding = $withEmbedding
            ? ", CASE WHEN m.embedding_model = '" . self::EMBEDDING_MODEL . "' THEN m.embedding_384::text END AS embedding"
            : '';
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT m.id, m.text, m.gamets, m.gametm, m.source_type, m.owner_character_id, m.character_ids::text AS character_ids, '
            . "m.location_id, m.tags, m.emotion, m.importance, m.memory_type, m.plugin_id{$embedding} "
            . "FROM core_memory m WHERE {$where} ORDER BY m.gamets DESC, m.gametm DESC, m.id DESC LIMIT :limit OFFSET :offset",
            $parameters
        );

        return array_map(static function (array $row) use ($withEmbedding): array {
            $memory = [
                'id' => (int) $row['id'],
                'text' => (string) $row['text'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'source_type' => (string) $row['source_type'],
                'owner_character_id' => $row['owner_character_id'] === null ? null : (int) $row['owner_character_id'],
                'character_ids' => self::characterIds((string) $row['character_ids']),
                'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'],
                'tags' => (string) $row['tags'],
                'emotion' => (string) $row['emotion'],
                'importance' => (float) $row['importance'],
                'memory_type' => (string) $row['memory_type'],
                'plugin_id' => $row['plugin_id'] === null ? null : (string) $row['plugin_id'],
            ];
            if ($withEmbedding) {
                // pgvector's text form "[0.1,-0.2]" is a JSON list.
                $vector = $row['embedding'] === null ? null : json_decode((string) $row['embedding'], true);
                $memory['embedding'] = is_array($vector) ? array_map('floatval', $vector) : null;
            }

            return $memory;
        }, $rows);
    }

    /**
     * Deletes one memory a plugin added (source_type $sourceType and its plugin_id), and tells whether it was there.
     *
     * Any other memory, including one another plugin added, is left alone and the answer is false. A memory that
     * reinforced it keeps its own row; its link becomes null (ON DELETE SET NULL).
     */
    public static function deletePluginMemory(int $memoryId, string $sourceType, string $pluginId): bool
    {
        return self::getInstance()->connection()->executeStatement(
            'DELETE FROM core_memory WHERE id = :id AND source_type = :source AND plugin_id = :plugin',
            ['id' => $memoryId, 'source' => $sourceType, 'plugin' => $pluginId]
        ) === 1;
    }

    /**
     * Tells whether a carried recall of this memory may be shown to this NPC in this playthrough.
     *
     * A missing row keeps the old payload while the bank is off, and is dropped
     * while the bank is on. While the bank is off, a carried payload is shown
     * as it was before the bank, including a memory this NPC is not listed on.
     * An individual-bank row stays out until the bank is on, and then only for
     * its owner. While the bank is on, a shared context summary is dropped,
     * and a letter, diary or other source still has to be remembered by this NPC.
     */
    public static function allowsCarriedRecall(string $playthroughId, int $characterId, int $memoryId): bool
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT m.playthrough_id, m.source_type, m.owner_character_id, '
            . 'CASE WHEN ' . self::rememberedBy('CAST(:character AS integer)') . ' THEN 1 ELSE 0 END AS remembered, '
            . 'CASE WHEN ' . self::individualEnabledSql('CAST(:character AS integer)') . ' THEN 1 ELSE 0 END AS enabled '
            . 'FROM core_memory m WHERE m.id = :id',
            ['character' => $characterId, 'id' => $memoryId]
        );
        $enabled = self::npcIndividualMemoryEnabled($characterId);
        if ($row === false || (string) $row['playthrough_id'] !== $playthroughId) {
            return !$enabled;
        }
        $source = (string) $row['source_type'];
        if ($source === self::SOURCE_INDIVIDUAL) {
            return (int) $row['enabled'] === 1 && $row['owner_character_id'] !== null
                && (int) $row['owner_character_id'] === $characterId;
        }
        if ((int) $row['enabled'] !== 1) {
            return true;
        }
        if ($source === self::SOURCE_CONTEXT) {
            return false;
        }

        return (int) $row['remembered'] === 1;
    }

    /**
     * Counts closed context windows after this NPC's bank cursor that contain an event the NPC can see.
     */
    public static function countIndividualSourceWindows(
        string $playthroughId,
        int $characterId,
        array $visibleTypes,
        array $partyTypes,
        array $everyoneTypes
    ): int {
        if (!self::npcIndividualMemoryEnabled($characterId)) {
            return 0;
        }
        $cursor = self::individualCursor($playthroughId, $characterId);

        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT COUNT(*) FROM (' . self::individualWindowSql() . ') AS eligible',
            self::individualWindowParameters($playthroughId, $characterId, $visibleTypes, $partyTypes, $everyoneTypes, $cursor),
            self::individualWindowTypes()
        );
    }

    /**
     * Reads and locks one batch of visible source events for an NPC whose bank is on, or null when no full batch is waiting.
     *
     * Transaction-neutral. The caller holds the worker control transaction.
     * The batch is the next threshold of context windows after the NPC's own
     * cursor. Only lasting spoken events that NPC can see are returned, so a
     * shared window that also covers someone else's scene does not enter the prompt.
     *
     * @param list<string> $visibleTypes
     * @param list<string> $partyTypes
     * @param list<string> $everyoneTypes
     * @return array<string, mixed>|null
     */
    public static function captureIndividualBank(
        string $playthroughId,
        int $characterId,
        array $visibleTypes,
        array $partyTypes,
        array $everyoneTypes,
        int $threshold
    ): ?array {
        $connection = self::getInstance()->connection();
        $npc = $connection->fetchAssociative(
            'SELECT character_id, canonical_name, core, npc_static_bio, personality, speechstyle, goals::text AS goals '
            . 'FROM core_npc WHERE character_id = :id FOR SHARE',
            ['id' => $characterId]
        );
        if ($npc === false || !self::npcIndividualMemoryEnabled($characterId) || (string) $npc['canonical_name'] === 'The Narrator') {
            return null;
        }
        $cursor = self::individualCursor($playthroughId, $characterId, true);
        $windows = $connection->fetchAllAssociative(
            self::individualWindowSql() . ' LIMIT :threshold',
            self::individualWindowParameters($playthroughId, $characterId, $visibleTypes, $partyTypes, $everyoneTypes, $cursor)
                + ['threshold' => $threshold],
            self::individualWindowTypes()
        );
        if (count($windows) < $threshold) {
            return null;
        }
        $events = [];
        foreach ($windows as $window) {
            $found = $connection->fetchAllAssociative(
                'SELECT e.id, e.event_type, e.dialogue_status, e.gamets, e.gametm, e.location_id, e.payload::text AS payload, '
                . 'e.characters_present::text AS present, e.party::text AS party '
                . 'FROM core_context_event e '
                . 'JOIN core_context_event f ON f.id = :fromId AND f.playthrough_id = e.playthrough_id '
                . 'JOIN core_context_event l ON l.id = :toId AND l.playthrough_id = e.playthrough_id '
                . 'WHERE e.playthrough_id = :playthrough AND (e.gamets, e.gametm, e.id) BETWEEN (f.gamets, f.gametm, f.id) '
                . 'AND (l.gamets, l.gametm, l.id) AND ' . self::visibleEventSql('e')
                . ' ORDER BY e.id FOR SHARE',
                [
                    'playthrough' => $playthroughId,
                    'fromId' => (int) $window['source_id_from'],
                    'toId' => (int) $window['source_id_to'],
                    'character' => $characterId,
                    'audience' => json_encode([['character_id' => $characterId]], JSON_THROW_ON_ERROR),
                    'visibleTypes' => $visibleTypes === [] ? [''] : $visibleTypes,
                    'partyTypes' => $partyTypes === [] ? [''] : $partyTypes,
                    'everyoneTypes' => $everyoneTypes === [] ? [''] : $everyoneTypes,
                    'neverSummarizedTypes' => array_map(
                        static fn (ContextEventType $type): string => $type->value,
                        ContextEventType::NEVER_SUMMARIZED
                    ),
                ],
                [
                    'visibleTypes' => ArrayParameterType::STRING,
                    'partyTypes' => ArrayParameterType::STRING,
                    'everyoneTypes' => ArrayParameterType::STRING,
                    'neverSummarizedTypes' => ArrayParameterType::STRING,
                ]
            );
            foreach ($found as $event) {
                $events[(int) $event['id']] = $event;
            }
        }
        if ($events === []) {
            return null;
        }
        ksort($events);
        $events = array_values($events);
        $nameIds = [];
        foreach ($events as $event) {
            $present = json_decode((string) $event['present'], true);
            foreach (is_array($present) ? $present : [] as $entry) {
                if (is_array($entry) && is_int($entry['character_id'] ?? null)) {
                    $nameIds[] = $entry['character_id'];
                }
            }
        }
        $nameIds = array_values(array_unique($nameIds));
        sort($nameIds);
        $names = array_fill_keys($nameIds, null);
        if ($nameIds !== []) {
            foreach ($connection->fetchAllAssociative(
                'SELECT character_id, canonical_name FROM core_npc WHERE character_id IN (:ids) ORDER BY character_id FOR SHARE',
                ['ids' => $nameIds],
                ['ids' => ArrayParameterType::INTEGER]
            ) as $row) {
                $names[(int) $row['character_id']] = (string) $row['canonical_name'];
            }
        }
        $previous = [];
        $remaining = 4000;
        foreach ($connection->fetchAllAssociative(
            "SELECT id, text FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :individual AND status = 'active' "
            . 'AND owner_character_id = :character ORDER BY gamets DESC, gametm DESC, id DESC LIMIT 8 FOR SHARE',
            ['playthrough' => $playthroughId, 'individual' => self::SOURCE_INDIVIDUAL, 'character' => $characterId]
        ) as $row) {
            $remaining -= mb_strlen($row['text']);
            if ($remaining < 0) {
                break;
            }
            $previous[] = ['id' => (int) $row['id'], 'text' => $row['text'], 'owner' => $characterId];
        }
        $first = $windows[0];
        $last = $windows[count($windows) - 1];
        $characterIds = $nameIds;
        // An individual summary covers the whole visible batch, which may span several places.
        $locations = array_unique(array_filter(array_column($events, 'location_id'), static fn ($id): bool => $id !== null));
        $locationId = count($locations) === 1 ? (int) reset($locations) : null;
        $work = [
            'character_id' => $characterId,
            'name' => (string) $npc['canonical_name'],
            'core' => (string) ($npc['core'] ?? ''),
            'bio' => (string) ($npc['npc_static_bio'] ?? ''),
            'personality' => (string) ($npc['personality'] ?? ''),
            'speechstyle' => (string) ($npc['speechstyle'] ?? ''),
            'goals' => (string) ($npc['goals'] ?? ''),
            'names' => $names,
            'cursor' => $cursor,
            'windows' => array_map(static fn (array $window): array => [
                'source_key' => (string) $window['source_key'],
                'source_id_from' => (int) $window['source_id_from'],
                'source_id_to' => (int) $window['source_id_to'],
                'gamets' => (int) $window['gamets'],
                'gametm' => (int) $window['gametm'],
            ], $windows),
            'events' => $events,
            'previous' => $previous,
            'source_key' => $characterId . ':' . $first['source_key'] . ':' . $last['source_key'],
            'from_gamets' => (int) $events[0]['gamets'],
            'gamets' => (int) $last['gamets'],
            'gametm' => (int) $last['gametm'],
            'source_id_from' => (int) $first['source_id_from'],
            'source_id_to' => (int) $last['source_id_to'],
            'character_ids' => $characterIds,
            'location_id' => $locationId,
            'threshold' => $threshold,
            'visible_types' => array_values($visibleTypes),
            'party_types' => array_values($partyTypes),
            'everyone_types' => array_values($everyoneTypes),
        ];
        $work['fingerprint'] = hash('sha256', json_encode($work, JSON_THROW_ON_ERROR));

        return $work;
    }

    /**
     * Stores one captured bank summary when the captured inputs and the NPC's flag still hold.
     *
     * Transaction-neutral. Returns false when the switch, the source events or
     * the NPC identity changed. A summary of this same source is left as it is.
     *
     * @param array<string, mixed> $work
     * @param array{text: string, tags: string, emotion?: string, importance?: float, type?: string} $episode
     */
    public static function commitIndividualBank(string $playthroughId, array $work, array $episode): bool
    {
        $current = self::captureIndividualBank(
            $playthroughId,
            (int) $work['character_id'],
            $work['visible_types'],
            $work['party_types'],
            $work['everyone_types'],
            (int) $work['threshold']
        );
        if ($current === null) {
            return false;
        }
        $currentFingerprint = $current['fingerprint'];
        unset($current['fingerprint'], $work['fingerprint']);
        if ($current != $work) {
            return false;
        }
        if ($currentFingerprint === '') {
            return false;
        }
        $inserted = self::getInstance()->connection()->executeStatement(self::INSERT_SQL, [
            'playthrough' => $playthroughId,
            'gamets' => $work['gamets'],
            'gametm' => $work['gametm'],
            'fromGamets' => $work['from_gamets'],
            'sourceType' => self::SOURCE_INDIVIDUAL,
            'sourceKey' => $work['source_key'],
            'sourceIdFrom' => $work['source_id_from'],
            'sourceIdTo' => $work['source_id_to'],
            'reinforces' => $episode['reinforces_id'] ?? null,
            'episode' => 1,
            'owner' => $work['character_id'],
            'characters' => json_encode(array_values($work['character_ids']), JSON_THROW_ON_ERROR),
            'location' => $work['location_id'],
            'text' => $episode['text'],
            'tags' => $episode['tags'],
            'emotion' => $episode['emotion'] ?? '',
            'importance' => $episode['importance'] ?? self::DEFAULT_IMPORTANCE,
            'memoryType' => $episode['type'] ?? self::DEFAULT_TYPE,
            'status' => self::STATUS_ACTIVE,
            'plugin' => null,
        ]);

        return $inserted > 0 || self::getInstance()->connection()->fetchOne(
            'SELECT 1 FROM core_memory WHERE playthrough_id = :playthrough AND source_type = :individual '
            . 'AND source_key = :sourceKey AND episode = 1 AND owner_character_id = :owner',
            [
                'playthrough' => $playthroughId,
                'individual' => self::SOURCE_INDIVIDUAL,
                'sourceKey' => $work['source_key'],
                'owner' => $work['character_id'],
            ]
        ) !== false;
    }

    /**
     * Tells whether this NPC's extended_data currently enables the individual bank.
     */
    public static function npcIndividualMemoryEnabled(int $characterId): bool
    {
        return (int) self::getInstance()->connection()->fetchOne(
            'SELECT CASE WHEN ' . self::individualEnabledSql('CAST(:character AS integer)') . ' THEN 1 ELSE 0 END',
            ['character' => $characterId]
        ) === 1;
    }

    /**
     * Returns the end of the newest bank summary for this NPC, or the start of the timeline.
     *
     * @return array{gamets: int, gametm: int, event_id: int}
     */
    private static function individualCursor(string $playthroughId, int $characterId, bool $lock = false): array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            'SELECT gamets, gametm, source_id_to FROM core_memory WHERE playthrough_id = :playthrough '
            . 'AND source_type = :individual AND owner_character_id = :character '
            . 'ORDER BY gamets DESC, gametm DESC, source_id_to DESC LIMIT 1' . ($lock ? ' FOR SHARE' : ''),
            ['playthrough' => $playthroughId, 'individual' => self::SOURCE_INDIVIDUAL, 'character' => $characterId]
        );

        return $row === false
            ? ['gamets' => -1, 'gametm' => -1, 'event_id' => 0]
            : ['gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm'], 'event_id' => (int) $row['source_id_to']];
    }

    /**
     * Returns the SQL that lists context windows after the cursor with at least one visible event.
     */
    private static function individualWindowSql(): string
    {
        return 'SELECT w.source_key, w.source_id_from, w.source_id_to, w.gamets, w.gametm FROM ('
            . 'SELECT m.source_key, MIN(m.source_id_from) AS source_id_from, MAX(m.source_id_to) AS source_id_to, '
            . 'MAX(m.gamets) AS gamets, MAX(m.gametm) AS gametm FROM core_memory m '
            // A window marked done for having no dialogue does not count toward a batch.
            . "WHERE m.playthrough_id = :playthrough AND m.source_type = :context AND m.status <> 'skipped' GROUP BY m.source_key) w "
            . 'JOIN core_context_event f ON f.id = w.source_id_from AND f.playthrough_id = :playthrough '
            . 'JOIN core_context_event l ON l.id = w.source_id_to AND l.playthrough_id = :playthrough '
            . 'WHERE (w.gamets, w.gametm, w.source_id_to) > (:cursorGamets, :cursorGametm, :cursorEvent) '
            . 'AND (f.gamets, f.gametm, f.id) <= (l.gamets, l.gametm, l.id) '
            . 'AND EXISTS (SELECT 1 FROM core_context_event e WHERE e.playthrough_id = :playthrough '
            . 'AND (e.gamets, e.gametm, e.id) BETWEEN (f.gamets, f.gametm, f.id) AND (l.gamets, l.gametm, l.id) '
            . 'AND ' . self::visibleEventSql('e') . ') '
            . 'ORDER BY w.gamets, w.gametm, w.source_id_to';
    }

    /**
     * Returns the parameters of individualWindowSql() and of a visible-event check.
     *
     * @param array{gamets: int, gametm: int, event_id: int} $cursor
     * @param list<string> $visibleTypes
     * @param list<string> $partyTypes
     * @param list<string> $everyoneTypes
     * @return array<string, mixed>
     */
    private static function individualWindowParameters(
        string $playthroughId,
        int $characterId,
        array $visibleTypes,
        array $partyTypes,
        array $everyoneTypes,
        array $cursor
    ): array {
        return [
            'playthrough' => $playthroughId,
            'context' => self::SOURCE_CONTEXT,
            'cursorGamets' => $cursor['gamets'],
            'cursorGametm' => $cursor['gametm'],
            'cursorEvent' => $cursor['event_id'],
            'audience' => json_encode([['character_id' => $characterId]], JSON_THROW_ON_ERROR),
            'visibleTypes' => $visibleTypes === [] ? [''] : array_values($visibleTypes),
            'partyTypes' => $partyTypes === [] ? [''] : array_values($partyTypes),
            'everyoneTypes' => $everyoneTypes === [] ? [''] : array_values($everyoneTypes),
            'neverSummarizedTypes' => array_map(
                static fn (ContextEventType $type): string => $type->value,
                ContextEventType::NEVER_SUMMARIZED
            ),
        ];
    }

    /**
     * Returns the parameter types for a context-window query that checks visibility.
     *
     * @return array<string, int>
     */
    private static function individualWindowTypes(): array
    {
        return [
            'visibleTypes' => ArrayParameterType::STRING,
            'partyTypes' => ArrayParameterType::STRING,
            'everyoneTypes' => ArrayParameterType::STRING,
            'neverSummarizedTypes' => ArrayParameterType::STRING,
        ];
    }

    /**
     * Returns the SQL condition for "event $alias is lasting, spoken, and visible to :character".
     */
    private static function visibleEventSql(string $alias): string
    {
        return "{$alias}.expires_gamets IS NULL AND ({$alias}.dialogue_status IS NULL OR {$alias}.dialogue_status = 'spoken') "
            . "AND {$alias}.event_type NOT IN (:neverSummarizedTypes) AND {$alias}.event_type IN (:visibleTypes) AND ("
            . "{$alias}.event_type IN (:everyoneTypes) OR {$alias}.characters_present @> CAST(:audience AS jsonb) "
            . "OR ({$alias}.event_type IN (:partyTypes) AND {$alias}.party @> CAST(:audience AS jsonb)))";
    }

    /**
     * Reads a stored character_ids value as a list of character IDs; anything else in it is left out.
     *
     * @return array<int, int>
     */
    private static function characterIds(string $json): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_int')) : [];
    }

    /**
     * Returns memories that still need a minime-384 vector, newest first.
     *
     * A vector already stored under another model name is not returned, so a
     * later run does not overwrite it. An empty embedding_384 whose model
     * name is already something else is left alone for the same reason.
     *
     * @return array<int, array{id: int, text: string}>
     */
    public static function findUnembedded(int $dimensions, string $model, int $limit): array
    {
        self::assertSupportedEmbedding($dimensions, $model);
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            "SELECT id, text FROM core_memory WHERE status = 'active' AND embedding_384 IS NULL "
            . "AND (embedding_model IS NULL OR embedding_model = :model) AND btrim(text) <> '' "
            . 'ORDER BY id DESC LIMIT :limit',
            ['model' => $model, 'limit' => $limit]
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'text' => (string) $row['text']], $rows);
    }

    /**
     * Counts the memories findUnembedded() would return without a limit.
     */
    public static function countUnembedded(int $dimensions, string $model): int
    {
        self::assertSupportedEmbedding($dimensions, $model);

        return (int) self::getInstance()->connection()->fetchOne(
            "SELECT COUNT(*) FROM core_memory WHERE status = 'active' AND embedding_384 IS NULL "
            . "AND (embedding_model IS NULL OR embedding_model = :model) AND btrim(text) <> ''",
            ['model' => $model]
        );
    }

    /**
     * Stores the vector of one memory and the model that wrote it; returns false when the memory no longer exists.
     *
     * @param array<int, float> $embedding
     */
    public static function saveEmbedding(int $memoryId, int $dimensions, array $embedding, string $model): bool
    {
        $column = self::embeddingColumn($dimensions);
        self::assertSupportedEmbedding($dimensions, $model);
        self::assertVector($embedding);

        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_memory SET {$column} = CAST(:vector AS vector), embedding_model = :model, embedded_at = NOW() "
            . "WHERE id = :id AND {$column} IS NULL AND (embedding_model IS NULL OR embedding_model = :model)",
            ['vector' => self::vectorLiteral($embedding), 'model' => $model, 'id' => $memoryId]
        ) > 0;
    }

    /**
     * Reads, and locks, the memory one embedding is computed from, in the worker's shared-control capture; null when gone or empty.
     *
     * Transaction-neutral. The memory may belong to any playthrough; its own
     * playthrough is returned with it.
     *
     * @return array{id: int, playthrough_id: string, text: string}|null
     */
    public static function captureEmbeddingWork(int $memoryId): ?array
    {
        $row = self::getInstance()->connection()->fetchAssociative(
            "SELECT id, playthrough_id, text, tags FROM core_memory WHERE id = :id AND btrim(text) <> '' FOR SHARE",
            ['id' => $memoryId]
        );

        return $row === false ? null : [
            'id' => (int) $row['id'], 'playthrough_id' => (string) $row['playthrough_id'], 'text' => (string) $row['text'], 'tags' => (string) $row['tags'],
        ];
    }

    /**
     * Stores a captured embedding in the worker's guarded publication, only on the exact unchanged memory row.
     *
     * Transaction-neutral. Returns false, writing nothing, when the memory
     * was deleted, its playthrough, text or tags changed since the capture, or it
     * already has a vector or another model's name. A deleted memory is never
     * recreated, and a different model's vector is never replaced.
     *
     * @param array{id: int, playthrough_id: string, text: string, tags: string} $work
     * @param array<int, float> $embedding
     */
    public static function commitEmbedding(array $work, int $dimensions, array $embedding, string $model): bool
    {
        $column = self::embeddingColumn($dimensions);
        self::assertSupportedEmbedding($dimensions, $model);
        self::assertVector($embedding);

        return self::getInstance()->connection()->executeStatement(
            "UPDATE core_memory SET {$column} = CAST(:vector AS vector), embedding_model = :model, embedded_at = NOW() "
            . "WHERE id = :id AND playthrough_id = :playthrough AND text = :text AND tags = :tags AND {$column} IS NULL "
            . 'AND (embedding_model IS NULL OR embedding_model = :model)',
            [
                'vector' => self::vectorLiteral($embedding), 'model' => $model, 'id' => $work['id'],
                'playthrough' => $work['playthrough_id'], 'text' => $work['text'], 'tags' => $work['tags'],
            ]
        ) > 0;
    }

    /**
     * Returns the vector column memory search uses. Only the installed 384-number model is accepted.
     */
    private static function embeddingColumn(int $dimensions): string
    {
        if ($dimensions !== self::EMBEDDING_DIMENSIONS) {
            throw new LogicException('Memory search uses ' . self::EMBEDDING_MODEL . '.');
        }

        return 'embedding_384';
    }

    /**
     * Refuses a size or model name other than the installed MiniMe model, before any row is read or written.
     */
    private static function assertSupportedEmbedding(int $dimensions, string $model): void
    {
        if ($dimensions !== self::EMBEDDING_DIMENSIONS || $model !== self::EMBEDDING_MODEL) {
            throw new LogicException('Memory indexing uses ' . self::EMBEDDING_MODEL . '.');
        }
    }

    /**
     * Refuses a vector that is not a list of the installed model's length.
     *
     * @param array<int, float> $embedding
     */
    private static function assertVector(array $embedding): void
    {
        if (count($embedding) !== self::EMBEDDING_DIMENSIONS || !array_is_list($embedding)) {
            throw new LogicException('An embedding must be ' . self::EMBEDDING_DIMENSIONS . ' numbers.');
        }
    }

    /**
     * Writes a vector in pgvector's text form, such as "[0.1,-0.2]".
     *
     * @param array<int, float> $embedding
     */
    private static function vectorLiteral(array $embedding): string
    {
        return '[' . implode(',', array_map(static fn (float $value): string => sprintf('%.8g', $value), $embedding)) . ']';
    }

    /**
     * Returns the SQL of the memory.middle_term.enabled override in a table alias's metadata.settings: 'true', 'false' or NULL.
     *
     * It reads the override as ConfigManager does: the exact key, else the
     * first other spelling, in stored order, that trims and lowercases (ASCII)
     * to it; then a JSON boolean, the integer 0 or 1, or a boolean word after
     * the same trimming and lowercasing. Any other value gives NULL, so the
     * next level decides, as ConfigManager skips an invalid override.
     */
    public static function middleTermOverride(string $alias): string
    {
        // ConfigManager's OVERRIDES_FIELD, MIDDLE_TERM_ENABLED, TRUE_WORDS and FALSE_WORDS, with PHP's trim() and strtolower().
        $normalize = static fn (string $text): string => "translate(btrim({$text}, E' \\t\\n\\r\\x0B'), "
            . "'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')";
        $settings = "CASE WHEN jsonb_typeof({$alias}.metadata->'settings') = 'object' THEN {$alias}.metadata->'settings' END";
        $word = $normalize("s.value #>> '{}'");

        return '(SELECT CASE '
            . "WHEN jsonb_typeof(s.value) = 'boolean' THEN s.value::text "
            . "WHEN jsonb_typeof(s.value) = 'number' AND s.value::text IN ('0', '1') THEN CASE s.value::text WHEN '1' THEN 'true' ELSE 'false' END "
            . "WHEN jsonb_typeof(s.value) = 'string' AND {$word} IN ('1', 'true', 'yes', 'on') THEN 'true' "
            . "WHEN jsonb_typeof(s.value) = 'string' AND {$word} IN ('0', 'false', 'no', 'off') THEN 'false' END "
            . "FROM jsonb_each({$settings}) WITH ORDINALITY s(key, value, position) "
            . 'WHERE ' . $normalize('s.key') . " = 'memory.middle_term.enabled' "
            . "ORDER BY s.key = 'memory.middle_term.enabled' DESC, s.position LIMIT 1)";
    }

    /**
     * Returns the SQL condition for "NPC n, with profile p, qualifies for middle-term memory".
     *
     * The NPC is active, middle-term memory is enabled for it, and it holds
     * a current actor link in core_npc_actor, which is a qualification, not
     * proof the actor is present in this load. The check sits before the
     * candidate LIMIT and uses core_npc_actor_character_idx, so NPCs without
     * a link cannot crowd out ones that have one. The aliases are fixed; no
     * caller SQL is taken. NpcDAO uses the same condition for the worker
     * capture and publication. The enabled test gives the value
     * ConfigManager::explain() gives (middleTermOverride()) when p is the
     * assigned profile. NPC defaults and then :globalEnabled supply missing values.
     */
    public static function middleTermEligibleSql(): string
    {
        return "n.metadata->>'active' = 'true' AND COALESCE(" . self::middleTermOverride('n') . ', '
            . self::middleTermOverride('p') . ', ' . self::npcDefaultsOverride() . ", :globalEnabled) = 'true' "
            . 'AND EXISTS (SELECT 1 FROM core_npc_actor a WHERE a.character_id = n.character_id)';
    }

    /**
     * Returns the SQL of the memory.middle_term.enabled override of the NPC defaults profile: 'true', 'false' or NULL.
     *
     * The row is found by its role (ConfigManager::NPC_DEFAULTS_ROLE), read as
     * middleTermOverride() reads any profile, so callers need no join or
     * parameter of their own. NULL without the row, or when it leaves the
     * setting open or holds an invalid value, so Global decides.
     */
    public static function npcDefaultsOverride(): string
    {
        return '(SELECT ' . self::middleTermOverride('d') . " FROM core_profiles d WHERE d.settings_role = '"
            . ConfigManager::NPC_DEFAULTS_ROLE . "')";
    }

    /**
     * Returns the SQL condition for "memory m is remembered by the character given as SQL expression".
     */
    public static function rememberedBy(string $character): string
    {
        // A forgotten memory (Memories page) is remembered by nobody; its row stays so no worker writes it again.
        // A memory a plugin added is kept while that plugin is disabled or removed, but only recalled while it is enabled.
        return "(m.status = 'active' AND (m.owner_character_id = {$character} OR (m.owner_character_id IS NULL "
            . "AND m.character_ids @> jsonb_build_array({$character}))) AND (m.plugin_id IS NULL OR EXISTS ("
            . "SELECT 1 FROM core_plugins x WHERE x.id = m.plugin_id AND x.state = '" . PluginState::Enabled->value . "')))";
    }

    /**
     * Tells whether the NPC expression has its own individual memory bank switched on.
     *
     * The flag lives only on that NPC's extended_data. A missing key, an empty
     * value and a PHP-empty value are off. Nothing in a profile or in global
     * settings is read.
     */
    public static function individualEnabledSql(string $character): string
    {
        return 'COALESCE((SELECT ' . self::individualFlagSql('imb') . " FROM core_npc imb WHERE imb.character_id = {$character}), false)";
    }

    /**
     * Returns the SQL of one NPC row's individual-memory flag, as a boolean.
     */
    public static function individualFlagSql(string $alias): string
    {
        $value = "{$alias}.extended_data->'" . self::INDIVIDUAL_MEMORY_KEY . "'";

        return "(jsonb_typeof({$alias}.extended_data) = 'object' AND jsonb_exists({$alias}.extended_data, '"
            . self::INDIVIDUAL_MEMORY_KEY . "') AND CASE jsonb_typeof({$value}) "
            . "WHEN 'boolean' THEN {$value} = 'true'::jsonb "
            . "WHEN 'number' THEN ({$value} #>> '{}')::numeric <> 0 "
            . "WHEN 'string' THEN ({$value} #>> '{}') <> '' AND ({$value} #>> '{}') <> '0' "
            . "WHEN 'array' THEN jsonb_array_length({$value}) > 0 "
            . "WHEN 'object' THEN {$value} <> '{}'::jsonb ELSE false END)";
    }

    /**
     * Returns the SQL for memories this character may recall.
     *
     * Diary, letter and every other non-context source keep rememberedBy().
     * Shared context summaries are used only while the NPC's own bank is off.
     * Bank rows are used only while it is on, and only for their owner.
     */
    public static function bankRecallSql(string $character): string
    {
        $enabled = self::individualEnabledSql($character);
        $remembered = self::rememberedBy($character);

        return '('
            . "(m.source_type NOT IN ('" . self::SOURCE_CONTEXT . "', '" . self::SOURCE_INDIVIDUAL . "') AND {$remembered})"
            . " OR ({$enabled} AND m.source_type = '" . self::SOURCE_INDIVIDUAL . "' AND m.owner_character_id = {$character} AND m.status = 'active')"
            . " OR (NOT {$enabled} AND m.source_type = '" . self::SOURCE_CONTEXT . "' AND {$remembered})"
            . ')';
    }

    /**
     * Returns the database connection behind the shared EntityManager.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before reading or writing memories.'
        );
    }
}
