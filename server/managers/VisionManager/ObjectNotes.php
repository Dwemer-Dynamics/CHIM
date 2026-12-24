<?php

/**
 * Short notes on what a seen object is for, so an NPC understands its surroundings and not only their names.
 *
 * A loose item takes the description stored for its base form on the Descriptions page (ItemDescription, authored text
 * first). Furniture, workstations, shrines and other fixtures take a built-in note matched on their game name. People
 * and doors get no note: their state and destination already say what matters. Notes are at most MAX_CHARS long.
 */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Chim\Core\Entities\System\ItemDescription;
use Throwable;

final class ObjectNotes
{
    public const MAX_CHARS = 140;

    /** Name fragment (lower case) => what the object is for. The first match wins, so longer fragments come first. */
    private const FIXTURES = [
        'arcane enchanter' => 'used to enchant weapons and armor',
        'alchemy lab' => 'used to brew potions and poisons',
        'blacksmith forge' => 'used to forge weapons and armor',
        'forge' => 'used to forge weapons and armor',
        'anvil' => 'used to forge weapons and armor',
        'workbench' => 'used to improve armor',
        'grindstone' => 'used to sharpen and improve weapons',
        'tanning rack' => 'used to turn hides into leather',
        'smelter' => 'used to smelt ore into ingots',
        'cooking pot' => 'used to cook meals',
        'cooking spit' => 'used to roast meat',
        'oven' => 'used to bake',
        'staff enchanter' => 'used to make magic staves',
        'shrine of' => 'pray here for a blessing',
        'shrine' => 'pray here for a blessing',
        'altar' => 'a place of worship',
        'bed' => 'for sleeping',
        'bedroll' => 'for sleeping',
        'chair' => 'a seat',
        'stool' => 'a seat',
        'bench' => 'a seat',
        'throne' => 'a seat of authority',
        'wood chopping block' => 'used to chop firewood',
        'woodcutter' => 'used to cut firewood',
        'ore vein' => 'ore can be mined here',
        'chest' => 'a container for valuables',
        'strongbox' => 'a container for valuables',
        'safe' => 'a container for valuables',
        'barrel' => 'a container',
        'sack' => 'a container',
        'wardrobe' => 'holds clothing',
        'dresser' => 'holds clothing',
        'end table' => 'a small table with drawers',
        'display case' => 'shows off a valuable item',
        'weapon rack' => 'holds weapons on display',
        'shield plaque' => 'holds a shield on display',
        'mannequin' => 'displays a set of armor',
        'lever' => 'operates something nearby',
        'pull chain' => 'operates something nearby',
        'shrine of talos' => 'pray here for a blessing; worshipping Talos is outlawed by the Thalmor',
    ];

    /**
     * Returns the note for one checked tag, or null when there is none.
     *
     * @param array<string, mixed> $tag A tag as NpcPerception::validate() returns it, with an optional 'base' key.
     */
    public static function noteFor(array $tag): ?string
    {
        $category = $tag['category'] ?? null;
        if ($category === 'actor' || $category === 'door') {
            return null;
        }
        if ($category === 'item' && is_array($tag['base'] ?? null)) {
            try {
                $text = ItemDescription::forPrompt((string) $tag['base']['plugin'], (string) $tag['base']['baseid']);
            } catch (Throwable) {
                $text = null;
            }
            if (is_string($text) && trim($text) !== '') {
                return self::short($text);
            }
        }
        // Name matching is only for fixtures; a loose item without a stored description gets no note.
        if ($category === 'item') {
            return null;
        }
        $name = mb_strtolower((string) ($tag['name'] ?? ''));
        // Talos first: the more specific shrine note must win over the general one.
        if (str_contains($name, 'shrine of talos')) {
            return self::FIXTURES['shrine of talos'];
        }
        foreach (self::FIXTURES as $fragment => $note) {
            if (str_contains($name, $fragment)) {
                return $note;
            }
        }

        return null;
    }

    private static function short(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= self::MAX_CHARS) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::MAX_CHARS);
        $stop = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '; ') ?: 0);

        return $stop > 40 ? mb_substr($cut, 0, $stop + 1) : rtrim($cut) . '…';
    }
}
