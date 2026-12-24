<?php

/**
 * Checks whether the game is running and whether a scheduled NPC is away from the player.
 *
 * A run reads the NPC's inventory and merchants from the game and may ask it to move goods; while the
 * game is paused those calls time out, so the run would spend an LLM call on half its inputs. The
 * game's game.state call answers paused while a pausing menu is open, and it runs on the game thread,
 * so it times out while the system pauses the game (the window lost focus): both count as paused, as
 * does a game that is not connected, not in a loaded save, or busy (it then refuses every call of the
 * round: the item lookups, inventories and moves would fail). A game whose chim.dll or notify-server
 * does not know game.state yet counts as running, the behaviour before this check.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameDeadlineExceededException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Closure;

final class BglGameState
{
    public const METHOD = 'game.state';
    // Same bound as BglPositionRpc::MAX_ACTORS in the game. Never check just part of an NPC.
    private const MAX_ACTORS = 20;
    // Long enough for a running game to answer between frames, short enough not to hold the worker.
    private const TIMEOUT_MS = 2000;
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    /**
     * Uses the given game call, or else notify-server.
     *
     * @param (Closure(string, array<string, mixed>, int): array<string, mixed>)|null $callGame
     */
    public function __construct(private readonly ?Closure $callGame = null)
    {
    }

    /**
     * A scheduled thought needs a live answer for every reference belonging to the NPC.
     * A partial reply, an absent actor or a lost connection leaves the slot open.
     *
     * @param list<array{plugin: string, refid: string}> $actors
     */
    public function isAway(array $actors): bool {
        if ($actors === [] || count($actors) > self::MAX_ACTORS) {
            return false;
        }
        $references = array_map(static fn (array $actor): array => $actor['plugin'] === ''
            ? ['rid' => $actor['refid']] : $actor, $actors);
        $params = ['actors' => $references, 'roster' => true];
        try {
            $answer = $this->callGame !== null
                ? ($this->callGame)('bgl.position.get', $params, self::TIMEOUT_MS)
                : GameRpcClient::fromConfig(require self::CONFIG_FILE)->call('bgl.position.get', $params, self::TIMEOUT_MS);
        } catch (GameRpcException) {
            return false;
        }
        $samples = $answer['samples'] ?? null;
        if (($answer['missing'] ?? null) !== [] || !is_array($samples) || !array_is_list($samples) || count($samples) !== count($actors)) {
            return false;
        }
        foreach ($samples as $sample) {
            if (($sample['loaded'] ?? null) !== false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns why Background Life should wait now ("paused", "not running"), or null when the game is running.
     */
    public function waitReason(): ?string
    {
        try {
            $answer = $this->callGame !== null
                ? ($this->callGame)(self::METHOD, [], self::TIMEOUT_MS)
                : GameRpcClient::fromConfig(require self::CONFIG_FILE)->call(self::METHOD, [], self::TIMEOUT_MS);
        } catch (GameTimeoutException | GameDeadlineExceededException) {
            return 'the game is paused (it did not answer)';
        } catch (GameNotConnectedException) {
            return 'the game is not running';
        } catch (GameCallFailedException $exception) {
            // An older chim.dll does not know the call: keep running as before. A busy game refuses every call of the round.
            return match ($exception->errorCode) {
                'not_in_game' => 'the game is in the main menu or loading',
                'busy' => 'the game is paused (its call queue is full)',
                default => null,
            };
        } catch (GameRpcException) {
            // notify-server refusing the method (not restarted after an update) is a setup gap, not a paused game.
            return null;
        }

        return ($answer['paused'] ?? false) === true ? 'the game is paused (a menu is open)' : null;
    }
}
