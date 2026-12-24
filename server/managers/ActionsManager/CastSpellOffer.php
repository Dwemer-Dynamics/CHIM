<?php

/**
 * Checks one cast_spell_offer object and freezes its spells, actors, and one permitted selection.
 *
 * The plugin builds this object for the answering actor. The object names that actor, the
 * playthrough, the session, the chain and the game clocks. This class accepts it only when those
 * values belong to the turn passed in, and only when the server passes eligibility separately.
 * A field named eligible on the turn is not a decision. The turn's actor is the answering NPC
 * the server resolved, never the owner copied from the offer. A hostile spell, a touch spell,
 * and a later concentration spell are not given a target rule here. A location spell may name
 * the caster or one of the first 31 actor rows, in the order the offer lists them. An actor
 * spell may still name every listed actor, including the 32nd.
 *
 * The published shape is the revised offer: fire-and-forget spells, one delivery each, a hostile
 * flag, an optional Skyrim.esm plugin, and actor rows with a whole distance. A form id stays eight
 * hex characters. It is never padded, never given a 0x prefix, and never stored as an integer.
 * A repeated form, a coordinate, or any other unpublished field refuses the whole object.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use JsonException;

final class CastSpellOffer
{
    /** Request field that carries the object. This class does not register an action or a capability. */
    public const FIELD = 'cast_spell_offer';

    /** The only casting kind the revised offer publishes. */
    public const CAST_FIRE_AND_FORGET = 'fire_and_forget';

    /** Most spell rows one object may list. */
    public const MAX_SPELLS = 128;

    /** Most actor rows one object may list, the player included. */
    public const MAX_ACTOR_TARGETS = 32;

    /**
     * Actor anchors a location spell may name. Self uses the other choice, so the last listed
     * actor is only a direct target.
     */
    public const MAX_LOCATION_ACTOR_ANCHORS = 31;

    /** Longest spell or actor name, in UTF-8 bytes. */
    public const MAX_NAME_BYTES = 160;

    /** Largest compact form of the frozen object, in bytes. */
    public const MAX_BYTES = 24 * 1024;

    /** Farthest actor distance the offer publishes, in game units, already rounded. */
    public const ACTOR_RANGE = 1024;

    /** Compact JSON used for the byte bound. Key order does not change the size. */
    public const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** Plugin spelling the offer keeps. Any other plugin is omitted by the plugin and refused here. */
    private const KNOWN_PLUGIN = 'Skyrim.esm';

    /** Deliveries a fire-and-forget spell can publish. One spell has one of these. */
    private const DELIVERIES = ['self', 'touch', 'aimed', 'target_actor', 'target_location'];

    /** Top-level fields, in comparison order. */
    private const OFFER_KEYS = [
        'chain_id', 'complete', 'gametm', 'gamets', 'owner_rid', 'playthrough_id', 'session_id', 'spells', 'targets',
    ];

    /**
     * Returns the offer frozen for this turn, or null when it cannot be used.
     *
     * The turn supplies the actor, the playthrough, the session, the chain and both game clocks.
     * $eligible is the server's own decision and is never read from the turn. The actor is the
     * answering NPC the server resolved. A mismatch, a malformed row, a repeated form, or an
     * object past the bounds refuses the whole offer. Nothing is trimmed into a smaller offer.
     *
     * @param array<string, mixed> $turn Server turn identity. actor_rid is the resolved answering NPC.
     * @param bool $eligible Server decision. A turn field of the same name is ignored.
     * @return array{
     *     owner_rid: string,
     *     playthrough_id: string,
     *     session_id: string,
     *     chain_id: string,
     *     gamets: int,
     *     gametm: int,
     *     complete: bool,
     *     spells: list<array{rid: string, name: string, casting: string, delivery: string, hostile: bool, plugin?: string}>,
     *     targets: list<array{rid: string, name: string, player: bool, distance: int}>
     * }|null
     */
    public static function freeze(mixed $offer, array $turn, bool $eligible): ?array
    {
        $bound = self::turn($turn);
        if (!$eligible || $bound === null || !is_array($offer) || array_is_list($offer)
            || !self::exactKeys($offer, self::OFFER_KEYS)) {
            return null;
        }
        $owner = self::formIdentity($offer['owner_rid']);
        $playthrough = self::uuid($offer['playthrough_id']);
        $session = self::uuid($offer['session_id']);
        $chain = self::uuid($offer['chain_id']);
        $gamets = self::clock($offer['gamets']);
        $gametm = self::clock($offer['gametm']);
        if ($owner === null || $playthrough === null || $session === null || $chain === null
            || $gamets === null || $gametm === null || !is_bool($offer['complete'])
            || $owner !== $bound['actor_rid'] || $playthrough !== $bound['playthrough_id']
            || $session !== $bound['session_id'] || $chain !== $bound['chain_id']
            || $gamets !== $bound['gamets'] || $gametm !== $bound['gametm']
            || !is_array($offer['spells']) || !array_is_list($offer['spells']) || count($offer['spells']) > self::MAX_SPELLS
            || !is_array($offer['targets']) || !array_is_list($offer['targets'])
            || count($offer['targets']) > self::MAX_ACTOR_TARGETS) {
            return null;
        }

        $spells = [];
        $seenSpells = [];
        foreach ($offer['spells'] as $row) {
            $spell = self::spell($row);
            if ($spell === null || isset($seenSpells['s' . $spell['rid']])) {
                return null;
            }
            // The prefix keeps an all-digit form id from becoming a PHP integer key.
            $seenSpells['s' . $spell['rid']] = true;
            $spells[] = $spell;
        }
        $targets = [];
        $seenTargets = [];
        foreach ($offer['targets'] as $row) {
            $target = self::actor($row, $owner);
            if ($target === null || isset($seenTargets['a' . $target['rid']])) {
                return null;
            }
            $seenTargets['a' . $target['rid']] = true;
            $targets[] = $target;
        }

        $frozen = [
            'owner_rid' => $owner,
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'chain_id' => $chain,
            'gamets' => $gamets,
            'gametm' => $gametm,
            'complete' => $offer['complete'],
            'spells' => $spells,
            'targets' => $targets,
        ];

        return self::withinBytes($frozen) ? $frozen : null;
    }

    /**
     * Returns the selection this frozen offer permits, or null when the spell cannot name that target.
     *
     * The stored array is frozen again for this turn before any row is used, so a raw or edited
     * array cannot skip the offer checks. The turn must still be the turn that froze the offer.
     * Self carries no target. An actor spell names any listed actor, including the 32nd. A location
     * spell names the self anchor or one of the first 31 actors in published order. The 32nd actor
     * stays listed and is not a location anchor. A hostile flag and a distance do not accept or
     * refuse the pair.
     *
     * @param array<string, mixed> $frozen
     * @param array<string, mixed> $choice
     * @param array<string, mixed> $turn Server turn identity. actor_rid is the resolved answering NPC.
     * @param bool $eligible Server decision. A turn field of the same name is ignored.
     * @return array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string}|null
     */
    public static function selection(array $frozen, array $choice, array $turn, bool $eligible): ?array
    {
        $frozen = self::freeze($frozen, $turn, $eligible);
        if ($frozen === null) {
            return null;
        }
        $rid = self::formIdentity($choice['spell_rid'] ?? null);
        if ($rid === null) {
            return null;
        }
        $spell = null;
        foreach ($frozen['spells'] as $row) {
            if (is_array($row) && ($row['rid'] ?? null) === $rid) {
                $spell = $row;
                break;
            }
        }
        if ($spell === null || ($spell['casting'] ?? null) !== self::CAST_FIRE_AND_FORGET || !is_string($spell['delivery'] ?? null)) {
            return null;
        }
        $kind = self::targetKind($spell['delivery']);
        if ($kind === null || ($choice['target_kind'] ?? null) !== $kind) {
            return null;
        }
        if ($kind === 'self') {
            if (!self::exactKeys($choice, ['spell_rid', 'target_kind'])) {
                return null;
            }

            return ['spell_rid' => $rid, 'target_kind' => 'self'];
        }
        if ($kind === 'actor') {
            if (!self::exactKeys($choice, ['spell_rid', 'target_kind', 'target_rid'])) {
                return null;
            }
            $target = self::offeredActor($frozen['targets'], $choice['target_rid'] ?? null);

            return $target === null ? null : ['spell_rid' => $rid, 'target_kind' => 'actor', 'target_rid' => $target];
        }
        $anchor = $choice['anchor_kind'] ?? null;
        if ($anchor === 'self') {
            if (!self::exactKeys($choice, ['anchor_kind', 'spell_rid', 'target_kind'])) {
                return null;
            }

            return ['spell_rid' => $rid, 'target_kind' => 'location', 'anchor_kind' => 'self'];
        }
        if ($anchor !== 'actor' || !self::exactKeys($choice, ['anchor_kind', 'spell_rid', 'target_kind', 'target_rid'])) {
            return null;
        }
        $anchorTargets = array_slice($frozen['targets'], 0, self::MAX_LOCATION_ACTOR_ANCHORS);
        $target = self::offeredActor($anchorTargets, $choice['target_rid'] ?? null);

        return $target === null ? null : [
            'spell_rid' => $rid,
            'target_kind' => 'location',
            'anchor_kind' => 'actor',
            'target_rid' => $target,
        ];
    }

    /**
     * Returns the server turn identity when every id is usable.
     *
     * Eligibility is not a turn field. The actor is the answering NPC the server resolved, and
     * this method does not copy one from the offer. Playthrough, session and chain are trimmed
     * and lowercased the way a dialogue request stores them. The offer itself must already be
     * in that form. The actor is eight hex digits.
     *
     * @param array<string, mixed> $turn
     * @return array{actor_rid: string, playthrough_id: string, session_id: string, chain_id: string, gamets: int, gametm: int}|null
     */
    private static function turn(array $turn): ?array
    {
        $actor = self::formIdentity($turn['actor_rid'] ?? null);
        $playthrough = self::uuid(is_string($turn['playthrough_id'] ?? null) ? strtolower(trim($turn['playthrough_id'])) : null);
        $session = self::uuid(is_string($turn['session_id'] ?? null) ? strtolower(trim($turn['session_id'])) : null);
        $chain = self::uuid(is_string($turn['chain_id'] ?? null) ? strtolower(trim($turn['chain_id'])) : null);
        $gamets = self::clock($turn['gamets'] ?? null);
        $gametm = self::clock($turn['gametm'] ?? null);
        if ($actor === null || $playthrough === null || $session === null || $chain === null
            || $gamets === null || $gametm === null) {
            return null;
        }

        return [
            'actor_rid' => $actor,
            'playthrough_id' => $playthrough,
            'session_id' => $session,
            'chain_id' => $chain,
            'gamets' => $gamets,
            'gametm' => $gametm,
        ];
    }

    /**
     * Returns one eight-digit form id, or null when the text is not already one form.
     *
     * Lowercase hex is folded to uppercase. A shorter id, a 0x prefix, and 00000000 are not forms.
     * The result is text, so two ids are the same only when all eight characters match.
     */
    private static function formIdentity(mixed $rid): ?string
    {
        if (!is_string($rid) || strlen($rid) !== 8 || preg_match('/\A[0-9A-Fa-f]{8}\z/', $rid) !== 1) {
            return null;
        }
        $identity = strtoupper($rid);

        return $identity === '00000000' ? null : $identity;
    }

    /**
     * Returns a lowercase 8-4-4-4-12 id, or null. The plugin accepts this spelling and no other.
     */
    private static function uuid(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) !== 36
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * Returns a game clock, or null when it is not a non-negative integer.
     */
    private static function clock(mixed $value): ?int
    {
        if (!is_int($value) || $value < 0) {
            return null;
        }

        return $value;
    }

    /**
     * Returns one published spell, or null when a field is not one the offer sends.
     *
     * @return array{rid: string, name: string, casting: string, delivery: string, hostile: bool, plugin?: string}|null
     */
    private static function spell(mixed $row): ?array
    {
        if (!is_array($row) || array_is_list($row)) {
            return null;
        }
        $withPlugin = self::exactKeys($row, ['casting', 'delivery', 'hostile', 'name', 'plugin', 'rid']);
        if (!$withPlugin && !self::exactKeys($row, ['casting', 'delivery', 'hostile', 'name', 'rid'])) {
            return null;
        }
        $rid = self::formIdentity($row['rid']);
        if ($rid === null || $row['casting'] !== self::CAST_FIRE_AND_FORGET || !is_string($row['delivery'])
            || !in_array($row['delivery'], self::DELIVERIES, true) || !is_bool($row['hostile'])
            || !is_string($row['name']) || !self::offerText($row['name'])) {
            return null;
        }
        $spell = [
            'rid' => $rid,
            'name' => $row['name'],
            'casting' => self::CAST_FIRE_AND_FORGET,
            'delivery' => $row['delivery'],
            'hostile' => $row['hostile'],
        ];
        if (!$withPlugin) {
            return $spell;
        }
        if ($row['plugin'] !== self::KNOWN_PLUGIN) {
            return null;
        }
        $spell['plugin'] = self::KNOWN_PLUGIN;

        return $spell;
    }

    /**
     * Returns one published actor, or null when the row is not an actor the offer can name.
     *
     * The player flag is true only for the player form. The owner is not a target. Distance is a
     * whole number from 0 through the offer range, not a world coordinate.
     *
     * @return array{rid: string, name: string, player: bool, distance: int}|null
     */
    private static function actor(mixed $row, string $owner): ?array
    {
        if (!is_array($row) || array_is_list($row) || !self::exactKeys($row, ['distance', 'name', 'player', 'rid'])
            || !is_bool($row['player']) || !is_int($row['distance']) || $row['distance'] < 0
            || $row['distance'] > self::ACTOR_RANGE) {
            return null;
        }
        $rid = self::formIdentity($row['rid']);
        if ($rid === null || $rid === $owner || !is_string($row['name']) || !self::offerText($row['name'])
            || $row['player'] !== ($rid === RuntimeId::PLAYER)) {
            return null;
        }

        return ['rid' => $rid, 'name' => $row['name'], 'player' => $row['player'], 'distance' => $row['distance']];
    }

    /**
     * Tells whether the text can be kept unchanged: valid UTF-8, no controls, and single spaces.
     */
    private static function offerText(string $text): bool
    {
        if ($text === '' || strlen($text) > self::MAX_NAME_BYTES) {
            return false;
        }
        $previousSpace = false;
        $any = false;
        $length = strlen($text);
        for ($index = 0; $index < $length;) {
            $code = self::codepoint($text, $index);
            if ($code === null || $code <= 0x1F || ($code >= 0x7F && $code <= 0x9F) || self::foldedSpace($code)) {
                return false;
            }
            $space = $code === 0x20;
            if ($space && (!$any || $previousSpace)) {
                return false;
            }
            $previousSpace = $space;
            $any = true;
        }

        return $any && !$previousSpace;
    }

    /**
     * Returns the next Unicode scalar and advances the byte index, or null when the bytes are not one character.
     */
    private static function codepoint(string $text, int &$index): ?int
    {
        $length = strlen($text);
        if ($index >= $length) {
            return null;
        }
        $lead = ord($text[$index]);
        if ($lead <= 0x7F) {
            $index++;

            return $lead;
        }
        if (($lead & 0xE0) === 0xC0) {
            $width = 2;
            $code = $lead & 0x1F;
            $minimum = 0x80;
        } elseif (($lead & 0xF0) === 0xE0) {
            $width = 3;
            $code = $lead & 0x0F;
            $minimum = 0x800;
        } elseif (($lead & 0xF8) === 0xF0) {
            $width = 4;
            $code = $lead & 0x07;
            $minimum = 0x10000;
        } else {
            return null;
        }
        if ($index + $width > $length) {
            return null;
        }
        for ($offset = 1; $offset < $width; $offset++) {
            $next = ord($text[$index + $offset]);
            if (($next & 0xC0) !== 0x80) {
                return null;
            }
            $code = ($code << 6) | ($next & 0x3F);
        }
        $index += $width;
        if ($code < $minimum || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
            return null;
        }

        return $code;
    }

    /**
     * Tells whether the character is a space the offer refuses rather than folding it into an ordinary space.
     */
    private static function foldedSpace(int $code): bool
    {
        return $code === 0xA0 || $code === 0x1680 || ($code >= 0x2000 && $code <= 0x200A) || $code === 0x2028
            || $code === 0x2029 || $code === 0x202F || $code === 0x205F || $code === 0x3000;
    }

    /**
     * Returns the target kind one delivery can name, or null when the delivery is not published.
     */
    private static function targetKind(string $delivery): ?string
    {
        return match ($delivery) {
            'self' => 'self',
            'touch', 'aimed', 'target_actor' => 'actor',
            'target_location' => 'location',
            default => null,
        };
    }

    /**
     * Returns the listed actor's form id, or null when that form was not offered.
     *
     * @param list<mixed> $targets
     */
    private static function offeredActor(array $targets, mixed $rid): ?string
    {
        $identity = self::formIdentity($rid);
        if ($identity === null) {
            return null;
        }
        foreach ($targets as $target) {
            if (is_array($target) && ($target['rid'] ?? null) === $identity) {
                return $identity;
            }
        }

        return null;
    }

    /**
     * Tells whether the object has exactly these fields and no coordinates or other extras.
     *
     * @param array<mixed> $value
     * @param list<string> $expected Comparison order.
     */
    private static function exactKeys(array $value, array $expected): bool
    {
        $keys = array_keys($value);
        sort($keys);

        return $keys === $expected;
    }

    /**
     * Tells whether the frozen object fits the published byte bound.
     *
     * @param array<string, mixed> $frozen
     */
    private static function withinBytes(array $frozen): bool
    {
        try {
            return strlen(json_encode($frozen, self::JSON_FLAGS)) <= self::MAX_BYTES;
        } catch (JsonException) {
            return false;
        }
    }
}
