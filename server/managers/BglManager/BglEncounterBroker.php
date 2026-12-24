<?php

/**
 * Verifies one bgl.encounter.observe sample against the load and roster this server already trusts.
 *
 * The native call is exactly playthrough_id, session_id, request_id and 1 to 6 ordered
 * {plugin, refid} actors. The answer echoes that scope, one positive gamets, and one record
 * per actor. An observed record carries the bound runtime id, an explicit is_dead, and an
 * inventory; meters, protections, level, gold and worn gear are kept only when they are the
 * same shape the game emits. A missing or unavailable record carries status and reason and
 * no stand-in facts. Only a reserved pair can dispatch effects. Match the receipt
 * against its original request before advancing the ledger.
 *
 * Wiring this into a worker is constructing the three bindings. $call is
 * GameRpcClient::callUntil once the socket is allowed to forward bgl.encounter.observe.
 * $currentScope is the active playthrough, session and gamets. $roster is the ordered
 * canonical plugin, local refid, and the runtime id the active manifest assigns that pair.
 * observe() names only the load.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\DbManager\Dao\BglEncounterDAO;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameDeadlineExceededException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\CrosshairDescription;
use Closure;

final class BglEncounterBroker
{
    public const METHOD = 'bgl.encounter.observe';
    public const APPLY_METHOD = 'bgl.encounter.apply';
    public const LOOT_METHOD = 'bgl.encounter.loot';

    public const ACCEPTED = 'accepted';
    public const INACTIVE = 'inactive';
    public const UNAVAILABLE = 'unavailable';

    public const STATUS_OBSERVED = 'observed';
    public const STATUS_MISSING = 'missing';
    public const STATUS_UNAVAILABLE = 'unavailable';
    public const STATUS_DUPLICATE = 'duplicate';

    public const NOT_FOUND = 'not_found';
    public const INVALID_ROSTER = 'invalid_roster';
    public const IDENTITY_CHANGED = 'identity_changed';
    public const TIMEOUT = 'timeout';
    public const NOT_CONNECTED = 'not_connected';
    public const UNSUPPORTED = 'unsupported';
    public const GAME_ERROR = 'game_error';
    public const INVALID_REPLY = 'invalid_reply';
    public const SWAPPED = 'swapped';
    public const DUPLICATE = 'duplicate';
    public const SPOOFED = 'spoofed';
    public const STALE_SCOPE = 'stale_scope';
    public const STALE_CLOCK = 'stale_clock';
    public const FUTURE_CLOCK = 'future_clock';
    public const TIME_MOVED = 'time_moved';
    public const WRONG_COUNT = 'wrong_count';
    public const INCOMPLETE = 'incomplete';

    // The donor encounter reads at most six participants, and the native frame stops at 48 KiB.
    public const MAX_ACTORS = 6;
    public const STACK_LIMIT = 16;
    public const NAME_BYTES = 160;
    public const MAX_BYTES = 49152;
    public const MAX_LEVEL = 65535;
    public const MAX_METER = 1000000;
    public const MAX_VALUE = 100000000;

    public const GAME_TIMEOUT_MS = 3000;
    public const DEADLINE_MS = 3500;

    private const MIN_METER = -1000000;
    private const MAX_STACK_COUNT = 2147483647;
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const LOCAL_REF = '/\A00(?!000000)[0-9A-F]{6}\z/';
    private const SCOPE_KEYS = ['gamets', 'playthrough_id', 'session_id'];
    private const ROSTER_KEYS = ['plugin', 'refid', 'rid'];
    private const REPLY_KEYS = ['actors', 'gamets', 'playthrough_id', 'request_id', 'session_id'];
    private const OBSERVED_KEYS = [
        'anchor_distance', 'equipment', 'health', 'in_party', 'inventory', 'is_dead', 'is_essential', 'is_protected', 'level',
        'magicka', 'plugin', 'refid', 'rid', 'stamina', 'status',
    ];
    private const OBSERVED_REQUIRED = ['inventory', 'is_dead', 'plugin', 'refid', 'rid', 'status'];
    private const ABSENT_KEYS = ['plugin', 'reason', 'refid', 'status'];
    private const INVENTORY_KEYS = ['gold', 'items', 'truncated'];
    private const INVENTORY_REQUIRED = ['items', 'truncated'];
    private const STACK_KEYS = ['base_id', 'count', 'equipped', 'is_quest_item', 'name', 'plugin', 'type', 'value'];
    private const STACK_REQUIRED = ['base_id', 'count', 'equipped', 'name', 'plugin'];
    private const WORN_KEYS = ['base_id', 'count', 'plugin', 'type', 'value'];
    private const WORN_REQUIRED = ['base_id', 'count', 'plugin'];
    private const METER_KEYS = ['current', 'maximum'];
    private const UNAVAILABLE_REASONS = ['deleted', 'disabled', 'not_loaded'];
    private const INACTIVE_CODES = ['session_mismatch', 'not_in_game'];
    private const TIME_CODES = ['time_moved'];
    private const UNSUPPORTED_CODES = ['unknown_method', 'unsupported_runtime'];

    /**
     * @param Closure(string, array<string, mixed>, int, int): array<string, mixed> $call
     * @param Closure(): (array{playthrough_id: string, session_id: string, gamets: int}|null) $currentScope
     * @param Closure(): (list<array{plugin: string, refid: string, rid: string}>|null) $roster
     */
    public function __construct(
        private readonly Closure $call,
        private readonly Closure $currentScope,
        private readonly Closure $roster,
    ) {
    }

    /**
     * Asks the game once and keeps the sample only when it is the roster and clock just trusted.
     *
     * A load that is not current is "inactive". Every other refusal is "unavailable" with one
     * reason and none of the game's text. A kept sample does not say the actors are nearby and
     * does not carry encounter preferences.
     *
     * @return array<string, mixed>
     */
    public function observe(string $playthroughId, string $sessionId): array
    {
        if (!self::isUuid($playthroughId) || !self::isUuid($sessionId)) {
            return self::unavailable(self::INVALID_REPLY);
        }
        $scope = $this->scope($playthroughId, $sessionId);
        if ($scope === null) {
            return self::inactive();
        }
        $roster = $this->rosterRows();
        if (isset($roster['reason'])) {
            return self::unavailable($roster['reason']);
        }
        $requestId = self::newRequestId();
        $params = [
            'playthrough_id' => $scope['playthrough_id'],
            'session_id' => $scope['session_id'],
            'request_id' => $requestId,
            'actors' => array_map(static fn (array $actor): array => [
                'plugin' => $actor['plugin'],
                'refid' => $actor['refid'],
            ], $roster),
        ];

        try {
            $deadlineNs = hrtime(true) + self::DEADLINE_MS * 1_000_000;
            $reply = ($this->call)(self::METHOD, $params, self::GAME_TIMEOUT_MS, $deadlineNs);
        } catch (GameTimeoutException|GameDeadlineExceededException) {
            return self::unavailable(self::TIMEOUT);
        } catch (GameCallFailedException $exception) {
            if (in_array($exception->errorCode, self::INACTIVE_CODES, true)) {
                return self::inactive();
            }
            if (in_array($exception->errorCode, self::TIME_CODES, true)) {
                return self::unavailable(self::TIME_MOVED);
            }

            return self::unavailable(in_array($exception->errorCode, self::UNSUPPORTED_CODES, true)
                ? self::UNSUPPORTED : self::GAME_ERROR);
        } catch (GameNotConnectedException) {
            return self::unavailable(self::NOT_CONNECTED);
        } catch (GameRpcException) {
            return self::unavailable(self::NOT_CONNECTED);
        }

        $sample = self::sample($reply, $scope['playthrough_id'], $scope['session_id'], $requestId, $scope['gamets'], $roster);
        if (isset($sample['reason'])) {
            return self::unavailable($sample['reason']);
        }
        $current = $this->scope($playthroughId, $sessionId);
        if ($current === null) {
            return self::inactive();
        }
        if ($current['gamets'] !== $scope['gamets']) {
            return self::unavailable(self::TIME_MOVED);
        }
        $again = $this->rosterRows();
        if (isset($again['reason']) || $again !== $roster) {
            return self::unavailable(self::IDENTITY_CHANGED);
        }

        return [
            'state' => self::ACCEPTED,
            'playthrough_id' => $scope['playthrough_id'],
            'session_id' => $scope['session_id'],
            'request_id' => $requestId,
            'gamets' => $scope['gamets'],
            'actors' => $sample['actors'],
        ];
    }

    /**
     * Dispatches the ledger's reserved outcomes against current server-owned actor bindings.
     * The ledger releases its transaction before each RPC. Missing receipts leave the encounter retryable.
     *
     * @param array<int, string> $runtimeIds Runtime IDs keyed by stable character ID.
     */
    public function dispatchOutcomes(
        BglEncounterDAO $ledger,
        string $playthroughId,
        string $sessionId,
        string $encounterKey,
        string $operationId,
        array $runtimeIds,
        ?Closure $permitted = null,
    ): array {
        $scope = $this->scope($playthroughId, $sessionId);
        if ($scope === null) {
            return self::inactive();
        }
        $dispatch = $ledger->advance($playthroughId, $sessionId, $encounterKey, $operationId, BglEncounterDAO::GATE_DISPATCH, $scope['gamets']);
        if ($dispatch['outcome'] !== BglEncounterDAO::ACCEPTED) {
            return self::unavailable($dispatch['reason']);
        }
        $encounter = $dispatch['encounter'];
        foreach ($encounter['participants'] as $participant) {
            if (!is_string($runtimeIds[$participant['character_id']] ?? null)) {
                return self::unavailable(self::INVALID_ROSTER);
            }
        }
        if (count(array_unique(array_intersect_key($runtimeIds, array_flip(array_column($encounter['participants'], 'character_id'))))) !== count($encounter['participants'])) {
            return self::unavailable(self::INVALID_ROSTER);
        }

        foreach ($encounter['participants'] as $participant) {
            if ($participant['applied_outcome'] !== null) {
                continue;
            }
            $character = $participant['character_id'];
            $result = $this->apply(
                $playthroughId, $sessionId, $operationId, $runtimeIds[$character], $participant['intended_outcome'],
                $permitted !== null && $permitted($encounter),
            );
            if ($result['state'] !== self::ACCEPTED) {
                return $result;
            }
            $scope = $this->scope($playthroughId, $sessionId);
            if ($scope === null) {
                return self::inactive();
            }
            $receipt = $result['receipt'];
            $gate = $receipt['status'] === 'applied' ? BglEncounterDAO::GATE_APPLY_OUTCOME : BglEncounterDAO::GATE_FAIL_OUTCOME;
            $ack = $ledger->acknowledgeOutcome(
                $playthroughId, $sessionId, $encounterKey, $operationId, $gate,
                $character, $receipt['status'], $receipt['intended_outcome'], $receipt['applied_outcome'], max($scope['gamets'], $receipt['gamets'], $encounter['latest_gamets'])
            );
            if ($ack['outcome'] !== BglEncounterDAO::ACCEPTED) {
                return self::unavailable($ack['reason']);
            }
            $encounter = $ack['encounter'];
            if ($receipt['status'] === 'failed') {
                break;
            }
        }

        return ['state' => self::ACCEPTED, 'encounter' => $encounter];
    }

    /** Transfers one reserved stack and matches the reply to its exact native request. */
    public function transferLoot(
        string $playthroughId, string $sessionId, string $encounterOperationId,
        string $sourceRid, string $recipientRid, string $itemKey, int $count,
        string $observationId, bool $allowed,
    ): array {
        $item = explode(':', $itemKey);
        if (!self::isUuid($observationId) || !self::isUuid($encounterOperationId) || count($item) !== 2 || !self::isPluginFile($item[0])
            || !self::isLocalRef(strtoupper($item[1])) || $sourceRid === $recipientRid || $count < 1 || $count > 999) {
            return self::unavailable(self::INVALID_REPLY);
        }
        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        $roster = $this->rosterRows();
        if (isset($roster['reason'])) {
            return self::unavailable($roster['reason']);
        }
        $byRid = array_column($roster, null, 'rid');
        if (count($byRid) !== count($roster) || !isset($byRid[$sourceRid], $byRid[$recipientRid])) {
            return self::unavailable(self::INVALID_ROSTER);
        }
        $source = array_intersect_key($byRid[$sourceRid], ['plugin' => true, 'refid' => true]);
        $recipient = array_intersect_key($byRid[$recipientRid], ['plugin' => true, 'refid' => true]);
        $object = ['plugin' => strtolower($item[0]), 'baseid' => strtoupper($item[1])];
        $operation = self::actorOperationId($encounterOperationId, implode("\0", [...array_values($source), ...array_values($recipient), ...array_values($object)]));
        $params = [
            'playthrough_id' => $playthroughId, 'session_id' => $sessionId, 'operation_id' => $operation,
            'source' => $source, 'recipient' => $recipient, 'item' => $object, 'count' => $count,
            'observation_id' => $observationId, 'allowed' => $allowed,
        ];
        try {
            $reply = ($this->call)(self::LOOT_METHOD, $params, self::GAME_TIMEOUT_MS, hrtime(true) + self::DEADLINE_MS * 1_000_000);
        } catch (GameRpcException) {
            return self::unavailable(self::GAME_ERROR);
        }
        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        if ($this->rosterRows() !== $roster) {
            return self::unavailable(self::IDENTITY_CHANGED);
        }
        foreach (['playthrough_id', 'session_id', 'operation_id'] as $field) {
            if (($reply[$field] ?? null) !== $params[$field]) {
                return self::unavailable(self::INVALID_REPLY);
            }
        }
        foreach (['source' => 'refid', 'recipient' => 'refid', 'item' => 'baseid'] as $field => $form) {
            $actual = $reply[$field] ?? null;
            if (!is_array($actual) || count($actual) !== 2 || !is_string($actual['plugin'] ?? null)
                || !self::samePlugin($actual['plugin'], $params[$field]['plugin']) || ($actual[$form] ?? null) !== $params[$field][$form]) {
                return self::unavailable(self::INVALID_REPLY);
            }
        }
        $applied = $reply['applied_count'] ?? null;
        $valid = match ($reply['status'] ?? null) {
            'applied' => $applied === $count,
            'partial' => is_int($applied) && $applied > 0 && $applied <= 999 && $applied !== $count,
            'unknown' => $applied === null,
            default => false,
        };
        if (!is_int($reply['gamets'] ?? null) || $reply['gamets'] < 1 || ($reply['observation_id'] ?? null) !== $observationId
            || !$valid || !array_key_exists('applied_count', $reply) || !is_bool($reply['repeat'] ?? null)
            || ($reply['requested_count'] ?? null) !== $count) {
            return self::unavailable(self::INVALID_REPLY);
        }

        foreach (['source_count', 'recipient_count'] as $witness) {
            $values = $reply[$witness] ?? null;
            if (!is_array($values) || self::objectKeys($values) !== ['after', 'before']) {
                return self::unavailable(self::INVALID_REPLY);
            }
            foreach ($values as $value) {
                if ($value !== null && (!is_int($value) || $value < 0 || $value > self::MAX_STACK_COUNT)) {
                    return self::unavailable(self::INVALID_REPLY);
                }
            }
        }
        if ($applied !== null) {
            $from = $reply['source_count'];
            $to = $reply['recipient_count'];
            if (in_array(null, [...array_values($from), ...array_values($to)], true)
                || $from['before'] - $from['after'] !== $applied || $to['after'] - $to['before'] !== $applied) {
                return self::unavailable(self::INVALID_REPLY);
            }
        }

        return ['state' => self::ACCEPTED, 'receipt' => $reply];
    }

    /**
     * Applies one reserved actor's outcome. A retry reuses the actor's operation UUID.
     * An unavailable or mismatched reply is not a receipt and must not close the ledger.
     */
    public function apply(string $playthroughId, string $sessionId, string $encounterOperationId, string $rid, string $outcome, bool $allowed = false): array
    {
        if (!self::isUuid($encounterOperationId) || !in_array($outcome, BglEncounterResolution::OUTCOMES, true)) {
            return self::unavailable(self::INVALID_REPLY);
        }
        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        $roster = $this->rosterRows();
        if (isset($roster['reason'])) {
            return self::unavailable($roster['reason']);
        }
        $matches = array_values(array_filter($roster, static fn (array $row): bool => $row['rid'] === $rid));
        if (count($matches) !== 1) {
            return self::unavailable(self::INVALID_ROSTER);
        }
        $others = array_values(array_filter($roster, static fn (array $row): bool => $row['rid'] !== $rid));
        $actor = ['plugin' => $matches[0]['plugin'], 'refid' => $matches[0]['refid']];
        $operation = self::actorOperationId($encounterOperationId, $actor['plugin'] . "\0" . $actor['refid']);
        $params = [
            'playthrough_id' => $playthroughId, 'session_id' => $sessionId,
            'operation_id' => $operation, 'actor' => $actor, 'outcome' => $outcome,
            'observation_id' => $encounterOperationId, 'allowed' => $allowed && count($others) === 1,
            'other' => array_intersect_key($others[0] ?? [], $actor),
        ];
        try {
            $reply = ($this->call)(self::APPLY_METHOD, $params, self::GAME_TIMEOUT_MS, hrtime(true) + self::DEADLINE_MS * 1_000_000);
        } catch (GameRpcException) {
            return self::unavailable(self::GAME_ERROR);
        }
        if ($this->scope($playthroughId, $sessionId) === null) {
            return self::inactive();
        }
        if ($this->rosterRows() !== $roster) {
            return self::unavailable(self::IDENTITY_CHANGED);
        }
        $receiptActor = $reply['actor'] ?? null;
        $applied = $reply['applied_outcome'] ?? null;
        $status = $reply['status'] ?? null;
        $downgraded = $outcome === 'dead' && $applied === 'incapacitated';
        if (($reply['playthrough_id'] ?? null) !== $playthroughId || ($reply['session_id'] ?? null) !== $sessionId
            || !is_int($reply['gamets'] ?? null) || $reply['gamets'] < 1 || ($reply['observation_id'] ?? null) !== $encounterOperationId
            || ($reply['other'] ?? null) !== $params['other']
            || ($reply['operation_id'] ?? null) !== $operation || ($reply['intended_outcome'] ?? null) !== $outcome
            || !is_array($receiptActor) || self::objectKeys($receiptActor) !== ['plugin', 'refid']
            || !is_string($receiptActor['plugin']) || !self::samePlugin($receiptActor['plugin'], $actor['plugin'])
            || $receiptActor['refid'] !== $actor['refid']
            || ($applied !== $outcome && !$downgraded) || ($reply['downgraded'] ?? null) !== $downgraded
            || !is_bool($reply['repeat'] ?? null) || !is_bool($reply['mutated'] ?? null) || !is_bool($reply['dead'] ?? null)
            || !array_key_exists('reason', $reply)
            || ($status === 'applied' && ($reply['reason'] !== null || $reply['dead'] !== ($applied === 'dead')))
            || ($status === 'failed' && !in_array($reply['reason'], ['not_applied', 'not_exact', 'unwitnessed', 'target_changed', 'died'], true))
            || !in_array($status, ['applied', 'failed'], true)
        ) {
            return self::unavailable(self::INVALID_REPLY);
        }

        return ['state' => self::ACCEPTED, 'receipt' => $reply];
    }

    /**
     * @return array{playthrough_id: string, session_id: string, gamets: int}|null
     */
    private function scope(string $playthroughId, string $sessionId): ?array
    {
        $scope = ($this->currentScope)();
        if (!is_array($scope) || self::objectKeys($scope) !== self::SCOPE_KEYS
            || $scope['playthrough_id'] !== $playthroughId || $scope['session_id'] !== $sessionId
            || !self::isUuid($scope['playthrough_id']) || !self::isUuid($scope['session_id'])
            || !is_int($scope['gamets']) || $scope['gamets'] < 1
        ) {
            return null;
        }

        return [
            'playthrough_id' => $scope['playthrough_id'],
            'session_id' => $scope['session_id'],
            'gamets' => $scope['gamets'],
        ];
    }

    /**
     * @return list<array{plugin: string, refid: string, rid: string}>|array{reason: string}
     */
    private function rosterRows(): array
    {
        $roster = ($this->roster)();
        if ($roster === null) {
            return ['reason' => self::NOT_FOUND];
        }
        $rows = self::validatedRoster($roster);
        if ($rows === null) {
            return ['reason' => self::INVALID_ROSTER];
        }

        return $rows;
    }

    /**
     * @return list<array{plugin: string, refid: string, rid: string}>|null
     */
    private static function validatedRoster(mixed $roster): ?array
    {
        if (!is_array($roster) || !array_is_list($roster) || $roster === [] || count($roster) > self::MAX_ACTORS) {
            return null;
        }
        $rows = [];
        $seen = [];
        foreach ($roster as $actor) {
            if (!is_array($actor) || self::objectKeys($actor) !== self::ROSTER_KEYS
                || !is_string($actor['plugin']) || !is_string($actor['refid']) || !is_string($actor['rid'])
                || CrosshairDescription::canonicalPlugin($actor['plugin']) !== $actor['plugin']
                || !self::isPluginFile($actor['plugin']) || !self::isLocalRef($actor['refid'])
            ) {
                return null;
            }
            $rid = RuntimeId::tryParse($actor['rid']);
            if ($rid === null || $actor['rid'] !== $rid->value || $rid->isRuntime() || $rid->isPlayer()
                || $rid->localFormId() !== $actor['refid']
                || (self::samePlugin($actor['plugin'], 'skyrim.esm') && $actor['refid'] === RuntimeId::PLAYER)
            ) {
                return null;
            }
            $key = self::lowerAscii($actor['plugin']) . "\0" . $actor['refid'];
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            $rows[] = ['plugin' => $actor['plugin'], 'refid' => $actor['refid'], 'rid' => $rid->value];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $reply
     * @param list<array{plugin: string, refid: string, rid: string}> $roster
     * @return array{actors: list<array<string, mixed>>}|array{reason: string}
     */
    private static function sample(
        array $reply,
        string $playthroughId,
        string $sessionId,
        string $requestId,
        int $gamets,
        array $roster,
    ): array {
        if (self::objectKeys($reply) !== self::REPLY_KEYS
            || !is_string($reply['playthrough_id']) || !is_string($reply['session_id']) || !is_string($reply['request_id'])
        ) {
            return ['reason' => self::INVALID_REPLY];
        }
        if ($reply['playthrough_id'] !== $playthroughId || $reply['session_id'] !== $sessionId) {
            return ['reason' => self::STALE_SCOPE];
        }
        if ($reply['request_id'] !== $requestId) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (!is_int($reply['gamets']) || $reply['gamets'] < 1) {
            return ['reason' => self::INVALID_REPLY];
        }
        if ($reply['gamets'] < $gamets) {
            return ['reason' => self::STALE_CLOCK];
        }
        // The newest recorded event predates the live calendar. Reject time skips beyond six game hours.
        if ($reply['gamets'] - $gamets > 2_500_000) {
            return ['reason' => self::FUTURE_CLOCK];
        }
        if (!is_array($reply['actors']) || !array_is_list($reply['actors'])) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (count($reply['actors']) !== count($roster)) {
            return ['reason' => self::WRONG_COUNT];
        }
        $encoded = json_encode($reply, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES) {
            return ['reason' => self::INVALID_REPLY];
        }

        $actors = [];
        foreach ($reply['actors'] as $index => $row) {
            $projected = self::actor($row, $roster[$index]);
            if (isset($projected['reason'])) {
                return $projected;
            }
            $actors[] = $projected['actor'];
        }

        $anchorDistance = $actors[0]['anchor_distance'] ?? null;
        foreach ($actors as $actor) {
            if (isset($actor['anchor_distance']) && $anchorDistance !== 0.0) {
                return ['reason' => self::INVALID_REPLY];
            }
        }

        return ['actors' => $actors];
    }

    /**
     * @param array{plugin: string, refid: string, rid: string} $expected
     * @return array{actor: array<string, mixed>}|array{reason: string}
     */
    private static function actor(mixed $row, array $expected): array
    {
        if (!is_array($row) || self::objectKeys($row) === null) {
            return ['reason' => self::INVALID_REPLY];
        }
        $identity = self::identityFault($row, $expected);
        if ($identity !== null) {
            return ['reason' => $identity];
        }
        $status = $row['status'] ?? null;
        if (!is_string($status)) {
            return ['reason' => self::INVALID_REPLY];
        }
        if ($status === self::STATUS_DUPLICATE) {
            return ['reason' => self::DUPLICATE];
        }
        if ($status === self::STATUS_MISSING || $status === self::STATUS_UNAVAILABLE) {
            return self::absentActor($row, $expected, $status);
        }
        if ($status !== self::STATUS_OBSERVED) {
            return ['reason' => self::INVALID_REPLY];
        }

        return self::observedActor($row, $expected);
    }

    /**
     * @param array<mixed> $row
     * @param array{plugin: string, refid: string, rid: string} $expected
     */
    private static function identityFault(array $row, array $expected): ?string
    {
        $plugin = $row['plugin'] ?? null;
        $refid = $row['refid'] ?? null;
        if (!is_string($plugin) || !is_string($refid) || !self::isPluginFile($plugin) || !self::isLocalRef($refid)) {
            return self::INVALID_REPLY;
        }
        if (!self::samePlugin($plugin, $expected['plugin']) || $refid !== $expected['refid']) {
            return self::SWAPPED;
        }

        return null;
    }

    /**
     * @param array<mixed> $row
     * @param array{plugin: string, refid: string, rid: string} $expected
     * @return array{actor: array<string, mixed>}|array{reason: string}
     */
    private static function absentActor(array $row, array $expected, string $status): array
    {
        if (self::objectKeys($row) !== self::ABSENT_KEYS) {
            return ['reason' => self::INVALID_REPLY];
        }
        $reason = $row['reason'];
        if (!is_string($reason)) {
            return ['reason' => self::INVALID_REPLY];
        }
        if ($status === self::STATUS_MISSING) {
            if ($reason !== self::NOT_FOUND) {
                return ['reason' => self::INVALID_REPLY];
            }
        } elseif ($reason === 'player') {
            return ['reason' => self::SPOOFED];
        } elseif (!in_array($reason, self::UNAVAILABLE_REASONS, true)) {
            return ['reason' => self::INVALID_REPLY];
        }

        return ['actor' => [
            'plugin' => $expected['plugin'],
            'refid' => $expected['refid'],
            'status' => $status,
            'reason' => $reason,
        ]];
    }

    /**
     * @param array<mixed> $row
     * @param array{plugin: string, refid: string, rid: string} $expected
     * @return array{actor: array<string, mixed>}|array{reason: string}
     */
    private static function observedActor(array $row, array $expected): array
    {
        $keys = self::objectKeys($row);
        if ($keys === null || array_diff($keys, self::OBSERVED_KEYS) !== []) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (array_diff(self::OBSERVED_REQUIRED, $keys) !== []) {
            return ['reason' => self::INCOMPLETE];
        }
        if (!is_bool($row['is_dead'])) {
            return ['reason' => self::INVALID_REPLY];
        }
        $ridFault = self::ridFault($row['rid'], $expected);
        if ($ridFault !== null) {
            return ['reason' => $ridFault];
        }
        $actor = [
            'plugin' => $expected['plugin'],
            'refid' => $expected['refid'],
            'status' => self::STATUS_OBSERVED,
            'rid' => $expected['rid'],
            'is_dead' => $row['is_dead'],
        ];
        if (array_key_exists('anchor_distance', $row)) {
            if ($row['is_dead'] || !self::isFiniteNumber($row['anchor_distance'], 0, 4096)) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor['anchor_distance'] = (float) $row['anchor_distance'];
        }
        foreach (['is_essential', 'is_protected', 'in_party'] as $flag) {
            if (!array_key_exists($flag, $row)) {
                continue;
            }
            if (!is_bool($row[$flag])) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor[$flag] = $row[$flag];
        }
        if (array_key_exists('level', $row)) {
            if (!is_int($row['level']) || $row['level'] < 1 || $row['level'] > self::MAX_LEVEL) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor['level'] = $row['level'];
        }
        foreach (['health', 'stamina', 'magicka'] as $meter) {
            if (!array_key_exists($meter, $row)) {
                continue;
            }
            $value = self::meter($row[$meter]);
            if ($value === null) {
                return ['reason' => self::INVALID_REPLY];
            }
            $actor[$meter] = $value;
        }
        $inventory = self::inventory($row['inventory'], array_key_exists('equipment', $row), $row['equipment'] ?? null);
        if (isset($inventory['reason'])) {
            return $inventory;
        }
        $actor['inventory'] = $inventory['inventory'];
        if (isset($inventory['equipment'])) {
            $actor['equipment'] = $inventory['equipment'];
        }

        return ['actor' => $actor];
    }

    /**
     * @param array{plugin: string, refid: string, rid: string} $expected
     */
    private static function ridFault(mixed $rid, array $expected): ?string
    {
        if (!is_string($rid)) {
            return self::INVALID_REPLY;
        }
        $parsed = RuntimeId::tryParse($rid);
        if ($parsed === null || $rid !== $parsed->value) {
            return self::INVALID_REPLY;
        }
        if ($parsed->isRuntime() || $parsed->isPlayer() || $parsed->localFormId() !== $expected['refid'] || $parsed->value !== $expected['rid']) {
            return self::SPOOFED;
        }

        return null;
    }

    /**
     * @return array{inventory: array<string, mixed>, equipment?: list<array<string, mixed>>}|array{reason: string}
     */
    private static function inventory(mixed $inventory, bool $hasEquipment, mixed $equipment): array
    {
        if (!is_array($inventory)) {
            return ['reason' => self::INVALID_REPLY];
        }
        $keys = self::objectKeys($inventory);
        if ($keys === null || array_diff($keys, self::INVENTORY_KEYS) !== [] || array_diff(self::INVENTORY_REQUIRED, $keys) !== []) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (!is_bool($inventory['truncated']) || !is_array($inventory['items']) || !array_is_list($inventory['items'])
            || count($inventory['items']) > self::STACK_LIMIT
        ) {
            return ['reason' => self::INVALID_REPLY];
        }
        $hasGold = array_key_exists('gold', $inventory);
        if ($hasGold && (!is_int($inventory['gold']) || $inventory['gold'] < 0 || $inventory['gold'] > self::MAX_STACK_COUNT)) {
            return ['reason' => self::INVALID_REPLY];
        }
        if (!$hasGold && $inventory['truncated'] !== true) {
            return ['reason' => self::INCOMPLETE];
        }
        $items = [];
        $worn = [];
        foreach ($inventory['items'] as $stack) {
            $item = self::stack($stack, false);
            if ($item === null) {
                return ['reason' => self::INVALID_REPLY];
            }
            if ($item['equipped'] === true) {
                $copy = $item;
                unset($copy['equipped'], $copy['name'], $copy['is_quest_item']);
                $worn[] = $copy;
            }
            $items[] = $item;
        }
        $projected = ['items' => $items, 'truncated' => $inventory['truncated']];
        if ($hasGold) {
            $projected['gold'] = $inventory['gold'];
        }
        if (!$hasEquipment) {
            return ['inventory' => $projected];
        }
        if (!is_array($equipment) || !array_is_list($equipment)) {
            return ['reason' => self::INVALID_REPLY];
        }
        $listed = [];
        foreach ($equipment as $stack) {
            $item = self::stack($stack, true);
            if ($item === null) {
                return ['reason' => self::INVALID_REPLY];
            }
            $listed[] = $item;
        }
        if ($listed !== $worn) {
            return ['reason' => self::INVALID_REPLY];
        }

        return ['inventory' => $projected, 'equipment' => $listed];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function stack(mixed $stack, bool $worn): ?array
    {
        if (!is_array($stack)) {
            return null;
        }
        $keys = self::objectKeys($stack);
        $allowed = $worn ? self::WORN_KEYS : self::STACK_KEYS;
        $required = $worn ? self::WORN_REQUIRED : self::STACK_REQUIRED;
        if ($keys === null || array_diff($keys, $allowed) !== [] || array_diff($required, $keys) !== []) {
            return null;
        }
        $plugin = $stack['plugin'];
        $baseId = $stack['base_id'];
        $name = $stack['name'] ?? null;
        if (!is_string($plugin) || !self::isPluginFile($plugin) || !is_string($baseId) || !self::isLocalRef($baseId) || (array_key_exists('name', $stack) && !self::isItemName($name))) {
            return null;
        }
        $canonical = CrosshairDescription::canonicalPlugin($plugin);
        if ($canonical === null || !self::isPluginFile($canonical)) {
            return null;
        }
        if (!is_int($stack['count']) || $stack['count'] < 1 || $stack['count'] > self::MAX_STACK_COUNT) {
            return null;
        }
        if (!$worn && !is_bool($stack['equipped'])) {
            return null;
        }
        $item = [
            'plugin' => $canonical,
            'base_id' => $baseId,
        ];
        if ($name !== null) {
            $item['name'] = $name;
        }
        $item['count'] = $stack['count'];
        if (!$worn) {
            $item['equipped'] = $stack['equipped'];
        }
        if (array_key_exists('is_quest_item', $stack)) {
            if (!is_bool($stack['is_quest_item'])) {
                return null;
            }
            $item['is_quest_item'] = $stack['is_quest_item'];
        }
        if (array_key_exists('type', $stack)) {
            if (!is_string($stack['type']) || preg_match('/\A[A-Z0-9_]{2,5}\z/', $stack['type']) !== 1) {
                return null;
            }
            $item['type'] = $stack['type'];
        }
        if (array_key_exists('value', $stack)) {
            if (!is_int($stack['value']) || $stack['value'] < 0 || $stack['value'] > self::MAX_VALUE) {
                return null;
            }
            $item['value'] = $stack['value'];
        }

        return $item;
    }

    /**
     * @return array{current: int|float, maximum: int|float}|null
     */
    private static function meter(mixed $value): ?array
    {
        if (!is_array($value) || self::objectKeys($value) !== self::METER_KEYS
            || !self::isFiniteNumber($value['current'], self::MIN_METER, self::MAX_METER)
            || !self::isFiniteNumber($value['maximum'], 0, self::MAX_METER) || $value['maximum'] <= 0
        ) {
            return null;
        }

        return ['current' => $value['current'], 'maximum' => $value['maximum']];
    }

    private static function isPluginFile(string $name): bool
    {
        $length = strlen($name);
        if ($length < 5 || $length > 128 || $name[$length - 4] !== '.' || $name[0] === ' ' || $name[$length - 1] === ' ') {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F-\xFF\\\\\\/:<>"|?*]/', $name) === 1) {
            return false;
        }
        $suffix = self::lowerAscii(substr($name, -3));

        return $suffix === 'esm' || $suffix === 'esp' || $suffix === 'esl';
    }

    private static function isLocalRef(string $refid): bool
    {
        return preg_match(self::LOCAL_REF, $refid) === 1;
    }

    private static function isItemName(mixed $name): bool
    {
        return is_string($name) && $name !== '' && strlen($name) <= self::NAME_BYTES
            && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1
            && mb_check_encoding($name, 'UTF-8');
    }

    private static function samePlugin(string $left, string $right): bool
    {
        return strlen($left) === strlen($right) && self::lowerAscii($left) === self::lowerAscii($right);
    }

    private static function lowerAscii(string $value): string
    {
        return strtr($value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }

    /**
     * @return list<string>|null
     */
    private static function objectKeys(array $value): ?array
    {
        if (array_is_list($value)) {
            return null;
        }
        $keys = array_map('strval', array_keys($value));
        sort($keys);

        return $keys;
    }

    private static function isFiniteNumber(mixed $value, int $min, int $max): bool
    {
        if (is_int($value)) {
            return $value >= $min && $value <= $max;
        }

        return is_float($value) && is_finite($value) && $value >= $min && $value <= $max;
    }

    private static function isUuid(string $value): bool
    {
        return preg_match(self::UUID, $value) === 1;
    }

    private static function actorOperationId(string $operationId, string $identity): string
    {
        $bytes = substr(sha1(hex2bin(str_replace('-', '', $operationId)) . $identity, true), 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function newRequestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @return array{state: string, reason: string}
     */
    private static function unavailable(string $reason): array
    {
        return ['state' => self::UNAVAILABLE, 'reason' => $reason];
    }

    /**
     * @return array{state: string}
     */
    private static function inactive(): array
    {
        return ['state' => self::INACTIVE];
    }
}
