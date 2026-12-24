<?php

/**
 * Reads the lines an NPC may write a requested diary entry about, and keeps those entries.
 *
 * A requested entry is written only when the player asks for it from this
 * machine. Its sources are confirmed, played dialogue involving the NPC and
 * the player in the active playthrough, read with fail-closed checks.
 * Requested entries may include dialogue the NPC heard or witnessed;
 * automatic wait entries keep the speaker-to-player rule. Entries are rows of
 * core_npc_diary with source requested; automatic entries after a wait or a
 * sleep are rows with source after_wait or after_sleep, and Background Life
 * entries (written by BglDAO) rows with source background_life. Every written
 * entry can become a private memory of its author (BglDiarySource). The
 * dialogue route also reads an NPC's newest requested entry into that NPC's own
 * reply prompt when its assigned named profile opts in
 * (ConfigManager::DIARY_LATEST_CONTEXT_ENABLED).
 *
 * A row is "running" while its one provider call is out and "written" once
 * its text is stored; one row per playthrough, NPC and source digest, so the
 * same lines never cost a second call. Every method that reads or writes for
 * a request is transaction-neutral and runs inside
 * Playthrough::captureWorkerControl() or withCurrentWorkerCapture(), so a
 * save, load or switch in between drops the work. PostgreSQL only.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\ConfigManager\ConfigManager;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;

final class RequestedDiaryDAO
{
    public const RUNNING = 'running';
    public const WRITTEN = 'written';
    // The source of an automatic entry in core_npc_diary. after_wait is the legacy value; after_sleep is only what a sleep claim records.
    public const PROVENANCE_AFTER_WAIT = 'after_wait';
    public const PROVENANCE_AFTER_SLEEP = 'after_sleep';
    // The source of an entry the player asked for.
    public const PROVENANCE_REQUESTED = 'requested';
    // The source of an entry an NPC wrote in Background Life (BglDAO), shown read-only in the diary book.
    public const PROVENANCE_BACKGROUND_LIFE = 'background_life';

    // At most this many newest eligible lines are sent, each cut to MAX_SOURCE_CHARS, all within MAX_TOTAL_SOURCE_CHARS.
    // MAX_SOURCES is the top of diary.history_events, which sets the count for each NPC.
    public const MAX_SOURCES = 60;
    public const MAX_SOURCE_CHARS = 600;
    public const MAX_TOTAL_SOURCE_CHARS = 18000;
    public const MAX_ENTRY_CHARS = 4000;
    public const MAX_READ_ENTRIES = 20;
    // The diary book pages back at most this far into one NPC's merged entries, and lists at most this many diarists.
    public const MAX_BOOK_OFFSET = 1000;
    public const MAX_DIARISTS = 200;
    // Age in wall-clock seconds after which a running wait diary belongs to a call that died; the cooldown is a setting.
    public const WAIT_RUNNING_STALE_SECONDS = 300;

    // How many newest candidate rows are checked; a malformed or private row still uses up a place.
    private const CANDIDATE_ROWS = 400;
    private const MAX_JSON_BYTES = 16384;
    private const MAX_NAME_CHARS = 128;
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const DIGEST_VERSION = 'requested-diary.v1';
    private const ATTRIBUTED_DIGEST_VERSION = 'requested-diary.v2';
    private const CONSENT_VERSION = 'requested-diary.consent.v2';

    // The only keys a qualifying dialogue row may carry: those of PrismaHistoryReadDAO, and the kept translation of a reply.
    private const PAYLOAD_KEYS = ['text', 'speaker_name', 'listener_name', 'input_mode', 'mood',
        'emotion_intensity', 'lang', 'gesture', 'source', 'nearby', 'visibility', 'translation'];
    // Older replies may carry this translation object. Diary input uses only the source text.
    private const TRANSLATION_KEYS = ['provider', 'text', 'source_language', 'target_language', 'applied_to'];
    // playback_session_id is internal playback proof; it qualifies the event but is never sent to the provider.
    // multichat marks a line of a group conversation (DialogueEventRecorder); without it nearly every live line was dropped.
    private const METADATA_KEYS = ['speech_confirmation', 'reason', 'message_id', 'conversation_id',
        'playback_gamets', 'playback_gametm', 'playback_session_id', 'rechat_hearers', 'visibility', 'multichat'];
    private const PERSON_KEYS = ['player', 'character_id', 'role', 'rid'];

    private const ENTRY_COLUMNS = 'id, character_id, gamets, gametm, first_event_id, last_event_id, source_count, '
        . 'connector_id, text, written_at';
    // When game time matches, a requested entry precedes a wait entry, which precedes a sleep entry; then the higher id.
    private const MERGE_RANK = [self::PROVENANCE_REQUESTED => 0, self::PROVENANCE_AFTER_WAIT => 1, self::PROVENANCE_AFTER_SLEEP => 2,
        self::PROVENANCE_BACKGROUND_LIFE => 3];

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Uses the EntityManager shared by every DAO.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the NPC a request names and the diary connector of its own assigned profile, or refuses.
     *
     * The playthrough must be the active one and still on the given load
     * (its load session). The assigned profile can override the global diary model.
     * Its destination holds the stored values that decide
     * where the lines go, typed as LlmConnector's getters return them. Call
     * it inside the capture's reader or a publication.
     *
     * @return array{character_id: int, name: string, connector_id: int, destination: array{connector_id: int, label: ?string,
     *         driver: ?string, url: ?string, model: ?string, provider: ?string, api_badge_id: ?int}}
     * @throws DomainException no_loaded_game, unknown_character or no_diary_connector.
     */
    public static function readSubject(string $playthroughId, string $sessionId, int $characterId): array
    {
        $connection = self::connection();
        $loaded = $connection->fetchOne(
            'SELECT 1 FROM core_playthrough WHERE active AND playthrough_id = ? AND companion_comment_session = ?',
            [$playthroughId, $sessionId]
        );
        if ($loaded === false) {
            throw new DomainException('no_loaded_game');
        }
        $npc = $connection->fetchAssociative(
            'SELECT n.canonical_name, c.id, c.label, c.driver, c.url, c.model, c.provider, c.api_badge_id FROM core_npc n '
            . 'LEFT JOIN core_profiles p ON p.id = n.profile_id '
            . 'LEFT JOIN core_llm_connector c ON c.id = COALESCE(p.diary_connector_id, CAST(? AS integer)) '
            . 'WHERE n.character_id = ?',
            [ConfigManager::diaryConnectorId(), $characterId]
        );
        if ($npc === false) {
            throw new DomainException('unknown_character');
        }
        $connectorId = $npc['id'] === null ? 0 : (int) $npc['id'];
        if ($connectorId < 1) {
            throw new DomainException('no_diary_connector');
        }

        return [
            'character_id' => $characterId,
            'name' => mb_substr(trim((string) $npc['canonical_name']), 0, self::MAX_NAME_CHARS),
            'connector_id' => $connectorId,
            'destination' => [
                'connector_id' => $connectorId,
                'label' => $npc['label'] === null ? null : (string) $npc['label'],
                'driver' => $npc['driver'] === null ? null : (string) $npc['driver'],
                'url' => $npc['url'] === null ? null : (string) $npc['url'],
                'model' => $npc['model'] === null ? null : (string) $npc['model'],
                'provider' => $npc['provider'] === null ? null : (string) $npc['provider'],
                'api_badge_id' => $npc['api_badge_id'] === null ? null : (int) $npc['api_badge_id'],
            ],
        ];
    }

    /**
     * Returns the NPC's newest eligible lines, oldest first, cut to the limits.
     *
     * A line qualifies only when it is a spoken, confirmed dialogue event the
     * game played, every key is known and nothing marks it as not public.
     * By default the NPC is its one speaker and the player its one listener.
     * When $includeNpcInConversation is true, the NPC may instead be a
     * listener or present, and the player's own typed or spoken lines count
     * (reason player_input, as the Player diary reads them).
     * Lines that fail any check are skipped, never repaired. With $through
     * only lines at or before that moment [gamets, gametm] count;
     * $maxSources can only lower MAX_SOURCES.
     *
     * @param array{0: int, 1: int}|null $through
     * The attributed shape is returned only when $includeNpcInConversation is true.
     *
     * @return list<array{event_id: int, gamets: int, gametm: int, text: string, speaker_id?: int|string,
     *         listener_id?: int|string, npc_role?: string, speaker_name?: ?string, listener_name?: ?string}>
     */
    public static function readSources(
        string $playthroughId,
        int $characterId,
        ?array $through = null,
        int $maxSources = self::MAX_SOURCES,
        bool $includeNpcInConversation = false,
    ): array
    {
        $npcRoles = $includeNpcInConversation ? ['speaker', 'listener', 'present'] : ['speaker'];
        $participantFilter = implode(' OR ', array_fill(0, count($npcRoles), 'characters_present @> CAST(? AS JSONB)'));
        $participantParams = array_map(
            static fn (string $role): string => json_encode(
                [['character_id' => $characterId, 'role' => $role]],
                JSON_THROW_ON_ERROR
            ),
            $npcRoles
        );
        $rows = self::connection()->fetchAllAssociative(
            "SELECT id, gamets, gametm, payload, context_metadata, characters_present FROM core_context_event "
            . "WHERE playthrough_id = ? AND event_type = 'dialogue' AND dialogue_status = 'spoken' "
            . "AND context_metadata->>'speech_confirmation' = 'confirmed' "
            . ($includeNpcInConversation ? "AND context_metadata->>'reason' IN ('played', 'player_input') " : "AND context_metadata->>'reason' = 'played' ")
            . 'AND (' . $participantFilter . ') '
            . 'AND LENGTH(payload::text) <= ' . self::MAX_JSON_BYTES . ' '
            . 'AND LENGTH(context_metadata::text) <= ' . self::MAX_JSON_BYTES . ' '
            . 'AND LENGTH(characters_present::text) <= ' . self::MAX_JSON_BYTES . ' '
            . ($through === null ? '' : 'AND (gamets, gametm) <= (?, ?) ')
            . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . self::CANDIDATE_ROWS,
            [$playthroughId, ...$participantParams, ...($through ?? [])]
        );

        $sources = [];
        $total = 0;
        foreach ($rows as $row) {
            $source = self::eligibleSource($row, $characterId, $includeNpcInConversation);
            if ($source === null) {
                continue;
            }
            $source['text'] = mb_substr($source['text'], 0, self::MAX_SOURCE_CHARS);
            if ($total + mb_strlen($source['text']) > self::MAX_TOTAL_SOURCE_CHARS) {
                break;
            }
            $total += mb_strlen($source['text']);
            $selected = [
                'event_id' => (int) $row['id'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'text' => $source['text'],
            ];
            if ($includeNpcInConversation) {
                $selected += array_diff_key($source, ['text' => true]);
            }
            $sources[] = $selected;
            if (count($sources) >= min($maxSources, self::MAX_SOURCES)) {
                break;
            }
        }

        return array_reverse($sources);
    }

    /**
     * Returns the digest of an NPC's source lines, which keys its entry. Attributed lines also bind the speaker, listener,
     * diarist role and displayed participant names to the digest.
     *
     * Event IDs are never reused, so a line spoken again after a load gives a
     * new digest even when its text is the same.
     *
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string, speaker_id?: int|string,
     *         listener_id?: int|string, npc_role?: string, speaker_name?: ?string, listener_name?: ?string, context_line?: string}> $sources
     */
    public static function sourceDigest(int $characterId, array $sources): string
    {
        $attributed = isset($sources[0]['speaker_id']);
        $lines = array_map(static function (array $source) use ($attributed): array {
            $line = [$source['event_id'], $source['gamets'], $source['gametm'], $source['text']];
            if ($attributed) {
                array_push(
                    $line,
                    $source['speaker_id'],
                    $source['listener_id'],
                    $source['npc_role'],
                    $source['speaker_name'],
                    $source['listener_name'],
                    $source['context_line'] ?? null,
                );
            }

            return $line;
        }, $sources);
        $version = $attributed ? self::ATTRIBUTED_DIGEST_VERSION : self::DIGEST_VERSION;

        return hash('sha256', json_encode([$version, $characterId, $lines], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Returns the fingerprint the player consents to: exact lines and profile context, the NPC's name and connector destination.
     *
     * @param array{character_id: int, name: string, destination: array<string, mixed>} $subject
     */
    public static function consentFingerprint(string $sourceDigest, array $subject, string $profileContext, array $context = []): string
    {
        return hash('sha256', json_encode(
            [
                self::CONSENT_VERSION,
                $sourceDigest,
                // The previous page and recollections sent with the lines; none keeps the fingerprint of an older preview.
                hash('sha256', $context === [] ? $profileContext : $profileContext . "\n" . implode("\n", $context)),
                $subject['character_id'],
                $subject['name'],
                $subject['destination'],
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * Returns the written entry for exactly these source lines, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findWritten(string $playthroughId, int $characterId, string $digest): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT ' . self::ENTRY_COLUMNS . ' FROM core_npc_diary '
            . "WHERE source = 'requested' AND playthrough_id = ? AND character_id = ? AND source_digest = ? AND status = ?",
            [$playthroughId, $characterId, $digest, self::WRITTEN]
        );

        return $row === false ? null : self::entryView($row);
    }

    /**
     * Claims the one provider call for these source lines, or returns the entry already written for them.
     *
     * Call it inside the publication fence while holding the playthrough's
     * diary lock: every running row of the playthrough then belongs to a
     * request that ended without cleaning up, so other running rows are
     * removed and a running row for the same lines is taken over (adopted).
     * A written row is never touched.
     *
     * @param array{character_id: int, connector_id: int} $subject
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string, speaker_id?: int|string,
     *         listener_id?: int|string, npc_role?: string, speaker_name?: ?string, listener_name?: ?string}> $sources At least one line.
     * @return array{claimed: bool, entry: ?array<string, mixed>}
     * @throws DomainException operation_reused when the operation ID already names another row.
     */
    public static function claim(string $playthroughId, array $subject, array $sources, string $digest, string $operationId): array
    {
        if ($sources === []) {
            throw new LogicException('A diary claim needs at least one source line.');
        }
        $connection = self::connection();
        $taken = $connection->fetchAssociative(
            'SELECT playthrough_id, character_id, source_digest FROM core_npc_diary WHERE operation_id = ?',
            [$operationId]
        );
        if ($taken !== false && [$taken['playthrough_id'], (int) $taken['character_id'], $taken['source_digest']]
            !== [$playthroughId, $subject['character_id'], $digest]) {
            throw new DomainException('operation_reused');
        }
        $connection->executeStatement(
            "DELETE FROM core_npc_diary WHERE source = 'requested' AND playthrough_id = ? AND status = ? AND NOT (character_id = ? AND source_digest = ?)",
            [$playthroughId, self::RUNNING, $subject['character_id'], $digest]
        );
        $last = $sources[count($sources) - 1];
        $claimed = $connection->fetchOne(
            'INSERT INTO core_npc_diary (source, playthrough_id, character_id, source_digest, operation_id, status, connector_id, '
            . 'source_event_ids, first_event_id, last_event_id, source_count, gamets, gametm, started_at) '
            . "VALUES ('requested', ?, ?, ?, ?, ?, ?, CAST(? AS JSONB), ?, ?, ?, ?, ?, CLOCK_TIMESTAMP()) "
            . "ON CONFLICT (playthrough_id, character_id, source_digest) WHERE source = 'requested' DO UPDATE SET operation_id = EXCLUDED.operation_id, "
            . 'connector_id = EXCLUDED.connector_id, started_at = EXCLUDED.started_at '
            . 'WHERE core_npc_diary.status = ? RETURNING id',
            [
                $playthroughId, $subject['character_id'], $digest, $operationId, self::RUNNING, $subject['connector_id'],
                json_encode(array_column($sources, 'event_id'), JSON_THROW_ON_ERROR),
                $sources[0]['event_id'], $last['event_id'], count($sources), $last['gamets'], $last['gametm'], self::RUNNING,
            ]
        );
        if ($claimed !== false) {
            return ['claimed' => true, 'entry' => null];
        }

        return ['claimed' => false, 'entry' => self::findWritten($playthroughId, $subject['character_id'], $digest)];
    }

    /**
     * Stores the text of a claimed call and returns the entry, or null when the claim was cancelled or removed meanwhile.
     *
     * Call it inside the publication fence.
     *
     * @return array<string, mixed>|null
     */
    public static function publish(string $operationId, string $text): ?array
    {
        $row = self::connection()->fetchAssociative(
            'UPDATE core_npc_diary SET status = ?, text = ?, written_at = CLOCK_TIMESTAMP() '
            . "WHERE source = 'requested' AND operation_id = ? AND status = ? RETURNING " . self::ENTRY_COLUMNS,
            [self::WRITTEN, $text, $operationId, self::RUNNING]
        );

        return $row === false ? null : self::entryView($row);
    }

    /**
     * Removes the running claim of an operation, so the same lines can be asked for again; tells whether there was one.
     *
     * A written entry is never removed here.
     */
    public static function release(string $operationId): bool
    {
        return self::connection()->executeStatement(
            "DELETE FROM core_npc_diary WHERE source = 'requested' AND operation_id = ? AND status = ?",
            [$operationId, self::RUNNING]
        ) === 1;
    }

    /**
     * Tells whether an operation wrote an entry.
     */
    public static function operationWrote(string $operationId): bool
    {
        return self::connection()->fetchOne(
            "SELECT 1 FROM core_npc_diary WHERE source = 'requested' AND operation_id = ? AND status = ?",
            [$operationId, self::WRITTEN]
        ) !== false;
    }

    /**
     * Returns the NPC's written entries in the loaded game, newest first, from one read snapshot.
     *
     * Only exactly this NPC's rows of the active playthrough are read, and
     * only while the given load is still the current one. Absent or false
     * $includeAutomatic keeps that requested list and its existing fields.
     * True reads this NPC's written after_wait and after_sleep rows in the
     * same snapshot, after that load check, at most $limit from each read,
     * and returns the newest $limit of the two. Game time orders them. A tie
     * is requested, then after_wait, then after_sleep, then the higher id.
     * Every merged entry carries provenance. An automatic entry keeps id,
     * character_id, gamets, gametm, source_count, text and finished_at, and
     * finished_at uses the same published-time form as a requested written_at.
     *
     * @return list<array<string, mixed>>
     * @throws DomainException no_loaded_game when the load is no longer current.
     * @throws InvalidArgumentException When the limit is outside 1 to MAX_READ_ENTRIES.
     */
    public static function readEntries(
        string $playthroughId,
        string $sessionId,
        int $characterId,
        int $limit,
        bool $includeAutomatic = false,
    ): array {
        if ($limit < 1 || $limit > self::MAX_READ_ENTRIES) {
            throw new InvalidArgumentException('The entry limit is out of range.');
        }
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Diary entries need their own read snapshot.');
        }

        return $connection->transactional(static function (Connection $connection) use (
            $playthroughId,
            $sessionId,
            $characterId,
            $limit,
            $includeAutomatic,
        ): array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            if ($connection->fetchOne(
                'SELECT 1 FROM core_playthrough WHERE active AND playthrough_id = ? AND companion_comment_session = ?',
                [$playthroughId, $sessionId]
            ) === false) {
                throw new DomainException('no_loaded_game');
            }
            $requested = $connection->fetchAllAssociative(
                'SELECT ' . self::ENTRY_COLUMNS . ' FROM core_npc_diary '
                . "WHERE source = 'requested' AND playthrough_id = ? AND character_id = ? AND status = ? "
                . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . $limit,
                [$playthroughId, $characterId, self::WRITTEN]
            );
            if (!$includeAutomatic) {
                return array_map(self::entryView(...), $requested);
            }
            $automatic = $connection->fetchAllAssociative(
                'SELECT id, character_id, gamets, gametm, source_count, text, written_at AS finished_at, source AS provenance '
                . "FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND playthrough_id = ? AND character_id = ? AND status = 'written' "
                . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . $limit,
                [$playthroughId, $characterId]
            );

            return self::mergedEntryViews($requested, $automatic, $limit);
        });
    }

    /** Read the same published text as the book, only while this load and author match. */
    public static function audioText(string $playthroughId, string $sessionId, int $characterId, int $entryId): string {
        $row = self::connection()->fetchAssociative(
            'SELECT d.text FROM core_playthrough p LEFT JOIN core_npc_diary d ON d.playthrough_id = p.playthrough_id '
            . 'AND d.character_id = ? AND d.id = ? AND d.status = ? AND d.source IN (?) '
            . 'WHERE p.active AND p.playthrough_id = ? AND p.companion_comment_session = ?',
            [$characterId, $entryId, self::WRITTEN, self::bookSources(true), $playthroughId, $sessionId],
            [3 => ArrayParameterType::STRING]
        );
        if ($row === false) {
            throw new DomainException('no_loaded_game');
        }
        if (trim((string) $row['text']) === '') {
            throw new DomainException('entry_unavailable');
        }

        return mb_substr($row['text'], 0, self::MAX_ENTRY_CHARS);
    }

    /**
     * Reads one page of an NPC's diary book: requested entries, automatic after_wait/after_sleep entries when asked for,
     * and the entries it wrote in Background Life, merged newest first like readEntries.
     *
     * The load check and the read share one REPEATABLE READ, read-only snapshot. One more row than the page is read,
     * so "more" says whether older entries exist. A Background Life entry has no PC clock time, so it sorts as gametm 0.
     * Each entry's provenance is its source.
     *
     * @return array{entries: list<array<string, mixed>>, more: bool}
     * @throws DomainException no_loaded_game when the load is no longer current.
     * @throws InvalidArgumentException When the limit or offset is out of range.
     */
    public static function readBook(
        string $playthroughId,
        string $sessionId,
        int $characterId,
        int $limit,
        int $offset,
        bool $includeAutomatic,
    ): array {
        if ($limit < 1 || $limit > self::MAX_READ_ENTRIES || $offset < 0 || $offset > self::MAX_BOOK_OFFSET) {
            throw new InvalidArgumentException('The diary page is out of range.');
        }
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Diary entries need their own read snapshot.');
        }

        return $connection->transactional(static function (Connection $connection) use (
            $playthroughId,
            $sessionId,
            $characterId,
            $limit,
            $offset,
            $includeAutomatic,
        ): array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            self::requireLoad($connection, $playthroughId, $sessionId);
            $rows = $connection->fetchAllAssociative(
                'SELECT id, character_id, gamets, gametm, source_count, text, written_at, source FROM core_npc_diary '
                . 'WHERE playthrough_id = ? AND character_id = ? AND status = ? AND source IN (?)'
                . ' ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . $offset,
                [$playthroughId, $characterId, self::WRITTEN, self::bookSources($includeAutomatic)],
                [3 => ArrayParameterType::STRING]
            );
            $entries = array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'character_id' => (int) $row['character_id'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'source_count' => $row['source_count'] === null ? null : (int) $row['source_count'],
                'text' => mb_substr((string) $row['text'], 0, self::MAX_ENTRY_CHARS),
                'written_at' => self::publishedAt($row['written_at']),
                'provenance' => (string) $row['source'],
            ], array_slice($rows, 0, $limit));

            return ['entries' => $entries, 'more' => count($rows) > $limit];
        });
    }

    /**
     * Returns the newest written NPC diary entries of a playthrough up to a game time, of every source, newest first.
     *
     * For the plugin API's diaries()->recent(); null $characterId reads every NPC. Texts are cut to MAX_ENTRY_CHARS.
     *
     * @return list<array{id: int, character_id: int, gamets: int, source: string, text: string}>
     */
    public static function recentWritten(string $playthroughId, ?int $characterId, int $upToGamets, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT id, character_id, gamets, source, text FROM core_npc_diary WHERE playthrough_id = ? AND status = ? AND text IS NOT NULL '
            . 'AND gamets <= ?' . ($characterId === null ? '' : ' AND character_id = ?')
            . ' ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . max(1, $limit),
            array_values(array_filter([$playthroughId, self::WRITTEN, $upToGamets, $characterId], static fn (mixed $value): bool => $value !== null))
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'character_id' => (int) $row['character_id'],
            'gamets' => (int) $row['gamets'],
            'source' => (string) $row['source'],
            'text' => mb_substr((string) $row['text'], 0, self::MAX_ENTRY_CHARS),
        ], $rows);
    }

    /**
     * Lists the NPCs with diary entries in the loaded playthrough, the one who wrote most recently (by game time) first.
     *
     * Counts requested entries, automatic after_wait/after_sleep entries when asked for, and Background Life entries.
     * At most $limit NPCs come back; "more" says whether others exist. Names are current catalog names.
     *
     * @return array{diarists: list<array{character_id: int, name: string, entries: int, latest_gamets: int}>, more: bool}
     * @throws DomainException no_loaded_game when the load is no longer current.
     */
    public static function readDiarists(string $playthroughId, string $sessionId, bool $includeAutomatic, int $limit): array
    {
        if ($limit < 1 || $limit > self::MAX_DIARISTS) {
            throw new InvalidArgumentException('The diarist limit is out of range.');
        }
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Diary entries need their own read snapshot.');
        }

        return $connection->transactional(static function (Connection $connection) use ($playthroughId, $sessionId, $includeAutomatic, $limit): array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            self::requireLoad($connection, $playthroughId, $sessionId);
            $rows = $connection->fetchAllAssociative(
                'SELECT d.character_id, n.canonical_name, COUNT(*) AS entries, MAX(d.gamets) AS latest FROM core_npc_diary d '
                . 'JOIN core_npc n ON n.character_id = d.character_id '
                . 'WHERE d.playthrough_id = :playthrough AND d.status = :written AND d.source IN (:sources) '
                . 'GROUP BY d.character_id, n.canonical_name ORDER BY MAX(d.gamets) DESC, d.character_id LIMIT ' . ($limit + 1),
                ['playthrough' => $playthroughId, 'written' => self::WRITTEN, 'sources' => self::bookSources($includeAutomatic)],
                ['sources' => ArrayParameterType::STRING]
            );
            $diarists = array_map(static fn (array $row): array => [
                'character_id' => (int) $row['character_id'],
                'name' => mb_substr((string) $row['canonical_name'], 0, self::MAX_NAME_CHARS),
                'entries' => (int) $row['entries'],
                'latest_gamets' => (int) $row['latest'],
            ], array_slice($rows, 0, $limit));

            return ['diarists' => $diarists, 'more' => count($rows) > $limit];
        });
    }

    /**
     * The sources the Diaries page shows: requested and Background Life entries, and automatic ones when it asks for them.
     *
     * @return list<string>
     */
    private static function bookSources(bool $includeAutomatic): array
    {
        return $includeAutomatic
            ? [self::PROVENANCE_REQUESTED, self::PROVENANCE_AFTER_WAIT, self::PROVENANCE_AFTER_SLEEP, self::PROVENANCE_BACKGROUND_LIFE]
            : [self::PROVENANCE_REQUESTED, self::PROVENANCE_BACKGROUND_LIFE];
    }

    /**
     * Read only opted-in authors with one unambiguous actor. Never use a temporary party profile
     * or the NPC defaults to issue an item. The current load and all book pages share a snapshot.
     *
     * @return list<array<string, mixed>>
     */
    public static function physicalBooks(string $playthroughId, string $sessionId): array
    {
        return self::connection()->transactional(static function (Connection $connection) use ($playthroughId, $sessionId): array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            self::requireLoad($connection, $playthroughId, $sessionId);
            $sql = <<<'SQL'
                SELECT authors.*, entry.gamets, entry.text
                FROM (
                    SELECT n.character_id, n.canonical_name, actor.plugin, actor.refid
                    FROM core_profiles p
                    JOIN core_npc n ON n.profile_id = p.id
                    JOIN LATERAL (
                        SELECT min(a.plugin) AS plugin, min(a.refid) AS refid
                        FROM core_npc_actor a WHERE a.character_id = n.character_id HAVING count(*) = 1
                    ) actor ON true
                    WHERE p.settings_role IS NULL AND p.metadata @> CAST(:enabled AS jsonb)
                ) authors
                JOIN LATERAL (
                    SELECT d.gamets, d.gametm, d.id, d.text
                    FROM core_npc_diary d WHERE d.playthrough_id = :playthrough AND d.character_id = authors.character_id
                      AND d.status = 'written' AND d.source IN ('requested', 'after_wait', 'after_sleep') AND d.text IS NOT NULL
                    ORDER BY d.gamets DESC, d.gametm DESC, d.id DESC LIMIT 10
                ) entry ON true
                ORDER BY authors.character_id, entry.gamets DESC, entry.gametm DESC, entry.id DESC
                LIMIT 2560
                SQL;
            $enabled = [ConfigManager::OVERRIDES_FIELD => [ConfigManager::DIARY_PHYSICAL_ENABLED => true]];
            $books = [];
            foreach ($connection->iterateAssociative($sql, ['enabled' => json_encode($enabled, JSON_THROW_ON_ERROR), 'playthrough' => $playthroughId]) as $row) {
                $id = (int) $row['character_id'];
                if (!isset($books[$id]) && count($books) === 256) {
                    break;
                }
                $books[$id] ??= ['character_id' => $id, 'name' => mb_substr($row['canonical_name'], 0, self::MAX_NAME_CHARS),
                    'plugin' => $row['plugin'], 'refid' => $row['refid'], 'entries' => []];
                $books[$id]['entries'][] = ['gamets' => (int) $row['gamets'], 'text' => mb_substr($row['text'], 0, self::MAX_ENTRY_CHARS)];
            }

            return array_values($books);
        });
    }

    /**
     * Refuses a read when the playthrough is not the active one with this load; call it inside the read snapshot.
     *
     * @throws DomainException no_loaded_game
     */
    private static function requireLoad(Connection $connection, string $playthroughId, string $sessionId): void
    {
        if ($connection->fetchOne(
            'SELECT 1 FROM core_playthrough WHERE active AND playthrough_id = ? AND companion_comment_session = ?',
            [$playthroughId, $sessionId]
        ) === false) {
            throw new DomainException('no_loaded_game');
        }
    }

    /**
     * Returns the stored event a wait diary would start from, or null; nothing is checked here.
     *
     * Call it inside the capture's reader.
     *
     * @return array{id: int, playthrough_id: string, event_type: string, gamets: int, gametm: int, request_id: ?string,
     *         payload: mixed, party: mixed, metadata: mixed, session: ?string}|null session is the playthrough's current load, if active.
     */
    public static function readWaitEvent(int $eventId): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT e.id, e.playthrough_id, e.event_type, e.gamets, e.gametm, e.request_id, e.payload, e.party, e.context_metadata, '
            . 'p.companion_comment_session FROM core_context_event e '
            . 'LEFT JOIN core_playthrough p ON p.playthrough_id = e.playthrough_id AND p.active '
            . 'WHERE e.id = ? AND LENGTH(e.party::text) <= ' . self::MAX_JSON_BYTES
            . ' AND LENGTH(e.payload::text) <= ' . self::MAX_JSON_BYTES . ' AND LENGTH(e.context_metadata::text) <= ' . self::MAX_JSON_BYTES,
            [$eventId]
        );
        if ($row === false) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'playthrough_id' => (string) $row['playthrough_id'],
            'event_type' => (string) $row['event_type'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'request_id' => $row['request_id'] === null ? null : (string) $row['request_id'],
            'payload' => json_decode((string) $row['payload'], true),
            'party' => json_decode((string) $row['party'], true),
            'metadata' => json_decode((string) $row['context_metadata'], true),
            'session' => $row['companion_comment_session'] === null ? null : (string) $row['companion_comment_session'],
        ];
    }

    /**
     * Claims the one wait-diary call of an author for one wait, or says why not.
     *
     * Call it inside the publication fence. A transaction advisory lock
     * keyed by playthrough and author makes the checks and the insert one
     * step against a concurrent claim; it ends with the publication, never
     * spanning the provider call. A running row older than
     * WAIT_RUNNING_STALE_SECONDS belongs to a call that died and becomes
     * failed. Refusals, in order: repeat (this wait already had its attempt),
     * cooldown (an attempt of this author started less than
     * cooldown_seconds ago by the database clock), busy, and
     * no_new_sources (the author's newest automatic entry, or a requested
     * one, already covers exactly these lines).
     *
     * provenance, when present, is after_wait or after_sleep. Omitted means after_wait, the legacy value.
     * One author still has one row per wait_id, whichever provenance the second claim asks for.
     *
     * @param array{playthrough_id: string, character_id: int, wait_id: string, wait_event_id: int, session_id: string,
     *        consent_id: string, destination_digest: string, connector_id: int, source_digest: string, cooldown_seconds: int,
     *        provenance?: string} $claim
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string}> $sources At least one line.
     * @return array{claimed: bool, id: ?int, reason: ?string}
     */
    public static function claimWaitDiary(array $claim, array $sources): array
    {
        if ($sources === []) {
            throw new LogicException('A wait diary claim needs at least one source line.');
        }
        $provenance = self::provenance($claim['provenance'] ?? self::PROVENANCE_AFTER_WAIT);
        $connection = self::connection();
        $author = [$claim['playthrough_id'], $claim['character_id']];
        $connection->executeStatement("SELECT pg_advisory_xact_lock(hashtext('wait-diary:' || ? || ':' || ?))", $author);
        $connection->executeStatement(
            "UPDATE core_npc_diary SET status = 'failed', written_at = CLOCK_TIMESTAMP() WHERE source IN ('after_wait', 'after_sleep') AND playthrough_id = ? AND character_id = ? "
            . "AND status = 'running' AND started_at < CLOCK_TIMESTAMP() - make_interval(secs => " . self::WAIT_RUNNING_STALE_SECONDS . ')',
            $author
        );
        $reason = match (true) {
            $connection->fetchOne("SELECT 1 FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND playthrough_id = ? AND character_id = ? AND wait_id = ?",
                [...$author, $claim['wait_id']]) !== false => 'repeat',
            $connection->fetchOne("SELECT 1 FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND playthrough_id = ? AND character_id = ? "
                . 'AND started_at > CLOCK_TIMESTAMP() - make_interval(secs => ' . (int) $claim['cooldown_seconds'] . ')', $author) !== false => 'cooldown',
            $connection->fetchOne("SELECT 1 FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND playthrough_id = ? AND character_id = ? AND status = 'running'", $author) !== false => 'busy',
            $connection->fetchOne("SELECT source_digest FROM core_npc_diary WHERE source IN ('after_wait', 'after_sleep') AND playthrough_id = ? AND character_id = ? AND status = 'written' "
                . 'ORDER BY started_at DESC, id DESC LIMIT 1', $author) === $claim['source_digest'],
            $connection->fetchOne("SELECT 1 FROM core_npc_diary WHERE source = 'requested' AND playthrough_id = ? AND character_id = ? AND source_digest = ? AND status = ?",
                [...$author, $claim['source_digest'], self::WRITTEN]) !== false => 'no_new_sources',
            default => null,
        };
        if ($reason !== null) {
            return ['claimed' => false, 'id' => null, 'reason' => $reason];
        }
        $last = $sources[count($sources) - 1];
        $id = $connection->fetchOne(
            'INSERT INTO core_npc_diary (playthrough_id, character_id, wait_id, wait_event_id, session_id, source, consent_id, '
            . 'destination_digest, connector_id, status, source_digest, source_event_ids, source_count, last_event_id, gamets, gametm, started_at) '
            . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'running', ?, CAST(? AS JSONB), ?, ?, ?, ?, CLOCK_TIMESTAMP()) RETURNING id",
            [
                ...$author, $claim['wait_id'], $claim['wait_event_id'], $claim['session_id'], $provenance, $claim['consent_id'],
                $claim['destination_digest'], $claim['connector_id'], $claim['source_digest'],
                json_encode(array_column($sources, 'event_id'), JSON_THROW_ON_ERROR),
                count($sources), $last['event_id'], $last['gamets'], $last['gametm'],
            ]
        );

        return ['claimed' => true, 'id' => (int) $id, 'reason' => null];
    }

    /**
     * Stores the text of a running wait-diary claim; false when the claim is gone (its wait or lines were loaded away) or ended.
     *
     * Call it inside the publication fence.
     */
    public static function publishWaitDiary(int $id, string $text): bool
    {
        return self::connection()->executeStatement(
            "UPDATE core_npc_diary SET status = 'written', text = ?, written_at = CLOCK_TIMESTAMP() WHERE id = ? AND source IN ('after_wait', 'after_sleep') AND status = 'running'",
            [$text, $id]
        ) === 1;
    }

    /**
     * Marks a running wait-diary claim failed, keeping it so the wait is not tried again and the cooldown still counts.
     */
    public static function failWaitDiary(int $id): void
    {
        self::connection()->executeStatement(
            "UPDATE core_npc_diary SET status = 'failed', written_at = CLOCK_TIMESTAMP() WHERE id = ? AND source IN ('after_wait', 'after_sleep') AND status = 'running'",
            [$id]
        );
    }

    /**
     * Queues the wait-diary job of a stored wait once; a second call for the same wait changes nothing.
     *
     * Call it inside the publication fence that stored the wait.
     */
    public static function queueWaitJob(int $waitEventId, string $playthroughId): void
    {
        self::connection()->executeStatement(
            'INSERT INTO core_wait_diary_job (wait_event_id, playthrough_id, queued_at) VALUES (?, ?, CLOCK_TIMESTAMP()) '
            . 'ON CONFLICT (wait_event_id) DO NOTHING',
            [$waitEventId, $playthroughId]
        );
    }

    /**
     * Returns the wait events of the active playthrough whose job is still open, oldest first, leaving out the skipped ones.
     *
     * @param list<int> $skip
     * @return list<int>
     */
    public static function findOpenWaitJobs(int $limit, array $skip = []): array
    {
        $ids = self::connection()->fetchFirstColumn(
            'SELECT j.wait_event_id FROM core_wait_diary_job j JOIN core_playthrough p ON p.playthrough_id = j.playthrough_id AND p.active '
            . 'WHERE j.finished_at IS NULL ' . ($skip === [] ? '' : 'AND j.wait_event_id NOT IN (' . implode(', ', array_map('intval', $skip)) . ') ')
            . 'ORDER BY j.wait_event_id LIMIT ' . max(1, $limit)
        );

        return array_map('intval', $ids);
    }

    /**
     * Counts the open wait-diary jobs of the active playthrough.
     */
    public static function countOpenWaitJobs(): int
    {
        return (int) self::connection()->fetchOne(
            'SELECT COUNT(*) FROM core_wait_diary_job j JOIN core_playthrough p ON p.playthrough_id = j.playthrough_id AND p.active '
            . 'WHERE j.finished_at IS NULL'
        );
    }

    /**
     * Closes an open wait-diary job with what happened to each author; false when it was gone or already closed.
     *
     * @param array<string, mixed> $outcome Never an entry's text.
     */
    public static function finishWaitJob(int $waitEventId, array $outcome): bool
    {
        return self::connection()->executeStatement(
            'UPDATE core_wait_diary_job SET finished_at = CLOCK_TIMESTAMP(), outcome = CAST(? AS JSONB) WHERE wait_event_id = ? AND finished_at IS NULL',
            [json_encode($outcome, JSON_THROW_ON_ERROR), $waitEventId]
        ) === 1;
    }

    /**
     * Returns the NPC's newest written diary page of any kind at or before a game moment, or null when it has none.
     *
     * Requested, automatic and Background Life entries all count: a new automatic entry continues from the last page,
     * whoever asked for it. Reads in the caller's transaction.
     *
     * @param array{0: int, 1: int} $through The (gamets, gametm) the page may not be later than.
     * @return array{gamets: int, gametm: int, last_event_id: ?int, text: string}|null
     */
    public static function readLastPage(string $playthroughId, int $characterId, array $through): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT gamets, gametm, last_event_id, text FROM core_npc_diary '
            . 'WHERE playthrough_id = ? AND character_id = ? AND status = ? AND (gamets, gametm) <= (?, ?) '
            . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT 1',
            [$playthroughId, $characterId, self::WRITTEN, $through[0], $through[1]]
        );
        if ($row === false) {
            return null;
        }

        return [
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'last_event_id' => $row['last_event_id'] === null ? null : (int) $row['last_event_id'],
            'text' => mb_substr((string) $row['text'], 0, self::MAX_ENTRY_CHARS),
        ];
    }

    /**
     * Returns an author's written diaries of one provenance in the loaded game, newest first, from one read snapshot.
     *
     * The default provenance is after_wait, so a sleep entry is not listed by the existing wait-entry read.
     *
     * @return list<array{id: int, character_id: int, wait_id: string, gamets: int, gametm: int, source_count: int, text: string, written_at: string}>
     * @throws DomainException no_loaded_game when the load is no longer current.
     * @throws InvalidArgumentException When the limit is outside 1 to MAX_READ_ENTRIES, or the provenance is unknown.
     */
    public static function readWaitEntries(
        string $playthroughId,
        string $sessionId,
        int $characterId,
        int $limit,
        string $provenance = self::PROVENANCE_AFTER_WAIT,
    ): array {
        if ($limit < 1 || $limit > self::MAX_READ_ENTRIES) {
            throw new InvalidArgumentException('The entry limit is out of range.');
        }
        $provenance = self::provenance($provenance);
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Diary entries need their own read snapshot.');
        }

        return $connection->transactional(static function (Connection $connection) use ($playthroughId, $sessionId, $characterId, $limit, $provenance): array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            if ($connection->fetchOne(
                'SELECT 1 FROM core_playthrough WHERE active AND playthrough_id = ? AND companion_comment_session = ?',
                [$playthroughId, $sessionId]
            ) === false) {
                throw new DomainException('no_loaded_game');
            }
            $rows = $connection->fetchAllAssociative(
                "SELECT id, character_id, wait_id, gamets, gametm, source_count, text, written_at AS finished_at FROM core_npc_diary "
                . "WHERE playthrough_id = ? AND character_id = ? AND status = 'written' AND source = ? "
                . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . $limit,
                [$playthroughId, $characterId, $provenance]
            );

            return array_map(static fn (array $row): array => [
                'id' => (int) $row['id'], 'character_id' => (int) $row['character_id'], 'wait_id' => (string) $row['wait_id'],
                'gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm'], 'source_count' => (int) $row['source_count'],
                'text' => (string) $row['text'], 'written_at' => (string) $row['finished_at'],
            ], $rows);
        });
    }

    /**
     * Returns after_wait or after_sleep, and refuses any other provenance.
     */
    private static function provenance(mixed $provenance): string
    {
        if ($provenance !== self::PROVENANCE_AFTER_WAIT && $provenance !== self::PROVENANCE_AFTER_SLEEP) {
            throw new InvalidArgumentException('A diary provenance must be after_wait or after_sleep.');
        }

        return $provenance;
    }

    /**
     * Refuses anything but a canonical lowercase UUID.
     *
     * @throws InvalidArgumentException
     */
    public static function checkUuid(mixed $value): string
    {
        if (!is_string($value) || preg_match(self::UUID_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException('Expected a canonical lowercase UUID.');
        }

        return $value;
    }

    /**
     * Returns a row's source line with validated speaker/listener attribution, or null for anything else.
     *
     * The shape checks follow PrismaHistoryReadDAO::publicItem(); unlike it,
     * only replies the game played qualify, never the player's own input, and
     * a reply with a kept translation qualifies with its original text only.
     *
     * @param array<string, mixed> $row
     * @return array{text: string, speaker_id: int|string, listener_id: int|string, npc_role: string,
     *         speaker_name: ?string, listener_name: ?string}|null
     */
    private static function eligibleSource(array $row, int $characterId, bool $includeNpcInConversation): ?array
    {
        $payload = json_decode((string) $row['payload'], true);
        $metadata = json_decode((string) $row['context_metadata'], true);
        $people = json_decode((string) $row['characters_present'], true);
        if (!is_array($payload) || !is_array($metadata) || !is_array($people) || !array_is_list($people)
            || array_diff(array_keys($payload), self::PAYLOAD_KEYS) !== []
            || array_diff(array_keys($metadata), self::METADATA_KEYS) !== []
            || (array_key_exists('visibility', $payload) && $payload['visibility'] !== 'public')
            || (array_key_exists('visibility', $metadata) && $metadata['visibility'] !== 'public')
            || ($metadata['speech_confirmation'] ?? null) !== 'confirmed'
            || !in_array($metadata['reason'] ?? null, $includeNpcInConversation ? ['played', 'player_input'] : ['played'], true)
            || ($metadata['reason'] === 'played' && (!is_int($metadata['message_id'] ?? null) || $metadata['message_id'] < 1))
            || !is_string($payload['text'] ?? null) || trim($payload['text']) === '' || !mb_check_encoding($payload['text'], 'UTF-8')
            || !in_array($payload['source'] ?? null, [null, 'companion_comment'], true)
            || (array_key_exists('translation', $payload) && (!is_array($payload['translation']) || $payload['translation'] === []
                || array_is_list($payload['translation']) || array_diff(array_keys($payload['translation']), self::TRANSLATION_KEYS) !== []))) {
            return null;
        }

        $speaker = null;
        $listener = null;
        $npcInConversation = false;
        foreach ($people as $person) {
            if (!is_array($person) || array_diff(array_keys($person), self::PERSON_KEYS) !== []
                || !in_array($person['role'] ?? null, ['speaker', 'listener', 'present'], true)
                || (array_key_exists('player', $person) && $person['player'] !== true)
                || (isset($person['rid']) && !is_string($person['rid']))) {
                return null;
            }
            $player = ($person['player'] ?? null) === true;
            if (($player && array_key_exists('character_id', $person))
                || (!$player && (!is_int($person['character_id'] ?? null) || $person['character_id'] < 1))) {
                return null;
            }
            $who = $player ? 'player' : $person['character_id'];
            if ($who === $characterId) {
                $npcInConversation = true;
            }
            if ($person['role'] === 'speaker') {
                if ($speaker !== null) {
                    return null;
                }
                $speaker = $who;
            } elseif ($person['role'] === 'listener') {
                if ($listener !== null) {
                    return null;
                }
                $listener = $who;
            } elseif ($player) {
                return null;
            }
        }

        $npcRole = $speaker === $characterId ? 'speaker' : ($listener === $characterId ? 'listener' : ($npcInConversation ? 'present' : null));
        // The player's own line (as the Player diary reads it): typed or spoken by the player to one NPC, never translated.
        if ($metadata['reason'] === 'player_input' && ($speaker !== 'player' || !is_int($listener)
            || !in_array($payload['input_mode'] ?? null, ['standard', 'voice'], true) || array_key_exists('translation', $payload))) {
            return null;
        }
        if ($speaker === null || $listener === null
            || ($includeNpcInConversation ? $npcRole === null : $npcRole !== 'speaker' || $listener !== 'player')) {
            return null;
        }

        return [
            'text' => trim($payload['text']),
            'speaker_id' => $speaker,
            'listener_id' => $listener,
            'npc_role' => $npcRole,
            'speaker_name' => self::sourceName($payload['speaker_name'] ?? null),
            'listener_name' => self::sourceName($payload['listener_name'] ?? null),
        ];
    }

    /**
     * Returns a bounded participant label when the source provides one.
     */
    private static function sourceName(mixed $name): ?string
    {
        return is_string($name) && trim($name) !== '' && mb_check_encoding($name, 'UTF-8')
            ? mb_substr(trim($name), 0, self::MAX_NAME_CHARS)
            : null;
    }

    /**
     * Turns a stored entry row into the values the page sees.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function entryView(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'character_id' => (int) $row['character_id'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'first_event_id' => (int) $row['first_event_id'],
            'last_event_id' => (int) $row['last_event_id'],
            'source_count' => (int) $row['source_count'],
            'connector_id' => $row['connector_id'] === null ? null : (int) $row['connector_id'],
            'text' => mb_substr((string) $row['text'], 0, self::MAX_ENTRY_CHARS),
            'written_at' => self::publishedAt($row['written_at']),
        ];
    }

    /**
     * Merges one bounded requested read with one bounded automatic read and keeps the newest $limit.
     *
     * Each read is already newest-first and capped, so an entry outside either
     * cap cannot belong in the combined cap. The comparator is a total order.
     *
     * @param list<array<string, mixed>> $requested
     * @param list<array<string, mixed>> $automatic
     * @return list<array<string, mixed>>
     */
    private static function mergedEntryViews(array $requested, array $automatic, int $limit): array
    {
        $entries = [];
        foreach ($requested as $row) {
            $view = self::entryView($row);
            $view['provenance'] = self::PROVENANCE_REQUESTED;
            $entries[] = $view;
        }
        foreach ($automatic as $row) {
            $entries[] = [
                'id' => (int) $row['id'],
                'character_id' => (int) $row['character_id'],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
                'source_count' => (int) $row['source_count'],
                'text' => mb_substr((string) $row['text'], 0, self::MAX_ENTRY_CHARS),
                'written_at' => self::publishedAt($row['finished_at']),
                'provenance' => self::provenance($row['provenance']),
            ];
        }
        usort($entries, self::newestEntryFirst(...));

        return array_values(array_slice($entries, 0, $limit));
    }

    /**
     * Orders two merged entries newest first: gamets, gametm, then id, then the fixed provenance rank.
     *
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    private static function newestEntryFirst(array $left, array $right): int
    {
        $byTime = [$right['gamets'], $right['gametm']] <=> [$left['gamets'], $left['gametm']];
        if ($byTime !== 0) {
            return $byTime;
        }
        $byId = $right['id'] <=> $left['id'];

        return $byId !== 0 ? $byId : self::MERGE_RANK[$left['provenance']] <=> self::MERGE_RANK[$right['provenance']];
    }

    /**
     * Returns a stored publish time in the UTC form a diary card reads, or null when the row has none.
     */
    private static function publishedAt(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return (new DateTimeImmutable((string) $value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }

    /**
     * Returns the shared database connection.
     *
     * @throws LogicException When configure() has not been called.
     */
    /**
     * Returns an NPC's written diary entries of every source after a (gamets, gametm, id) point, oldest first.
     *
     * The sentiments worker reads them as private reflection. Only written entries with text count; the row is
     * returned as stored, never with its consent or digest columns.
     *
     * @return list<array{id: int, source: string, gamets: int, gametm: int, text: string}>
     */
    public static function findWrittenAfter(string $playthroughId, int $characterId, int $gamets, int $gametm, int $id, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT id, source, gamets, gametm, text FROM core_npc_diary WHERE playthrough_id = :playthrough '
            . "AND character_id = :character AND status = :written AND text IS NOT NULL AND btrim(text) <> '' "
            . 'AND (gamets > :gamets OR (gamets = :gamets AND (gametm > :gametm OR (gametm = :gametm AND id > :id)))) '
            . 'ORDER BY gamets, gametm, id LIMIT ' . max(1, min(500, $limit)),
            ['playthrough' => $playthroughId, 'character' => $characterId, 'written' => self::WRITTEN,
                'gamets' => $gamets, 'gametm' => $gametm, 'id' => $id]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'source' => (string) $row['source'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'text' => (string) $row['text'],
        ], $rows);
    }

    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called before the database is used.'))
            ->getConnection();
    }
}
