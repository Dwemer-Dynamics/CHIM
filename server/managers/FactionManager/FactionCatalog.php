<?php

/**
 * Decides what a faction is called, how it is described and who may hear of it.
 *
 * A stored faction (core_faction) holds what the game sent and what the user
 * saved on the Factions page. The shipped list in
 * resources/factions/skyrim-curated.json names base-game factions, many of
 * which have no display name in the game. Each value resolves in this order:
 * the user's, the shipped one, then a rule applied to the game's name.
 *
 * Visibility is one of three:
 * - public: the member knows it, and NPCs nearby are told too;
 * - secret: only the member is told;
 * - hidden: no prompt is told.
 *
 * A faction without a display name is hidden, as are names that read as the
 * game's or a mod's bookkeeping (see BOOKKEEPING_PATTERNS). Names of covert
 * groups are secret (see COVERT_PATTERN). Nothing here reads the database.
 */
declare(strict_types=1);

namespace Chim\Managers\FactionManager;

use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use RuntimeException;

final class FactionCatalog
{
    public const VISIBILITY_PUBLIC = 'public';
    public const VISIBILITY_SECRET = 'secret';
    public const VISIBILITY_HIDDEN = 'hidden';
    public const VISIBILITIES = [self::VISIBILITY_PUBLIC, self::VISIBILITY_SECRET, self::VISIBILITY_HIDDEN];

    public const MAX_NAME_LENGTH = 128;
    public const MAX_DESCRIPTION_LENGTH = 480;

    private const CURATED_FILE = __DIR__ . '/../../resources/factions/skyrim-curated.json';
    // A longer name is a sentence a mod author wrote for themselves.
    private const MAX_SHOWN_NAME_LENGTH = 60;
    private const BOOKKEEPING_PATTERNS = [
        // Words the game and mods use in the names of factions that only steer scripts, combat or dialogue.
        '/\b(exclusion|exlusion|excluded?|ignore[sd]?|enemy|enemies|hostile|hates?|friend(ly)?|ally|allies|neutral|prey|predator|'
            . 'player|player\'s|npcs?|dialogue|dialog|dailogue|quest|alias(es)?|package|condition(s)?|marker|dummy|test|debug|'
            . 'spectators?|protected|crime ?faction|recurringtarget|spawn(er|ed)?|actors?|scene|rank|used|makes?|only|can\'t|cannot|won\'t)\b/iu',
        // Quest and record codes such as DB09, TG02, MS08, mq101 or DLC1.
        '/\b[a-z]{1,5}\d{1,4}[a-z0-9]*\b/iu',
        // An editor ID used as a name: one word with an underscore, or ending in "Faction".
        '/\A\S*(_\S*|Faction)\z/u',
        // Notes with a formula, such as "1 = Imperial, 2 = Stormcloak supporter".
        '/=/u',
    ];
    private const COVERT_PATTERN = '/\b(dark brotherhood|thieves\'? ?guild|nightingales?|assassins?|vampires?|werewol(f|ves)|blades|'
        . 'morag tong|spy|spies|secret|covert|cults?|cultists?|coven)\b/iu';

    /** @var array<string, array<string, string>>|null */
    private static ?array $curated = null;

    /**
     * Returns the key a faction is known by: its canonical plugin name and local FormID.
     */
    public static function key(string $plugin, string $localFormid): string
    {
        return LoadOrderSynchronizer::canonicalName($plugin) . '|' . strtoupper($localFormid);
    }

    /**
     * Returns what a stored faction is called, how it is described and who may hear of it.
     *
     * label is '' when the faction has no display name at all. source says
     * where the visibility came from: user, shipped or automatic.
     *
     * @param array{plugin: string, local_formid: string, game_name: string, is_vendor: bool|int|string,
     *     custom_name: ?string, custom_description: ?string, visibility: ?string} $faction
     * @return array{label: string, description: string, visibility: string, source: string, vendor: bool}
     */
    public static function describe(array $faction): array
    {
        $shipped = self::curated()[self::key($faction['plugin'], $faction['local_formid'])] ?? [];
        $vendor = (bool) $faction['is_vendor'];
        $label = trim((string) ($faction['custom_name'] ?? ''));
        if ($label === '') {
            $label = $shipped['name'] ?? self::cleanName($faction['game_name'], $vendor);
        }
        $description = trim((string) ($faction['custom_description'] ?? ''));
        if ($description === '') {
            $description = $shipped['description'] ?? '';
        }

        $visibility = $faction['visibility'] ?? null;
        $source = 'user';
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            $visibility = $shipped['visibility'] ?? null;
            $source = 'shipped';
        }
        if ($visibility === null) {
            // A name the user typed is meant to be shown, so only the covert words still apply to it.
            $checked = trim((string) ($faction['custom_name'] ?? '')) === '' ? trim($faction['game_name']) : '';
            $visibility = self::automaticVisibility($label, $checked);
            $source = 'automatic';
        }
        // Nothing can be said of a faction without a name.
        if ($label === '') {
            $visibility = self::VISIBILITY_HIDDEN;
        }

        return ['label' => $label, 'description' => $description, 'visibility' => $visibility, 'source' => $source, 'vendor' => $vendor];
    }

    /**
     * Drops the words records add to a name, such as a trailing "Faction", and a vendor's trailing "Services".
     */
    private static function cleanName(string $gameName, bool $vendor): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $gameName));
        // One word ending in "Faction" is an editor ID and is kept whole, so the bookkeeping rule still sees it.
        $name = (string) preg_replace('/(?<=\S) faction$/iu', '', $name);
        if ($vendor) {
            $name = (string) preg_replace('/(?<=\S) (vendor )?services?$/iu', '', $name);
        }

        return $name;
    }

    /**
     * Applies the rules for a faction neither the user nor the shipped list decided.
     */
    private static function automaticVisibility(string $label, string $gameName): string
    {
        if ($label === '') {
            return self::VISIBILITY_HIDDEN;
        }
        if ($gameName !== '') {
            if (mb_strlen($gameName) > self::MAX_SHOWN_NAME_LENGTH
                || preg_match('/\A\p{Ll}\S*( \S+){3,}/u', $gameName) === 1) {
                return self::VISIBILITY_HIDDEN;
            }
            foreach (self::BOOKKEEPING_PATTERNS as $pattern) {
                if (preg_match($pattern, $gameName) === 1) {
                    return self::VISIBILITY_HIDDEN;
                }
            }
        }

        return preg_match(self::COVERT_PATTERN, $label) === 1 ? self::VISIBILITY_SECRET : self::VISIBILITY_PUBLIC;
    }

    /**
     * Returns the shipped entries by faction key, read once per process.
     *
     * @return array<string, array<string, string>>
     */
    private static function curated(): array
    {
        if (self::$curated !== null) {
            return self::$curated;
        }
        $text = file_get_contents(self::CURATED_FILE);
        $data = $text === false ? null : json_decode($text, true);
        if (!is_array($data['factions'] ?? null)) {
            throw new RuntimeException('The shipped faction list could not be read.');
        }
        $entries = [];
        foreach ($data['factions'] as $entry) {
            $entries[self::key($entry['plugin'], $entry['local_formid'])] = array_intersect_key(
                $entry,
                ['name' => true, 'description' => true, 'visibility' => true]
            );
        }

        return self::$curated = $entries;
    }
}
