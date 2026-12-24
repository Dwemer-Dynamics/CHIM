<?php

/**
 * Reads what the player's character may write a diary entry about, and keeps the Player diary switches, entries and receipts.
 *
 * The sources are the player's own conversations in the active playthrough:
 * the player's confirmed lines to an NPC and an NPC's confirmed, played
 * replies to the player, read with the same fail-closed checks as the public
 * history (PrismaHistoryReadDAO), plus the player background and speech
 * style of the playthrough. Nothing else is read: no NPC-only or private
 * line, no other event, memory or plugin data. Entries live in
 * core_player_diary, receipts in core_player_diary_receipt and the switches
 * in core_player_diary_setting, one row per playthrough; nothing here feeds a
 * prompt or a memory.
 *
 * Every method that reads or writes for a diary request is
 * transaction-neutral and runs inside Playthrough::captureWorkerControl() or
 * withCurrentWorkerCapture(), so a save, load or switch in between drops the
 * work. saveSettings() and readEntries() open their own transaction.
 * PostgreSQL only.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\ConfigManager\ConfigManager;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use InvalidArgumentException;
use LogicException;

final class PlayerDiaryDAO
{
    public const RUNNING = 'running';
    public const WRITTEN = 'written';

    // Triggers: the page's own request, or a completed sleep or wait.
    public const MANUAL = 'manual';
    public const SLEEP = 'sleep';
    public const WAIT = 'wait';

    // How a receipt ended; "running" only while its call is out.
    public const OUTCOMES = ['running', 'written', 'existing', 'skipped', 'failed', 'revoked'];

    // At most this many newest eligible lines are sent, each cut to MAX_SOURCE_CHARS, all within MAX_TOTAL_SOURCE_CHARS.
    public const MAX_SOURCES = 30;
    public const MAX_SOURCE_CHARS = 600;
    public const MAX_TOTAL_SOURCE_CHARS = 9000;
    public const MAX_BACKGROUND_CHARS = 2000;
    public const MAX_SPEECH_STYLE_CHARS = 500;
    public const MAX_ENTRY_CHARS = 4000;
    public const MAX_READ_ENTRIES = 20;
    public const MAX_NAME_CHARS = 128;

    // How many newest candidate rows are checked; a malformed or private row still uses up a place.
    private const CANDIDATE_ROWS = 200;
    private const MAX_JSON_BYTES = 16384;
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const DIGEST_VERSION = 'player-diary.sources.v1';

    // The only keys a qualifying dialogue row may carry: those of PrismaHistoryReadDAO, and the kept translation of a reply.
    private const PAYLOAD_KEYS = ['text', 'speaker_name', 'listener_name', 'input_mode', 'mood',
        'emotion_intensity', 'lang', 'gesture', 'source', 'nearby', 'visibility', 'translation'];
    // Older replies may carry this translation object. Diary input uses only the source text.
    private const TRANSLATION_KEYS = ['provider', 'text', 'source_language', 'target_language', 'applied_to'];
    // As RequestedDiaryDAO: playback_session_id and multichat qualify a live line and are never sent to the provider.
    private const METADATA_KEYS = ['speech_confirmation', 'reason', 'message_id', 'conversation_id',
        'playback_gamets', 'playback_gametm', 'playback_session_id', 'rechat_hearers', 'visibility', 'multichat'];
    private const PERSON_KEYS = ['player', 'character_id', 'role', 'rid'];
    // The only payload keys of a time skip (TimeSkipEventNormalizer and its narrative text).
    private const TIME_SKIP_KEYS = ['cause', 'hours', 'interrupted', 'text'];
    private const MAX_SKIP_HOURS = 24 * 31;

    private const ENTRY_COLUMNS = 'id, trigger_kind, trigger_event_id, gamets, gametm, source_count, connector_id, text, written_at';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Uses the EntityManager shared by every DAO.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Returns the switches, the standing consent and the revision of a playthrough; every switch off when it has no row.
     *
     * With $shared the row is read FOR SHARE, so a settings change waits for
     * the caller's transaction (a publication) to end.
     *
     * @return array{enabled: bool, after_sleep: bool, after_wait: bool, standing_consent: ?string, consent_granted_at: ?string,
     *         revision: int, updated_at: ?string}
     */
    public static function readSettings(string $playthroughId, bool $shared = false): array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT enabled, after_sleep, after_wait, standing_consent, consent_granted_at, revision, updated_at '
            . 'FROM core_player_diary_setting WHERE playthrough_id = ?' . ($shared ? ' FOR SHARE' : ''),
            [$playthroughId]
        );
        if ($row === false) {
            return ['enabled' => false, 'after_sleep' => false, 'after_wait' => false, 'standing_consent' => null,
                'consent_granted_at' => null, 'revision' => 0, 'updated_at' => null];
        }

        return [
            'enabled' => self::isTrue($row['enabled']),
            'after_sleep' => self::isTrue($row['after_sleep']),
            'after_wait' => self::isTrue($row['after_wait']),
            'standing_consent' => $row['standing_consent'] === null ? null : (string) $row['standing_consent'],
            'consent_granted_at' => self::time($row['consent_granted_at']),
            'revision' => (int) $row['revision'],
            'updated_at' => self::time($row['updated_at']),
        ];
    }

    /**
     * Replaces the switches and the standing consent of the loaded playthrough when $expectedRevision is still its revision.
     *
     * In one transaction the playthrough must be active and on the given load,
     * and its row is locked (created all off when missing). Another revision
     * is refused with stale_revision; the same values are accepted without
     * any change. With $keepConsent the stored consent stays exactly as it is
     * and $standingConsent is not used. A change moves the revision on and, in
     * the same transaction, removes every running claim of the playthrough
     * and marks its receipt revoked, so a call already out can never store
     * its reply and one about to start is refused.
     *
     * @return array{outcome: string, changed: bool, revision: int}
     * @throws DomainException no_loaded_game or stale_revision.
     * @throws InvalidArgumentException When a value is malformed.
     */
    public static function saveSettings(
        string $playthroughId,
        string $sessionId,
        int $expectedRevision,
        bool $enabled,
        bool $afterSleep,
        bool $afterWait,
        ?string $standingConsent,
        bool $keepConsent = false,
    ): array {
        if ($expectedRevision < 0 || ($standingConsent !== null && preg_match('/\A[0-9a-f]{64}\z/', $standingConsent) !== 1)) {
            throw new InvalidArgumentException('The Player diary settings are malformed.');
        }
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Player diary settings need their own transaction.');
        }

        return $connection->transactional(static function (Connection $connection) use (
            $playthroughId, $sessionId, $expectedRevision, $enabled, $afterSleep, $afterWait, $standingConsent, $keepConsent
        ): array {
            // Keep the verified load active until its settings transaction commits.
            self::checkLoaded($playthroughId, $sessionId, true);
            $connection->executeStatement(
                'INSERT INTO core_player_diary_setting (playthrough_id) VALUES (?) ON CONFLICT (playthrough_id) DO NOTHING',
                [$playthroughId]
            );
            $current = $connection->fetchAssociative(
                'SELECT enabled, after_sleep, after_wait, standing_consent, revision FROM core_player_diary_setting '
                . 'WHERE playthrough_id = ? FOR UPDATE',
                [$playthroughId]
            );
            if ($current === false || (int) $current['revision'] !== $expectedRevision) {
                throw new DomainException('stale_revision');
            }
            $storedConsent = $current['standing_consent'] === null ? null : (string) $current['standing_consent'];
            $standingConsent = $keepConsent ? $storedConsent : $standingConsent;
            $stored = [self::isTrue($current['enabled']), self::isTrue($current['after_sleep']), self::isTrue($current['after_wait']), $storedConsent];
            if ($stored === [$enabled, $afterSleep, $afterWait, $standingConsent]) {
                return ['outcome' => 'accepted', 'changed' => false, 'revision' => $expectedRevision];
            }
            if ($expectedRevision === PHP_INT_MAX) {
                throw new DomainException('stale_revision');
            }
            $connection->executeStatement(
                'UPDATE core_player_diary_setting SET enabled = ?, after_sleep = ?, after_wait = ?, standing_consent = CAST(? AS CHAR(64)), '
                . 'consent_granted_at = CASE WHEN CAST(? AS CHAR(64)) IS NULL THEN NULL '
                . 'WHEN standing_consent IS NOT DISTINCT FROM CAST(? AS CHAR(64)) THEN consent_granted_at ELSE CLOCK_TIMESTAMP() END, '
                . 'revision = revision + 1, updated_at = CLOCK_TIMESTAMP() WHERE playthrough_id = ?',
                [$enabled ? 'true' : 'false', $afterSleep ? 'true' : 'false', $afterWait ? 'true' : 'false',
                    $standingConsent, $standingConsent, $standingConsent, $playthroughId]
            );
            // Every call out was allowed by the old values; none of them may store its reply now.
            $connection->executeStatement(
                "UPDATE core_player_diary_receipt SET outcome = 'revoked', reason = 'settings_changed', finished_at = CLOCK_TIMESTAMP() "
                . 'WHERE playthrough_id = ? AND outcome = ?',
                [$playthroughId, self::RUNNING]
            );
            $connection->executeStatement('DELETE FROM core_player_diary WHERE playthrough_id = ? AND status = ?', [$playthroughId, self::RUNNING]);

            return ['outcome' => 'accepted', 'changed' => true, 'revision' => $expectedRevision + 1];
        });
    }

    /**
     * Refuses unless the playthrough is the active one and still on the given load.
     *
     * @throws DomainException no_loaded_game.
     */
    public static function checkLoaded(string $playthroughId, string $sessionId, bool $shared = false): void
    {
        if (self::connection()->fetchOne(
            'SELECT 1 FROM core_playthrough WHERE active AND playthrough_id = ? AND companion_comment_session = ?'
            . ($shared ? ' FOR SHARE' : ''),
            [$playthroughId, $sessionId]
        ) === false) {
            throw new DomainException('no_loaded_game');
        }
    }

    /**
     * Returns the Diary Connector of the supplied profile, else the global diary model, with the stored values that decide where the sources go.
     *
     * Only an ordinary profile counts, never the server-owned NPC defaults.
     * Without a profile (a fresh or migrated install), or without a Diary
     * Connector on it, the global diary model is used
     * (ConfigManager::diaryConnectorId()). No other profile is used.
     *
     * @return array{profile_id: int|null, connector_id: int, destination: array{connector_id: int, label: ?string, driver: ?string,
     *         url: ?string, model: ?string, provider: ?string, api_badge_id: ?int}}
     * @throws DomainException no_diary_connector.
     */
    public static function readDestination(?int $profileId): array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT c.id, c.label, c.driver, c.url, c.model, c.provider, c.api_badge_id FROM core_llm_connector c WHERE c.id = COALESCE('
            . '(SELECT p.diary_connector_id FROM core_profiles p WHERE p.id = CAST(? AS integer) AND p.settings_role IS NULL), CAST(? AS integer))',
            [$profileId, ConfigManager::diaryConnectorId()]
        );
        if ($row === false) {
            throw new DomainException('no_diary_connector');
        }
        $connectorId = (int) $row['id'];

        return [
            'profile_id' => $profileId,
            'connector_id' => $connectorId,
            'destination' => [
                'connector_id' => $connectorId,
                'label' => $row['label'] === null ? null : (string) $row['label'],
                'driver' => $row['driver'] === null ? null : (string) $row['driver'],
                'url' => $row['url'] === null ? null : (string) $row['url'],
                'model' => $row['model'] === null ? null : (string) $row['model'],
                'provider' => $row['provider'] === null ? null : (string) $row['provider'],
                'api_badge_id' => $row['api_badge_id'] === null ? null : (int) $row['api_badge_id'],
            ],
        ];
    }

    /**
     * Returns the completed sleep or wait an automatic entry is about, or refuses anything else.
     *
     * The event must be a time.skip of exactly this playthrough, recorded
     * with exactly this load session and request ID, with only known payload keys, a cause of
     * sleep or wait, hours in range, and not interrupted.
     *
     * @return array{event_id: int, cause: string, hours: float, gamets: int, gametm: int, recorded_at: string}
     * @throws DomainException unknown_trigger or interrupted.
     */
    public static function readTimeSkip(string $playthroughId, int $eventId, string $sessionId, string $requestId): array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT id, event_type, gamets, gametm, recorded_at, payload, request_id FROM core_context_event '
            . "WHERE id = ? AND playthrough_id = ? AND context_metadata->>'session_id' = ? "
            . 'AND LENGTH(payload::text) <= ' . self::MAX_JSON_BYTES,
            [$eventId, $playthroughId, $sessionId]
        );
        if ($row === false || $row['event_type'] !== 'time.skip' || $row['request_id'] === null
            || !hash_equals((string) $row['request_id'], $requestId)) {
            throw new DomainException('unknown_trigger');
        }
        $payload = json_decode((string) $row['payload'], true);
        $hours = is_array($payload) ? ($payload['hours'] ?? null) : null;
        if (!is_array($payload) || array_is_list($payload) || array_diff(array_keys($payload), self::TIME_SKIP_KEYS) !== []
            || !in_array($payload['cause'] ?? null, [self::SLEEP, self::WAIT], true)
            || (!is_int($hours) && !is_float($hours)) || !is_finite((float) $hours) || $hours <= 0 || $hours > self::MAX_SKIP_HOURS
            || (array_key_exists('interrupted', $payload) && !is_bool($payload['interrupted']))) {
            throw new DomainException('unknown_trigger');
        }
        if (($payload['interrupted'] ?? null) !== false) {
            throw new DomainException('interrupted');
        }

        return ['event_id' => (int) $row['id'], 'cause' => $payload['cause'], 'hours' => (float) $hours,
            'gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm'], 'recorded_at' => self::time($row['recorded_at'])];
    }

    /**
     * Returns the player's newest eligible conversation lines, oldest first, cut to the limits.
     *
     * A line qualifies only when it is a spoken, confirmed dialogue event
     * that is either the player's own typed or spoken line to one NPC, or one
     * NPC's played reply to the player; every key is known, nothing marks it
     * as not public and the NPC is known. Lines that fail any check are
     * skipped, never repaired. With $until, only lines at or before that game
     * time are read (those before the time skip).
     *
     * @param array{event_id: int, gamets: int, gametm: int}|null $until
     * @return list<array{event_id: int, gamets: int, gametm: int, kind: string, npc: string, text: string}>
     */
    public static function readSources(string $playthroughId, ?array $until = null): array
    {
        $connection = self::connection();
        $parameters = [$playthroughId];
        $before = '';
        if ($until !== null) {
            // A reply recorded after the skip can share its game clock. Do not let it into the earlier entry.
            $before = 'AND (gamets, gametm, id) < (?, ?, ?) ';
            array_push($parameters, $until['gamets'], $until['gametm'], $until['event_id']);
        }
        $rows = $connection->fetchAllAssociative(
            "SELECT id, gamets, gametm, payload, context_metadata, characters_present FROM core_context_event "
            . "WHERE playthrough_id = ? AND event_type = 'dialogue' AND dialogue_status = 'spoken' "
            . "AND context_metadata->>'speech_confirmation' = 'confirmed' "
            . "AND context_metadata->>'reason' IN ('player_input', 'played') "
            . $before
            . 'AND LENGTH(payload::text) <= ' . self::MAX_JSON_BYTES . ' '
            . 'AND LENGTH(context_metadata::text) <= ' . self::MAX_JSON_BYTES . ' '
            . 'AND LENGTH(characters_present::text) <= ' . self::MAX_JSON_BYTES . ' '
            . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . self::CANDIDATE_ROWS,
            $parameters
        );

        $sources = [];
        $names = [];
        $total = 0;
        foreach ($rows as $row) {
            $line = self::eligibleLine($row);
            if ($line === null) {
                continue;
            }
            // The NPC's stable canonical name, never the payload's label; an unknown NPC is skipped.
            $names[$line['npc']] ??= $connection->fetchOne('SELECT canonical_name FROM core_npc WHERE character_id = ?', [$line['npc']]);
            $name = $names[$line['npc']] === false ? '' : mb_substr(trim((string) $names[$line['npc']]), 0, self::MAX_NAME_CHARS);
            if ($name === '') {
                continue;
            }
            $text = mb_substr($line['text'], 0, self::MAX_SOURCE_CHARS);
            if ($total + mb_strlen($text) > self::MAX_TOTAL_SOURCE_CHARS) {
                break;
            }
            $total += mb_strlen($text);
            $sources[] = ['event_id' => (int) $row['id'], 'gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm'],
                'kind' => $line['kind'], 'npc' => $name, 'text' => $text];
            if (count($sources) === self::MAX_SOURCES) {
                break;
            }
        }

        return array_reverse($sources);
    }

    /**
     * Returns the player background and speech style the player wrote for this playthrough, each cut to its limit.
     *
     * @return array{background: string, speech_style: string}
     */
    public static function readPlayerProfile(string $playthroughId): array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT player_background, player_speech_style FROM core_playthrough WHERE playthrough_id = ?',
            [$playthroughId]
        );
        if ($row === false) {
            return ['background' => '', 'speech_style' => ''];
        }

        return [
            'background' => mb_substr(trim((string) $row['player_background']), 0, self::MAX_BACKGROUND_CHARS),
            'speech_style' => mb_substr(trim((string) $row['player_speech_style']), 0, self::MAX_SPEECH_STYLE_CHARS),
        ];
    }

    /**
     * Returns the digest of everything an entry would be written from; the same material always gives the same value.
     *
     * Event IDs are never reused, so a line spoken again after a load gives a
     * new digest even when its text is the same.
     *
     * @param list<array{event_id: int, gamets: int, gametm: int, kind: string, npc: string, text: string}> $sources
     * @param array{background: string, speech_style: string} $profile
     * @param array<string, mixed>|null $trigger The time skip of an automatic entry.
     */
    public static function sourceDigest(array $sources, array $profile, string $playerName, ?array $trigger): string
    {
        $lines = array_map(static fn (array $source): array => [$source['event_id'], $source['gamets'], $source['gametm'],
            $source['kind'], $source['npc'], $source['text']], $sources);

        return hash('sha256', json_encode(
            [self::DIGEST_VERSION, $playerName, $profile['background'], $profile['speech_style'], $lines, $trigger],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        ));
    }

    /**
     * Returns the receipt of a trigger in a playthrough, or null when it was never handled.
     *
     * @return array{outcome: string, reason: ?string, entry_id: ?int}|null
     */
    public static function findReceipt(string $playthroughId, string $scopeKey): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT outcome, reason, entry_id FROM core_player_diary_receipt WHERE playthrough_id = ? AND scope_key = ?',
            [$playthroughId, $scopeKey]
        );

        return $row === false ? null : ['outcome' => (string) $row['outcome'], 'reason' => $row['reason'] === null ? null : (string) $row['reason'],
            'entry_id' => $row['entry_id'] === null ? null : (int) $row['entry_id']];
    }

    /**
     * Returns the written entry of a playthrough with this scope (or this ID), or null.
     *
     * @return array<string, mixed>|null
     */
    public static function findWritten(string $playthroughId, ?string $scopeKey, ?int $entryId = null): ?array
    {
        $row = self::connection()->fetchAssociative(
            'SELECT ' . self::ENTRY_COLUMNS . ' FROM core_player_diary WHERE playthrough_id = ? AND status = ? '
            . ($entryId === null ? 'AND scope_key = ?' : 'AND id = ?'),
            [$playthroughId, self::WRITTEN, $entryId ?? $scopeKey]
        );

        return $row === false ? null : self::entryView($row);
    }

    /**
     * Tells whether an automatic entry of this playthrough was stored less than $seconds ago.
     */
    public static function automaticWrittenWithin(string $playthroughId, int $seconds): bool
    {
        return self::connection()->fetchOne(
            'SELECT 1 FROM core_player_diary WHERE playthrough_id = ? AND status = ? AND trigger_kind IN (?, ?) '
            . "AND written_at > CLOCK_TIMESTAMP() - (CAST(? AS INTEGER) * INTERVAL '1 second') LIMIT 1",
            [$playthroughId, self::WRITTEN, self::SLEEP, self::WAIT, $seconds]
        ) !== false;
    }

    /**
     * Records how a trigger ended without a call (skipped or existing); tells whether this was the first receipt for it.
     *
     * Call it inside the publication fence.
     *
     * @param array{scope_key: string, trigger_kind: string, trigger_event_id: ?int, request_id: ?string} $receipt
     */
    public static function recordReceipt(string $playthroughId, array $receipt, string $outcome, ?string $reason, ?int $entryId = null): bool
    {
        if (!in_array($outcome, self::OUTCOMES, true) || $outcome === self::RUNNING) {
            throw new LogicException('A receipt recorded without a call needs a final outcome.');
        }

        return self::connection()->fetchOne(
            'INSERT INTO core_player_diary_receipt (playthrough_id, scope_key, trigger_kind, trigger_event_id, request_id, outcome, reason, '
            . 'entry_id, created_at, finished_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CLOCK_TIMESTAMP(), CLOCK_TIMESTAMP()) '
            . 'ON CONFLICT (playthrough_id, scope_key) DO NOTHING RETURNING id',
            [$playthroughId, $receipt['scope_key'], $receipt['trigger_kind'], $receipt['trigger_event_id'], $receipt['request_id'],
                $outcome, $reason, $entryId]
        ) !== false;
    }

    /**
     * Claims the one provider call of a trigger, or tells why there is none.
     *
     * Call it inside the publication fence while holding the playthrough's
     * Player diary lock: every running row of the playthrough then belongs to
     * a request that ended without cleaning up, so it is removed and its
     * receipt marked failed (abandoned) first. A trigger that already has a
     * receipt is never claimed again. When an entry with the same scope is
     * already written, the receipt points to it and nothing is claimed.
     *
     * @param array{scope_key: string, trigger_kind: string, trigger_event_id: ?int, request_id: ?string} $receipt
     * @param array{scope_key: string, operation_id: string, settings_revision: int, connector_id: int, source_digest: string,
     *        sources: list<array<string, mixed>>, last_event_id: int, gamets: int, gametm: int} $entry
     * @return array{claimed: bool, receipt: ?array<string, mixed>, entry: ?array<string, mixed>}
     */
    public static function claim(string $playthroughId, array $receipt, array $entry): array
    {
        $connection = self::connection();
        $existing = self::findReceipt($playthroughId, $receipt['scope_key']);
        if ($existing !== null) {
            return ['claimed' => false, 'receipt' => $existing, 'entry' => null];
        }
        $connection->executeStatement(
            "UPDATE core_player_diary_receipt SET outcome = 'failed', reason = 'abandoned', finished_at = CLOCK_TIMESTAMP() "
            . 'WHERE playthrough_id = ? AND outcome = ?',
            [$playthroughId, self::RUNNING]
        );
        $connection->executeStatement('DELETE FROM core_player_diary WHERE playthrough_id = ? AND status = ?', [$playthroughId, self::RUNNING]);

        $written = self::findWritten($playthroughId, $entry['scope_key']);
        if ($written !== null) {
            self::recordReceipt($playthroughId, $receipt, 'existing', null, $written['id']);

            return ['claimed' => false, 'receipt' => null, 'entry' => $written];
        }
        $connection->executeStatement(
            'INSERT INTO core_player_diary (playthrough_id, scope_key, trigger_kind, trigger_event_id, operation_id, status, settings_revision, '
            . 'connector_id, source_digest, source_event_ids, source_count, last_event_id, gamets, gametm, started_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS JSONB), ?, ?, ?, ?, CLOCK_TIMESTAMP())',
            [
                $playthroughId, $entry['scope_key'], $receipt['trigger_kind'], $receipt['trigger_event_id'], $entry['operation_id'],
                self::RUNNING, $entry['settings_revision'], $entry['connector_id'], $entry['source_digest'],
                json_encode(array_column($entry['sources'], 'event_id'), JSON_THROW_ON_ERROR), count($entry['sources']),
                $entry['last_event_id'], $entry['gamets'], $entry['gametm'],
            ]
        );
        $connection->executeStatement(
            'INSERT INTO core_player_diary_receipt (playthrough_id, scope_key, trigger_kind, trigger_event_id, request_id, outcome, created_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, CLOCK_TIMESTAMP())',
            [$playthroughId, $receipt['scope_key'], $receipt['trigger_kind'], $receipt['trigger_event_id'], $receipt['request_id'], self::RUNNING]
        );

        return ['claimed' => true, 'receipt' => null, 'entry' => null];
    }

    /**
     * Tells whether a claimed call may still store its reply: its claim is running and the settings revision is unchanged.
     */
    public static function stillAuthorized(string $operationId, int $settingsRevision): bool
    {
        return self::connection()->fetchOne(
            'SELECT 1 FROM core_player_diary d JOIN core_player_diary_setting s ON s.playthrough_id = d.playthrough_id '
            . 'WHERE d.operation_id = ? AND d.status = ? AND d.settings_revision = s.revision AND s.revision = ?',
            [$operationId, self::RUNNING, $settingsRevision]
        ) !== false;
    }

    /**
     * Stores the text of a claimed call and its receipt, and returns the entry; null when the claim was revoked meanwhile.
     *
     * Call it inside the publication fence, after readSettings(true) found
     * the same revision the call was claimed under.
     *
     * @return array<string, mixed>|null
     */
    public static function publish(string $playthroughId, string $receiptScope, string $operationId, int $settingsRevision, string $text): ?array
    {
        $connection = self::connection();
        $row = $connection->fetchAssociative(
            'UPDATE core_player_diary SET status = ?, text = ?, written_at = CLOCK_TIMESTAMP() '
            . 'WHERE playthrough_id = ? AND operation_id = ? AND status = ? AND settings_revision = ? RETURNING ' . self::ENTRY_COLUMNS,
            [self::WRITTEN, $text, $playthroughId, $operationId, self::RUNNING, $settingsRevision]
        );
        if ($row === false) {
            return null;
        }
        $entry = self::entryView($row);
        $connection->executeStatement(
            "UPDATE core_player_diary_receipt SET outcome = 'written', entry_id = ?, finished_at = CLOCK_TIMESTAMP() "
            . 'WHERE playthrough_id = ? AND scope_key = ? AND outcome = ?',
            [$entry['id'], $playthroughId, $receiptScope, self::RUNNING]
        );

        return $entry;
    }

    /**
     * Ends a claimed call that stored nothing: removes its running row and gives its running receipt a final outcome.
     *
     * A written entry and a receipt that already ended (for example revoked
     * by a settings change) are never touched.
     */
    public static function release(string $playthroughId, string $receiptScope, string $operationId, string $outcome, string $reason): void
    {
        $connection = self::connection();
        $connection->executeStatement(
            'DELETE FROM core_player_diary WHERE playthrough_id = ? AND operation_id = ? AND status = ?',
            [$playthroughId, $operationId, self::RUNNING]
        );
        $connection->executeStatement(
            'UPDATE core_player_diary_receipt SET outcome = ?, reason = ?, finished_at = CLOCK_TIMESTAMP() '
            . 'WHERE playthrough_id = ? AND scope_key = ? AND outcome = ?',
            [$outcome, $reason, $playthroughId, $receiptScope, self::RUNNING]
        );
    }

    /**
     * Returns the Player's written entries in the loaded game, newest first, from one read snapshot.
     *
     * Only rows of the active playthrough are read, and only while the given
     * load is still the current one.
     *
     * @return list<array<string, mixed>>
     * @throws DomainException no_loaded_game when the load is no longer current.
     * @throws InvalidArgumentException When the limit is outside 1 to MAX_READ_ENTRIES.
     */
    public static function readEntries(string $playthroughId, string $sessionId, int $limit): array
    {
        if ($limit < 1 || $limit > self::MAX_READ_ENTRIES) {
            throw new InvalidArgumentException('The entry limit is out of range.');
        }
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Player diary entries need their own read snapshot.');
        }

        return $connection->transactional(static function (Connection $connection) use ($playthroughId, $sessionId, $limit): array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            self::checkLoaded($playthroughId, $sessionId);
            $rows = $connection->fetchAllAssociative(
                'SELECT ' . self::ENTRY_COLUMNS . ' FROM core_player_diary WHERE playthrough_id = ? AND status = ? '
                . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . $limit,
                [$playthroughId, self::WRITTEN]
            );

            return array_map(self::entryView(...), $rows);
        });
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
     * Returns a row's line when it is the player's own public exchange with one known-shaped NPC, or null for anything else.
     *
     * The shape checks follow PrismaHistoryReadDAO::publicItem(): either the
     * player's typed or spoken line to one NPC, or one NPC's played reply to
     * the player. A reply with a kept translation qualifies with its original
     * text only; a player line never carries one.
     *
     * @param array<string, mixed> $row
     * @return array{kind: string, npc: int, text: string}|null
     */
    private static function eligibleLine(array $row): ?array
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
            || !is_string($payload['text'] ?? null) || trim($payload['text']) === '' || !mb_check_encoding($payload['text'], 'UTF-8')
            || !is_string($payload['speaker_name'] ?? null) || trim($payload['speaker_name']) === ''
            || !in_array($payload['source'] ?? null, [null, 'companion_comment'], true)) {
            return null;
        }

        $roles = [];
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
            if ($person['role'] === 'present') {
                if ($player) {
                    return null;
                }
                continue;
            }
            if (isset($roles[$person['role']])) {
                return null;
            }
            $roles[$person['role']] = $player ? 'player' : $person['character_id'];
        }
        if (!isset($roles['speaker'], $roles['listener'])) {
            return null;
        }

        $said = $metadata['reason'] === 'player_input' && $roles['speaker'] === 'player' && is_int($roles['listener'])
            && in_array($payload['input_mode'] ?? null, ['standard', 'voice'], true) && !array_key_exists('translation', $payload);
        $heard = $metadata['reason'] === 'played' && $roles['listener'] === 'player' && is_int($roles['speaker'])
            && is_int($metadata['message_id'] ?? null) && $metadata['message_id'] > 0
            && (!array_key_exists('translation', $payload) || (is_array($payload['translation']) && $payload['translation'] !== []
                && !array_is_list($payload['translation']) && array_diff(array_keys($payload['translation']), self::TRANSLATION_KEYS) === []));
        if (!$said && !$heard) {
            return null;
        }

        return ['kind' => $said ? 'said' : 'heard', 'npc' => $said ? $roles['listener'] : $roles['speaker'], 'text' => trim($payload['text'])];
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
            'trigger' => (string) $row['trigger_kind'],
            'trigger_event_id' => $row['trigger_event_id'] === null ? null : (int) $row['trigger_event_id'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'source_count' => (int) $row['source_count'],
            'connector_id' => $row['connector_id'] === null ? null : (int) $row['connector_id'],
            'text' => mb_substr((string) $row['text'], 0, self::MAX_ENTRY_CHARS),
            'written_at' => self::time($row['written_at']),
        ];
    }

    /**
     * Returns a stored time as UTC ISO 8601 with microseconds, or null.
     */
    private static function time(mixed $value): ?string
    {
        return $value === null ? null
            : (new DateTimeImmutable((string) $value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP');
    }

    /**
     * Reads a PostgreSQL boolean as DBAL returns it.
     */
    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * Returns the newest written entries of the player's diary in a playthrough up to a game time, newest first.
     *
     * For the plugin API's diaries()->recent(). Texts are cut to MAX_ENTRY_CHARS.
     *
     * @return list<array{id: int, gamets: int, text: string}>
     */
    public static function recentWritten(string $playthroughId, int $upToGamets, int $limit): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT id, gamets, text FROM core_player_diary WHERE playthrough_id = ? AND status = ? AND text IS NOT NULL AND gamets <= ? '
            . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . max(1, $limit),
            [$playthroughId, self::WRITTEN, $upToGamets]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'gamets' => (int) $row['gamets'],
            'text' => mb_substr((string) $row['text'], 0, self::MAX_ENTRY_CHARS),
        ], $rows);
    }

    /**
     * Returns the shared database connection.
     *
     * @throws LogicException When configure() has not been called.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called before the database is used.'))
            ->getConnection();
    }
}
