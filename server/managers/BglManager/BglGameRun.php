<?php

/**
 * Queues a Run now from the game's own Background Life page, for one roster NPC of the load the server follows.
 *
 * The game names the NPC by its character ID or by one of its actor
 * references. The run itself is BglManager::requestRun(), the same queue the
 * web page's Run now uses; the bgl-life worker carries it out on its next
 * pass. Before queuing, the request is answered without a write when the NPC
 * is not on the roster, a Run now already waits, Background Life's model
 * requests are paused (bgl.llm_enabled) or this hour's budget
 * (bgl.budget.calls_per_hour) is used up. The task is written only while the
 * named playthrough is active and its load session is the named one, checked
 * under the active-playthrough lock, so a save or load cannot let it through.
 * No model is called here.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\BglTask;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Workers\BglLife\BglLifeWorker;
use DomainException;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class BglGameRun
{
    public const TYPE = 'bgl.game.run';

    // The type, two UUIDs and a character ID or an actor reference fit well within this.
    public const MAX_BODY_BYTES = 512;

    public const QUEUED = 'queued';
    public const ALREADY_PENDING = 'already_pending';
    public const NOT_ON_ROSTER = 'not_on_roster';
    public const MODEL_REQUESTS_OFF = 'model_requests_off';
    public const BUDGET = 'budget';
    // The playthrough has no game time yet, so a run has no moment to run at (BglManager::requestRun()).
    public const NO_GAME_TIME = 'no_game_time';

    private const KEYS = ['type', 'playthrough_id', 'session_id'];
    private const PLUGIN_PATTERN = '/\A[^\x00-\x1F\x7F]{0,255}\z/u';
    private const REFID_PATTERN = '/\A[0-9A-Fa-f]{1,8}\z/';

    // Returned by the locked write when the session changed before it.
    private const INACTIVE = 'inactive';

    /**
     * Uses the given Background Life manager and settings.
     */
    public function __construct(private readonly BglManager $manager, private readonly ConfigManager $config)
    {
    }

    /**
     * Creates the queue on the shared database set up by Database::boot().
     */
    public static function createDefault(): self
    {
        return new self(BglManager::createDefault(), new ConfigManager());
    }

    /**
     * Reads one raw JSON body into the load and NPC it names, or refuses it.
     *
     * The body has type, playthrough_id and session_id, and exactly one of
     * character_id (a positive integer) or actor ({"plugin", "refid"}, as the
     * roster read lists them). Anything else is refused; the refusal never
     * repeats a sent value.
     *
     * @return array{playthrough_id: string, session_id: string, character_id: ?int, actor: ?array{plugin: string, refid: string}}
     * @throws InvalidArgumentException When the body is not an exact request.
     */
    public static function parseRequest(string $body): array
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('bad_request');
        }
        try {
            $decoded = json_decode($body, false, 3, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('bad_request', 0, $exception);
        }
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('bad_request');
        }
        $fields = get_object_vars($decoded);
        $keys = array_keys($fields);
        $target = array_values(array_diff($keys, self::KEYS));
        if (array_diff(self::KEYS, $keys) !== [] || count($target) !== 1 || !in_array($target[0], ['character_id', 'actor'], true)
            || $fields['type'] !== self::TYPE) {
            throw new InvalidArgumentException('bad_request');
        }
        foreach (['playthrough_id', 'session_id'] as $key) {
            if (!is_string($fields[$key]) || preg_match(BglGameRoster::UUID_PATTERN, $fields[$key]) !== 1) {
                throw new InvalidArgumentException('bad_request');
            }
        }
        $load = ['playthrough_id' => $fields['playthrough_id'], 'session_id' => $fields['session_id'], 'character_id' => null, 'actor' => null];
        if ($target[0] === 'character_id') {
            if (!is_int($fields['character_id']) || $fields['character_id'] < 1 || $fields['character_id'] > 2147483647) {
                throw new InvalidArgumentException('bad_request');
            }
            $load['character_id'] = $fields['character_id'];

            return $load;
        }
        $actor = $fields['actor'];
        $actorFields = $actor instanceof stdClass ? get_object_vars($actor) : null;
        $actorKeys = $actorFields === null ? [] : array_keys($actorFields);
        sort($actorKeys);
        if ($actorKeys !== ['plugin', 'refid']
            || !is_string($actorFields['plugin']) || preg_match(self::PLUGIN_PATTERN, $actorFields['plugin']) !== 1
            || !is_string($actorFields['refid']) || preg_match(self::REFID_PATTERN, $actorFields['refid']) !== 1) {
            throw new InvalidArgumentException('bad_request');
        }
        $load['actor'] = ['plugin' => $actorFields['plugin'], 'refid' => $actorFields['refid']];

        return $load;
    }

    /**
     * Queues a Run now for the NPC, or says why not; null when the load is not (or no longer) the one the server follows.
     *
     * @param array{plugin: string, refid: string}|null $actor Used when $characterId is null.
     * @return array{type: string, playthrough_id: string, session_id: string, character_id: ?int, outcome: string}|null
     */
    public function run(string $playthroughId, string $sessionId, ?int $characterId, ?array $actor): ?array
    {
        if (!BglGameRoster::isActive($playthroughId, $sessionId)) {
            return null;
        }
        $characterId ??= $actor === null ? null : self::characterOf($actor['plugin'], $actor['refid']);
        $answer = static fn (string $outcome): array => ['type' => self::TYPE, 'playthrough_id' => $playthroughId,
            'session_id' => $sessionId, 'character_id' => $characterId, 'outcome' => $outcome];
        if ($characterId === null || !in_array($characterId, array_column(BglPosition::findRoster(), 'character_id'), true)) {
            return $answer(self::NOT_ON_ROSTER);
        }
        if (in_array($characterId, array_column(BglTask::findPendingManualRuns($playthroughId), 'character_id'), true)) {
            return $answer(self::ALREADY_PENDING);
        }
        // The worker's own checks: a queued run would wait for either of them.
        if (BglLifeWorker::requestsPaused()) {
            return $answer(self::MODEL_REQUESTS_OFF);
        }
        if (BglLifeWorker::budgetRemaining($this->config) <= 0) {
            return $answer(self::BUDGET);
        }
        try {
            $locked = Playthrough::withActivePlaythrough($playthroughId, function () use ($playthroughId, $sessionId, $characterId): array|string {
                if (!Playthrough::companionCommentSessionMatches($playthroughId, $sessionId)) {
                    return self::INACTIVE;
                }

                return $this->manager->requestRun($playthroughId, $characterId);
            });
        } catch (DomainException $exception) {
            return match ($exception->getMessage()) {
                'not_on_roster' => $answer(self::NOT_ON_ROSTER),
                'no_game_time' => $answer(self::NO_GAME_TIME),
                default => throw $exception,
            };
        }
        if ($locked['outcome'] !== Playthrough::ACCEPTED || !is_array($locked['result'] ?? null)) {
            return null;
        }

        return $answer($locked['result']['created'] ? self::QUEUED : self::ALREADY_PENDING);
    }

    /**
     * Returns the character of one actor reference as the roster read lists it, or null when it is not registered or names more than one NPC.
     */
    private static function characterOf(string $plugin, string $refId): ?int
    {
        $actors = NpcActor::findByPluginAndRefId($plugin, $refId);

        return count($actors) === 1 ? reset($actors)->getCharacterId() : null;
    }
}
