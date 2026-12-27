<?php

/**
 * Tells whether an NPC is drunk at a game moment, read from the drinks the game reported for it.
 *
 * The game reports every drink an NPC takes through CHIM (the consume action, or a drink the
 * player hands over) as its consume_item action. An NPC gets drunk when enough alcoholic drinks
 * fall within the drinking window, and stays drunk for the set game hours after its last drink;
 * a drink taken while drunk keeps it drunk longer. A death or a return from the dead after that
 * drink sobers it. Nothing else is stored, so a save rollback takes the state back with the events.
 *
 * A drink is alcohol when its tags hold "alcohol": the Items page tags when it has any, else the
 * tags the shipped item catalog gives it. A drink the catalog does not know and nobody tagged is
 * alcohol when its name holds a word such as mead or wine.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\ItemDescriptionDAO;
use Chim\Core\Entities\System\ItemDescription;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final class DrunkState
{
    // The item tag that marks a drink as alcohol, in the shipped catalog or on the Items page.
    public const TAG = 'alcohol';
    // The newest drinks read; an NPC that drank more within a day is drunk either way.
    private const MAX_EVENTS = 40;
    // Game hours of drinks read before the window: a longer bout kept topped up still counts from its start.
    private const LOOKBACK_HOURS = 24;
    // Whole words that mark a drink the item catalog does not know, such as a modded "Honey Mead".
    private const NAME_PATTERN = '/\b(ale|beer|mead|wine|bloodwine|brandy|cider|flin|matze|rum|shein|sujamma)\b/iu';

    /**
     * Returns the game hours the NPC stays drunk after $gamets, or null when it is sober or the feature is off for it.
     */
    public static function hoursLeft(string $playthroughId, int $characterId, int $gamets): ?float
    {
        $config = new ConfigManager();
        if (!$config->isOn(ConfigManager::NPC_DRUNK_ENABLED, $characterId)) {
            return null;
        }
        $needed = (int) $config->getForCharacter(ConfigManager::NPC_DRUNK_DRINKS, $characterId);
        $window = (int) $config->getForCharacter(ConfigManager::NPC_DRUNK_WINDOW_HOURS, $characterId) * WorldManager::GAMETS_PER_HOUR;
        $duration = (int) $config->getForCharacter(ConfigManager::NPC_DRUNK_DURATION_HOURS, $characterId) * WorldManager::GAMETS_PER_HOUR;
        $since = $gamets - (self::LOOKBACK_HOURS * WorldManager::GAMETS_PER_HOUR) - $window;
        $drinks = array_reverse(self::alcoholicDrinks(
            ContextEventDAO::findNpcConsumeEvents($playthroughId, $characterId, $since, $gamets, self::MAX_EVENTS)
        ));

        // Oldest first: a drink that fills the window starts a bout, and every drink during a bout extends it.
        $until = null;
        $last = null;
        foreach ($drinks as $index => $drink) {
            $inWindow = count(array_filter(
                array_slice($drinks, 0, $index + 1),
                static fn (array $earlier): bool => $earlier['gamets'] >= $drink['gamets'] - $window
            ));
            if ($inWindow >= $needed || ($until !== null && $drink['gamets'] <= $until)) {
                $until = $drink['gamets'] + $duration;
                $last = $drink;
            }
        }
        if ($until === null || $last === null || $gamets > $until
            || ContextEventDAO::lifeChangeAfter($playthroughId, $characterId, $last['id'], $last['gamets'], $gamets) !== null) {
            return null;
        }

        return ($until - $gamets) / WorldManager::GAMETS_PER_HOUR;
    }

    /** What a drunk NPC is told about itself, unless the Prompts Manager wording npc_drunk replaces it. */
    public const DEFAULT_DESCRIPTION = 'You have had too much to drink and you are drunk. Talk and act like it: loose, too loud or too friendly, '
        . 'quick to overshare, losing your thread, your guard down. Slur a word now and then, but keep your words readable. '
        . 'It wears off in a few hours.';

    /** The reminder that ends a drunk NPC's dialogue turn, unless the Prompts Manager wording npc_drunk_turn replaces it. */
    public const DEFAULT_TURN_REMINDER = '{{npc}} is drunk right now: write the line the way a drunk {{npc}} would say it.';

    /** Writes what a drunk NPC is told about itself: the npc_drunk wording, edited in the Prompts Manager. */
    public static function describe(): string
    {
        return PromptWording::owned('npc_drunk');
    }

    /**
     * Keeps the drinks that are alcohol, in the order given.
     *
     * The tags of all their items are read in one query.
     *
     * @param list<array{id: int, gamets: int, payload: array<string, mixed>}> $events
     * @return list<array{id: int, gamets: int, payload: array<string, mixed>}>
     */
    private static function alcoholicDrinks(array $events): array
    {
        $keys = [];
        foreach ($events as $event) {
            $key = self::itemKey($event['payload']);
            if ($key !== null) {
                $keys[$key['plugin'] . '|' . $key['baseid']] = $key;
            }
        }
        $tags = ItemDescriptionDAO::findTags(array_values($keys));

        return array_values(array_filter($events, static function (array $event) use ($tags): bool {
            $key = self::itemKey($event['payload']);
            $known = $key === null ? null : ($tags[$key['plugin'] . '|' . $key['baseid']] ?? null);
            $custom = trim((string) ($known['custom'] ?? ''));
            if ($custom !== '') {
                return self::hasTag($custom);
            }
            if (($known['factory'] ?? null) !== null) {
                return self::hasTag($known['factory']);
            }
            $name = $event['payload']['item_name'] ?? null;

            return is_string($name) && preg_match(self::NAME_PATTERN, $name) === 1;
        }));
    }

    /** Tells whether pipe-, comma- or space-separated tags hold "alcohol", in any case. */
    private static function hasTag(string $tags): bool
    {
        return in_array(self::TAG, preg_split('/[\s,;|]+/', strtolower(trim($tags))) ?: [], true);
    }

    /**
     * Returns the item catalog key of a drink event's item, or null when the game sent no usable base and plugin.
     *
     * @param array<string, mixed> $payload
     * @return array{plugin: string, baseid: string}|null
     */
    private static function itemKey(array $payload): ?array
    {
        $base = RuntimeId::tryParse($payload['base_rid'] ?? null);
        if ($base === null || $base->isRuntime() || !is_string($payload['base_plugin'] ?? null)) {
            return null;
        }
        try {
            return ItemDescription::canonicalKey($payload['base_plugin'], $base->localFormId());
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
