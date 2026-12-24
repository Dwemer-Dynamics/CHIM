<?php

/**
 * Asks the running game for the NPC schedule clock and for one schedule task.
 *
 * Each method is sent once through notify-server. The clock returns the broker's
 * witness for the game socket it asked. Apply, status and release repeat that
 * witness beside their parameters. Nothing is stored and nothing is tried again.
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

use InvalidArgumentException;

final class ScheduleBroker
{
    public const CLOCK = 'schedule.clock.get';
    public const APPLY = 'schedule.task.apply';
    public const STATUS = 'schedule.task.status';
    public const RELEASE = 'schedule.task.release';
    public const ARRIVE = 'schedule.task.arrive';

    // The witness notify-server stamps on a socket when it accepts the connection.
    private const WITNESS = '/\Anw[0-9a-f]{32}\z/';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const TOKEN = '/\A[A-Za-z0-9._:-]{1,128}\z/';
    private const MIN_TIMEOUT_MS = 1;
    private const MAX_TIMEOUT_MS = 10000;
    // Two game days, the furthest Stay the native slot accepts past the current clock.
    private const STAY_LIMIT_GAMETS = 20000000;

    /**
     * Uses the same notify-server endpoint as every other game call.
     */
    public function __construct(private readonly GameRpcClient $game)
    {
    }

    /**
     * Builds the caller from the application setting "internal_api".
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(GameRpcClient::fromConfig($config));
    }

    /**
     * Reads the in-game time of one load and the witness of the socket that answered.
     *
     * The witness is the broker's. It is not one of the game's parameters or result fields.
     *
     * @return array{playthrough_id: string, session_id: string, gamets: int, witness: string}
     * @throws InvalidArgumentException When the load ids or the time limit are not usable.
     * @throws GameNotConnectedException When no game can be asked.
     * @throws GameTimeoutException When the game does not answer in time, including a success that was dropped.
     * @throws GameCallFailedException When the game answers with an error.
     * @throws GameRpcException When the answer is not for this load, or notify-server cannot be used.
     */
    public function clock(string $playthroughId, string $sessionId, int $timeoutMs): array
    {
        $this->loadIds($playthroughId, $sessionId);
        $this->timeout($timeoutMs);
        $answer = $this->game->exchange(self::CLOCK, [
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
        ], $timeoutMs);
        $result = $answer['result'];
        $witness = $answer['witness'] ?? null;
        $gamets = is_array($result) ? ($result['gamets'] ?? null) : null;
        if (!is_array($result)
            || ($result['playthrough_id'] ?? null) !== $playthroughId
            || ($result['session_id'] ?? null) !== $sessionId
            || !is_int($gamets)
            || $gamets < 0
            || array_key_exists('witness', $result)
            || !is_string($witness)
            || preg_match(self::WITNESS, $witness) !== 1) {
            throw new GameRpcException('schedule.clock.get answered without its load and witness.');
        }

        return [
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'gamets' => $gamets,
            'witness' => $witness,
        ];
    }

    /** One token covers Travel and its optional timed Stay through disconnection. */
    public function schedule(array $scope, string $token, array $actor, array $target, array $occurrence, int $timeoutMs): array {
        $end = $occurrence['ends_at'];
        $stayAt = $occurrence['kind'] === 'stay' ? $occurrence['arrives_at'] : null;
        if (!is_int($end) || $end <= $scope['gamets'] || $end - $scope['gamets'] > self::STAY_LIMIT_GAMETS
            || ($stayAt !== null && (!is_int($stayAt) || $stayAt < 0 || $stayAt >= $end))) {
            throw new InvalidArgumentException('Invalid schedule window.');
        }

        return $this->sendTask(self::APPLY, $scope['playthrough_id'], $scope['session_id'], $scope['witness'], $token, [
            'actor' => $this->placedActor($actor),
            'target' => $this->placedActor($target),
            'mode' => 'travel',
            'until_gamets' => $end,
            'stay_at' => $stayAt,
        ], $timeoutMs);
    }

    /**
     * Asks the game once to put one placed NPC on a travel or a stay at one placed marker.
     *
     * $mode is "travel" or "stay". $untilGamets is null for travel. For stay it is an
     * integer after $gamets, the clock reading for this load, and at most two game days
     * (20000000) ahead. $gamets is the bound for that check. The game parameters are the
     * load, the token, the actor, the marker, the mode and until_gamets. $witness must
     * be the one returned with the clock for this socket. The game never receives it.
     *
     * @param array{plugin: string, refid: string} $actor
     * @param array{plugin: string, refid: string} $target
     * @return array<string, mixed>
     */
    public function apply(
        string $playthroughId,
        string $sessionId,
        string $witness,
        string $operationToken,
        array $actor,
        array $target,
        string $mode,
        ?int $untilGamets,
        int $gamets,
        int $timeoutMs
    ): array {
        return $this->sendTask(self::APPLY, $playthroughId, $sessionId, $witness, $operationToken, [
            'actor' => $this->placedActor($actor),
            'target' => $this->placedActor($target),
        ] + $this->scheduleMode($mode, $untilGamets, $gamets), $timeoutMs);
    }

    /**
     * Asks the game once how the task for this token stands in this load.
     *
     * @return array<string, mixed>
     */
    public function status(
        string $playthroughId,
        string $sessionId,
        string $witness,
        string $operationToken,
        int $timeoutMs
    ): array {
        return $this->sendTask(self::STATUS, $playthroughId, $sessionId, $witness, $operationToken, [], $timeoutMs);
    }

    /**
     * Asks the game once to clear the task held by this token in this load.
     *
     * @return array<string, mixed>
     */
    public function release(
        string $playthroughId,
        string $sessionId,
        string $witness,
        string $operationToken,
        int $timeoutMs
    ): array {
        return $this->sendTask(self::RELEASE, $playthroughId, $sessionId, $witness, $operationToken, [], $timeoutMs);
    }

    /**
     * Asks the game once to finish the scheduled travel held by this token off-screen, as Background Life does.
     *
     * The game moves the NPC to its marker only while neither is near the player. An
     * older game answers unknown_method.
     *
     * @return array<string, mixed>
     */
    public function arrive(
        string $playthroughId,
        string $sessionId,
        string $witness,
        string $operationToken,
        int $timeoutMs
    ): array {
        return $this->sendTask(self::ARRIVE, $playthroughId, $sessionId, $witness, $operationToken, [], $timeoutMs);
    }

    /**
     * Sends one task call and keeps the answer only when it repeats this load and token.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the load, witness, token or time limit is not usable.
     * @throws GameNotConnectedException When no game can be asked.
     * @throws GameTimeoutException When the game does not answer in time, including a success that was dropped.
     * @throws GameCallFailedException When the game answers with an error.
     * @throws GameRpcException When the witness is no longer current, or the answer is for something else.
     */
    private function sendTask(
        string $method,
        string $playthroughId,
        string $sessionId,
        string $witness,
        string $operationToken,
        array $fields,
        int $timeoutMs
    ): array {
        $this->loadIds($playthroughId, $sessionId);
        $this->witness($witness);
        $this->token($operationToken);
        $this->timeout($timeoutMs);
        $answer = $this->game->exchange($method, [
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'operation_token' => $operationToken,
        ] + $fields, $timeoutMs, $witness);
        $result = $answer['result'];
        if (!is_array($result)
            || ($result['playthrough_id'] ?? null) !== $playthroughId
            || ($result['session_id'] ?? null) !== $sessionId
            || ($result['operation_token'] ?? null) !== $operationToken
            || array_key_exists('witness', $result)
            || array_key_exists('witness', $answer)) {
            throw new GameRpcException("{$method} answered for a different load or token.");
        }

        return $result;
    }

    /**
     * Refuses a playthrough or session that is not a lowercase UUID before any call is sent.
     */
    private function loadIds(string $playthroughId, string $sessionId): void
    {
        if (preg_match(self::UUID, $playthroughId) !== 1 || preg_match(self::UUID, $sessionId) !== 1) {
            throw new InvalidArgumentException('A schedule call names one playthrough and one load session.');
        }
    }

    /**
     * Refuses a witness that cannot be one issued with the clock.
     */
    private function witness(string $witness): void
    {
        if (preg_match(self::WITNESS, $witness) !== 1) {
            throw new InvalidArgumentException('A schedule task needs the witness returned with the clock.');
        }
    }

    /**
     * Refuses a token the game would not accept, before the call is sent.
     */
    private function token(string $operationToken): void
    {
        if (preg_match(self::TOKEN, $operationToken) !== 1) {
            throw new InvalidArgumentException('A schedule operation token must be 1 to 128 letters, digits, dots, underscores, colons or hyphens.');
        }
    }

    /**
     * Refuses a time limit notify-server would not accept.
     */
    private function timeout(int $timeoutMs): void
    {
        if ($timeoutMs < self::MIN_TIMEOUT_MS || $timeoutMs > self::MAX_TIMEOUT_MS) {
            throw new InvalidArgumentException('A schedule call waits between 1 and 10000 ms.');
        }
    }

    /**
     * Keeps travel with a null deadline, or stay with a deadline after the clock and within two game days.
     *
     * @return array{mode: string, until_gamets: int|null}
     */
    private function scheduleMode(string $mode, ?int $untilGamets, int $gamets): array
    {
        if ($gamets < 0) {
            throw new InvalidArgumentException('A schedule apply is bounded by the gamets returned with the clock.');
        }
        if ($mode === 'travel') {
            if ($untilGamets !== null) {
                throw new InvalidArgumentException('A travel apply sends until_gamets as null.');
            }

            return ['mode' => 'travel', 'until_gamets' => null];
        }
        if ($mode !== 'stay') {
            throw new InvalidArgumentException('A schedule mode is travel or stay.');
        }
        if ($untilGamets === null
            || $untilGamets <= $gamets
            || $untilGamets - $gamets > self::STAY_LIMIT_GAMETS) {
            throw new InvalidArgumentException('A stay until_gamets is a positive gamets after the current clock and at most two game days ahead.');
        }

        return ['mode' => 'stay', 'until_gamets' => $untilGamets];
    }

    /**
     * Keeps a placed actor as plugin and refid, the only form a schedule task names.
     *
     * @param array<string, mixed> $actor
     * @return array{plugin: string, refid: string}
     */
    private function placedActor(array $actor): array
    {
        $plugin = $actor['plugin'] ?? null;
        $refid = $actor['refid'] ?? null;
        if (count($actor) !== 2 || !is_string($plugin) || $plugin === '' || !is_string($refid) || $refid === '') {
            throw new InvalidArgumentException('A schedule actor or marker is named by plugin and refid.');
        }

        return ['plugin' => $plugin, 'refid' => $refid];
    }
}
