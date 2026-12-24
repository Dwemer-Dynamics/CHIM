<?php

/**
 * core()->actions(): reads and changes the user's settings of NPC actions: field overrides (such as enabled and
 * description) and offer rules (policy).
 *
 * Changes go through the same store and checks as the Actions page. Uninstalling the plugin puts back an action's
 * overrides and rules from before its first change, unless someone changed them since.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\PluginManager\PluginChanges;
use InvalidArgumentException;

final class ActionEditor
{
    private const MAX_REASON_LENGTH = 200;
    // core_plugin_change.kind of an action change; the target is "<owner>/<action id>".
    private const CHANGE_KIND = 'action';

    /**
     * Keeps the plugin the changes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns one action's stored overrides and rules, and the revision they share; empty when the user changed nothing.
     *
     * @return array{revision: int, overrides: array<string, mixed>, policy: array<string, mixed>}
     */
    public function get(string $owner, string $actionId): array
    {
        Database::boot();

        return self::state($owner, $actionId);
    }

    /**
     * Sets field overrides of one action (such as enabled or description) and clears the fields in $reset.
     *
     * @param array<string, mixed> $set
     * @param list<string> $reset
     * @return array{revision: int, overrides: array<string, mixed>, policy: array<string, mixed>}
     * @throws InvalidArgumentException When the action or a field is not editable, a value is refused, or the reason is
     *         empty or too long.
     */
    public function set(string $owner, string $actionId, array $set, array $reset, string $reason): array
    {
        self::checkReason($reason);
        Database::boot();
        $before = self::state($owner, $actionId);
        self::applyOverrides($owner, $actionId, $before['revision'], $set, $reset);

        return $this->recorded($owner, $actionId, $before, $reason);
    }

    /**
     * Replaces one action's offer rules; [] clears them.
     *
     * @param array<string, mixed> $policy
     * @return array{revision: int, overrides: array<string, mixed>, policy: array<string, mixed>}
     * @throws InvalidArgumentException When the action has no editable rules, a rule is refused, or the reason is empty
     *         or too long.
     */
    public function setPolicy(string $owner, string $actionId, array $policy, string $reason): array
    {
        self::checkReason($reason);
        Database::boot();
        $before = self::state($owner, $actionId);
        self::applyPolicy($owner, $actionId, $before['revision'], $policy);

        return $this->recorded($owner, $actionId, $before, $reason);
    }

    /**
     * Puts back the actions a plugin changed, each whose overrides and rules still hold the plugin's, and forgets them.
     *
     * @internal Run by PluginManager::uninstall().
     */
    public static function undoAll(string $pluginId): void
    {
        PluginChanges::undoAll($pluginId, self::CHANGE_KIND,
            static function (string $target): array {
                [$owner, $actionId] = explode('/', $target, 2);
                $state = self::state($owner, $actionId);

                return ['overrides' => $state['overrides'], 'policy' => $state['policy']];
            },
            static function (string $target, mixed $original): void {
                [$owner, $actionId] = explode('/', $target, 2);
                $state = self::state($owner, $actionId);
                $overrides = is_array($original['overrides'] ?? null) ? $original['overrides'] : [];
                $policy = is_array($original['policy'] ?? null) ? $original['policy'] : [];
                $revision = self::applyOverrides($owner, $actionId, $state['revision'], $overrides,
                    array_values(array_diff(array_keys($state['overrides']), array_keys($overrides))));
                if ($policy !== $state['policy']) {
                    self::applyPolicy($owner, $actionId, $revision, $policy);
                }
            });
    }

    /**
     * Records the action's overrides and rules from before and after one change, writes the log line, and returns the
     * state now stored.
     *
     * @param array{revision: int, overrides: array<string, mixed>, policy: array<string, mixed>} $before
     * @return array{revision: int, overrides: array<string, mixed>, policy: array<string, mixed>}
     */
    private function recorded(string $owner, string $actionId, array $before, string $reason): array
    {
        $after = self::state($owner, $actionId);
        if ($after['revision'] !== $before['revision']) {
            PluginChanges::record($this->pluginId, self::CHANGE_KIND, $owner . '/' . $actionId,
                ['overrides' => $before['overrides'], 'policy' => $before['policy']], ['overrides' => $after['overrides'], 'policy' => $after['policy']]);
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Action {$owner}/{$actionId} changed: " . trim($reason));
        }

        return $after;
    }

    /**
     * Applies field overrides at the expected revision and returns the revision after it.
     *
     * @param array<string, mixed> $set
     * @param list<string> $reset
     * @throws InvalidArgumentException When the store refuses the change or the action changed meanwhile.
     */
    private static function applyOverrides(string $owner, string $actionId, int $revision, array $set, array $reset): int
    {
        if ($set === [] && $reset === []) {
            return $revision;
        }
        $answer = ActionMetadataDAO::apply([['owner' => $owner, 'id' => $actionId, 'expected_revision' => $revision,
            'reset_action' => false, 'set' => $set, 'reset' => $reset]]);
        if (($answer['outcome'] ?? null) !== ActionMetadataDAO::ACCEPTED) {
            throw new InvalidArgumentException("The overrides of action {$owner}/{$actionId} were not saved (" . ($answer['outcome'] ?? 'refused') . ').');
        }

        return self::state($owner, $actionId)['revision'];
    }

    /**
     * Replaces the offer rules at the expected revision, after the Actions page's checks.
     *
     * @param array<string, mixed> $policy
     * @throws InvalidArgumentException When a rule is refused or the action changed meanwhile.
     */
    private static function applyPolicy(string $owner, string $actionId, int $revision, array $policy): void
    {
        $answer = ActionMetadataDAO::applyPolicy($owner, $actionId, $revision, ActionEligibility::normalize($actionId, $policy));
        if (($answer['outcome'] ?? null) !== ActionMetadataDAO::ACCEPTED) {
            throw new InvalidArgumentException("The rules of action {$owner}/{$actionId} were not saved (" . ($answer['outcome'] ?? 'refused') . ').');
        }
    }

    /**
     * Returns one action's stored overrides, rules and revision; revision 0 and empty values when it has no row.
     *
     * @return array{revision: int, overrides: array<string, mixed>, policy: array<string, mixed>}
     */
    private static function state(string $owner, string $actionId): array
    {
        foreach (ActionMetadataDAO::readRows() as $row) {
            if ($row['owner'] === $owner && $row['id'] === $actionId) {
                $policy = ActionMetadataDAO::readPolicy($owner, $actionId);

                return ['revision' => $row['revision'], 'overrides' => is_array($row['overrides']) ? $row['overrides'] : [],
                    'policy' => is_array($policy) ? $policy : []];
            }
        }

        return ['revision' => 0, 'overrides' => [], 'policy' => []];
    }

    /**
     * Refuses an empty or too long reason.
     */
    private static function checkReason(string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Give a reason of 1 to ' . self::MAX_REASON_LENGTH . ' characters.');
        }
    }
}
