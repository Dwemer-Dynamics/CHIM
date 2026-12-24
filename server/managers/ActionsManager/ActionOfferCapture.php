<?php

/**
 * Keeps the identity of the final action offer for one NPC on one turn.
 *
 * The rows are the list TurnActionSet, the Director catalog or the Rechat
 * sleep offer already produced. Names, descriptions, arguments, item lists
 * and target lists are left behind. Selector modes are the groups
 * ActionGroups::active already reports for those action ids. A failed write
 * is logged and does not change the offer the turn uses.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\ActionOfferCapture as StoredActionOffer;
use Chim\Lib\Logger;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Throwable;

final class ActionOfferCapture
{
    public const DIALOGUE_SINGLE = 'dialogue_single';

    public const DIALOGUE_TWO_STEP = 'dialogue_two_step';

    public const DIRECTOR_SINGLE = 'director_single';

    public const DIRECTOR_MULTI = 'director_multi';

    public const RECHAT = 'rechat';

    /** @var list<string> */
    public const SURFACES = [
        self::DIALOGUE_SINGLE,
        self::DIALOGUE_TWO_STEP,
        self::DIRECTOR_SINGLE,
        self::DIRECTOR_MULTI,
        self::RECHAT,
    ];

    private const MAX_ACTIONS = 64;

    private const MAX_MODES = 32;

    private const MAX_DOCUMENT = 8192;

    /**
     * Stores one final offer. Invalid identity is ignored. A database error is logged.
     *
     * @param list<array<string, mixed>> $rows Prompt rows or rows that carry a name.
     * @param array<string, array{owner?: mixed, revision?: mixed}> $admitted Owners admitted with opted-in rows.
     * @param list<array{id: string, reason: string}> $withheld Rows saved offer policies removed, and why.
     * @param int|null $gamets The line's game time, so a preview can check cooldown holds at that moment.
     */
    public static function keep(
        string $requestId,
        string $playthroughId,
        string $sessionId,
        string $ownerRid,
        int $characterId,
        string $surface,
        array $rows,
        array $admitted,
        array $withheld = [],
        ?int $gamets = null,
    ): void {
        $identity = self::identity($requestId, $playthroughId, $sessionId, $ownerRid, $characterId, $surface);
        if ($identity === null) {
            return;
        }
        $offers = self::project($rows, $admitted);
        $policy = self::withheld($withheld);
        if ($policy !== []) {
            $offers['withheld'] = $policy;
        }
        if ($gamets !== null && $gamets > 0) {
            $offers['gamets'] = $gamets;
        }
        try {
            $encoded = json_encode($offers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionOfferCapture', 'Action offer capture was not stored (' . $exception::class . ').');

            return;
        }
        if (strlen($encoded) > self::MAX_DOCUMENT) {
            Logger::log(Logger::ERROR, 'ActionOfferCapture', 'Action offer capture was not stored (document_bound).');

            return;
        }
        try {
            StoredActionOffer::insert($identity + ['offers' => $offers]);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionOfferCapture', 'Action offer capture was not stored (' . $exception::class . ').');
        }
    }

    /**
     * Notes that the model named an action on this direct line, the resolver ran, and no game action was sent.
     *
     * The intent is the model's own action text (DialogueActions::intentOf()), cut to one line of at most
     * DialogueActions::MAX_INTENT_LENGTH characters. Only the turn's dialogue capture row is changed, once.
     * A failed write is logged and changes nothing else.
     */
    public static function noteUnfulfilled(string $requestId, int $characterId, string $intent): void
    {
        $line = trim(preg_replace('/\s+/u', ' ', $intent) ?? '');
        $line = mb_substr($line, 0, DialogueActions::MAX_INTENT_LENGTH, 'UTF-8');
        if ($requestId === '' || $characterId < 1 || $line === '' || preg_match('/\p{Cc}/u', $line) === 1) {
            return;
        }
        try {
            StoredActionOffer::markUnfulfilled($requestId, $characterId, $line);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionOfferCapture', 'Unfulfilled action intent was not stored (' . $exception::class . ').');
        }
    }

    /**
     * Stores a Director catalog, which is already a list of action ids.
     *
     * @param list<string> $actionIds
     */
    public static function keepIds(
        string $requestId,
        string $playthroughId,
        string $sessionId,
        string $ownerRid,
        int $characterId,
        string $surface,
        array $actionIds,
    ): void {
        $rows = [];
        foreach ($actionIds as $actionId) {
            $rows[] = ['name' => $actionId];
        }
        self::keep($requestId, $playthroughId, $sessionId, $ownerRid, $characterId, $surface, $rows, []);
    }

    /**
     * Returns action ids, owners and the active selector modes for those ids.
     *
     * @param list<mixed> $rows
     * @param array<string, mixed> $admitted
     * @return array{actions: list<array{id: string, owner: string}>, modes: list<array{code: string, selector: string, mode: string}>}
     */
    public static function project(array $rows, array $admitted): array
    {
        $actions = [];
        $seen = [];
        foreach ($rows as $row) {
            if (count($actions) >= self::MAX_ACTIONS) {
                break;
            }
            if (!is_array($row)) {
                continue;
            }
            $name = $row['name'] ?? null;
            if (!is_string($name) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name) !== 1 || isset($seen[$name])) {
                continue;
            }
            $owner = self::owner($name, $row, $admitted[$name] ?? null);
            if ($owner === null) {
                continue;
            }
            $seen[$name] = true;
            $actions[] = ['id' => $name, 'owner' => $owner];
        }
        $leaves = array_column($actions, 'id');
        $active = ActionGroups::active($leaves);
        $modes = [];
        foreach (ActionGroups::definitions() as $group) {
            if (!isset($active[$group['code']])) {
                continue;
            }
            foreach ($group['modes'] as $mode => $leaf) {
                if (count($modes) >= self::MAX_MODES) {
                    break 2;
                }
                if (!is_string($leaf) || !in_array($leaf, $leaves, true)) {
                    continue;
                }
                $modes[] = [
                    'code' => $group['code'],
                    'selector' => $group['selector'],
                    'mode' => $mode,
                ];
            }
        }

        return ['actions' => $actions, 'modes' => $modes];
    }

    /**
     * Reads captures for one request and keeps only tokens this preview can show.
     *
     * @return list<array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, actions: list<array{id: string, owner: string}>, modes: list<array{code: string, selector: string, mode: string}>}>
     */
    public static function stored(string $requestId): array
    {
        if (preg_match(MessageRequest::REQUEST_ID_PATTERN, $requestId) !== 1) {
            return [];
        }
        $stored = [];
        foreach (StoredActionOffer::forRequest($requestId) as $row) {
            $clean = self::cleanStored($row);
            if ($clean !== null) {
                $stored[] = $clean;
            }
        }

        return $stored;
    }

    /**
     * Returns the newest capture kept for one NPC on any turn, or null when none is stored.
     *
     * @return array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, actions: list<array{id: string, owner: string}>, modes: list<array{code: string, selector: string, mode: string}>, withheld: list<array{id: string, reason: string}>, gamets: ?int}|null
     */
    public static function latestFor(int $characterId): ?array
    {
        if ($characterId < 1) {
            return null;
        }
        $row = StoredActionOffer::latestForCharacter($characterId);

        return $row === null ? null : self::cleanStored($row);
    }

    /**
     * Keeps well-formed withheld entries: an action id, a known reason and, for a context rule, the rule's own
     * words (detail, at most 240 characters), at most MAX_ACTIONS.
     *
     * @param list<mixed> $withheld
     * @return list<array{id: string, reason: string, detail?: string}>
     */
    private static function withheld(array $withheld): array
    {
        $reasons = [
            ActionEligibility::DENIED_NPC, ActionEligibility::NOT_ALLOWED_NPC, ActionEligibility::DENIED_FACTION,
            ActionEligibility::NOT_ALLOWED_FACTION, ActionEligibility::ROLE_MISSING, ActionEligibility::NPC_UNKNOWN,
            ActionEligibility::RULE_AUDIENCE, ActionEligibility::RULE_STATE, ActionEligibility::RULE_LOCATION,
            ActionEligibility::RULE_HOURS, ActionEligibility::RULE_RECHAT, ActionEligibility::RULE_ACTOR_STATE, ActionEligibility::RULE_FACTION,
            ActionEligibility::RULE_PLAYER_STATE, ActionEligibility::REPLACED, ActionEligibility::COOLDOWN, 'disabled',
        ];
        $kept = [];
        $seen = [];
        foreach ($withheld as $entry) {
            if (!is_array($entry) || count($kept) >= self::MAX_ACTIONS) {
                continue;
            }
            $id = $entry['id'] ?? null;
            $reason = $entry['reason'] ?? null;
            if (!is_string($id) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $id) !== 1 || isset($seen[$id])
                || !in_array($reason, $reasons, true)) {
                continue;
            }
            $seen[$id] = true;
            $entryKept = ['id' => $id, 'reason' => $reason];
            $detail = $entry['detail'] ?? null;
            if (is_string($detail) && $detail !== '' && mb_strlen($detail, 'UTF-8') <= 240 && preg_match('/\p{C}/u', $detail) !== 1) {
                $entryKept['detail'] = $detail;
            }
            $kept[] = $entryKept;
        }

        return $kept;
    }

    /**
     * Returns the owner token for one offered row, or null when the row has none.
     *
     * Admitted owners win. A plugin capability id is used only when this name
     * is not a built-in. The registry owner covers every other built-in.
     *
     * @param array<string, mixed> $row
     */
    private static function owner(string $name, array $row, mixed $admitted): ?string
    {
        if (is_array($admitted)) {
            $admittedOwner = self::ownerToken($admitted['owner'] ?? null);
            if ($admittedOwner !== null) {
                return $admittedOwner;
            }
        }
        $declaration = ActionRegistry::find($name);
        if ($declaration !== null) {
            return self::ownerToken($declaration->owner);
        }
        // Plugin content actions are captured under their plugin id.
        $content = ContentActions::find($name);

        return $content === null ? null : self::ownerToken(str_replace('-', '_', $content['owner']));
    }

    /**
     * Returns an owner token, or null when the value is not one.
     */
    private static function ownerToken(mixed $owner): ?string
    {
        if (!is_string($owner) || preg_match('/^[A-Za-z][A-Za-z0-9_.:()]{0,119}$/', $owner) !== 1) {
            return null;
        }

        return $owner;
    }

    /**
     * Returns the checked identity columns, or null when one of them is not an id.
     *
     * @return array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string}|null
     */
    private static function identity(
        string $requestId,
        string $playthroughId,
        string $sessionId,
        string $ownerRid,
        int $characterId,
        string $surface,
    ): ?array {
        $playthroughId = strtolower($playthroughId);
        $sessionId = strtolower($sessionId);
        $ownerRid = strtoupper($ownerRid);
        if (preg_match(MessageRequest::REQUEST_ID_PATTERN, $requestId) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthroughId) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $sessionId) !== 1
            || preg_match('/\A[0-9A-F]{8}\z/', $ownerRid) !== 1
            || $ownerRid === '00000000'
            || $characterId < 1
            || $characterId > 2147483647
            || !in_array($surface, self::SURFACES, true)) {
            return null;
        }

        return [
            'request_id' => $requestId,
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'owner_rid' => $ownerRid,
            'character_id' => $characterId,
            'surface' => $surface,
        ];
    }

    /**
     * Drops anything in a stored document that is not an action id, owner or selector mode.
     *
     * @param array<string, mixed> $row
     * @return array{request_id: string, playthrough_id: string, session_id: string, owner_rid: string, character_id: int, surface: string, actions: list<array{id: string, owner: string}>, modes: list<array{code: string, selector: string, mode: string}>}|null
     */
    private static function cleanStored(array $row): ?array
    {
        $identity = self::identity(
            is_string($row['request_id'] ?? null) ? $row['request_id'] : '',
            is_string($row['playthrough_id'] ?? null) ? $row['playthrough_id'] : '',
            is_string($row['session_id'] ?? null) ? $row['session_id'] : '',
            is_string($row['owner_rid'] ?? null) ? $row['owner_rid'] : '',
            is_int($row['character_id'] ?? null) ? $row['character_id'] : 0,
            is_string($row['surface'] ?? null) ? $row['surface'] : '',
        );
        if ($identity === null) {
            return null;
        }
        $offers = is_array($row['offers'] ?? null) ? $row['offers'] : [];
        $actions = [];
        $seen = [];
        foreach (is_array($offers['actions'] ?? null) ? $offers['actions'] : [] as $action) {
            if (!is_array($action) || count($actions) >= self::MAX_ACTIONS) {
                continue;
            }
            $id = $action['id'] ?? null;
            $owner = self::ownerToken($action['owner'] ?? null);
            if (!is_string($id) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $id) !== 1
                || $owner === null || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $actions[] = ['id' => $id, 'owner' => $owner];
        }
        $leaves = array_column($actions, 'id');
        $knownModes = [];
        foreach (ActionGroups::definitions() as $group) {
            foreach ($group['modes'] as $mode => $leaf) {
                if (is_string($leaf)) {
                    $knownModes[$group['code'] . "\0" . $group['selector'] . "\0" . $mode] = $leaf;
                }
            }
        }
        $modes = [];
        foreach (is_array($offers['modes'] ?? null) ? $offers['modes'] : [] as $mode) {
            if (!is_array($mode) || count($modes) >= self::MAX_MODES) {
                continue;
            }
            $code = $mode['code'] ?? null;
            $selector = $mode['selector'] ?? null;
            $name = $mode['mode'] ?? null;
            if (!is_string($code) || !is_string($selector) || !is_string($name)) {
                continue;
            }
            $leaf = $knownModes[$code . "\0" . $selector . "\0" . $name] ?? null;
            if (!is_string($leaf) || !in_array($leaf, $leaves, true)) {
                continue;
            }
            $modes[] = ['code' => $code, 'selector' => $selector, 'mode' => $name];
        }

        $gamets = $offers['gamets'] ?? null;

        return $identity + [
            'actions' => $actions,
            'modes' => $modes,
            'withheld' => self::withheld(is_array($offers['withheld'] ?? null) ? $offers['withheld'] : []),
            'gamets' => is_int($gamets) && $gamets > 0 ? $gamets : null,
        ];
    }
}
