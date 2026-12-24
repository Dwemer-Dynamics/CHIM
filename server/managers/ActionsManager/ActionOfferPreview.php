<?php

/**
 * Reads what a selected NPC can be offered, without starting a turn.
 *
 * Metadata gates come from the stored action metadata, and policy gates from
 * the saved per-NPC, faction and role restrictions (ActionEligibility).
 * Without a request ID the NPC's newest captured turn is used. For that turn
 * each action says why it was or was not offered: offered, removed by a
 * saved restriction, stopped by metadata, inside its cooldown hold at that
 * line's game time, or not flagged by the game on that line. A captured turn
 * for a request ID is shown only when its NPC, playthrough, session and
 * runtime id are the ones on that request. The read does not write, and it
 * does not call a model, a plugin or the dialogue resolver.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Throwable;

final class ActionOfferPreview
{
    public const CAPTURED = 'captured';

    public const UNCAPTURED = 'uncaptured';

    public const MISMATCH = 'mismatch';

    public const UNKNOWN_REQUEST = 'unknown_request';

    public const GATE_OPEN = 'open';

    public const GATE_CLOSED = 'closed';

    public const GATE_UNKNOWN = 'unknown';

    public const GATE_NONE = 'none';

    public const NONE_CAPTURED = 'none_captured';

    public const OFFERED = 'offered';

    public const METADATA_CLOSED = 'metadata_closed';

    public const COOLDOWN = 'cooldown';

    public const NOT_FLAGGED = 'not_flagged';

    /**
     * Returns a refusal for a request that is not a local GET with an empty body and no query.
     *
     * @param array<string, mixed> $server
     */
    public static function refusal(array $server, string $method, string $body, array $query): ?array
    {
        if (!LocalAccess::allows($server)) {
            return ['status' => 403, 'body' => ['error' => 'forbidden']];
        }
        if ($method !== 'GET') {
            return ['status' => 405, 'body' => ['error' => 'Method not allowed. Use GET.']];
        }
        if ($query !== [] || $body !== '') {
            return ['status' => 400, 'body' => ['error' => 'This route accepts no query and no body.']];
        }

        return null;
    }

    /**
     * Returns the character and optional request id in the path, or null when the path is not one.
     *
     * @param list<string> $key
     * @return array{character_id: int, request_id: ?string}|null
     */
    public static function path(array $key): ?array
    {
        if ($key === [] || count($key) > 2) {
            return null;
        }
        $character = $key[0];
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $character) !== 1) {
            return null;
        }
        $characterId = (int) $character;
        if ((string) $characterId !== $character || $characterId > 2147483647) {
            return null;
        }
        $requestId = null;
        if (isset($key[1])) {
            $requestId = strtolower($key[1]);
            if (preg_match(MessageRequest::REQUEST_ID_PATTERN, $requestId) !== 1) {
                return null;
            }
        }

        return ['character_id' => $characterId, 'request_id' => $requestId];
    }

    /**
     * Returns the selected NPC's metadata gates and, when asked, one captured turn.
     *
     * Null means that character is not stored. A capture read failure throws
     * so the route can say the preview is unavailable instead of uncaptured.
     *
     * @return array{character_id: int, actions: list<array<string, mixed>>, turn: array<string, mixed>|null}|null
     */
    public static function forCharacter(int $characterId, ?string $requestId): ?array
    {
        if (Npc::findByCharacterId($characterId) === null) {
            return null;
        }
        $metadata = self::metadataRows();
        $capture = null;
        if ($requestId !== null) {
            $request = DialogueRequest::findByRequestId($requestId);
            $captures = self::captures($requestId);
            $turn = self::turnView(
                $request === null ? null : self::requestIdentity($request),
                $captures,
                $characterId,
                $requestId
            );
            if ($turn['status'] === self::CAPTURED) {
                foreach ($captures as $candidate) {
                    if (($candidate['character_id'] ?? null) === $characterId && $candidate['surface'] === $turn['surface']
                        && $candidate['owner_rid'] === $turn['owner_rid']) {
                        $capture = $candidate;
                        break;
                    }
                }
            }
        } else {
            $capture = ActionOfferCapture::latestFor($characterId);
            $turn = $capture === null ? ['status' => self::NONE_CAPTURED] : [
                'status' => self::CAPTURED,
                'latest' => true,
                'request_id' => $capture['request_id'],
                'playthrough_id' => $capture['playthrough_id'],
                'session_id' => $capture['session_id'],
                'owner_rid' => $capture['owner_rid'],
                'character_id' => $characterId,
                'surface' => $capture['surface'],
                'actions' => $capture['actions'],
                'modes' => $capture['modes'],
            ];
        }
        $actions = self::currentActions($metadata['rows'], $metadata['readable']);

        return [
            'character_id' => $characterId,
            'actions' => self::explain($actions, $characterId, $capture),
            'turn' => $turn,
        ];
    }

    /**
     * Adds the policy gate, the cooldown and, for a captured turn, why each action was or was not offered.
     *
     * A capture made before policies existed has no withheld list; its reasons are then read from the
     * policies and cooldowns saved now, and say so. The game flag itself is never stored, so an action
     * with no other reason is reported as not flagged by the game on that line.
     *
     * @param list<array{id: string, owner: string, metadata_gate: string, turn_conditions: string}> $actions
     * @param array<string, mixed>|null $capture A cleaned capture for this NPC, or null.
     * @return list<array<string, mixed>>
     */
    public static function explain(array $actions, int $characterId, ?array $capture): array
    {
        $policies = ActionEligibility::stored();
        $subject = ActionEligibility::subject($characterId);
        $offered = $capture === null ? [] : array_column($capture['actions'] ?? [], 'id');
        $withheld = $capture === null ? [] : array_column($capture['withheld'] ?? [], 'reason', 'id');
        $withheldDetail = $capture === null ? [] : array_column($capture['withheld'] ?? [], 'detail', 'id');
        $playthrough = is_string($capture['playthrough_id'] ?? null) ? $capture['playthrough_id'] : null;
        $gamets = is_int($capture['gamets'] ?? null) ? $capture['gamets'] : null;
        foreach ($actions as $index => $action) {
            $id = $action['id'];
            $policy = $policies['policies'][$id] ?? null;
            if (!$policies['readable']) {
                $verdict = ['gate' => self::GATE_UNKNOWN, 'reason' => null, 'detail' => 'Saved restrictions could not be read.'];
            } elseif ($policy === null || !ActionEligibility::restricts($policy)) {
                $verdict = ['gate' => self::GATE_NONE, 'reason' => null, 'detail' => 'No NPC, faction or role restriction is saved.'];
            } else {
                $checked = ActionEligibility::evaluate($id, $policy, $subject);
                $verdict = [
                    'gate' => $checked['eligible'] ? self::GATE_OPEN : self::GATE_CLOSED,
                    'reason' => $checked['eligible'] ? null : $checked['reason'],
                    'detail' => $checked['detail'],
                ];
            }
            $actions[$index]['policy_gate'] = $verdict['gate'];
            $actions[$index]['policy_reason'] = $verdict['reason'];
            $actions[$index]['policy_detail'] = $verdict['detail'];
            $default = ActionEligibility::defaultCooldown($id);
            $holding = null;
            if ($default !== null && $playthrough !== null && $gamets !== null && !in_array($id, $offered, true)) {
                $holding = self::holdingAt($id, $playthrough, $characterId, $gamets);
            }
            $actions[$index]['cooldown'] = $default === null ? null : [
                'default' => $default,
                'effective' => ActionEligibility::cooldownSeconds(ActionEligibility::cooldownOwner($id) ?? $id, $default),
                'holding' => $holding,
                'shared_with' => ActionEligibility::cooldownOwner($id) !== $id ? ActionEligibility::cooldownOwner($id) : null,
            ];
            if ($capture === null) {
                $actions[$index]['offer'] = null;
                continue;
            }
            if (in_array($id, $offered, true)) {
                $reason = self::OFFERED;
            } elseif (($withheld[$id] ?? null) === 'disabled') {
                $reason = self::METADATA_CLOSED;
            } elseif (isset($withheld[$id])) {
                $reason = $withheld[$id];
                $actions[$index]['offer_detail'] = $withheldDetail[$id] ?? null;
            } elseif ($action['metadata_gate'] === self::GATE_CLOSED) {
                $reason = self::METADATA_CLOSED;
            } elseif ($holding === true) {
                $reason = self::COOLDOWN;
            } else {
                $reason = self::NOT_FLAGGED;
            }
            $actions[$index]['offer'] = $reason;
        }

        return $actions;
    }

    /**
     * Whether the action's in-game hold, with the window saved now, covered this NPC at that line's game time.
     *
     * Null when the hold cannot be read.
     */
    private static function holdingAt(string $id, string $playthroughId, int $characterId, int $gamets): ?bool
    {
        try {
            return match ($id) {
                ComeCloserAction::ACTION => !ComeCloserAction::available($playthroughId, $characterId, $gamets),
                ToastAction::ACTION => !ToastAction::available($playthroughId, $characterId, $gamets),
                UseSoulGazeAction::ACTION => !UseSoulGazeAction::available($playthroughId, $characterId, $gamets),
                FollowActorAction::ACTION => !FollowActorAction::available($playthroughId, $characterId, $gamets),
                OpenInventoryAction::ACTION, AcceptGiftAction::ACTION
                    => !OpenInventoryAction::available($playthroughId, $characterId, $gamets),
                CompanionOrders::FOLLOW_ACTION, CompanionOrders::WAIT_ACTION
                    => in_array($id, CompanionOrders::withheld($playthroughId, $characterId, $gamets), true),
                ReturnBackHomeAction::ACTION, TravelToAction::ACTION => ReturnBackHomeAction::coolingDown($playthroughId, $characterId, $gamets),
                default => null,
            };
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionOfferPreview', 'A cooldown hold could not be read (' . $exception::class . ').');

            return null;
        }
    }

    /**
     * Lists every built-in action with its metadata gate. Turn conditions stay unknown.
     *
     * @param list<array<string, mixed>> $metadataRows
     * @return list<array{id: string, owner: string, metadata_gate: string, turn_conditions: string}>
     */
    public static function currentActions(array $metadataRows, bool $readable): array
    {
        $byId = [];
        foreach ($metadataRows as $row) {
            if (!is_array($row) || ($row['owner'] ?? null) !== ActionMetadata::OWNER || !is_string($row['id'] ?? null)) {
                continue;
            }
            $byId[$row['id']] = $row;
        }
        $actions = [];
        foreach (ActionRegistry::declarations() as $declaration) {
            $definition = ActionMetadata::definition(ActionMetadata::OWNER, $declaration->name);
            if ($definition === null) {
                $gate = self::GATE_NONE;
            } elseif (!$readable) {
                $gate = self::GATE_UNKNOWN;
            } else {
                $row = $byId[$declaration->name] ?? null;
                $revision = is_array($row) && is_int($row['revision'] ?? null) ? $row['revision'] : 0;
                $stored = is_array($row) ? ($row['overrides'] ?? []) : [];
                $projected = ActionMetadata::project($definition, $revision, $stored);
                $enabled = $projected['fields']['enabled']['effective'] ?? null;
                $blocked = ($projected['blocked_by_invalid_override'] ?? false) === true
                    || ($projected['sale_blocked_by_invalid_override'] ?? false) === true
                    || $enabled !== true;
                $gate = $blocked ? self::GATE_CLOSED : self::GATE_OPEN;
            }
            $actions[] = [
                'id' => $declaration->name,
                'owner' => $declaration->owner,
                'metadata_gate' => $gate,
                'turn_conditions' => self::GATE_UNKNOWN,
            ];
        }
        // The hand-wired built-ins and the plugin content actions, gated by the same effective values dialogue reads.
        $extra = [TakeHeldItemAction::ACTION => TakeHeldItemAction::class];
        foreach (ContentActions::all() as $content) {
            $extra[$content['id']] = $content['owner'];
        }
        foreach ($extra as $id => $owner) {
            $effective = ActionMetadata::effective(ActionEligibility::ownerOf($id) ?? ActionMetadata::OWNER, $id);
            $actions[] = [
                'id' => $id,
                'owner' => $owner,
                'metadata_gate' => !$readable ? self::GATE_UNKNOWN
                    : ($effective === null ? self::GATE_NONE : ($effective['blocked'] ? self::GATE_CLOSED : self::GATE_OPEN)),
                'turn_conditions' => self::GATE_UNKNOWN,
            ];
        }

        return $actions;
    }

    /**
     * Decides whether a stored capture belongs to this NPC on this request.
     *
     * A missing request is unknown. A request that names the NPC and has no
     * capture is uncaptured. Any other combination is a mismatch, and its
     * offer list is not returned.
     *
     * @param array{playthrough_id: mixed, session_id: mixed, listener_rid: mixed, listener_character_id: mixed, roster: list<array{rid: string, character_id: int}>}|null $request
     * @param list<array<string, mixed>> $captures
     * @return array<string, mixed>
     */
    public static function turnView(?array $request, array $captures, int $characterId, string $requestId): array
    {
        if ($request === null) {
            return ['status' => self::UNKNOWN_REQUEST];
        }
        $exact = [];
        $forCharacter = [];
        foreach ($captures as $capture) {
            if (!is_array($capture) || ($capture['character_id'] ?? null) !== $characterId) {
                continue;
            }
            $forCharacter[] = $capture;
            if (self::sameActor($request, $capture, $characterId)) {
                $exact[] = $capture;
            }
        }
        if (count($exact) === 1) {
            $capture = $exact[0];

            return [
                'status' => self::CAPTURED,
                'request_id' => $requestId,
                'playthrough_id' => $capture['playthrough_id'],
                'session_id' => $capture['session_id'],
                'owner_rid' => $capture['owner_rid'],
                'character_id' => $characterId,
                'surface' => $capture['surface'],
                'actions' => $capture['actions'],
                'modes' => $capture['modes'],
            ];
        }
        if (count($exact) > 1 || $forCharacter !== []) {
            return ['status' => self::MISMATCH];
        }
        if (self::namesCharacter($request, $characterId)) {
            return ['status' => self::UNCAPTURED];
        }

        return ['status' => self::MISMATCH];
    }

    /**
     * Copies the identity fields of a stored request. Names in a roster are not copied.
     *
     * @return array{playthrough_id: mixed, session_id: mixed, listener_rid: ?string, listener_character_id: ?int, roster: list<array{rid: string, character_id: int}>}
     */
    public static function requestIdentity(DialogueRequest $request): array
    {
        $payload = $request->getRequestPayload();
        $listenerRid = $request->getListenerRid();
        $listenerCharacterId = $request->getListenerCharacterId();
        // Older single Director requests validate the payload actor but leave the character column empty.
        if ($listenerCharacterId === null && ($payload['type'] ?? null) === 'dialogue.director'
            && $listenerRid !== null && ($payload['listener_rid'] ?? null) === $listenerRid
            && is_int($payload['listener_character_id'] ?? null) && $payload['listener_character_id'] > 0) {
            $listenerCharacterId = $payload['listener_character_id'];
        }
        $roster = [];
        foreach (is_array($payload['roster'] ?? null) ? $payload['roster'] : [] as $actor) {
            if (!is_array($actor) || !is_string($actor['rid'] ?? null) || !is_int($actor['character_id'] ?? null)) {
                continue;
            }
            $roster[] = ['rid' => $actor['rid'], 'character_id' => $actor['character_id']];
        }

        return [
            'playthrough_id' => is_string($payload['playthrough_id'] ?? null) ? strtolower($payload['playthrough_id']) : null,
            'session_id' => is_string($payload['session_id'] ?? null) ? strtolower($payload['session_id']) : null,
            'listener_rid' => $listenerRid,
            'listener_character_id' => $listenerCharacterId,
            'roster' => $roster,
        ];
    }

    /**
     * Reads override rows. A failed read leaves every metadata gate unknown.
     *
     * @return array{rows: list<array<string, mixed>>, readable: bool}
     */
    private static function metadataRows(): array
    {
        try {
            $rows = ActionMetadataDAO::readRows();
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionOfferPreview', 'Action metadata could not be read (' . $exception::class . ').');

            return ['rows' => [], 'readable' => false];
        }

        return ['rows' => $rows, 'readable' => true];
    }

    /**
     * Reads captures for the request. A failed read is not reported as uncaptured.
     *
     * @return list<array<string, mixed>>
     */
    private static function captures(string $requestId): array
    {
        return ActionOfferCapture::stored($requestId);
    }

    /**
     * True when the capture is this NPC on the request's playthrough, session and runtime id.
     *
     * @param array{playthrough_id: mixed, session_id: mixed, listener_rid: mixed, listener_character_id: mixed, roster: list<array{rid: string, character_id: int}>} $request
     * @param array<string, mixed> $capture
     */
    private static function sameActor(array $request, array $capture, int $characterId): bool
    {
        if (($capture['character_id'] ?? null) !== $characterId) {
            return false;
        }
        $playthrough = $request['playthrough_id'] ?? null;
        $session = $request['session_id'] ?? null;
        $rid = $capture['owner_rid'] ?? null;
        if (!is_string($playthrough) || !is_string($session) || !is_string($rid)
            || $capture['playthrough_id'] !== $playthrough
            || $capture['session_id'] !== $session) {
            return false;
        }
        if ($request['listener_character_id'] === $characterId && $request['listener_rid'] === $rid) {
            return true;
        }
        foreach ($request['roster'] as $actor) {
            if ($actor['character_id'] === $characterId && $actor['rid'] === $rid) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the request's listener or roster names this character.
     *
     * @param array{listener_character_id: mixed, roster: list<array{rid: string, character_id: int}>} $request
     */
    private static function namesCharacter(array $request, int $characterId): bool
    {
        if ($request['listener_character_id'] === $characterId) {
            return true;
        }
        foreach ($request['roster'] as $actor) {
            if ($actor['character_id'] === $characterId) {
                return true;
            }
        }

        return false;
    }
}
