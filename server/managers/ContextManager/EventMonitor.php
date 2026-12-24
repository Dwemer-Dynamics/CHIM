<?php

/**
 * Tells, for each recorded event the Events page lists, whether prompts are offered it, and why not when they are not.
 *
 * Everything is worked out from what the server already has: the stored row,
 * the event type registry, the global include switches and the newest game
 * time of the playthrough. Nothing is written and no second log is kept, so
 * an event the server refused, or a plugin dropped, is not here: it was
 * never stored.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;

final class EventMonitor
{
    // The event is stored and prompts are offered it.
    public const STORED = 'stored';
    // The event is stored, but something keeps it out of prompts.
    public const FILTERED = 'filtered';
    // The event is stored, but its lifetime has ended.
    public const EXPIRED = 'expired';

    private const OFFERED_TO = [
        EventTypeDefinition::VISIBLE_PRESENT => 'Offered to the NPCs that were present.',
        EventTypeDefinition::VISIBLE_PRESENT_OR_PARTY => 'Offered to the NPCs that took part and to the party.',
        EventTypeDefinition::VISIBLE_EVERYONE => 'Offered to every NPC.',
        EventTypeDefinition::VISIBLE_OWN_NPC => 'Offered only to the NPC it belongs to.',
    ];

    /** @var array<string, bool> Global switch values already read for this page. */
    private array $switches = [];

    /**
     * Uses the given registry and settings; tests pass their own.
     */
    public function __construct(private readonly EventTypeRegistry $registry, private readonly ConfigManager $config)
    {
    }

    /**
     * Creates the monitor of this server.
     */
    public static function createDefault(): self
    {
        return new self(EventTypeRegistry::createDefault(), new ConfigManager());
    }

    /**
     * Returns the status of each listed event, in the order given.
     *
     * "Now" is the newest game time recorded in the event's playthrough: the
     * server has no other clock for the game. Without it nothing counts as
     * expired.
     *
     * @param list<array<string, mixed>> $items Events as the edit API lists them, keyed by column name.
     * @param array<string, int> $latestGamets Playthrough ID => the game time of its newest event.
     * @return list<array{state: string, reason: string}>
     */
    public function statuses(array $items, array $latestGamets): array
    {
        return array_map(
            fn (array $item): array => $this->statusOf($item, $latestGamets[(string) ($item['playthrough_id'] ?? '')] ?? null),
            $items
        );
    }

    /**
     * Works out one event's status: the first reason that keeps it out of prompts, else that it is offered.
     *
     * @param array<string, mixed> $item
     * @return array{state: string, reason: string}
     */
    private function statusOf(array $item, ?int $now): array
    {
        $type = (string) ($item['event_type'] ?? '');
        $dialogueStatus = $item['dialogue_status'] ?? null;
        if ($dialogueStatus === DialogueStatus::Cancelled->value) {
            return self::status(self::FILTERED, 'The line was cancelled before it was spoken.');
        }
        if ($dialogueStatus === DialogueStatus::Pending->value) {
            return self::status(self::FILTERED, 'The line waits for the game to report it was spoken; until then only its own conversation uses it.');
        }

        $definition = $this->registry->find($type);
        if ($definition === null) {
            return self::status(self::FILTERED, EventTypeRegistry::isPluginTypeName($type)
                ? 'Its plugin is not enabled, or no longer declares this type.'
                : 'The server does not know this event type.');
        }
        if ($definition->visibleTo === EventTypeDefinition::VISIBLE_NEVER) {
            return self::status(self::FILTERED, $definition->pluginId === null
                ? 'Kept for the server\'s own bookkeeping; it is never part of a history.'
                : 'Its plugin declared it as not visible to NPCs.');
        }

        $expires = is_int($item['expires_gamets'] ?? null) ? $item['expires_gamets'] : null;
        if ($expires !== null && $now !== null && $expires <= $now) {
            return self::status(self::EXPIRED, 'Its lifetime ended on ' . self::moment($expires) . '.');
        }
        $switchedOff = $this->switchedOff($definition);
        if ($switchedOff !== null) {
            return self::status(self::FILTERED, $switchedOff);
        }

        $reason = self::OFFERED_TO[$definition->visibleTo];
        if ($expires !== null) {
            $reason .= ' It expires on ' . self::moment($expires) . '.';
        }
        $unresolved = $item['context_metadata']['unresolved_references'] ?? [];
        if (is_array($unresolved) && $unresolved !== []) {
            $reason .= ' ' . count($unresolved) . ' reference(s) are not registered yet.';
        }

        return self::status(self::STORED, $reason);
    }

    /**
     * Says which switch keeps the type out of prompts, or returns null when its switch is on or it has none.
     *
     * A core switch is read at the global level only, because the page lists
     * events, not one NPC's history; a profile or an NPC may set it otherwise.
     */
    private function switchedOff(EventTypeDefinition $definition): ?string
    {
        if ($definition->includeSwitch === null) {
            return null;
        }
        if ($definition->pluginId !== null) {
            return $definition->included ? null
                : "The setting {$definition->includeSwitch} of the plugin {$definition->pluginId} is off.";
        }
        $this->switches[$definition->includeSwitch] ??= $this->config->isOn($definition->includeSwitch);

        return $this->switches[$definition->includeSwitch] ? null
            : "The switch {$definition->includeSwitch} is off globally; a profile or an NPC may still turn it on.";
    }

    /**
     * Writes a game time as the game's date and time of day.
     */
    private static function moment(int $gamets): string
    {
        $clock = WorldManager::clock($gamets);

        return "{$clock['date']}, {$clock['time']}";
    }

    /**
     * Builds one status.
     *
     * @return array{state: string, reason: string}
     */
    private static function status(string $state, string $reason): array
    {
        return ['state' => $state, 'reason' => $reason];
    }
}
