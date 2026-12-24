<?php

/**
 * Checks a small sample of public groups for actors around the answering NPC, and words it for the prompt.
 *
 * The game may send the sample with the player's original direct line. It is
 * bound with NearbyEquippedItems::binding(): the same listener, session, chain
 * and game time, and only actors that the line lists once in actors.present
 * (never the player or the answering NPC). A sample that does not fit that
 * turn, or whose outer shape is wrong, is dropped as a whole; the line goes
 * on without it. One unusable group id is only left out.
 *
 * Each group is an integer local FormID from Skyrim.esm. Only the six ids
 * listed below are kept. Their names and descriptions are the public rows in
 * resources/item-descriptions/herikaserver-5fe38b7-items-20260611005/not-shipped.json
 * (factions, source data/faction_descriptions.sql), with the donor's doubled
 * SQL quotes restored to apostrophes. Secret groups and every other donor row
 * are not used. There is no rank.
 *
 * Nothing is stored. The request itself, the actor roster and the action
 * choices keep everything they had. The answering NPC's own guilds are a
 * different reading and are not changed here.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class NearbyActorFactions
{
    public const FIELD = 'nearby_actor_factions';

    public const SECTION = 'nearby_actors.factions';

    public const DESCRIPTIONS_SECTION = 'nearby_actors.faction_descriptions';

    private const FIELDS = ['owner_rid', 'session_id', 'chain_id', 'gamets', 'gametm', 'targets'];

    private const TURN_FIELDS = ['session_id', 'chain_id', 'gamets', 'gametm'];

    private const TARGET_FIELDS = ['rid', 'factions'];

    public const MAX_TARGETS = 8;

    public const MAX_ENTRIES = 6;

    // Shown text stays short even if a stored sentence is later edited.
    private const MAX_DESCRIPTION_CHARS = 200;

    /**
     * Public Skyrim.esm groups only, keyed by local FormID.
     *
     * College of Winterhold 0x1F259, Whiterun Guard 0x2BE39, Imperial Legion 0x2BF9A,
     * Stormcloaks 0x2BF9B, Greybeards 0x2C6C8, The Companions 0x48362.
     *
     * @var array<int, array{name: string, description: string}>
     */
    private const GROUPS = [
        0x1F259 => [
            'name' => 'College of Winterhold',
            'description' => 'The premier institution for magical study in Skyrim, where mages learn and practice various schools of magic, despite the general Nord distrust of magic.',
        ],
        0x2BE39 => [
            'name' => 'Whiterun Guard',
            'description' => 'The city guard of Whiterun, responsible for maintaining order and protecting the citizens of this central trading hub in Skyrim.',
        ],
        0x2BF9A => [
            'name' => 'Imperial Legion',
            'description' => 'The military force of the Empire, fighting to maintain Imperial control over Skyrim during the civil war against the Stormcloak rebellion.',
        ],
        0x2BF9B => [
            'name' => 'Stormcloaks',
            'description' => 'The rebel army led by Ulfric Stormcloak, fighting for Skyrim\'s independence from the Empire and the right to worship Talos freely.',
        ],
        0x2C6C8 => [
            'name' => 'Greybeards',
            'description' => 'Ancient masters of the Thu\'um who live in seclusion at High Hrothgar, serving as mentors to those who can use the power of the Voice.',
        ],
        0x48362 => [
            'name' => 'The Companions',
            'description' => 'A prestigious warrior guild based in Whiterun, following the traditions of Ysgramor and his Five Hundred Companions, known for their honor and combat prowess.',
        ],
    ];

    /**
     * Returns the checked sample of the original direct line, or null so the line goes on without it.
     *
     * $sample is the value as the request decoded it (an object or an array); only when it is not
     * passed at all is the FIELD of the original request read, so an explicit null is rejected and
     * never replaced by another decoding. The result keeps the binding, and the displayed name each
     * sampled actor had in the original line, so a later step can check that the request still
     * belongs to the same turn and still names those actors the same way.
     *
     * The targets are keyed by the actor's canonical runtime ID. PHP may store an all-digit key as
     * an int; a lookup with the string ID still finds it.
     *
     * @return array{binding: array<string, mixed>, owner_rid: string, targets: array<int|string, list<int>>,
     *     names: array<int|string, mixed>}|null
     */
    public static function validate(array $original, mixed $sample = null): ?array
    {
        if (func_num_args() < 2) {
            $sample = $original[self::FIELD] ?? null;
        }
        $binding = NearbyEquippedItems::binding($original);
        $envelope = NearbyEquippedItems::record($sample, self::FIELDS);
        if ($binding === null || $envelope === null || !NearbyEquippedItems::fitsJsonBound($sample)
            || $envelope['owner_rid'] !== $binding['owner_rid']
            || !is_string($envelope['session_id']) || $envelope['session_id'] === '' || strlen($envelope['session_id']) > 128
            || !is_string($envelope['chain_id']) || $envelope['chain_id'] === '' || strlen($envelope['chain_id']) > 128
            || !is_int($envelope['gamets']) || !is_int($envelope['gametm'])
            || !is_array($envelope['targets']) || !array_is_list($envelope['targets'])
            || $envelope['targets'] === [] || count($envelope['targets']) > self::MAX_TARGETS) {
            return null;
        }
        foreach (self::TURN_FIELDS as $field) {
            if ($envelope[$field] !== $binding[$field]) {
                return null;
            }
        }

        $targets = [];
        $seen = [];
        foreach ($envelope['targets'] as $row) {
            $target = NearbyEquippedItems::record($row, self::TARGET_FIELDS);
            $rid = $target['rid'] ?? null;
            if ($target === null || !is_string($rid) || !isset($binding['scene'][$rid]) || isset($seen[$rid])
                || !is_array($target['factions']) || !array_is_list($target['factions'])
                || count($target['factions']) > self::MAX_ENTRIES) {
                return null;
            }
            $seen[$rid] = true;
            $ids = self::ids($target['factions']);
            // An actor left with no verified group says nothing about that actor.
            if ($ids !== []) {
                $targets[$rid] = $ids;
            }
        }
        if ($targets === []) {
            return null;
        }
        $names = [];
        foreach ($original['actors']['present'] as $actor) {
            if (is_array($actor) && is_string($actor['rid'] ?? null) && isset($targets[$actor['rid']])) {
                $names[$actor['rid']] = $actor['name'];
            }
        }

        return ['binding' => $binding, 'owner_rid' => $binding['owner_rid'], 'targets' => $targets, 'names' => $names];
    }

    /**
     * Returns the public name of one allowlisted local FormID, or null when it is not one of them.
     */
    public static function name(int $localId): ?string
    {
        return self::GROUPS[$localId]['name'] ?? null;
    }

    /**
     * Returns the public description of one allowlisted local FormID, shortened when it is longer than the prompt bound.
     */
    public static function description(int $localId): string
    {
        $text = self::GROUPS[$localId]['description'] ?? '';
        if ($text === '' || mb_strlen($text, 'UTF-8') <= self::MAX_DESCRIPTION_CHARS) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::MAX_DESCRIPTION_CHARS - 1, 'UTF-8')) . '…';
    }

    /**
     * Keeps the first of each verified local FormID, in the game's order.
     *
     * Anything that is not an integer on the allowlist is left out, including a rank,
     * a name, or an id from another group. Repeats of a kept id are left out too.
     *
     * @param list<mixed> $entries
     * @return list<int>
     */
    private static function ids(array $entries): array
    {
        $ids = [];
        $seen = [];
        foreach ($entries as $entry) {
            if (!is_int($entry) || isset($seen[$entry]) || !isset(self::GROUPS[$entry])) {
                continue;
            }
            $seen[$entry] = true;
            $ids[] = $entry;
        }

        return $ids;
    }
}
