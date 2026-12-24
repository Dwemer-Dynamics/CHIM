<?php

/**
 * Turns location keyword editor IDs into readable tags, such as LocTypeBanditCamp into Bandit Camp.
 *
 * Only LocType* keywords become tags; other keywords say nothing a prompt can
 * use. The name is derived from the editor ID itself, so keywords added by mods
 * get a tag too; the few vanilla names that would read badly are overridden.
 * This replaces the hard-coded GetLocationTag() table of the previous plugin.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

final class LocationTags
{
    private const PREFIX = 'LocType';

    /**
     * The types a custom location (or a game location's override) can be given on the configuration page.
     *
     * A short list, in the order the pages show it. Town, City, Inn and Farm
     * match tags the game's LocType keywords give, so a custom place reads like
     * a game one; Home, Camp, Shop and Landmark name places the keywords have
     * no word for. Home, Town and City make a custom location a Background Life
     * destination and a valid bgl.home.
     */
    public const CUSTOM_TAGS = ['Home', 'Camp', 'Town', 'City', 'Inn', 'Shop', 'Farm', 'Landmark'];

    // The tags that make a custom location a Background Life destination and a valid bgl.home.
    public const BGL_PLACE_TAGS = ['City', 'Town', 'Home'];

    // Vanilla keywords whose derived name would read badly.
    private const OVERRIDES = [
        'LocTypeDwarvenAutomatons' => 'Dwarven Ruin',
        'LocTypeMilitaryFort' => 'Fort',
        'LocTypeHoldMajor' => 'Major Hold',
        'LocTypeHoldMinor' => 'Minor Hold',
        'LocTypeStewardsDwelling' => "Steward's Dwelling",
        'LocTypeClearable' => null,
    ];

    /**
     * Returns the tags of a keyword list, in keyword order and without duplicates.
     *
     * @param list<string> $keywords
     * @return list<string>
     */
    public static function fromKeywords(array $keywords): array
    {
        $tags = [];
        foreach ($keywords as $keyword) {
            $tag = self::fromKeyword($keyword);
            if ($tag !== null && !in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /**
     * Returns the tag of one keyword, or null when it is not a location type.
     */
    public static function fromKeyword(string $keyword): ?string
    {
        if (array_key_exists($keyword, self::OVERRIDES)) {
            return self::OVERRIDES[$keyword];
        }
        if (!str_starts_with($keyword, self::PREFIX) || strlen($keyword) === strlen(self::PREFIX)) {
            return null;
        }

        // Split CamelCase into words: BanditCamp -> Bandit Camp, DLC2Temple -> DLC2 Temple.
        $words = preg_split('/(?<=[a-z0-9])(?=[A-Z])/', substr($keyword, strlen(self::PREFIX)));

        return trim(implode(' ', $words === false ? [] : $words)) ?: null;
    }
}
