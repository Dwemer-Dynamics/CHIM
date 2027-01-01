<?php

/**
 * Reads a bounded public dialogue projection for the active loaded game; never exports raw events.
 *
 * Each item carries its event id and whether it was recorded during the
 * current load (deletable), so the in-game History page can offer the
 * load-scoped delete of PrismaHistoryDelete for exactly those lines.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Lib\PlayerName;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use LogicException;
use DomainException;

final class PrismaHistoryReadDAO
{
    private static ?EntityManagerInterface $entityManager = null;
    private const PAYLOAD_KEYS = ['text', 'speaker_name', 'listener_name', 'input_mode', 'mood',
        'emotion_intensity', 'lang', 'gesture', 'source', 'nearby', 'visibility'];
    // Every key the server writes on a public player or NPC line; the diaries use this list too. A key only lets the row
    // qualify and is never copied out. Add a new key here when a line starts to carry it, or that line drops out of history,
    // delete, clear and diaries. unresolved_references stays out: that row does not yet know everyone who was there.
    public const METADATA_KEYS = ['speech_confirmation', 'reason', 'message_id', 'conversation_id',
        'playback_gamets', 'playback_gametm', 'playback_session_id', 'rechat_hearers', 'visibility',
        'multichat', 'multichat_playing', 'reply_action', 'scene_genre', 'player_presentation',
        'projected_speech', 'projected_history_hash'];
    // The stored-row conditions of a public conversation line; publicItem() then checks its shape. Columns are unqualified.
    public const PUBLIC_DIALOGUE_FILTER = "event_type = 'dialogue' AND dialogue_status = 'spoken' "
        . "AND context_metadata->>'speech_confirmation' = 'confirmed' "
        . "AND context_metadata->>'reason' IN ('player_input', 'played') "
        . 'AND LENGTH(payload::text) <= 16384 AND LENGTH(context_metadata::text) <= 16384 '
        . 'AND LENGTH(characters_present::text) <= 16384';

    /** Uses the same database connection as the existing context and save authorities. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Checks the exact load, then projects only proven public fields before anything leaves the server. */
    public static function read(
        mixed $playthrough,
        mixed $session,
        bool $includeVanilla = false,
        string $lineKey = '',
        bool $includeThoughts = false
    ): array
    {
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
        if (!is_string($playthrough) || !is_string($session)
            || preg_match($uuid, $playthrough) !== 1 || preg_match($uuid, $session) !== 1) {
            throw new InvalidArgumentException('A loaded game is required.');
        }
        $connection = (self::$entityManager ?? throw new LogicException('Database is not configured.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('History requires its own read snapshot.');
        }
        return $connection->transactional(static function () use ($connection, $playthrough, $session, $includeVanilla, $lineKey, $includeThoughts): array {
            $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            // The existing load witness is replaced by restoreLoad, including a reload of the same save.
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE active AND playthrough_id = ? '
                . 'AND companion_comment_session = ?', [$playthrough, $session]) === false) {
                throw new DomainException('The loaded game is no longer active.');
            }
            $loadedGamets = self::loadedGamets($connection, $playthrough);
            // Only the transcript opts in. Deletion still reads confirmed conversation lines alone.
            $filter = self::PUBLIC_DIALOGUE_FILTER;
            if ($includeVanilla) {
                $filter = '(' . $filter . ") OR (event_type IN ('menu_dialogue', 'ambient_dialogue') "
                    . "AND (dialogue_status IS NULL OR dialogue_status = 'spoken') "
                    . 'AND LENGTH(payload::text) <= 16384 AND LENGTH(context_metadata::text) <= 16384 '
                    . 'AND LENGTH(characters_present::text) <= 16384)';
            }
            $rows = $connection->fetchAllAssociative(
                'SELECT id, event_type, gamets, gametm, payload, context_metadata, characters_present, chain_id, '
                . "context_metadata->>'message_id' AS message_id FROM core_context_event "
                . 'WHERE playthrough_id = ? AND (' . $filter . ') '
                . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT 200', [$playthrough]
            );
            $items = [];
            $knownNpcs = [];
            foreach ($rows as $row) {
                if (count($items) === 100) {
                    break;
                }
                if ($includeVanilla && $row['event_type'] !== 'dialogue') {
                    $item = self::vanillaItem($row, $connection, $knownNpcs);
                    if ($item !== null) {
                        $items[] = $item;
                    }
                    continue;
                }
                $item = self::publicItem($row);
                if ($item !== null) {
                    $npc = $item['npc'];
                    // Resolve the recorded stable profile, not today's mutable actor-reference assignment.
                    $knownNpcs[$npc] ??= $connection->fetchOne(
                        'SELECT canonical_name FROM core_npc WHERE character_id = ?', [$npc]
                    );
                    if ($knownNpcs[$npc] === false) {
                        continue;
                    }
                    unset($item['npc']);
                    $item['id'] = (int) $row['id'];
                    $item['deletable'] = self::recordedThisLoad((int) $row['gamets'], $loadedGamets);
                    // Confirm the displayed line without exposing chain or message IDs in the transcript.
                    if ($lineKey !== '') {
                        $source = $item['kind'] === 'player' ? $row['chain_id'] : $row['message_id'];
                        $item['matches_line'] = $lineKey === 'event:' . $item['id']
                            || ($source !== null && $source !== '' && $lineKey === $item['kind'] . ':' . $source);
                    }
                    $items[] = $item;
                }
            }
            if ($includeThoughts && $items !== []) {
                // Attach heard private thoughts only when the Recent Context viewer explicitly opts in.
                $npcEventIds = [];
                foreach ($items as $item) {
                    if (($item['kind'] ?? null) === 'npc' && isset($item['id']) && is_int($item['id'])) {
                        $npcEventIds[] = $item['id'];
                    }
                }
                if ($npcEventIds !== []) {
                    $thoughts = PrivateThoughtDAO::findForViewerBatch($playthrough, $npcEventIds, $connection);
                    foreach ($items as &$item) {
                        $id = $item['id'] ?? null;
                        if (($item['kind'] ?? null) === 'npc' && is_int($id) && isset($thoughts[$id])) {
                            $item['thought'] = $thoughts[$id]['text'];
                        }
                    }
                    unset($item);
                }
            }
            return ['type' => 'history.result', 'playthrough_id' => $playthrough, 'session_id' => $session, 'items' => $items];
        });
    }

    /**
     * Returns the loaded save's game time of a playthrough, or null when it was never loaded.
     *
     * Read it while the playthrough row is locked or inside the read snapshot, so a load cannot move it meanwhile.
     */
    public static function loadedGamets(Connection $connection, string $playthrough): ?int
    {
        $loaded = $connection->fetchOne(
            'SELECT last_loaded_gamets FROM core_playthrough WHERE playthrough_id = ?',
            [$playthrough]
        );
        if ($loaded === false || $loaded === null) {
            return null;
        }

        return (int) $loaded;
    }

    /**
     * Tells whether a line at $gamets was recorded during the current load.
     *
     * A load discards every event after the save it loaded, so a line later
     * than that save belongs to this load; one at or before it is older. A
     * playthrough that was never loaded has only the session its first save
     * started, so all of its lines belong to it.
     */
    public static function recordedThisLoad(int $gamets, ?int $loadedGamets): bool
    {
        if ($loadedGamets === null) {
            return true;
        }

        return $gamets > $loadedGamets;
    }

    /** Project only public game speech, resolving the speaker as the context reader does. */
    private static function vanillaItem(array $row, Connection $connection, array &$knownNpcs): ?array {
        $payload = json_decode($row['payload'], true);
        $metadata = json_decode($row['context_metadata'], true);
        $people = json_decode($row['characters_present'], true);
        if (!is_array($payload) || !is_array($metadata) || !is_array($people) || !array_is_list($people)
            || (array_key_exists('visibility', $payload) && $payload['visibility'] !== 'public')
            || (array_key_exists('visibility', $metadata) && $metadata['visibility'] !== 'public')
            || !is_string($payload['text'] ?? null) || trim($payload['text']) === '') {
            return null;
        }
        // A game line has one speaker. Never infer one from a listener or a nearby witness.
        $speaker = null;
        foreach ($people as $person) {
            if (($person['role'] ?? null) === 'speaker') {
                if ($speaker !== null) {
                    return null;
                }
                $speaker = $person;
            }
        }
        $player = ($speaker['player'] ?? null) === true;
        $npc = $speaker['character_id'] ?? null;
        if ($player && $row['event_type'] === 'menu_dialogue' && $npc === null) {
            $name = PlayerName::forDisplay();
        } elseif (!isset($speaker['player']) && is_int($npc) && $npc > 0) {
            $name = $knownNpcs[$npc] ??= $connection->fetchOne(
                'SELECT canonical_name FROM core_npc WHERE character_id = ?', [$npc]
            );
        } else {
            return null;
        }
        if (!is_string($name) || trim($name) === '') {
            return null;
        }

        return ['id' => (int) $row['id'], 'gamets' => (string) $row['gamets'], 'deletable' => false,
            'kind' => $player ? 'vanilla-player' : 'vanilla-npc',
            'speaker' => mb_substr($name, 0, 128), 'text' => mb_substr($payload['text'], 0, 1000)];
    }

    /**
     * Unknown shapes and mixed/private visibility fail closed; only confirmed player exchanges qualify.
     *
     * Public so the load-scoped delete qualifies a line with exactly the same rules as this read.
     */
    public static function publicItem(array $row): ?array
    {
        $payload = json_decode($row['payload'], true);
        $metadata = json_decode($row['context_metadata'], true);
        $people = json_decode($row['characters_present'], true);
        if (!is_array($payload) || !is_array($metadata) || !is_array($people) || !array_is_list($people)
            || array_diff(array_keys($payload), self::PAYLOAD_KEYS) !== []
            || array_diff(array_keys($metadata), self::METADATA_KEYS) !== []
            || (array_key_exists('visibility', $payload) && $payload['visibility'] !== 'public')
            || (array_key_exists('visibility', $metadata) && $metadata['visibility'] !== 'public')
            || !is_string($payload['text'] ?? null) || trim($payload['text']) === ''
            || !is_string($payload['speaker_name'] ?? null) || trim($payload['speaker_name']) === ''
            || !in_array($payload['source'] ?? null, [null, 'companion_comment'], true)) {
            return null;
        }
        $roles = [];
        foreach ($people as $person) {
            if (!is_array($person) || array_diff(array_keys($person), ['player', 'character_id', 'role', 'rid']) !== []
                || !in_array($person['role'] ?? null, ['speaker', 'listener', 'present'], true)
                || (array_key_exists('player', $person) && $person['player'] !== true)
                || (isset($person['rid']) && !is_string($person['rid']))) {
                return null;
            }
            $player = ($person['player'] ?? null) === true;
            if (($player && array_key_exists('character_id', $person))
                || (!$player && (!is_int($person['character_id'] ?? null) || $person['character_id'] <= 0))) {
                return null;
            }
            $role = $person['role'];
            if ($role !== 'present') {
                if (isset($roles[$role])) {
                    return null;
                }
                $roles[$role] = $player ? 'player' : $person['character_id'];
            } elseif ($player) {
                return null;
            }
        }
        if (!isset($roles['speaker'], $roles['listener'])) {
            return null;
        }
        $input = $metadata['reason'] === 'player_input' && $roles['speaker'] === 'player' && is_int($roles['listener'])
            && in_array($payload['input_mode'] ?? null, ['standard', 'voice'], true);
        $reply = $metadata['reason'] === 'played' && $roles['listener'] === 'player' && is_int($roles['speaker'])
            && is_int($metadata['message_id'] ?? null) && $metadata['message_id'] > 0;
        if (!$input && !$reply) {
            return null;
        }
        // Nearby readings, recipients and internal metadata are deliberately absent from this DTO.
        return ['npc' => $input ? $roles['listener'] : $roles['speaker'],
            'gamets' => (string) $row['gamets'], 'kind' => $input ? 'player' : 'npc',
            'speaker' => mb_substr($payload['speaker_name'], 0, 128), 'text' => mb_substr($payload['text'], 0, 1000)];
    }
}
