<?php

/**
 * Applies the hand-kept vanilla quest rules to the quest line the decision model picked.
 *
 * The rules come from core_vanilla_quest_rule. A line is refused when its own
 * quest is blocked by name or by quest type, when a quest whose stage it sets
 * is blocked by name (the request does not carry those quests' types), when it
 * sets a stage of any quest other than its own unless an allow_cross_quest
 * rule names that pair, and when it would set its own quest back to a stage
 * below the one the quest is at. In the allowlist scope (quest.vanilla.scope,
 * the default) a line is also refused unless an allow_quest, allow_plugin or
 * allow_quest_type rule names its own quest; block rules win over allow rules.
 * Plugins and editor IDs compare without regard to case, as the game does.
 * Nothing here reads the database.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

final class VanillaQuestRules
{
    public const BLOCKED_QUEST = 'blocked_quest';
    public const BLOCKED_QUEST_TYPE = 'blocked_quest_type';
    public const CROSS_QUEST = 'cross_quest';
    public const NOT_ALLOWED = 'not_allowed';
    public const STAGE_REGRESS = 'stage_regress';

    // quest.vanilla.scope: only allowed quests, or every quest no block rule names.
    public const SCOPE_ALLOWLIST = 'allowlist';
    public const SCOPE_ALL = 'all';

    /**
     * Keeps the rules as read.
     *
     * @param list<array{rule_kind: string, quest_plugin: ?string, quest_editor_id: ?string, quest_type: ?string,
     *     target_plugin: ?string, target_editor_id: ?string}> $rules
     * @param string $scope SCOPE_ALLOWLIST or SCOPE_ALL; anything else reads as the allowlist.
     */
    public function __construct(private readonly array $rules, private readonly string $scope = self::SCOPE_ALL)
    {
    }

    /**
     * Returns why the option may not run, or null when the rules allow it.
     *
     * @param array<string, mixed> $option An option as VanillaQuestDecisionRequest checked it.
     */
    public function refusal(array $option): ?string
    {
        $quest = $option['quest'];
        if ($this->blocksType($quest['type'])) {
            return self::BLOCKED_QUEST_TYPE;
        }
        if ($this->blocksQuest($quest)) {
            return self::BLOCKED_QUEST;
        }
        foreach ($option['sets_stages'] as $set) {
            $target = $set['quest'];
            if ($this->blocksQuest($target)) {
                return self::BLOCKED_QUEST;
            }
            if (!self::sameQuest($quest, $target) && !$this->allowsCrossQuest($quest, $target)) {
                return self::CROSS_QUEST;
            }
            // Vanilla dialogue moves its own quest forward; a line that would set it back is a mistake to leave to the menu.
            if (self::sameQuest($quest, $target) && is_int($set['stage']) && is_int($quest['stage'] ?? null) && $set['stage'] < $quest['stage']) {
                return self::STAGE_REGRESS;
            }
        }
        if ($this->scope !== self::SCOPE_ALL && !$this->allowsQuest($quest)) {
            return self::NOT_ALLOWED;
        }

        return null;
    }

    /**
     * Tells whether an allow rule names the quest itself, its plugin or its type.
     *
     * @param array{plugin: string, editor_id: string, type: string} $quest
     */
    private function allowsQuest(array $quest): bool
    {
        foreach ($this->rules as $rule) {
            $allowed = match ($rule['rule_kind']) {
                'allow_quest' => self::same($rule['quest_plugin'], $quest['plugin']) && self::same($rule['quest_editor_id'], $quest['editor_id']),
                'allow_plugin' => self::same($rule['quest_plugin'], $quest['plugin']),
                'allow_quest_type' => $rule['quest_type'] === $quest['type'],
                default => false,
            };
            if ($allowed) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether a block_quest_type rule names this quest type.
     */
    private function blocksType(string $type): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule['rule_kind'] === 'block_quest_type' && $rule['quest_type'] === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether a block_quest rule names this quest.
     *
     * @param array{plugin: string, editor_id: string} $quest
     */
    private function blocksQuest(array $quest): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule['rule_kind'] === 'block_quest'
                && self::same($rule['quest_plugin'], $quest['plugin']) && self::same($rule['quest_editor_id'], $quest['editor_id'])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether an allow_cross_quest rule lets a line of $source set a stage of $target.
     *
     * @param array{plugin: string, editor_id: string} $source
     * @param array{plugin: string, editor_id: string} $target
     */
    private function allowsCrossQuest(array $source, array $target): bool
    {
        foreach ($this->rules as $rule) {
            if ($rule['rule_kind'] === 'allow_cross_quest'
                && self::same($rule['quest_plugin'], $source['plugin']) && self::same($rule['quest_editor_id'], $source['editor_id'])
                && self::same($rule['target_plugin'], $target['plugin'])
                && ($rule['target_editor_id'] === null || self::same($rule['target_editor_id'], $target['editor_id']))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether two quest keys name the same quest: the same plugin and local form ID.
     *
     * @param array{plugin: string, form_id: string} $first
     * @param array{plugin: string, form_id: string} $second
     */
    private static function sameQuest(array $first, array $second): bool
    {
        return strcasecmp($first['plugin'], $second['plugin']) === 0 && $first['form_id'] === $second['form_id'];
    }

    /**
     * Compares a rule value with a game value without regard to case; an empty rule value matches nothing.
     */
    private static function same(?string $ruleValue, string $value): bool
    {
        return $ruleValue !== null && strcasecmp($ruleValue, $value) === 0;
    }
}
