<?php

/**
 * The vanilla quest rules and the one stored decision per played NPC reply (VanillaQuestDecisionDAO).
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\VanillaQuestDecisionDAO;

final class VanillaQuestDecisionLog
{
    public const ACCEPTED = VanillaQuestDecisionDAO::ACCEPTED;

    /**
     * Returns every hand-kept rule.
     *
     * @return list<array{rule_kind: string, quest_plugin: ?string, quest_editor_id: ?string, quest_type: ?string,
     *     target_plugin: ?string, target_editor_id: ?string}>
     */
    public static function rules(): array
    {
        return VanillaQuestDecisionDAO::rules();
    }

    /**
     * Counts the lines the game reported running for live decisions of the playthrough during the last hour.
     */
    public static function runsInLastHour(string $playthroughId): int
    {
        return VanillaQuestDecisionDAO::runsSince($playthroughId, 3600);
    }

    /**
     * Marks the reply's live run decision as run by the game, once, checking the timeline.
     *
     * @return array{outcome: string, marked?: bool, reason?: string}
     */
    public static function markRan(string $playthroughId, string $sessionId, int $messageId, string $actionId): array
    {
        return VanillaQuestDecisionDAO::markRan($playthroughId, $sessionId, $messageId, $actionId);
    }

    /**
     * Checks the timeline and returns any decision already stored for this reply.
     *
     * @return array{outcome: string, existing?: ?array<string, mixed>, reason?: string}
     */
    public static function preflight(string $playthroughId, string $sessionId, int $messageId): array
    {
        return VanillaQuestDecisionDAO::preflight($playthroughId, $sessionId, $messageId);
    }

    /**
     * Stores the decision unless one exists, checking the timeline again; returns the stored decision.
     *
     * @param array<string, mixed> $decision
     * @return array{outcome: string, decision?: array<string, mixed>, inserted?: bool, reason?: string}
     */
    public static function record(string $playthroughId, string $sessionId, int $messageId, array $decision): array
    {
        return VanillaQuestDecisionDAO::record($playthroughId, $sessionId, $messageId, $decision);
    }
}
