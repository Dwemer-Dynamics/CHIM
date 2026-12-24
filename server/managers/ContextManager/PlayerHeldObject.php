<?php

/**
 * The object the player holds with the grab key (or in a VR hand) while saying a line: player_held_object,
 * {name, owner?}, in a dialogue.request.
 *
 * It is a fact of the scene, told to the answering NPC whether or not the NPC may take the object: taking it is the
 * separate take_held_item offer (TakeHeldItemAction). "owner" is the name of the NPC the object belongs to, sent only
 * when the game knows one and it is not the player. A missing or malformed value adds nothing to the prompt.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class PlayerHeldObject
{
    /** The request field. */
    public const FIELD = 'player_held_object';

    /** Longest object or owner name read, in bytes. */
    public const MAX_NAME_BYTES = 160;

    /**
     * Returns what the player holds on this line, or null when the request names nothing usable.
     *
     * The player's sex comes from the scene observation of the same request, when the game read it.
     *
     * @param array<string, mixed> $input The dialogue request.
     * @param string|null $offeredName The item of a take_held_item offer, used when an older game sends no
     *     player_held_object.
     * @return array{name: string, owner?: string, sex?: string}|null
     */
    public static function fromRequest(array $input, ?string $offeredName = null): ?array
    {
        $raw = is_array($input[self::FIELD] ?? null) ? $input[self::FIELD] : [];
        $name = self::cleanName($raw['name'] ?? null) ?? self::cleanName($offeredName);
        if ($name === null) {
            return null;
        }
        $held = ['name' => $name];
        $owner = self::cleanName($raw['owner'] ?? null);
        if ($owner !== null) {
            $held['owner'] = $owner;
        }
        $observed = $input[SceneObservation::FIELD] ?? null;
        $sex = is_array($observed) && is_array($observed['player'] ?? null) ? ($observed['player']['sex'] ?? null) : null;
        if ($sex === 'male' || $sex === 'female') {
            $held['sex'] = $sex;
        }

        return $held;
    }

    /**
     * Returns one clean name line, or null when the value is not one.
     */
    private static function cleanName(mixed $name): ?string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        return $clean === '' || strlen($clean) > self::MAX_NAME_BYTES || preg_match('/\p{Cc}/u', $clean) !== 0 ? null : $clean;
    }
}
