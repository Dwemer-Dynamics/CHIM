<?php

/**
 * Provides Doctrine persistence operations for context events.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractContextEvent;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use LogicException;

final class ContextEventDAO
{
    private const DIALOGUE = 'dialogue';
    private const PENDING = 'pending';
    private const SPOKEN = 'spoken';
    private const CANCELLED = 'cancelled';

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
     * Persists an event and returns the managed entity with its ID.
     */
    public static function add(AbstractContextEvent $event): AbstractContextEvent
    {
        $entityManager = self::getInstance()->entityManager;
        $entityManager->persist($event);
        $entityManager->flush();

        return $event;
    }

    /**
     * Finds an event by its ID, reading the stored row again.
     */
    public static function find(int $id): ?AbstractContextEvent
    {
        return self::getInstance()->entityManager
            ->createQueryBuilder()
            ->select('e')
            ->from(AbstractContextEvent::class, 'e')
            ->where('e.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Finds the oldest event of a playthrough that carries a request ID, of any type, reading the stored row again.
     *
     * The request_id index finds the rows; the playthrough narrows them.
     */
    public static function findFirstByRequestId(string $playthroughId, string $requestId): ?AbstractContextEvent
    {
        return self::getInstance()->entityManager
            ->createQueryBuilder()
            ->select('e')
            ->from(AbstractContextEvent::class, 'e')
            ->where('e.requestId = :request')
            ->andWhere('e.playthroughId = :playthrough')
            ->setParameter('request', $requestId)
            ->setParameter('playthrough', $playthroughId)
            ->orderBy('e.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /**
     * Finds the newest dialogue line with context_metadata.message_id equal to the given message ID.
     *
     * JSONB containment matches the stored integer exactly; no index covers
     * it yet, which is fine while only playback confirmations look it up.
     */
    public static function findDialogueByMessageId(int $messageId): ?AbstractContextEvent
    {
        $id = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT id FROM core_context_event WHERE event_type = :dialogue '
            . 'AND context_metadata @> CAST(:filter AS JSONB) ORDER BY id DESC LIMIT 1',
            [
                'dialogue' => self::DIALOGUE,
                'filter' => json_encode(['message_id' => $messageId], JSON_THROW_ON_ERROR),
            ]
        );

        return $id === false ? null : self::find((int) $id);
    }

    /** Reads fresh playback proof for the exact closing line. A terminal line without proof is cancelled. */
    public static function dialoguePlayback(string $playthroughId, string $requestId, string $chainId, int $messageId, string $sessionId): string
    {
        $state = self::getInstance()->entityManager->getConnection()->fetchOne(
            "SELECT CASE WHEN dialogue_status = :spoken AND context_metadata @> CAST(:proof AS JSONB) THEN 'played' "
            . "WHEN dialogue_status = 'pending' THEN 'pending' ELSE 'cancelled' END "
            . 'FROM core_context_event WHERE event_type = :dialogue '
            . 'AND playthrough_id = :playthrough AND request_id = :request AND chain_id = :chain '
            . 'AND context_metadata @> CAST(:message AS JSONB) ORDER BY id DESC LIMIT 1',
            [
                'dialogue' => self::DIALOGUE, 'spoken' => self::SPOKEN, 'playthrough' => $playthroughId,
                'request' => $requestId, 'chain' => $chainId,
                'message' => json_encode(['message_id' => $messageId], JSON_THROW_ON_ERROR),
                'proof' => json_encode(['reason' => 'played', 'speech_confirmation' => 'confirmed',
                    'playback_session_id' => $sessionId], JSON_THROW_ON_ERROR),
            ]
        );

        return $state === false ? 'pending' : (string) $state;
    }

    /**
     * Moves a pending dialogue line to spoken or cancelled and adds the metadata; returns whether it changed.
     *
     * Only pending lines change, so a spoken line is never cancelled and a
     * cancelled one never comes back. The metadata is merged in the database,
     * so notes written by another request are kept. Empty metadata is stored
     * as a JSON list by Doctrine, so it is read as an empty object first.
     *
     * @param array<string, mixed> $metadata
     */
    public static function closePendingDialogue(int $id, string $status, array $metadata): bool
    {
        return self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_context_event SET dialogue_status = :status, '
            . "context_metadata = (CASE WHEN jsonb_typeof(context_metadata) = 'object' THEN context_metadata ELSE '{}' END) "
            . '|| CAST(:metadata AS JSONB), updated_at = NOW() '
            . 'WHERE id = :id AND event_type = :dialogue AND dialogue_status = :pending',
            [
                'id' => $id,
                'status' => $status,
                'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
                'dialogue' => self::DIALOGUE,
                'pending' => self::PENDING,
            ]
        ) === 1;
    }

    /**
     * Settles one pending narration line in a single update: text, visibility, status and metadata.
     *
     * Every settlement drops the pending show_in_history marker and the inline_narration_proof metadata.
     * A hidden settlement stores an empty text string. Nothing is written when the line
     * is no longer pending.
     *
     * @param array<string, mixed> $metadata
     * @param list<int>|null $hearerIds Null leaves characters_present and party unchanged. A list, including an empty
     *                                  one, keeps only the speaker, the player, and those stable IDs, in their existing order.
     */
    public static function settlePendingNarration(
        int $id,
        string $status,
        string $text,
        bool $visible,
        array $metadata,
        ?array $hearerIds = null
    ): bool {
        if ($status !== self::SPOKEN && $status !== self::CANCELLED) {
            return false;
        }
        $kept = "elem->>'role' = 'speaker' OR elem->>'player' = 'true' OR ("
            . "elem->>'character_id' ~ '^[0-9]+$' AND (elem->>'character_id')::int IN ("
            . "SELECT (allowed.value)::int FROM jsonb_array_elements_text(incoming.hearers) AS allowed(value) "
            . "WHERE allowed.value ~ '^[0-9]+$'))";

        return self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_context_event AS event SET dialogue_status = incoming.status, '
            . "payload = jsonb_set(event.payload - 'show_in_history', '{text}', to_jsonb(incoming.line), true), "
            . 'characters_present = CASE WHEN incoming.hearers IS NULL THEN event.characters_present ELSE ('
            . 'SELECT COALESCE(jsonb_agg(elem ORDER BY ord), \'[]\'::jsonb) FROM jsonb_array_elements('
            . "CASE WHEN jsonb_typeof(event.characters_present) = 'array' THEN event.characters_present ELSE '[]'::jsonb END) "
            . "WITH ORDINALITY AS present(elem, ord) WHERE {$kept}) END, "
            . 'party = CASE WHEN incoming.hearers IS NULL THEN event.party ELSE ('
            . 'SELECT COALESCE(jsonb_agg(elem ORDER BY ord), \'[]\'::jsonb) FROM jsonb_array_elements('
            . "CASE WHEN jsonb_typeof(event.party) = 'array' THEN event.party ELSE '[]'::jsonb END) "
            . "WITH ORDINALITY AS present(elem, ord) WHERE {$kept} OR ("
            . "elem->>'character_id' ~ '^[0-9]+$' AND (elem->>'character_id')::int IN ("
            . "SELECT (speaker.elem->>'character_id')::int FROM jsonb_array_elements("
            . "CASE WHEN jsonb_typeof(event.characters_present) = 'array' THEN event.characters_present ELSE '[]'::jsonb END) AS speaker(elem) "
            . "WHERE speaker.elem->>'role' = 'speaker' AND speaker.elem->>'character_id' ~ '^[0-9]+$'))) END, "
            . "context_metadata = ((CASE WHEN jsonb_typeof(event.context_metadata) = 'object' THEN event.context_metadata ELSE '{}'::jsonb END) "
            . "|| incoming.meta) - 'inline_narration_proof', updated_at = NOW() "
            . 'FROM (SELECT CAST(:text AS text) AS line, CAST(:status AS text) AS status, CAST(:metadata AS jsonb) AS meta, '
            . 'CAST(NULLIF(:hearers, \'\') AS jsonb) AS hearers) AS incoming '
            . 'WHERE event.id = :id AND event.event_type = :dialogue AND event.dialogue_status = :pending',
            [
                'id' => $id,
                'status' => $status,
                'text' => $visible ? $text : '',
                'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
                'hearers' => $hearerIds === null ? '' : json_encode(array_values($hearerIds), JSON_THROW_ON_ERROR),
                'dialogue' => self::DIALOGUE,
                'pending' => self::PENDING,
            ]
        ) === 1;
    }

    /** Release only a matching start receipt. Never create speech evidence or reopen a settled message. */
    public static function finishMultichatPlayback(array $receipt, string $session): bool
    {
        return self::getInstance()->entityManager->getConnection()->executeStatement(
            "UPDATE core_context_event SET context_metadata = context_metadata - 'multichat_playing', updated_at = NOW()
             WHERE playthrough_id = ? AND request_id = ? AND chain_id = ? AND event_type = 'dialogue'
             AND dialogue_status = 'spoken' AND context_metadata->'message_id' = to_jsonb(CAST(? AS bigint))
             AND context_metadata->>'playback_session_id' = ? AND context_metadata->>'multichat' = 'true'
             AND context_metadata->>'multichat_playing' = 'true'",
            [$receipt['playthrough_id'], $receipt['request_id'], $receipt['chain_id'], $receipt['message_id'], $session]
        ) === 1;
    }

    /**
     * Keeps the action a reply sent on the line of queue message $lineMessageId, as context_metadata.reply_action.
     *
     * Only a dialogue line of $request is changed. Nothing is written once the game reported that action message
     * refused, cancelled, expired, failed or unknown: only a sent or applied action is shown again.
     */
    public static function noteReplyAction(int $lineMessageId, string $request, int $actionMessageId, string $action, string $item): bool
    {
        return self::getInstance()->entityManager->getConnection()->executeStatement(
            "UPDATE core_context_event SET context_metadata = (CASE WHEN jsonb_typeof(context_metadata) = 'object' "
            . "THEN context_metadata ELSE '{}' END) || jsonb_build_object('reply_action', jsonb_build_object("
            . "'action', CAST(:action AS text), 'item', CAST(:item AS text), 'message_id', CAST(:action_message AS bigint))) "
            . 'WHERE event_type = :dialogue AND request_id = :request AND context_metadata @> CAST(:filter AS JSONB) '
            . "AND NOT EXISTS (SELECT 1 FROM core_action_receipt r WHERE r.action_message_id = :action_message AND r.outcome <> 'applied')",
            [
                'action' => $action, 'item' => $item, 'action_message' => $actionMessageId, 'dialogue' => self::DIALOGUE,
                'request' => $request, 'filter' => json_encode(['message_id' => $lineMessageId], JSON_THROW_ON_ERROR),
            ]
        ) > 0;
    }

    /** The item noted with action message $actionMessageId on a reply line of $request, or '' when none is noted. */
    public static function replyActionItem(string $request, int $actionMessageId): string
    {
        $item = self::getInstance()->entityManager->getConnection()->fetchOne(
            "SELECT context_metadata->'reply_action'->>'item' FROM core_context_event "
            . "WHERE event_type = :dialogue AND request_id = :request AND context_metadata->'reply_action'->'message_id' = to_jsonb(CAST(:action_message AS bigint)) "
            . 'ORDER BY id DESC LIMIT 1',
            ['dialogue' => self::DIALOGUE, 'request' => $request, 'action_message' => $actionMessageId]
        );

        return is_string($item) ? $item : '';
    }

    /** Removes the reply_action of $request that names action message $actionMessageId; returns how many lines changed. */
    public static function dropReplyAction(string $request, int $actionMessageId): int
    {
        return (int) self::getInstance()->entityManager->getConnection()->executeStatement(
            "UPDATE core_context_event SET context_metadata = context_metadata - 'reply_action' "
            . "WHERE event_type = :dialogue AND request_id = :request AND context_metadata->'reply_action'->'message_id' = to_jsonb(CAST(:action_message AS bigint))",
            ['dialogue' => self::DIALOGUE, 'request' => $request, 'action_message' => $actionMessageId]
        );
    }

    /** Keeps the genre read after a reply on that reply's event, for the next turn's scene cue. */
    public static function noteSceneGenre(int $id, string $playthrough, string $request, string $genre): bool
    {
        return self::getInstance()->entityManager->getConnection()->executeStatement(
            "UPDATE core_context_event SET context_metadata = (CASE WHEN jsonb_typeof(context_metadata) = 'object' "
            . "THEN context_metadata ELSE '{}' END) || jsonb_build_object('scene_genre', CAST(:genre AS text)) "
            . 'WHERE id = :id AND playthrough_id = :playthrough AND request_id = :request AND event_type = :dialogue',
            ['id' => $id, 'playthrough' => $playthrough, 'request' => $request, 'genre' => $genre, 'dialogue' => self::DIALOGUE]
        ) === 1;
    }

    /**
     * The newest genre kept on a spoken dialogue event of the playthrough at or after $sinceGamets, or null.
     *
     * @return array{genre: string, location_id: int|null, gamets: int}|null
     */
    public static function latestSceneGenre(string $playthrough, int $sinceGamets): ?array
    {
        $row = self::getInstance()->entityManager->getConnection()->fetchAssociative(
            "SELECT context_metadata->>'scene_genre' AS genre, location_id, gamets FROM core_context_event "
            . "WHERE playthrough_id = :playthrough AND event_type = :dialogue AND gamets >= :since "
            . "AND dialogue_status = 'spoken' AND jsonb_typeof(context_metadata) = 'object' AND context_metadata->>'scene_genre' IS NOT NULL "
            . 'ORDER BY gamets DESC, id DESC LIMIT 1',
            ['playthrough' => $playthrough, 'dialogue' => self::DIALOGUE, 'since' => $sinceGamets]
        );
        if ($row === false || !is_string($row['genre'])) {
            return null;
        }

        return [
            'genre' => $row['genre'],
            'location_id' => $row['location_id'] === null ? null : (int) $row['location_id'],
            'gamets' => (int) $row['gamets'],
        ];
    }

    /** Records the first presentation outcome without changing the original input event. */
    public static function recordPlayerPresentation(
        int $id, string $playthrough, string $request, string $chain, array $presentation
    ): bool {
        return self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_context_event SET context_metadata = context_metadata || CAST(:metadata AS JSONB) '
            . 'WHERE id = :id AND playthrough_id = :playthrough AND request_id = :request AND chain_id = :chain '
            . 'AND event_type = :dialogue AND dialogue_status = :spoken '
            . "AND context_metadata->>'reason' = 'player_input' AND NOT jsonb_exists(context_metadata, 'player_presentation')",
            [
                'id' => $id, 'playthrough' => $playthrough, 'request' => $request, 'chain' => $chain,
                'dialogue' => self::DIALOGUE, 'spoken' => self::SPOKEN,
                'metadata' => json_encode(['player_presentation' => $presentation], JSON_THROW_ON_ERROR),
            ]
        ) === 1;
    }

    /**
     * Cancels every pending dialogue line of a conversation chain and returns how many changed.
     */
    public static function cancelPendingForChain(string $chainId): int
    {
        return (int) self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_context_event SET dialogue_status = :cancelled, updated_at = NOW() '
            . 'WHERE chain_id = :chain AND event_type = :dialogue AND dialogue_status = :pending',
            ['chain' => $chainId, 'cancelled' => self::CANCELLED, 'dialogue' => self::DIALOGUE, 'pending' => self::PENDING]
        );
    }

    /**
     * Returns the newest events that happened up to a game moment, newest first.
     *
     * A short-lived event whose expiry is at or before that moment is left
     * out: it is no longer offered to prompts. The row itself stays.
     *
     * @param array<int, string>|null $eventTypes Only these event types; null means every type.
     * @param int|null $presentCharacterId Only events whose characters_present include this character.
     * @param array<int, string> $partyEventTypes Types where the character also counts as present when it is in the party.
     * @param array<int, string> $everyoneEventTypes Types every character counts as present for, such as time skips.
     * @param bool $withoutExpiring Also leave out events that will expire, as findHappenedAfter() does, for writers of lasting text.
     * @return array<int, AbstractContextEvent>
     */
    public static function findHappened(
        string $playthroughId,
        int $gamets,
        int $gametm,
        ?int $oldestGamets,
        int $limit,
        ?array $eventTypes = null,
        ?int $presentCharacterId = null,
        array $partyEventTypes = [],
        array $everyoneEventTypes = [],
        bool $withoutExpiring = false
    ): array {
        $queryBuilder = self::upTo(self::getInstance()->entityManager->createQueryBuilder(), $playthroughId, $gamets, $gametm)
            ->andWhere('e.dialogueStatus IS NULL OR e.dialogueStatus = :spoken')
            ->andWhere('e.expiresGamets IS NULL OR e.expiresGamets > :gamets')
            ->setParameter('spoken', self::SPOKEN)
            ->orderBy('e.gamets', 'DESC')
            ->addOrderBy('e.gametm', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults($limit);
        if ($oldestGamets !== null) {
            $queryBuilder->andWhere('e.gamets >= :oldest')->setParameter('oldest', $oldestGamets);
        }
        if ($withoutExpiring) {
            $queryBuilder->andWhere('e.expiresGamets IS NULL');
        }
        if ($eventTypes !== null) {
            $queryBuilder->andWhere('e.eventType IN (:types)')->setParameter('types', $eventTypes, ArrayParameterType::STRING);
        }
        if ($presentCharacterId !== null) {
            // JSON containment is not available in DQL, so the matching IDs come from SQL first.
            // A follower sees what the player does, so the party counts for the types that allow it;
            // the types for everyone, such as a time skip, count for every character.
            $ids = self::getInstance()->entityManager->getConnection()->fetchFirstColumn(
                'SELECT id FROM core_context_event WHERE playthrough_id = :playthrough '
                . 'AND (characters_present @> CAST(:character AS jsonb) '
                . 'OR (event_type IN (:partyTypes) AND party @> CAST(:character AS jsonb)) '
                . 'OR event_type IN (:everyoneTypes))',
                [
                    'playthrough' => $playthroughId,
                    'character' => json_encode([['character_id' => $presentCharacterId]], JSON_THROW_ON_ERROR),
                    // An empty IN list is not valid SQL, so a type no event has stands in for it.
                    'partyTypes' => $partyEventTypes === [] ? [''] : array_values($partyEventTypes),
                    'everyoneTypes' => $everyoneEventTypes === [] ? [''] : array_values($everyoneEventTypes),
                ],
                ['partyTypes' => ArrayParameterType::STRING, 'everyoneTypes' => ArrayParameterType::STRING]
            );
            if ($ids === []) {
                return [];
            }
            $queryBuilder->andWhere('e.id IN (:present)')->setParameter('present', array_map('intval', $ids), ArrayParameterType::INTEGER);
        }

        return $queryBuilder->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    /**
     * Tells whether an NPC is in the player's party as the newest game event recorded in the last $maxAgeSeconds saw it.
     *
     * The party is stored only on events, so it is as fresh as the newest one. The event types are the ones the plugin
     * API's party() reads (only the game's own events carry the party it saw). An event older than $maxAgeSeconds of
     * real time does not count, so a party seen before the game was closed stops applying after that long.
     *
     * @param list<string> $eventTypes
     */
    public static function latestPartyHas(string $playthroughId, int $characterId, array $eventTypes, int $maxAgeSeconds, string $playerRid): bool
    {
        return (bool) self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM (SELECT e.party FROM core_context_event e '
            . 'WHERE e.playthrough_id = :playthrough AND e.event_type IN (:types) '
            . 'AND (e.dialogue_status IS NULL OR e.dialogue_status = :spoken) '
            . 'AND e.recorded_at >= now() - make_interval(secs => CAST(:age AS integer)) '
            . 'ORDER BY e.gamets DESC, e.gametm DESC, e.id DESC LIMIT 1) latest '
            . "CROSS JOIN LATERAL jsonb_array_elements(CASE WHEN jsonb_typeof(latest.party) = 'array' THEN latest.party ELSE '[]'::jsonb END) m "
            . "WHERE m ->> 'character_id' = CAST(:character AS text) AND m ->> 'rid' IS DISTINCT FROM :player)",
            ['playthrough' => $playthroughId, 'types' => $eventTypes, 'spoken' => self::SPOKEN, 'age' => $maxAgeSeconds,
                'character' => $characterId, 'player' => $playerRid],
            ['types' => ArrayParameterType::STRING]
        );
    }

    /**
     * Returns the newest events of a playthrough up to a game time that say a corpse was reanimated or that its
     * reanimation ended, newest first.
     *
     * @return array<int, AbstractContextEvent>
     */
    public static function findReanimationEvents(string $playthroughId, int $gamets, int $limit): array
    {
        $ids = self::getInstance()->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM core_context_event WHERE playthrough_id = :playthrough AND gamets <= :gamets '
            . "AND (payload->>'action') IN ('reanimate', 'reanimated', 'reanimation_end') "
            . "AND event_type IN ('npc.action', 'player.action') "
            . 'ORDER BY gamets DESC, id DESC LIMIT ' . max(1, $limit),
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        if ($ids === []) {
            return [];
        }

        return self::getInstance()->entityManager->createQueryBuilder()
            ->select('e')
            ->from(AbstractContextEvent::class, 'e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', array_map('intval', $ids), ArrayParameterType::INTEGER)
            ->orderBy('e.gamets', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Returns the newest consume_item actions of one NPC from $sinceGamets up to $gamets, newest first.
     *
     * @return list<array{id: int, gamets: int, payload: array<string, mixed>}>
     */
    public static function findNpcConsumeEvents(string $playthroughId, int $characterId, int $sinceGamets, int $gamets, int $limit): array
    {
        $rows = self::getInstance()->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, gamets, payload FROM core_context_event WHERE playthrough_id = :playthrough '
            . "AND event_type = 'npc.action' AND (payload->>'action') = 'consume_item' "
            . 'AND gamets >= :since AND gamets <= :gamets AND characters_present @> CAST(:actor AS jsonb) '
            . 'ORDER BY gamets DESC, id DESC LIMIT ' . max(1, $limit),
            [
                'playthrough' => $playthroughId,
                'since' => $sinceGamets,
                'gamets' => $gamets,
                'actor' => json_encode([['character_id' => $characterId, 'role' => 'actor']], JSON_THROW_ON_ERROR),
            ]
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'gamets' => (int) $row['gamets'],
            'payload' => is_array($payload = json_decode((string) $row['payload'], true)) ? $payload : [],
        ], $rows);
    }

    /**
     * Tells whether the character died after an event and was still dead at a game time: its newest death, as the
     * victim of a kill or on its own, has no later return from the dead.
     */
    public static function diedAfter(string $playthroughId, int $characterId, int $afterId, int $afterGamets, int $gamets): bool
    {
        return self::lifeChangeAfter($playthroughId, $characterId, $afterId, $afterGamets, $gamets) === 'died';
    }

    /**
     * Returns the newest change of the character's life after an event and up to a game time: 'died' for a death, as
     * the victim of a kill or on its own, 'resurrected' for a return from the dead, or null when there was neither.
     */
    public static function lifeChangeAfter(string $playthroughId, int $characterId, int $afterId, int $afterGamets, int $gamets): ?string
    {
        $action = self::getInstance()->entityManager->getConnection()->fetchOne(
            "SELECT payload->>'action' FROM core_context_event WHERE playthrough_id = :playthrough "
            . "AND event_type IN ('npc.action', 'player.action') AND gamets <= :gamets "
            . 'AND (gamets > :after_gamets OR (gamets = :after_gamets AND id > :after_id)) '
            . "AND (((payload->>'action') = 'killed' AND characters_present @> CAST(:victim AS jsonb)) "
            . "OR ((payload->>'action') IN ('died', 'resurrected') AND characters_present @> CAST(:alone AS jsonb))) "
            . 'ORDER BY gamets DESC, id DESC LIMIT 1',
            [
                'playthrough' => $playthroughId,
                'gamets' => $gamets,
                'after_gamets' => $afterGamets,
                'after_id' => $afterId,
                'victim' => json_encode([['character_id' => $characterId, 'role' => 'target']], JSON_THROW_ON_ERROR),
                'alone' => json_encode([['character_id' => $characterId, 'role' => 'actor']], JSON_THROW_ON_ERROR),
            ]
        );

        return match ($action) {
            false, null => null,
            'resurrected' => 'resurrected',
            default => 'died',
        };
    }

    /**
     * Counts the earlier exchanges an NPC spoke or was spoken to in, before a game moment, outside one chain, up to $cap.
     *
     * Only spoken (or game-authored) dialogue and menu_dialogue lines count,
     * with the NPC as their speaker or listener; ambient barks and lines it
     * only overheard do not. An exchange is one chain; a line without a chain
     * is an exchange of its own. The chain left out is the current exchange,
     * whose player line is already stored. The scan stops after $cap exchanges.
     *
     * @param array<int, string> $eventTypes The dialogue types that count.
     */
    public static function countConversationsWith(
        string $playthroughId,
        int $characterId,
        int $gamets,
        int $gametm,
        ?string $excludedChainId,
        array $eventTypes,
        int $cap
    ): int {
        $role = static fn (string $role): string => json_encode([['character_id' => $characterId, 'role' => $role]], JSON_THROW_ON_ERROR);

        return (int) self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM (SELECT DISTINCT COALESCE(chain_id, CONCAT(\'event:\', id)) FROM core_context_event '
            . 'WHERE playthrough_id = :playthrough '
            . 'AND event_type IN (:types) '
            . "AND (payload->>'source' IS NULL OR payload->>'source' NOT IN ('companion_comment', 'combat_bark', 'npc_greeting')) "
            . 'AND (dialogue_status IS NULL OR dialogue_status = :spoken) '
            . 'AND (gamets < :gamets OR (gamets = :gamets AND gametm <= :gametm)) '
            . 'AND (CAST(:chain AS text) IS NULL OR chain_id IS DISTINCT FROM CAST(:chain AS text)) '
            . 'AND (characters_present @> CAST(:speaker AS jsonb) OR characters_present @> CAST(:listener AS jsonb)) '
            . 'LIMIT :cap) AS exchanges',
            [
                'playthrough' => $playthroughId,
                'types' => $eventTypes === [] ? [''] : array_values($eventTypes),
                'spoken' => self::SPOKEN,
                'gamets' => $gamets,
                'gametm' => $gametm,
                'chain' => $excludedChainId,
                'speaker' => $role('speaker'),
                'listener' => $role('listener'),
                'cap' => max(0, $cap),
            ],
            ['types' => ArrayParameterType::STRING, 'cap' => ParameterType::INTEGER]
        );
    }

    /**
     * Tells whether an NPC spoke or was spoken to in a dialogue line with a game time in [$from, $to).
     *
     * The same lines as countConversationsWith() count: spoken (or game-authored) dialogue and menu_dialogue
     * with the NPC as speaker or listener, never barks, greetings or companion comments. Read when a
     * meeting with the player is closed.
     */
    public static function spokeWithBetween(string $playthroughId, int $characterId, int $from, int $to): bool
    {
        $role = static fn (string $role): string => json_encode([['character_id' => $characterId, 'role' => $role]], JSON_THROW_ON_ERROR);

        return self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM core_context_event WHERE playthrough_id = :playthrough '
            . "AND event_type IN ('dialogue', 'menu_dialogue') "
            . "AND (payload->>'source' IS NULL OR payload->>'source' NOT IN ('companion_comment', 'combat_bark', 'npc_greeting')) "
            . 'AND (dialogue_status IS NULL OR dialogue_status = :spoken) '
            . 'AND gamets >= :from AND gamets < :to '
            . 'AND (characters_present @> CAST(:speaker AS jsonb) OR characters_present @> CAST(:listener AS jsonb)) LIMIT 1',
            [
                'playthrough' => $playthroughId,
                'spoken' => self::SPOKEN,
                'from' => $from,
                'to' => $to,
                'speaker' => $role('speaker'),
                'listener' => $role('listener'),
            ],
            ['from' => ParameterType::INTEGER, 'to' => ParameterType::INTEGER]
        ) !== false;
    }

    /**
     * Returns the distinct resolved locations of the playthrough's location events with a game time in [$from, $to).
     *
     * Where the player already was at $from is findLocationIdAt($from, ...), which this leaves out.
     *
     * @return list<int>
     */
    public static function locationIdsBetween(string $playthroughId, int $from, int $to): array
    {
        $ids = self::getInstance()->entityManager->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT location_id FROM core_context_event WHERE playthrough_id = :playthrough AND event_type = 'location' "
            . 'AND gamets >= :from AND gamets < :to AND location_id IS NOT NULL LIMIT 64',
            ['playthrough' => $playthroughId, 'from' => $from, 'to' => $to],
            ['from' => ParameterType::INTEGER, 'to' => ParameterType::INTEGER]
        );

        return array_map('intval', $ids);
    }

    /**
     * Returns a subquery counting each character's distinct observations of a playthrough, for other DAOs to join.
     *
     * Its columns are character_id and observed. An observation is an event
     * of :observed_types with the character in characters_present (only in
     * :observed_role when that is not null) and spoken or game-authored:
     * pending and cancelled lines never reached the game. One dialogue line
     * (the rows sharing a request_id and a speaker, such as the segments of
     * one NPC reply) is one observation. It reads the whole playthrough once
     * and writes nothing. The caller binds the parameters
     * observationParameters() returns.
     *
     * With $withPlayer only events the player took part in count: the player
     * ({"player": true}) is in characters_present with any role, so an NPC
     * that was only nearby counts as a witness of the player's line or
     * action, or the character is in party, the player's followers. Lines
     * between NPCs with no player recorded do not count.
     */
    public static function observationCountsSql(bool $withPlayer = false): string
    {
        $present = "jsonb_array_elements(CASE WHEN jsonb_typeof(e.characters_present) = 'array' "
            . "THEN e.characters_present ELSE '[]'::jsonb END)";
        $people = $withPlayer
            ? "LATERAL (SELECT c.value, false FROM {$present} c UNION ALL SELECT c.value, true "
                . "FROM jsonb_array_elements(CASE WHEN jsonb_typeof(e.party) = 'array' THEN e.party ELSE '[]'::jsonb END) c) AS p(value, in_party) "
            : "LATERAL {$present} AS p(value) ";
        $player = $withPlayer
            ? "AND (p.in_party OR (jsonb_typeof(e.characters_present) = 'array' AND e.characters_present @> '[{\"player\": true}]'::jsonb)) "
            : '';

        return "SELECT CAST(p.value->>'character_id' AS bigint) AS character_id, COUNT(DISTINCT CASE "
            . "WHEN e.event_type = 'dialogue' AND e.request_id IS NOT NULL "
            . "THEN CONCAT('r:', e.request_id, '|', (SELECT s.value::text FROM {$present} AS s(value) "
            . "WHERE s.value->>'role' = 'speaker' LIMIT 1)) ELSE CONCAT('e:', e.id) END) AS observed "
            . 'FROM core_context_event e CROSS JOIN ' . $people
            . 'WHERE e.playthrough_id = :observed_playthrough AND e.event_type IN (:observed_types) '
            . 'AND (e.dialogue_status IS NULL OR e.dialogue_status = :observed_spoken) '
            . "AND jsonb_typeof(p.value->'character_id') = 'number' AND p.value->>'character_id' ~ '^[0-9]{1,18}$' "
            . "AND (CAST(:observed_role AS text) IS NULL OR p.value->>'role' = CAST(:observed_role AS text)) "
            . $player
            . "GROUP BY CAST(p.value->>'character_id' AS bigint)";
    }

    /**
     * Returns an EXISTS condition: the NPC in $characterColumn said a spoken (or game-authored) line to the player in the playthrough.
     *
     * A line is a dialogue or menu_dialogue event with the NPC as speaker and
     * the player ({"player": true}) as listener. It binds the parameters of
     * observationParameters().
     */
    public static function repliedToPlayerSql(string $characterColumn): string
    {
        return 'EXISTS (SELECT 1 FROM core_context_event r WHERE r.playthrough_id = :observed_playthrough '
            . "AND r.event_type IN ('dialogue', 'menu_dialogue') "
            . 'AND (r.dialogue_status IS NULL OR r.dialogue_status = :observed_spoken) '
            . "AND jsonb_typeof(r.characters_present) = 'array' "
            . "AND r.characters_present @> jsonb_build_array(jsonb_build_object('character_id', {$characterColumn}, 'role', 'speaker')) "
            . "AND r.characters_present @> '[{\"player\": true, \"role\": \"listener\"}]'::jsonb)";
    }

    /**
     * Returns the parameters and their types for observationCountsSql().
     *
     * @param array<int, string> $eventTypes The event types that count; never empty.
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function observationParameters(string $playthroughId, array $eventTypes, ?string $role): array
    {
        return [
            [
                'observed_playthrough' => $playthroughId,
                'observed_types' => $eventTypes === [] ? [''] : array_values($eventTypes),
                'observed_spoken' => self::SPOKEN,
                'observed_role' => $role,
            ],
            ['observed_types' => ArrayParameterType::STRING],
        ];
    }

    /**
     * Returns the events that happened after a point of the timeline, oldest first.
     *
     * The point is the (gamets, gametm, id) of an event, so events sharing
     * the same game time are never skipped or read twice. Pending and
     * cancelled dialogue lines are left out, as in findHappened(). Events
     * with an expiry are left out too: the memory worker reads from here, and
     * a short-lived event must not come back as a long-term memory.
     *
     * @return array<int, AbstractContextEvent>
     */
    public static function findHappenedAfter(string $playthroughId, int $gamets, int $gametm, int $id, int $limit): array
    {
        return self::getInstance()->entityManager->createQueryBuilder()
            ->select('e')
            ->from(AbstractContextEvent::class, 'e')
            ->where('e.playthroughId = :playthrough')
            ->andWhere('e.gamets > :gamets OR (e.gamets = :gamets AND (e.gametm > :gametm OR (e.gametm = :gametm AND e.id > :id)))')
            ->andWhere('e.dialogueStatus IS NULL OR e.dialogueStatus = :spoken')
            ->andWhere('e.expiresGamets IS NULL')
            ->setParameter('playthrough', $playthroughId)
            ->setParameter('gamets', $gamets)
            ->setParameter('gametm', $gametm)
            ->setParameter('id', $id)
            ->setParameter('spoken', self::SPOKEN)
            ->orderBy('e.gamets', 'ASC')
            ->addOrderBy('e.gametm', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Event types and npc.action actions the sentiments worker reads.
     */
    public const SENTIMENT_DIALOGUE_TYPES = ['dialogue', 'menu_dialogue', 'bgl.conversation'];
    public const SENTIMENT_ACTIONS = ['combat_start', 'items_transferred'];

    /**
     * Returns the events one NPC took part in after a (gamets, gametm, id) point, oldest first, as plain rows.
     *
     * The sentiments worker's inputs: spoken dialogue, menu dialogue and background conversations the NPC spoke
     * or heard, its background thoughts (actor), and its combat starts and item transfers (actor or target).
     * Pending and cancelled lines, barks, greetings, companion comments and short-lived events are left out.
     *
     * @return list<array{id: int, event_type: string, gamets: int, gametm: int, recorded_at: string, chain_id: ?string, characters_present: list<array<string, mixed>>, payload: array<string, mixed>}>
     */
    public static function findSentimentSources(string $playthroughId, int $characterId, int $gamets, int $gametm, int $id, int $limit): array
    {
        $role = static fn (string $role): string => json_encode([['character_id' => $characterId, 'role' => $role]], JSON_THROW_ON_ERROR);
        $rows = self::getInstance()->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, event_type, gamets, gametm, recorded_at, chain_id, characters_present, payload FROM core_context_event '
            . 'WHERE playthrough_id = :playthrough AND event_type IN (:types) AND expires_gamets IS NULL '
            . 'AND (dialogue_status IS NULL OR dialogue_status = :spoken) '
            . 'AND (gamets > :gamets OR (gamets = :gamets AND (gametm > :gametm OR (gametm = :gametm AND id > :id)))) '
            . "AND (payload->>'source' IS NULL OR payload->>'source' NOT IN ('companion_comment', 'combat_bark', 'npc_greeting')) "
            . 'AND ((event_type IN (:dialogue) AND (characters_present @> CAST(:speaker AS jsonb) OR characters_present @> CAST(:listener AS jsonb))) '
            . "OR (event_type = 'bgl.thought' AND characters_present @> CAST(:actor AS jsonb)) "
            . "OR (event_type = 'npc.action' AND (payload->>'action') IN (:actions) "
            . 'AND (characters_present @> CAST(:actor AS jsonb) OR characters_present @> CAST(:target AS jsonb)))) '
            . 'ORDER BY gamets, gametm, id LIMIT ' . max(1, min(1000, $limit)),
            [
                'playthrough' => $playthroughId,
                'types' => [...self::SENTIMENT_DIALOGUE_TYPES, 'bgl.thought', 'npc.action'],
                'dialogue' => self::SENTIMENT_DIALOGUE_TYPES,
                'actions' => self::SENTIMENT_ACTIONS,
                'spoken' => self::SPOKEN,
                'gamets' => $gamets,
                'gametm' => $gametm,
                'id' => $id,
                'speaker' => $role('speaker'),
                'listener' => $role('listener'),
                'actor' => $role('actor'),
                'target' => $role('target'),
            ],
            ['types' => ArrayParameterType::STRING, 'dialogue' => ArrayParameterType::STRING, 'actions' => ArrayParameterType::STRING]
        );
        $decode = static fn (mixed $json): array => is_array($value = json_decode((string) $json, true)) ? $value : [];

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'event_type' => (string) $row['event_type'],
            'gamets' => (int) $row['gamets'],
            'gametm' => (int) $row['gametm'],
            'recorded_at' => (string) $row['recorded_at'],
            'chain_id' => $row['chain_id'] === null ? null : (string) $row['chain_id'],
            'characters_present' => array_values($decode($row['characters_present'])),
            'payload' => $decode($row['payload']),
        ], $rows);
    }

    /**
     * Returns the NPCs that spoke with the player, or were spoken to by the player, in the newest $scan dialogue lines.
     *
     * The sentiments worker's candidates; the bounded scan keeps the read cheap on a long playthrough.
     *
     * @return list<int>
     */
    public static function findPlayerConversationPartners(string $playthroughId, int $scan): array
    {
        $ids = self::getInstance()->entityManager->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT (c->>\'character_id\')::int FROM (SELECT characters_present FROM core_context_event '
            . "WHERE playthrough_id = :playthrough AND event_type IN ('dialogue', 'menu_dialogue') "
            . 'AND (dialogue_status IS NULL OR dialogue_status = :spoken) AND characters_present @> CAST(:player AS jsonb) '
            . 'ORDER BY gamets DESC, gametm DESC, id DESC LIMIT ' . max(1, min(20000, $scan)) . ') recent, '
            . "jsonb_array_elements(recent.characters_present) c WHERE c->>'role' IN ('speaker', 'listener') "
            . "AND jsonb_typeof(c->'character_id') = 'number'",
            ['playthrough' => $playthroughId, 'spoken' => self::SPOKEN, 'player' => json_encode([['player' => true]], JSON_THROW_ON_ERROR)]
        );

        return array_values(array_map('intval', $ids));
    }

    /**
     * Returns the location of the playthrough's newest location event at or before a game time, or null when that
     * event's location is not resolved or there is none. Ordered by gamets, gametm and id (core_context_event_type_idx).
     */
    public static function findLocationIdAt(string $playthroughId, int $gamets, int $gametm): ?int
    {
        $locationId = self::getInstance()->entityManager->getConnection()->fetchOne(
            "SELECT location_id FROM core_context_event WHERE playthrough_id = :playthrough AND event_type = 'location' "
            . 'AND (gamets < :gamets OR (gamets = :gamets AND gametm <= :gametm)) ORDER BY gamets DESC, gametm DESC, id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'gamets' => $gamets, 'gametm' => $gametm]
        );

        return $locationId === null || $locationId === false ? null : (int) $locationId;
    }

    /**
     * Returns the newest event of a playthrough at or before a game time (any time when null), or null when none.
     *
     * @return array{id: int, gamets: int, gametm: int}|null
     */
    public static function findLatestEventAtOrBefore(string $playthroughId, ?int $gamets): ?array
    {
        $row = self::getInstance()->entityManager->getConnection()->fetchAssociative(
            'SELECT id, gamets, gametm FROM core_context_event WHERE playthrough_id = :playthrough'
            . ($gamets === null ? '' : ' AND gamets <= :gamets') . ' ORDER BY gamets DESC, gametm DESC, id DESC LIMIT 1',
            ['playthrough' => $playthroughId] + ($gamets === null ? [] : ['gamets' => $gamets])
        );

        return $row === false ? null : ['id' => (int) $row['id'], 'gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm']];
    }

    /**
     * Returns the oldest event of a playthrough, or null when it has none.
     *
     * @return array{id: int, gamets: int, gametm: int}|null
     */
    public static function findEarliestEvent(string $playthroughId): ?array
    {
        $row = self::getInstance()->entityManager->getConnection()->fetchAssociative(
            'SELECT id, gamets, gametm FROM core_context_event WHERE playthrough_id = :playthrough ORDER BY gamets, gametm, id LIMIT 1',
            ['playthrough' => $playthroughId]
        );

        return $row === false ? null : ['id' => (int) $row['id'], 'gamets' => (int) $row['gamets'], 'gametm' => (int) $row['gametm']];
    }

    /**
     * Returns the game time of the playthrough's newest event, or null when it has none.
     */
    public static function findLatestGamets(string $playthroughId): ?int
    {
        $latest = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT MAX(gamets) FROM core_context_event WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return $latest === null || $latest === false ? null : (int) $latest;
    }

    /**
     * Returns the text of NPC lines recorded in the playthrough during the last $seconds, newest first.
     *
     * A player line carries input_mode in its payload and an NPC line never does, so only NPC lines are
     * returned. Lines kept out of history (no text) and pending placeholders are skipped by the caller's
     * comparison, which ignores text it cannot match. Read by the speech echo guard only.
     *
     * @return list<string>
     */
    public static function recentNpcLineTexts(string $playthroughId, int $seconds, int $limit): array
    {
        $rows = self::getInstance()->entityManager->getConnection()->fetchFirstColumn(
            "SELECT payload->>'text' FROM core_context_event"
            . ' WHERE playthrough_id = :playthrough AND event_type = :type'
            . " AND recorded_at >= NOW() - make_interval(secs => :seconds)"
            . " AND NOT jsonb_exists(payload, 'input_mode') AND jsonb_typeof(payload->'text') = 'string'"
            . ' ORDER BY id DESC LIMIT :limit',
            ['playthrough' => $playthroughId, 'type' => self::DIALOGUE, 'seconds' => $seconds, 'limit' => $limit],
            ['seconds' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER]
        );

        return array_values(array_filter($rows, 'is_string'));
    }

    /**
     * Deletes expired events that no load can still need, and returns how many were deleted; for now always 0.
     *
     * Expiry is a game time, so loading a save from before an event expired
     * makes it live again. A load may name a save the server never recorded,
     * earlier than every kept save point, so no kept save point bounds the
     * game times a load can return to. Until such a bound exists, expired
     * events stay stored and leave prompts by their game time alone, and
     * this touches no database. $limit is kept for callers.
     */
    public static function purgeExpired(int $limit): int
    {
        return 0;
    }

    /**
     * Returns the pending dialogue lines of a conversation chain up to the given game time, oldest first.
     *
     * @return array<int, AbstractContextEvent>
     */
    public static function findPendingDialogue(string $playthroughId, string $chainId, int $gamets, int $gametm, int $limit): array
    {
        return self::upTo(self::getInstance()->entityManager->createQueryBuilder(), $playthroughId, $gamets, $gametm)
            ->andWhere('e.eventType = :dialogue')
            ->andWhere('e.dialogueStatus = :pending')
            ->andWhere('e.chainId = :chain')
            ->setParameter('dialogue', self::DIALOGUE)
            ->setParameter('pending', self::PENDING)
            ->setParameter('chain', $chainId)
            ->orderBy('e.gamets', 'ASC')
            ->addOrderBy('e.gametm', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Returns events after $afterId that still have unresolved references, oldest first.
     *
     * Reading in ID order from a cursor lets a pass visit every such event
     * once, even when some of them never resolve.
     *
     * @return array<int, AbstractContextEvent>
     */
    public static function findWithUnresolvedReferences(int $afterId, int $limit): array
    {
        return self::findByIds(self::getInstance()->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM core_context_event WHERE context_metadata -> 'unresolved_references' IS NOT NULL "
            . 'AND id > :after ORDER BY id LIMIT :limit',
            ['after' => $afterId, 'limit' => $limit]
        ));
    }

    /**
     * Returns events after $afterId whose unresolved references include $rid, oldest first.
     *
     * @return array<int, AbstractContextEvent>
     */
    public static function findWithUnresolvedReference(string $rid, int $afterId, int $limit): array
    {
        return self::findByIds(self::getInstance()->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM core_context_event WHERE context_metadata -> 'unresolved_references' @> CAST(:needle AS jsonb) "
            . 'AND id > :after ORDER BY id LIMIT :limit',
            ['needle' => json_encode([['rid' => $rid]], JSON_THROW_ON_ERROR), 'after' => $afterId, 'limit' => $limit]
        ));
    }

    /**
     * Loads the events with the given IDs, oldest first, fresh from the database.
     *
     * @param array<int, mixed> $ids
     * @return array<int, AbstractContextEvent>
     */
    private static function findByIds(array $ids): array
    {
        $entityManager = self::getInstance()->entityManager;
        if ($ids === []) {
            return [];
        }

        return $entityManager->createQueryBuilder()
            ->select('e')
            ->from(AbstractContextEvent::class, 'e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', array_map('intval', $ids), ArrayParameterType::INTEGER)
            ->orderBy('e.id', 'ASC')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    /**
     * Locks an event row and hands its stored characters, party, and metadata to $update, in one transaction.
     *
     * The row lock (FOR UPDATE on PostgreSQL) is held until the transaction
     * ends, joining one the caller already holds, so a second resolver of the
     * same event waits and then reads what the first stored. Returns what
     * $update returns, or null when the event no longer exists.
     *
     * @template T
     * @param callable(array<int, array<string, mixed>>, array<int, array<string, mixed>>, array<string, mixed>): T $update
     * @return T|null
     */
    public static function updateLocked(int $id, callable $update): mixed
    {
        return self::getInstance()->entityManager->getConnection()->transactional(
            static function (Connection $connection) use ($id, $update): mixed {
                $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
                $row = $connection->fetchAssociative(
                    'SELECT characters_present, party, context_metadata FROM core_context_event WHERE id = :id' . $lock,
                    ['id' => $id]
                );
                if ($row === false) {
                    return null;
                }
                $decode = static fn (mixed $json): array => json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR) ?? [];

                return $update($decode($row['characters_present']), $decode($row['party']), $decode($row['context_metadata']));
            }
        );
    }

    /**
     * Replaces an event's characters, party, and metadata after references were resolved again.
     *
     * A location ID, when given, is written too; null leaves the stored one.
     *
     * @param array<int, array<string, mixed>> $charactersPresent
     * @param array<int, array<string, mixed>> $party
     * @param array<string, mixed> $metadata
     */
    public static function updateReferences(int $id, array $charactersPresent, array $party, array $metadata, ?int $locationId = null): void
    {
        self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_context_event SET characters_present = CAST(:characters AS JSONB), party = CAST(:party AS JSONB), '
            . 'context_metadata = CAST(:metadata AS JSONB), location_id = COALESCE(:location, location_id), updated_at = NOW() WHERE id = :id',
            [
                'id' => $id,
                'location' => $locationId,
                'characters' => json_encode($charactersPresent, JSON_THROW_ON_ERROR),
                'party' => json_encode($party, JSON_THROW_ON_ERROR),
                'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
            ]
        );
    }

    /**
     * Limits a query to the events of a playthrough at or before a game moment.
     */
    private static function upTo(QueryBuilder $queryBuilder, string $playthroughId, int $gamets, int $gametm): QueryBuilder
    {
        return $queryBuilder
            ->select('e')
            ->from(AbstractContextEvent::class, 'e')
            ->where('e.playthroughId = :playthrough')
            ->andWhere('e.gamets < :gamets OR (e.gamets = :gamets AND e.gametm <= :gametm)')
            ->setParameter('playthrough', $playthroughId)
            ->setParameter('gamets', $gamets)
            ->setParameter('gametm', $gametm);
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before querying context events.'
        );
    }
}
