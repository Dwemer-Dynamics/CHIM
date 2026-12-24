<?php

/**
 * Checks and words scene_observation: what the game read about the scene at the moment it asked for a line.
 *
 * The game sends it with every request that asks an NPC to speak:
 *
 * - speakers: the NPC who may answer (several when the server picks one of the offered candidates), each with
 *   its state (posture, furniture, sneaking, weapon drawn, combat target, restrained, unconscious, in a scene),
 *   the factions it is in (for the action faction rules), and on lines without a player utterance its equipped
 *   items and condition.
 * - player: the player's race, sex, visible worn and wielded gear, and whether they sneak, have a weapon drawn or
 *   are in combat.
 * - location and actors: only on lines whose request carries neither (Rechat, bored, companion and event comments).
 *
 * Everything is optional and read on demand, so nothing here can be older than the request. A missing value means
 * unknown, never "no". Anything malformed is dropped on its own; it never refuses the line. Names are game text:
 * they are cleaned and bounded here and escaped where the prompt is written. Nothing here calls a provider.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\CharacterManager\ConditionObservation;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\LocationObservation;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class SceneObservation
{
    public const FIELD = 'scene_observation';

    // The largest observation read from a request, as encoded JSON; a larger one is dropped.
    public const MAX_WIRE_BYTES = 24576;
    // Most speakers one request may offer, as many as an event comment's candidates.
    public const MAX_SPEAKERS = 8;
    // Equipped items kept for the speaker and for the player.
    public const MAX_EQUIPPED = 8;
    // Actors kept in an observed scene, nearest first as the game listed them.
    public const MAX_PRESENT = 16;
    public const MAX_COMPANIONS = 8;
    /** Most factions one speaker entry keeps, for the action faction rules. */
    public const MAX_FACTIONS = 32;
    private const MAX_NAME_CHARS = 80;
    private const MAX_RACE_CHARS = 40;
    private const MAX_DISTANCE = 100000.0;
    // Where an equipped item is, as the game names it.
    private const SLOTS = ['head', 'body', 'hands', 'feet', 'amulet', 'ring', 'circlet', 'shield', 'right_hand', 'left_hand'];
    private const HAND_SLOTS = ['right_hand', 'left_hand'];
    private const POSTURES = ['sitting', 'sleeping'];
    private const STATE_FLAGS = ['sneaking', 'weapon_drawn', 'in_combat', 'restrained', 'unconscious', 'bleeding_out', 'in_scene'];
    // Flags of a nearby actor row and the words the prompt marks it with, in the order they are written.
    private const ACTOR_MARKS = [
        'unconscious' => 'unconscious', 'restrained' => 'restrained', 'sleeping' => 'asleep', 'busy' => 'busy in a scene',
        'hostile' => 'hostile to the player', 'fighting' => 'in combat',
    ];

    /**
     * Takes the observation out of a request body, so it is bounded on its own and neither the body limits of the
     * short comment requests nor any plugin see it.
     *
     * @return array{body: string, scene: mixed}|null Null when the body carries none; scene is null when too large.
     */
    public static function takeFromBody(string $body): ?array
    {
        try {
            $decoded = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
            if (!$decoded instanceof stdClass || !property_exists($decoded, self::FIELD)) {
                return null;
            }
            $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
            $wire = json_encode($decoded->{self::FIELD}, $flags);
            unset($decoded->{self::FIELD});

            return [
                'body' => json_encode($decoded, $flags),
                'scene' => strlen($wire) > self::MAX_WIRE_BYTES ? null : json_decode($wire, true, 16),
            ];
        } catch (JsonException) {
            // The route itself refuses a body that cannot be read.
            return null;
        }
    }

    /**
     * Returns the observation with only valid values, or null when nothing usable is left.
     *
     * @param list<string> $speakerRids The NPCs this request may be answered by; any other speaker entry is dropped.
     * @return array<string, mixed>|null
     */
    public static function canonical(mixed $raw, array $speakerRids): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $allowed = [];
        foreach ($speakerRids as $rid) {
            $parsed = RuntimeId::tryParse($rid);
            if ($parsed !== null && !$parsed->isPlayer()) {
                $allowed[$parsed->value] = true;
            }
        }
        $scene = [];
        $speakers = [];
        foreach (array_slice(is_array($raw['speakers'] ?? null) ? $raw['speakers'] : [], 0, self::MAX_SPEAKERS) as $entry) {
            $rid = is_array($entry) ? RuntimeId::tryParse($entry['rid'] ?? null)?->value : null;
            if ($rid === null || !isset($allowed[$rid]) || isset($speakers[$rid])) {
                continue;
            }
            $speaker = array_filter([
                'state' => self::state($entry['state'] ?? null),
                'equipped' => self::equipped($entry['equipped'] ?? null),
                'condition' => self::condition($entry['condition'] ?? null),
                'factions' => self::factions($entry['factions'] ?? null),
            ]);
            if ($speaker !== []) {
                $speakers[$rid] = ['rid' => $rid] + $speaker;
            }
        }
        if ($speakers !== []) {
            $scene['speakers'] = array_values($speakers);
        }
        $player = self::player($raw['player'] ?? null);
        if ($player !== []) {
            $scene['player'] = $player;
        }
        if (is_array($raw['location'] ?? null)) {
            try {
                $location = array_replace($raw['location'], LocationObservation::canonical($raw['location'], 'location'));
                $scene['location'] = $location;
            } catch (InvalidArgumentException) {
                // A place that cannot be checked is left out; the rest of the scene stands.
            }
        }
        $actors = self::actors($raw['actors'] ?? null);
        if ($actors !== null) {
            $scene['actors'] = $actors;
        }

        return $scene === [] ? null : $scene;
    }

    /**
     * Returns what the game read about one speaker, or null when the request carries nothing about it.
     *
     * @param array<string, mixed> $input A request whose scene_observation was made canonical.
     * @return array{rid: string, state?: array<string, mixed>, equipped?: list<array{name: string, slot: ?string}>,
     *     condition?: array<string, mixed>}|null
     */
    public static function speaker(array $input, ?string $rid): ?array
    {
        $parsed = RuntimeId::tryParse($rid);
        foreach (is_array($input[self::FIELD]['speakers'] ?? null) ? $input[self::FIELD]['speakers'] : [] as $speaker) {
            if ($parsed !== null && is_array($speaker) && RuntimeId::tryParse($speaker['rid'] ?? null)?->value === $parsed->value) {
                return $speaker;
            }
        }

        return null;
    }

    /**
     * Words what an NPC is doing, as short sentences, or '' when nothing is known or it is simply standing about.
     */
    public static function activityText(mixed $state): string
    {
        if (!is_array($state)) {
            return '';
        }
        $sentences = [];
        if (($state['unconscious'] ?? false) === true) {
            $sentences[] = 'You are unconscious.';
        }
        if (($state['bleeding_out'] ?? false) === true) {
            $sentences[] = 'You are down on the ground, badly hurt.';
        }
        if (($state['restrained'] ?? false) === true) {
            $sentences[] = 'You are restrained and cannot move freely.';
        }
        $furniture = is_string($state['furniture'] ?? null) ? $state['furniture'] : '';
        $sentences[] = match ($state['posture'] ?? null) {
            'sleeping' => $furniture === '' ? 'You are asleep.' : "You are asleep ({$furniture}).",
            'sitting' => $furniture === '' ? 'You are sitting.' : "You are sitting ({$furniture}).",
            default => $furniture === '' ? '' : "You are using this: {$furniture}.",
        };
        if (($state['sneaking'] ?? false) === true) {
            $sentences[] = 'You are sneaking.';
        }
        $target = is_string($state['combat_target'] ?? null) ? $state['combat_target'] : '';
        if (($state['in_combat'] ?? false) === true) {
            $sentences[] = $target === '' ? 'You are in combat.' : "You are in combat with {$target}.";
        }
        if (($state['weapon_drawn'] ?? false) === true) {
            $sentences[] = 'Your weapon or spell is drawn and ready.';
        }
        if (($state['in_scene'] ?? false) === true) {
            $sentences[] = 'You are in the middle of a staged scene with others.';
        }

        return implode(' ', array_filter($sentences));
    }

    /**
     * Returns the words that mark a nearby actor row as busy, restrained, unconscious, asleep or hostile.
     *
     * @param array<string, mixed> $actor
     * @return list<string>
     */
    public static function actorMarks(array $actor): array
    {
        $marks = [];
        foreach (self::ACTOR_MARKS as $flag => $word) {
            if (($actor[$flag] ?? false) === true) {
                $marks[] = $word;
            }
        }

        return $marks;
    }

    /**
     * Splits equipped items into the worn ones and the ones in hand, by their item names.
     *
     * @return array{worn: list<string>, held: list<string>}
     */
    public static function wornAndHeld(mixed $equipped): array
    {
        $names = ['worn' => [], 'held' => []];
        foreach (is_array($equipped) ? $equipped : [] as $item) {
            if (is_array($item) && is_string($item['name'] ?? null)) {
                $names[in_array($item['slot'] ?? null, self::HAND_SLOTS, true) ? 'held' : 'worn'][] = $item['name'];
            }
        }

        return $names;
    }

    /**
     * Keeps the known state values: a posture, true flags, and the furniture and combat target names.
     *
     * @return array<string, mixed>
     */
    private static function state(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $state = [];
        if (in_array($raw['posture'] ?? null, self::POSTURES, true)) {
            $state['posture'] = $raw['posture'];
        }
        foreach (self::STATE_FLAGS as $flag) {
            if (($raw[$flag] ?? null) === true) {
                $state[$flag] = true;
            }
        }
        foreach (['furniture', 'combat_target'] as $field) {
            $name = self::name($raw[$field] ?? null, self::MAX_NAME_CHARS);
            if ($name !== '') {
                $state[$field] = $name;
            }
        }

        return $state;
    }

    /**
     * Keeps at most MAX_EQUIPPED named items, each with its slot when the game named a known one.
     *
     * @return list<array{name: string, slot: ?string}>
     */
    private static function equipped(mixed $raw): array
    {
        $items = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            $name = is_array($row) ? self::name($row['name'] ?? null, self::MAX_NAME_CHARS) : '';
            if ($name === '' || count($items) >= self::MAX_EQUIPPED) {
                continue;
            }
            $items[] = ['name' => $name, 'slot' => in_array($row['slot'] ?? null, self::SLOTS, true) ? $row['slot'] : null];
        }

        return $items;
    }

    /**
     * Keeps health, stamina and magicka readings that have a finite current value and a maximum above zero.
     *
     * @return array<string, array{current: float, max: float}>
     */
    private static function condition(mixed $raw): array
    {
        $condition = [];
        foreach (['health', 'stamina', 'magicka'] as $stat) {
            $current = $raw[$stat]['current'] ?? null;
            $max = $raw[$stat]['max'] ?? null;
            if ((is_int($current) || is_float($current)) && (is_int($max) || is_float($max))
                && is_finite((float) $current) && is_finite((float) $max) && $max > 0) {
                $condition[$stat] = ['current' => (float) $current, 'max' => (float) $max];
            }
        }

        // Only readings the condition words know about are worth keeping.
        return ConditionObservation::describe($condition) === [] ? [] : $condition;
    }

    /**
     * Keeps what the game read about the player: race, sex, equipment, physical holds and two flags.
     *
     * @return array<string, mixed>
     */
    private static function player(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $player = [];
        $race = self::name($raw['race'] ?? null, self::MAX_RACE_CHARS);
        if ($race !== '') {
            $player['race'] = $race;
        }
        if (in_array($raw['sex'] ?? null, ['male', 'female'], true)) {
            $player['sex'] = $raw['sex'];
        }
        $equipped = self::equipped($raw['equipped'] ?? null);
        if ($equipped !== []) {
            $player['equipped'] = $equipped;
        }
        // An empty reading supersedes old grabs. Missing data means the client could not observe hands.
        if (is_array($raw['grabbed'] ?? null)) {
            $hands = $raw['grabbed'];
            if ($hands === []) {
                $player['grabbed'] = [];
            }
            foreach (isset($hands['flat']) ? ['flat'] : ['right', 'left'] as $hand) {
                $name = self::name($hands[$hand] ?? null, self::MAX_NAME_CHARS);
                if ($name !== '') {
                    $player['grabbed'][$hand] = $name;
                }
            }
        }
        foreach (['weapon_drawn', 'sneaking', 'in_combat'] as $flag) {
            if (($raw[$flag] ?? null) === true) {
                $player[$flag] = true;
            }
        }

        return $player;
    }

    /**
     * Keeps the factions a speaker is in, each "<game file>:<local form id>", for the action rules; [] when none.
     *
     * @return list<string>
     */
    private static function factions(mixed $raw): array
    {
        $factions = [];
        foreach (is_array($raw) && array_is_list($raw) ? array_slice($raw, 0, self::MAX_FACTIONS) : [] as $faction) {
            if (is_string($faction) && preg_match(ActionEligibility::FACTION_PATTERN, $faction) === 1) {
                $factions[] = $faction;
            }
        }

        return $factions;
    }

    /**
     * Keeps the observed actors: present and companions by rid and name, and nearby rows as the game sent them.
     *
     * Nearby rows are checked again by NearbyCreatures when they are read.
     *
     * @return array{present: list<array<string, mixed>>, companions: list<array{rid: string, name: string}>,
     *     nearby: list<array<string, mixed>>}|null
     */
    private static function actors(mixed $raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $rows = static function (mixed $list, int $limit): array {
            $kept = [];
            foreach (is_array($list) ? $list : [] as $actor) {
                $rid = is_array($actor) ? RuntimeId::tryParse($actor['rid'] ?? null) : null;
                $name = $rid === null ? '' : self::name($actor['name'] ?? null, self::MAX_NAME_CHARS);
                if ($rid === null || $rid->isPlayer() || $name === '' || isset($kept[$rid->value])) {
                    continue;
                }
                $row = ['rid' => $rid->value, 'name' => $name];
                $distance = $actor['distance'] ?? null;
                if ((is_int($distance) || is_float($distance)) && is_finite((float) $distance)) {
                    $row['distance'] = max(0.0, min(self::MAX_DISTANCE, (float) $distance));
                }
                foreach (['is_creature', 'in_combat', 'dead', 'far', ...array_keys(self::ACTOR_MARKS)] as $flag) {
                    if (($actor[$flag] ?? null) === true) {
                        $row[$flag] = true;
                    }
                }
                // Combat on an observed row is marked here; a direct line's own actors are marked by its admitted sample.
                if (($row['in_combat'] ?? false) === true) {
                    $row['fighting'] = true;
                }
                $kept[$rid->value] = $row;
                if (count($kept) >= $limit) {
                    break;
                }
            }

            return array_values($kept);
        };
        $actors = [
            'present' => $rows($raw['present'] ?? null, self::MAX_PRESENT),
            'companions' => $rows($raw['companions'] ?? null, self::MAX_COMPANIONS),
            'nearby' => $rows($raw['nearby'] ?? null, NearbyCreatures::MAX_ENTRIES),
        ];

        return $actors['present'] === [] && $actors['companions'] === [] && $actors['nearby'] === [] ? null : $actors;
    }

    /**
     * Returns a game name on one line without control or format characters, cut to $limit; '' when unusable.
     */
    private static function name(mixed $text, int $limit): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $line = preg_replace(['/\p{Cf}+/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $text);

        return is_string($line) ? trim(mb_substr(trim($line), 0, $limit, 'UTF-8')) : '';
    }
}
