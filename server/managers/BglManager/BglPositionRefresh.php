<?php

/**
 * Asks the running game for one roster NPC's current position and stores that sample alone.
 *
 * This is the NPC editor's Update Location request. It names the active
 * playthrough and one NPC, asks bgl.position.get for that NPC's single actor,
 * and keeps the answer only when BglManager::recordPositions would keep it and
 * the save/load capture still matches. It does not refresh the roster or add
 * a game method.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\ReferenceResolver\UnresolvedReason;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use Chim\Workers\BglTrack\BglTrackWorker;
use Closure;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

final class BglPositionRefresh
{
    // What the NPC editor sends in X-Chim-Request.
    public const MARKER = 'npc-bgl-position-refresh';
    public const MAX_BODY_BYTES = 256;
    public const TYPE = 'bgl.position.refreshed';

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const MAX_CHARACTER_ID = 2147483647;
    private const GAME_ERROR = '/\A[a-z0-9_]{1,64}\z/';
    // Reasons recordPositions already uses; anything else is not returned as text.
    private const SAMPLE_ERRORS = [
        'not_an_object',
        'unknown_actor',
        'invalid_gamets',
        'invalid_position',
        'missing_worldspace',
        'invalid_worldspace',
        'invalid_cell',
        'invalid_location',
        'invalid_package',
        'not_on_roster',
    ];

    private ?RuntimeReferenceResolver $references = null;

    /**
     * Uses the given manager and game call, or else the application's.
     *
     * @param (Closure(string, array<string, mixed>, int): array<string, mixed>)|null $callGame
     */
    public function __construct(
        private readonly ?BglManager $manager = null,
        private readonly ?Closure $callGame = null,
    ) {
    }

    /**
     * Creates a refresh that asks the game through notify-server.
     */
    public static function createDefault(): self
    {
        return new self();
    }

    /**
     * Returns why the request is refused before any database or game work, or null when it may go on.
     *
     * Local access is required first. The marker, JSON content type and
     * same-origin headers are required as well, so another site cannot ask.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function refusal(array $server): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }

        return SameOriginRequest::check($server, self::MARKER) ? null : 'invalid_origin';
    }

    /**
     * Reads a body that names exactly one playthrough and one NPC, or rejects it.
     *
     * No other spelling is accepted: the playthrough is a lowercase UUID, the
     * NPC id is a JSON integer, and those are the only two keys, in either
     * order. The active playthrough is never filled in when the id is missing.
     *
     * @return array{playthrough_id: string, character_id: int}
     */
    public static function readBody(string $body): array
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('bad_request');
        }
        try {
            $input = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('bad_request', 0, $exception);
        }
        $playthroughId = is_array($input) ? ($input['playthrough_id'] ?? null) : null;
        $characterId = is_array($input) ? ($input['character_id'] ?? null) : null;
        if (!is_array($input) || array_is_list($input) || count($input) !== 2
            || !array_key_exists('playthrough_id', $input) || !array_key_exists('character_id', $input)
            || !is_string($playthroughId) || preg_match(self::UUID, $playthroughId) !== 1
            || !is_int($characterId) || $characterId < 1 || $characterId > self::MAX_CHARACTER_ID
        ) {
            throw new InvalidArgumentException('bad_request');
        }

        return ['playthrough_id' => $playthroughId, 'character_id' => $characterId];
    }

    /**
     * Returns bad_request when a query is present or the declared body is missing or over the limit, before the body is read.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     * @param array<mixed> $query The request's $_GET values.
     */
    public static function bodyGate(array $server, array $query): ?string
    {
        if ($query !== [] || (string) ($server['QUERY_STRING'] ?? '') !== '') {
            return 'bad_request';
        }
        $declared = (string) ($server['CONTENT_LENGTH'] ?? '');
        if (!ctype_digit($declared) || (int) $declared > self::MAX_BODY_BYTES) {
            return 'bad_request';
        }

        return null;
    }

    /**
     * Asks for one NPC and stores the verified sample, or returns the refusal without writing.
     *
     * The playthrough in the body must be the active one captured with the
     * worker control. The NPC must be on the roster and have one actor. The
     * game is asked for that actor only, and only while the track worker is
     * not already tracking. A sample is kept when it is that actor's, current
     * for the witnessed game time, and accepted by recordPositions. A save or
     * load since the capture stores nothing.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function refresh(string $playthroughId, int $characterId): array
    {
        $capture = Playthrough::captureWorkerControl(
            function (array $control) use ($playthroughId, $characterId): array {
                if ($control['playthrough_id'] !== $playthroughId) {
                    return ['error' => 'inactive_playthrough'];
                }

                return $this->binding($playthroughId, $characterId);
            }
        );
        $input = $capture['input'] ?? null;
        if (!is_array($input) || isset($input['error'])) {
            return $this->conflict(is_array($input) ? (string) ($input['error'] ?? 'inactive_playthrough') : 'inactive_playthrough');
        }

        if (!WorkerUnit::tryLock(BglTrackWorker::NAME, BglTrackWorker::LOCK)) {
            return $this->conflict('tracking');
        }
        try {
            $actor = $input['actor'];
            $asked = $actor['plugin'] === '' ? ['rid' => $actor['refid']] : $actor;
            try {
                $answer = $this->callGame(BglTrackWorker::METHOD, ['actors' => [$asked]], BglTrackWorker::GAME_TIMEOUT_MS);
            } catch (GameTimeoutException) {
                return ['status' => 504, 'body' => ['error' => 'game_timeout']];
            } catch (GameCallFailedException $exception) {
                $code = preg_match(self::GAME_ERROR, $exception->errorCode) === 1 ? $exception->errorCode : 'game_error';

                return ['status' => 502, 'body' => ['error' => $code]];
            } catch (GameNotConnectedException|GameRpcException) {
                return ['status' => 502, 'body' => ['error' => 'game_unavailable']];
            }

            $published = Playthrough::withCurrentWorkerCapture(
                $capture,
                fn (): array => $this->store($playthroughId, $characterId, $actor, $answer)
            );
        } finally {
            WorkerUnit::unlock(BglTrackWorker::NAME, BglTrackWorker::LOCK);
        }

        if ($published['outcome'] !== Playthrough::ACCEPTED) {
            return $this->conflict('timeline_moved');
        }
        $result = $published['result'];
        if (isset($result['error'])) {
            $error = (string) $result['error'];

            return $error === 'invalid_reply'
                ? ['status' => 502, 'body' => ['error' => 'invalid_reply']]
                : $this->conflict($error);
        }

        return ['status' => 200, 'body' => [
            'type' => self::TYPE,
            'playthrough_id' => $playthroughId,
            'character_id' => $characterId,
            'gamets' => $result['gamets'],
            'stored' => $result['stored'],
        ]];
    }

    /**
     * Returns the NPC's one actor, or an error when the NPC cannot be asked for alone.
     *
     * More than one actor, or a reference that does not belong only to this
     * NPC, is ambiguous. With no witnessed game time there is no current
     * sample to keep.
     *
     * @return array{actor: array{plugin: string, refid: string}}|array{error: string}
     */
    private function binding(string $playthroughId, int $characterId): array
    {
        $found = null;
        foreach ($this->manager()->roster() as $npc) {
            if ($npc['character_id'] === $characterId) {
                $found = $npc;
                break;
            }
        }
        if ($found === null) {
            return ['error' => 'not_on_roster'];
        }
        if (count($found['actors']) === 0) {
            return ['error' => 'no_actor'];
        }
        if (count($found['actors']) !== 1) {
            return ['error' => 'ambiguous_actor'];
        }
        $actor = $found['actors'][0];
        $links = NpcActor::findByPluginAndRefId($actor['plugin'], $actor['refid']);
        if (count($links) !== 1 || $links[0]->getCharacterId() !== $characterId) {
            return ['error' => 'ambiguous_actor'];
        }
        if (BglPosition::findNewestGamets($playthroughId) === null) {
            return ['error' => 'unwitnessed_sample'];
        }

        return ['actor' => $actor];
    }

    /**
     * Stores the one current sample for the asked actor, or returns why nothing was stored.
     *
     * An answer that is not exactly one sample is dropped whole. A sample for
     * another actor is unrelated. A sample older than the playthrough's newest
     * witnessed game time is unwitnessed. Field checks are recordPositions'
     * own, and only a sample that passes them can match a stored row. The same
     * actor, time and location is already stored, so it is not written again.
     * A sample older than this NPC's newest stored sample is refused, and that
     * older sample is not reported as stored or current.
     *
     * @param array{plugin: string, refid: string} $actor
     * @param array<string, mixed> $answer
     * @return array{error: string}|array{stored: bool, gamets: int}
     */
    private function store(string $playthroughId, int $characterId, array $actor, array $answer): array
    {
        $binding = $this->binding($playthroughId, $characterId);
        if (isset($binding['error'])) {
            return $binding;
        }
        if ($binding['actor'] !== $actor) {
            return ['error' => 'ambiguous_actor'];
        }
        $samples = $answer['samples'] ?? null;
        if (!is_array($samples) || !array_is_list($samples) || count($samples) !== 1) {
            return ['error' => $samples === [] ? 'unwitnessed_sample' : 'invalid_reply'];
        }
        $sample = $samples[0];
        $match = $this->matchActor($actor, $characterId, $sample);
        if ($match !== null) {
            return ['error' => $match];
        }
        $newest = BglPosition::findNewestGamets($playthroughId);
        if ($newest === null || (is_array($sample) && is_int($sample['gamets'] ?? null) && $sample['gamets'] < $newest)) {
            return ['error' => 'unwitnessed_sample'];
        }
        try {
            $row = $this->manager()->validatedPosition($sample);
        } catch (InvalidArgumentException $exception) {
            $reason = $exception->getMessage();

            return ['error' => in_array($reason, self::SAMPLE_ERRORS, true) ? $reason : 'malformed_sample'];
        }
        $latest = BglPosition::findLatest($playthroughId, [$characterId])[$characterId] ?? null;
        if (is_array($latest) && (int) $latest['gamets'] > $row['gamets']) {
            return ['error' => 'stale_sample'];
        }
        if (is_array($latest) && $this->matchesCurrent($latest, $row)) {
            return ['stored' => false, 'gamets' => $row['gamets']];
        }

        $summary = $this->manager()->recordPositions($playthroughId, 'rpc', [$sample]);
        if ($summary['stored'] !== 1 || $summary['character_ids'] !== [$characterId]) {
            if ($summary['stored'] !== 0) {
                throw new RuntimeException('Position refresh stored a sample for a different NPC.');
            }
            $reason = $summary['refused'][0]['reason'] ?? 'malformed_sample';

            return ['error' => in_array($reason, self::SAMPLE_ERRORS, true) ? $reason : 'malformed_sample'];
        }

        return ['stored' => true, 'gamets' => $row['gamets']];
    }

    /**
     * Returns an error when the sample is a different or ambiguous actor, or null when recordPositions may judge it.
     *
     * An unresolved rid is left to recordPositions, which refuses it and stores nothing.
     *
     * @param array{plugin: string, refid: string} $actor
     */
    private function matchActor(array $actor, int $characterId, mixed $sample): ?string
    {
        if (!is_array($sample)) {
            return null;
        }
        $resolution = $this->references()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $sample['rid'] ?? null);
        if ($resolution->reason === UnresolvedReason::AmbiguousReference) {
            return 'ambiguous_actor';
        }
        if (!$resolution->isResolved() || !is_int($resolution->stableId)) {
            return null;
        }
        if ($resolution->stableId !== $characterId) {
            return 'unrelated_sample';
        }
        if ($actor['plugin'] === '') {
            return is_string($sample['rid'] ?? null) && strcasecmp($sample['rid'], $actor['refid']) === 0 ? null : 'unrelated_sample';
        }
        $form = $resolution->formId;
        if ($form === null || strcasecmp($form->plugin, $actor['plugin']) !== 0 || strcasecmp($form->baseId, $actor['refid']) !== 0) {
            return 'unrelated_sample';
        }

        return null;
    }

    /**
     * Tells whether the newest stored row is already this validated sample.
     *
     * Actor, game time, position, worldspace, cell, interior and the other
     * raw location columns must all agree. A different cell, package or
     * interior is a different sample.
     *
     * @param array<string, mixed> $latest
     * @param array<string, mixed> $row The raw columns from validatedPosition().
     */
    private function matchesCurrent(array $latest, array $row): bool
    {
        if ((int) $latest['character_id'] !== $row['character_id'] || (int) $latest['gamets'] !== $row['gamets']) {
            return false;
        }
        if ($this->storedFlag($latest['interior'] ?? null) !== $row['interior']
            || $this->storedFlag($latest['loaded'] ?? null) !== $row['loaded']
        ) {
            return false;
        }
        foreach (['x', 'y', 'z'] as $axis) {
            if ((float) $latest[$axis] !== (float) $row[$axis]) {
                return false;
            }
        }
        foreach ([
            ['worldspace_plugin', 'worldspace_baseid'],
            ['cell_plugin', 'cell_baseid'],
            ['reported_location_plugin', 'reported_location_baseid'],
        ] as [$plugin, $baseId]) {
            if (!$this->sameForm($latest[$plugin] ?? null, $latest[$baseId] ?? null, $row[$plugin], $row[$baseId])) {
                return false;
            }
        }

        return $this->samePackage($latest['package'] ?? null, $row['package']);
    }

    /**
     * Reads a stored boolean the way PostgreSQL may return it.
     */
    private function storedFlag(mixed $value): bool
    {
        return in_array($value, [true, 1, 't', '1', 'true'], true);
    }

    /**
     * Compares one stored plugin and local FormID with the validated pair.
     */
    private function sameForm(mixed $plugin, mixed $baseId, mixed $expectedPlugin, mixed $expectedBaseId): bool
    {
        return $this->sameText($plugin, $expectedPlugin) && $this->sameText($baseId, $expectedBaseId);
    }

    /**
     * Compares two optional texts, ignoring case only when both are present.
     */
    private function sameText(mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return $left === $right;
        }

        return is_string($left) && is_string($right) && strcasecmp($left, $right) === 0;
    }

    /**
     * Compares the stored package with the validated one, field by field.
     *
     * @param ?array<string, mixed> $decoded
     */
    private function samePackage(mixed $stored, ?array $decoded): bool
    {
        if ($decoded === null) {
            return $stored === null;
        }
        if (!is_array($stored)) {
            return false;
        }
        foreach (['plugin', 'baseid', 'target_plugin', 'target_baseid'] as $field) {
            if (!$this->sameText($stored[$field] ?? null, $decoded[$field] ?? null)) {
                return false;
            }
        }
        $procedure = $stored['procedure'] ?? null;
        $expected = $decoded['procedure'] ?? null;
        if ($procedure === null || $expected === null) {
            return $procedure === $expected;
        }

        return is_string($procedure) && $procedure === $expected;
    }

    /**
     * Returns a conflict answer whose only field is a stable error code.
     *
     * @return array{status: int, body: array{error: string}}
     */
    private function conflict(string $error): array
    {
        return ['status' => 409, 'body' => ['error' => $error]];
    }

    /**
     * Calls the game through the injected call, or through notify-server.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callGame(string $method, array $params, int $timeoutMs): array
    {
        if ($this->callGame !== null) {
            return ($this->callGame)($method, $params, $timeoutMs);
        }

        return GameRpcClient::fromConfig(require self::CONFIG_FILE)->call($method, $params, $timeoutMs);
    }

    /**
     * Returns the injected manager or the application's.
     */
    private function manager(): BglManager
    {
        return $this->manager ?? BglManager::createDefault();
    }

    /**
     * Returns the resolver that tells which actor a sample rid belongs to.
     */
    private function references(): RuntimeReferenceResolver
    {
        return $this->references ??= RuntimeReferenceResolver::createDefault();
    }
}
