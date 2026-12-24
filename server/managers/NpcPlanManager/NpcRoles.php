<?php

/**
 * Role actors: {"role": "innkeeper"} wherever a script names the NPC who acts or an actor value, and as the argument
 * or default of an actor parameter. It stands for the nearest NPC with that role around the player when the script
 * starts, so one trigger ("when I enter any inn, its innkeeper greets me") works in every place.
 *
 * Saving a script and adding a trigger accept a role without asking the game (NpcScriptValidator takes it as a
 * placeholder). NpcScripts::run puts the NPC in before it checks the program: it asks the game who is near the
 * player (bgl.nearby.get, the same interior cell or ROLE_RADIUS outdoors) and takes the nearest one whose actor class
 * or name gives the role (ActionEligibility::hasRole) or, for guard and merchant, whom the game flags as one. follower
 * is only the game's flag: the player's current follower (PlayerFollowers::isFollower), so with several the one nearest
 * the player acts. A person CHIM does not know yet is registered first. No one with the role near the player refuses
 * the run.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Core\Entities\System\Npc;
use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\BglManager\BglConversation;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use InvalidArgumentException;

final class NpcRoles
{
    public const ROLES = [ActionEligibility::ROLE_INNKEEPER, 'merchant', ActionEligibility::ROLE_GUARD, ActionEligibility::ROLE_TRAINER, 'follower'];
    // How far outdoors, in game units, an NPC counts as near the player; indoors the whole cell counts.
    public const ROLE_RADIUS = 4096;
    private const NEARBY_LIMIT = 40;
    private const TIMEOUT_MS = 3000;
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';

    /**
     * The role a value names when it is exactly {"role": name}, else null. An unknown role name is refused.
     */
    public static function of(mixed $value): ?string
    {
        if (!is_array($value) || array_keys($value) !== ['role']) {
            return null;
        }
        $role = is_string($value['role']) ? strtolower(trim($value['role'])) : '';
        if (!in_array($role, self::ROLES, true)) {
            throw new InvalidArgumentException('role must be one of ' . implode(', ', self::ROLES) . '.');
        }

        return $role;
    }

    /** How a role reads where a name would, as in "the innkeeper near the player" or "the player's follower". */
    public static function label(string $role): string
    {
        return $role === 'follower' ? "the player's follower" : "the {$role} near the player";
    }

    /**
     * $program with every {"role": name} replaced by the name of the nearest NPC with that role around the player.
     * The game is asked once, and only when the program holds a role; $game defaults to the application's client.
     *
     * @throws InvalidArgumentException When the game does not answer or no one with a role is near the player.
     */
    public static function resolve(mixed $program, ?GameRpcClient $game = null): mixed
    {
        $wanted = [];
        self::collect($program, $wanted);
        if ($wanted === []) {
            return $program;
        }
        $game ??= GameRpcClient::fromConfig(require self::CONFIG_FILE);
        $names = [];
        try {
            $answer = $game->call(BglConversation::NEARBY_METHOD, ['actor' => ['rid' => RuntimeId::PLAYER], 'radius' => self::ROLE_RADIUS,
                'limit' => self::NEARBY_LIMIT], self::TIMEOUT_MS);
            foreach (array_keys($wanted) as $role) {
                $names[$role] = self::nearest($role, is_array($answer['nearby'] ?? null) ? $answer['nearby'] : [], $game)
                    ?? throw new InvalidArgumentException($role === 'follower' ? 'The player has no follower nearby.' : 'No ' . $role . ' is near the player.');
            }
        } catch (GameRpcException) {
            throw new InvalidArgumentException('The game did not answer, so ' . self::label(array_key_first($wanted)) . ' could not be found.');
        }

        return self::replace($program, $names);
    }

    /**
     * Adds each role the program names to $wanted.
     *
     * @param array<string, true> $wanted
     */
    private static function collect(mixed $value, array &$wanted): void
    {
        if (!is_array($value)) {
            return;
        }
        $role = self::of($value);
        if ($role !== null) {
            $wanted[$role] = true;
            return;
        }
        foreach ($value as $item) {
            self::collect($item, $wanted);
        }
    }

    /**
     * The program with each role replaced by its NPC's name.
     *
     * @param array<string, string> $names
     */
    private static function replace(mixed $value, array $names): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $role = self::of($value);
        if ($role !== null) {
            return $names[$role];
        }

        return array_map(static fn (mixed $item): mixed => self::replace($item, $names), $value);
    }

    /**
     * The canonical name of the nearest person with the role, registering one CHIM does not know; null when none fits.
     *
     * @param list<mixed> $nearby bgl.nearby.get's people, nearest first.
     */
    private static function nearest(string $role, array $nearby, GameRpcClient $game): ?string
    {
        $references = RuntimeReferenceResolver::createDefault();
        foreach ($nearby as $entry) {
            if (!is_array($entry) || !is_string($entry['rid'] ?? null) || !is_string($entry['name'] ?? null)) {
                continue;
            }
            $resolved = $references->resolve(ActorReferenceResolver::REFERENCE_TYPE, $entry['rid']);
            $characterId = $resolved->isResolved() && is_int($resolved->stableId) ? $resolved->stableId : null;
            $seen = ['name' => $entry['name'], 'actor_class' => is_string($entry['class'] ?? null) ? $entry['class'] : null, 'tags' => []];
            $stored = $characterId === null ? null : ActionEligibility::subject($characterId);
            $fits = match ($role) {
                'merchant' => ($entry['merchant'] ?? false) === true,
                'follower' => ($entry['follower'] ?? false) === true,
                ActionEligibility::ROLE_GUARD => ($entry['guard'] ?? false) === true || ActionEligibility::hasRole($role, $seen, []),
                default => ActionEligibility::hasRole($role, $seen, []) || ($stored !== null && ActionEligibility::hasRole($role, $stored, [])),
            };
            if (!$fits) {
                continue;
            }
            if ($characterId === null) {
                $formId = $references->decode($entry['rid']);
                $characterId = $formId === null ? null : (new BglConversation(
                    static fn (string $method, array $params, int $timeout): array => $game->call($method, $params, $timeout)
                ))->register(['plugin' => $formId->plugin, 'refid' => $formId->baseId]);
            }
            $name = $characterId === null ? null : Npc::findByCharacterId($characterId)?->getCanonicalName();
            if ($name !== null) {
                return $name;
            }
        }

        return null;
    }
}
