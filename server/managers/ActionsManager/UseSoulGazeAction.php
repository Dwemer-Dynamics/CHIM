<?php

/**
 * Use Soul Gaze: the answering NPC looks at the scene the player is seeing.
 *
 * The hold uses the same gamets conversion as come closer, floor(gamets * 0.00864),
 * for 300 in-game seconds from the newest use_soulgaze row of that character and
 * playthrough. Rows live on core_come_closer_issued with action use_soulgaze.
 * Another action's row does not hold this one. A receipt does not start or refresh
 * the hold. Saves and loads drop issues after the restored point. Rechat and Director
 * are excluded. The model names no target, item or amount. The published
 * dialogue.action carries result.use_soulgaze true and no closing message id.
 * Nothing here starts a follow-up line. The JPEG is a later vision/describe of the
 * delivered message, claimed once, and only while this action is authorized and the
 * listener has a vision connector. Authorization is off until actions.use_soulgaze.authorized
 * is turned on.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;
use Chim\Core\DbManager\Dao\UseSoulGazeClaimDAO;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\CharacterManager\NpcVision;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;

final class UseSoulGazeAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'use_soulgaze';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'UseSoulGaze';

    /**
     * In-game seconds from the newest issued use_soulgaze of this actor.
     * The hold is clear once the converted difference reaches this number.
     */
    public const COOLDOWN_SECONDS = 300;

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'use_soulgaze';

    /** The dialogue.action field. Boolean true tells the game to capture one Soul Gaze frame. */
    public const RESULT_FIELD = 'use_soulgaze';

    /** JPEG vision/describe mode. The key-press and background modes stay on their own paths. */
    public const VISION_MODE = 'soulgaze_action';

    /** The delivered queue message was not this action, or the line does not match the headers. */
    public const ERROR_MISMATCH = 'mismatch';

    /** The queue message is not in the delivered state. */
    public const ERROR_NOT_DELIVERED = 'not_delivered';

    /** This delivered message was already claimed. */
    public const ERROR_ALREADY_CLAIMED = 'already_claimed';

    /** The server switch for this action is off. */
    public const ERROR_UNAUTHORIZED = 'unauthorized';

    /** The listener has no vision connector. */
    public const ERROR_NO_CONNECTOR = 'no_connector';

    /** The playthrough's recorded load is not this session. */
    public const ERROR_INACTIVE_SESSION = 'inactive_session';

    /** The named playthrough is not the one the server is following. */
    public const ERROR_INACTIVE_PLAYTHROUGH = 'inactive_playthrough';

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Look at the scene the player is seeing.',
            'description' => 'Look through Soul Gaze at the scene in front of the player. '
                . 'Name nobody. Leave the target blank. '
                . 'Use when you should see what the player sees.',
        ],
    ];

    /** Result keys a delivered use_soulgaze message may carry. Any other key is a different action. */
    private const RESULT_KEYS = ['kind', 'action', 'owner_rid', 'character_id', self::RESULT_FIELD];

    /**
     * Returns the action for the prompt.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Builds the dialogue.action field. It carries no target and no model-supplied value.
     *
     * The frame belongs to the client. The cooldown is not sent, and nothing here speaks a follow-up.
     *
     * @return array{use_soulgaze: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }

    /**
     * Whether the server has turned this action on. The default is off, and a failed read stays off.
     */
    public static function authorized(): bool
    {
        return (new ConfigManager())->getMany(ConfigManager::USE_SOULGAZE_AUTHORIZED)[ConfigManager::USE_SOULGAZE_AUTHORIZED] === true;
    }

    /**
     * Returns the listener's vision connector, using the same profile rule as key-press Soul Gaze.
     *
     * Null when the NPC is unknown or no connector is chosen.
     */
    public static function listenerConnectorId(int $characterId): ?int
    {
        $npc = Npc::findByCharacterId($characterId);
        if ($npc === null) {
            return null;
        }
        $chosen = NpcVision::connectorFor($npc->getProfileId());

        return is_int($chosen['connector_id'] ?? null) ? $chosen['connector_id'] : null;
    }

    /**
     * Whether this line may list or publish the action: the switch is on and the listener can see.
     */
    public static function permitted(int $characterId): bool
    {
        return self::authorized() && self::listenerConnectorId($characterId) !== null;
    }

    /**
     * Whether this actor is still inside the hold that started when use_soulgaze was published.
     *
     * $issuedGamets is that publication's line gamets. A later one is ignored: a save or load
     * drops it, and until then it is not a past issue. Both converted seconds must be positive,
     * and their difference must be under 300. Receipts do not participate.
     */
    public static function holding(int $nowGamets, int $issuedGamets): bool
    {
        if ($nowGamets <= 0 || $issuedGamets > $nowGamets) {
            return false;
        }
        $now = ComeCloserAction::inGameSeconds($nowGamets);
        $then = ComeCloserAction::inGameSeconds($issuedGamets);
        if ($now <= 0 || $then <= 0) {
            return false;
        }

        // The window is the catalog's saved cooldown, else 300. Zero means no hold.
        $seconds = ActionEligibility::cooldownSeconds(self::ACTION, self::COOLDOWN_SECONDS);

        return $seconds > 0 && ($now - $then) < $seconds;
    }

    /**
     * Whether this line may list the action. The final publication checks again under the dialogue lock.
     */
    public static function available(string $playthroughId, int $characterId, int $gamets): bool
    {
        $issued = ComeCloserIssuedDAO::latestGamets($playthroughId, $characterId, $gamets, self::ACTION);

        return $issued === null || !self::holding($gamets, $issued);
    }

    /**
     * Records this publication when the actor is clear, and reports whether it was recorded.
     *
     * Call it inside the playthrough dialogue lock, before the message is completed, so a
     * second publisher of the same playthrough sees the row. If completion then fails, the
     * caller's transaction drops the row with the message. A receipt must not call this.
     * A cancelled publication does not call this, so it starts no hold.
     */
    public static function claimIssued(string $playthroughId, int $characterId, int $gamets): bool
    {
        if (!self::available($playthroughId, $characterId, $gamets)) {
            return false;
        }
        ComeCloserIssuedDAO::record($playthroughId, $characterId, $gamets, self::ACTION);

        return true;
    }

    /**
     * Tells why this locked queue row cannot be the delivered action the headers name.
     *
     * Null when the row is that action. $resolvedCharacterId is the listener header's character.
     *
     * @param array<string, mixed> $row
     */
    public static function refusal(
        array $row,
        string $playthroughId,
        string $sessionId,
        string $chainId,
        string $listenerRid,
        int $resolvedCharacterId
    ): ?string {
        $status = $row['status'] ?? null;
        if ($status instanceof MessageStatus) {
            $status = $status->value;
        }
        if ($status !== MessageStatus::Delivered->value) {
            return self::ERROR_NOT_DELIVERED;
        }
        $payload = self::object($row['payload'] ?? null);
        $request = self::object($row['request_payload'] ?? null);
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : null;
        $origin = $request === null ? null : self::origin($request);
        if (($row['message_type'] ?? null) !== DialogueActions::MESSAGE_TYPE
            || $payload === null || $request === null || $result === null || $origin === null
            || ($payload['type'] ?? null) !== DialogueActions::MESSAGE_TYPE
            || ($result['kind'] ?? null) !== 'npc_action'
            || ($result['action'] ?? null) !== self::ACTION
            || ($result[self::RESULT_FIELD] ?? null) !== true
            || self::keysDiffer($result)
            || ($payload['session_id'] ?? null) !== $sessionId
            || ($payload['chain_id'] ?? null) !== $chainId
            || ($request['playthrough_id'] ?? null) !== $playthroughId
            || ($request['session_id'] ?? null) !== $sessionId
            || ($request['chain_id'] ?? null) !== $chainId
            || ($origin['chain_id'] ?? null) !== $chainId
            || ($origin['owner_rid'] ?? null) !== $listenerRid
            || ($result['owner_rid'] ?? null) !== $listenerRid
            || (int) ($result['character_id'] ?? 0) !== $resolvedCharacterId
            || $resolvedCharacterId < 1) {
            return self::ERROR_MISMATCH;
        }

        return null;
    }

    /**
     * Claims the delivered message once, after the load, the switch and the connector are accepted.
     *
     * The provider is not called here. A refusal writes no claim, so a later authorized request
     * of the same delivered message can still take it. The second successful claim is refused.
     *
     * @return array{ok: bool, error?: string, connector_id?: int}
     */
    public static function prepareVision(
        int $messageId,
        string $playthroughId,
        string $sessionId,
        string $chainId,
        string $listenerRid
    ): array {
        $outcome = Playthrough::withActivePlaythrough($playthroughId, static function () use (
            $messageId, $playthroughId, $sessionId, $chainId, $listenerRid
        ): array {
            if (!Playthrough::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return ['ok' => false, 'error' => self::ERROR_INACTIVE_SESSION];
            }
            if (!self::authorized()) {
                return ['ok' => false, 'error' => self::ERROR_UNAUTHORIZED];
            }
            $row = UseSoulGazeClaimDAO::lockMessage($messageId);
            if ($row === null) {
                return ['ok' => false, 'error' => self::ERROR_NOT_DELIVERED];
            }
            $resolution = RuntimeReferenceResolver::createDefault()->resolve('actor', $listenerRid);
            $characterId = $resolution->isResolved() && is_int($resolution->stableId) ? $resolution->stableId : 0;
            $refusal = self::refusal($row, $playthroughId, $sessionId, $chainId, $listenerRid, $characterId);
            if ($refusal !== null) {
                return ['ok' => false, 'error' => $refusal];
            }
            if (!self::recentDelivery($row) || UseSoulGazeClaimDAO::retired($messageId, $playthroughId, $sessionId, $chainId)) {
                return ['ok' => false, 'error' => self::ERROR_MISMATCH];
            }
            $connectorId = self::listenerConnectorId($characterId);
            if ($connectorId === null) {
                return ['ok' => false, 'error' => self::ERROR_NO_CONNECTOR];
            }
            if (!UseSoulGazeClaimDAO::insert($messageId)) {
                return ['ok' => false, 'error' => self::ERROR_ALREADY_CLAIMED];
            }

            return ['ok' => true, 'connector_id' => $connectorId];
        }, serializeDialogue: true);
        if (($outcome['outcome'] ?? null) !== Playthrough::ACCEPTED || !is_array($outcome['result'] ?? null)) {
            return ['ok' => false, 'error' => self::ERROR_INACTIVE_PLAYTHROUGH];
        }
        $result = $outcome['result'];
        if (($result['ok'] ?? false) !== true || !is_int($result['connector_id'] ?? null)) {
            return ['ok' => false, 'error' => is_string($result['error'] ?? null) ? $result['error'] : self::ERROR_MISMATCH];
        }

        return ['ok' => true, 'connector_id' => $result['connector_id']];
    }

    /**
     * Whether the captured load still matches this playthrough and session.
     *
     * Call it after the provider returns. A save or load since the capture drops the text.
     *
     * @param array<string, mixed> $captured
     */
    public static function fresh(array $captured, int $messageId, string $playthroughId, string $sessionId, string $chainId, string $description): bool
    {
        $published = Playthrough::withCurrentWorkerCapture($captured, static function () use ($messageId, $playthroughId, $sessionId, $chainId, $description): bool {
            return Playthrough::companionCommentSessionMatches($playthroughId, $sessionId)
                && self::authorized()
                && !UseSoulGazeClaimDAO::retired($messageId, $playthroughId, $sessionId, $chainId)
                && UseSoulGazeClaimDAO::recordDescription($messageId, $description);
        });

        return ($published['outcome'] ?? null) === Playthrough::ACCEPTED && ($published['result'] ?? null) === true;
    }

    /**
     * Identifies a Soulgaze scene and verifies its exact returned description.
     * Null leaves unrelated action observations to their own validators.
     *
     * @return array{soulgaze: true, character_id: int}|false|null
     */
    public static function boundScene(array $input, string $description): array|false|null
    {
        $messageId = $input[InspectAction::MESSAGE_FIELD] ?? null;
        if (!is_int($messageId) || $messageId < 1) {
            return null;
        }
        $row = UseSoulGazeClaimDAO::lockMessage($messageId);
        $payload = self::object($row['payload'] ?? null);
        if (($payload['result']['action'] ?? null) !== self::ACTION) {
            return null;
        }
        $playthrough = $input['playthrough_id'] ?? null;
        $session = $input['session_id'] ?? null;
        $chain = $input['chain_id'] ?? null;
        $listener = $input['routing']['listener_rid'] ?? null;
        $characterId = $payload['result']['character_id'] ?? null;
        if (!is_string($playthrough) || !is_string($session) || !is_string($chain) || !is_string($listener)
            || !is_int($characterId) || !self::recentDelivery($row)
            || !self::permitted($characterId)
            || self::refusal($row, $playthrough, $session, $chain, $listener, $characterId) !== null
            || UseSoulGazeClaimDAO::retired($messageId, $playthrough, $session, $chain)
            || !UseSoulGazeClaimDAO::matchesDescription($messageId, $description)) {
            return false;
        }

        return ['soulgaze' => true, 'character_id' => $characterId];
    }

    /** Limits a capture to the lifetime of the delivered action. */
    private static function recentDelivery(array $row): bool
    {
        $deliveredAt = $row['delivered_at'] ?? null;
        $delivered = $deliveredAt instanceof \DateTimeInterface
            ? $deliveredAt->getTimestamp()
            : (is_string($deliveredAt) ? strtotime($deliveredAt) : false);
        $now = time();
        return $delivered !== false && $delivered <= $now && $now - $delivered <= InspectAction::OBSERVATION_LIFETIME;
    }

    /**
     * Decodes a queue JSON column. A raw driver string and an already decoded object both count.
     *
     * @return array<string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : null;
    }

    /**
     * True when the result carries a key other than the delivered use_soulgaze shape.
     *
     * @param array<string, mixed> $result
     */
    private static function keysDiffer(array $result): bool
    {
        $keys = array_keys($result);
        sort($keys);
        $expected = self::RESULT_KEYS;
        sort($expected);

        return $keys !== $expected;
    }
}
