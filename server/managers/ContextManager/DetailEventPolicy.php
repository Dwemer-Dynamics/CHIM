<?php

/**
 * Tells the game which small gameplay events to send, from the global context.detail_events.* settings.
 *
 * Small gameplay events are the player.action and npc.action events of little
 * deeds: turning a puzzle pillar, praying at a shrine, crafting, eating. The
 * game reads this policy when it loads a save, through
 * GET /api/v1/context/detail-events, and checks it before it sends one of
 * them, so a switched-off event never leaves the game. Each key of EVENTS is
 * one switch, stored as context.detail_events.<key>; a switch may cover
 * several actions, such as speech for persuade, intimidate and bribe.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ConfigManager\ConfigManager;

final class DetailEventPolicy
{
    // The answer's type, which the game checks before it reads anything else.
    public const TYPE = 'context.detail_events';

    /**
     * Every switch and the actions the game sends under it.
     *
     * @var array<string, list<string>>
     */
    public const EVENTS = [
        'pull_lever' => ['pull_lever'],
        'rotate_pillar' => ['rotate_pillar'],
        'use_claw_door' => ['use_claw_door'],
        'pray_shrine' => ['pray_shrine'],
        'standing_stone' => ['standing_stone'],
        'press_button' => ['press_button'],
        'unlock_with_key' => ['unlock_with_key'],
        'location_discovered' => ['location_discovered'],
        'spell_learned' => ['spell_learned'],
        'disease_contracted' => ['disease_contracted'],
        'soul_trapped' => ['soul_trapped'],
        'craft_items' => ['craft_items'],
        'skill_increase' => ['skill_increase'],
        'consume_item' => ['consume_item'],
        'harvest' => ['harvest'],
        'speech' => ['persuade', 'intimidate', 'bribe'],
        'jail' => ['jailed', 'jail_escape'],
        'furniture' => ['use_furniture', 'leave_furniture'],
    ];

    /**
     * The policy as the game reads it: the master switch, each switch, and the numbers that shape the events.
     *
     * A switch stays on unless it is stored as false, so a missing or broken value never silences an event.
     *
     * @return array{type: string, enabled: bool, events: array<string, bool>, skill_step: int, consume_repeat_seconds: int, harvest_repeat_seconds: int}
     */
    public static function read(ConfigManager $config): array
    {
        $events = [];
        foreach (array_keys(self::EVENTS) as $key) {
            $events[$key] = $config->get(ConfigManager::CONTEXT_DETAIL_EVENTS_PREFIX . $key) !== false;
        }

        return [
            'type' => self::TYPE,
            'enabled' => $config->get(ConfigManager::CONTEXT_DETAIL_EVENTS_ENABLED) !== false,
            'events' => $events,
            'skill_step' => (int) $config->get(ConfigManager::CONTEXT_DETAIL_EVENTS_SKILL_STEP),
            'consume_repeat_seconds' => (int) $config->get(ConfigManager::CONTEXT_DETAIL_EVENTS_CONSUME_REPEAT),
            'harvest_repeat_seconds' => (int) $config->get(ConfigManager::CONTEXT_DETAIL_EVENTS_HARVEST_REPEAT),
        ];
    }
}
