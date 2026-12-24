<?php

/**
 * Holds a validated save.created or save.loaded signal sent by the DLL.
 *
 * A signal names its type, the playthrough and the game time of the save.
 * session_id is optional: the UUID the DLL created for the load (or new game)
 * it is playing, kept only for the log. The server stores nothing for it.
 * The fields of the retired guarded protocol (operation_id, client_load_id,
 * expected_control_revision, load_generation, starts_load and
 * registration_protocol) are refused, so a client that still sends them
 * learns that this server does not follow them instead of being half
 * understood.
 *
 * The optional "player" object reports the character the game is playing:
 * name, race, level, location and save_file, each optional. A malformed
 * "player" is logged once and ignored as a whole; it never refuses the
 * signal, and a signal without it behaves as before.
 *
 * On save.created, "new_game": true marks the signal a new game sends before
 * any save exists: the playthrough starts without a save point.
 */
declare(strict_types=1);

namespace Chim\Managers\SaveState;

use Chim\Lib\Logger;
use InvalidArgumentException;

final class SaveSignal
{
    public const SAVE_CREATED = 'save.created';
    public const SAVE_LOADED = 'save.loaded';

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
    private const RETIRED_FIELDS = [
        'operation_id',
        'client_load_id',
        'expected_control_revision',
        'load_generation',
        'starts_load',
        'registration_protocol',
    ];
    // The text keys of "player" and their limits in UTF-8 bytes.
    // voice_type: the lowercase editor ID of the player's voice type, as NPC registration sends voice_id.
    private const PLAYER_TEXT = ['name' => 64, 'race' => 64, 'voice_type' => 128, 'location' => 128, 'save_file' => 256];
    private const PLAYER_LEVEL_MAX = 1000;

    /**
     * Keeps already validated values; use fromArray() to create one.
     *
     * @param string $type save.created or save.loaded.
     * @param string $playthroughId Lowercase UUID the DLL keeps in the SKSE co-save.
     * @param int $gamets In-game time of the save.
     * @param string|null $sessionId Lowercase UUID of the load the game is playing, for the log; null when not sent.
     * @param array{name?: string, race?: string, level?: int, location?: string, save_file?: string}|null $player
     *        The known values the game reported, unknown (empty) and missing keys left out; null when not sent or malformed.
     * @param bool $newGame True for the save.created of a new game, which has no save on disk yet.
     */
    private function __construct(
        public readonly string $type,
        public readonly string $playthroughId,
        public readonly int $gamets,
        public readonly ?string $sessionId = null,
        public readonly ?array $player = null,
        public readonly bool $newGame = false,
    ) {
    }

    /**
     * Validates the decoded request body for the expected signal type.
     *
     * @throws InvalidArgumentException When the type, playthrough_id, gamets or session_id is invalid, or a retired field is sent.
     */
    public static function fromArray(mixed $input, string $expectedType): self
    {
        if (!is_array($input) || ($input['type'] ?? null) !== $expectedType) {
            throw new InvalidArgumentException("The request type must be {$expectedType}.");
        }
        foreach (self::RETIRED_FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                throw new InvalidArgumentException(
                    "The {$field} field belongs to the retired guarded save protocol, which this server no longer follows; "
                    . 'send type, playthrough_id, gamets and optionally session_id.'
                );
            }
        }

        $playthroughId = self::uuid($input['playthrough_id'] ?? null, 'playthrough_id');
        $gamets = $input['gamets'] ?? null;
        if (!is_int($gamets) || $gamets < 0) {
            throw new InvalidArgumentException('The gamets field must be a non-negative integer.');
        }
        // Only a missing field means "not sent"; a sent null or any other non-UUID is refused.
        $sessionId = array_key_exists('session_id', $input) ? self::uuid($input['session_id'], 'session_id') : null;

        $player = array_key_exists('player', $input) ? self::player($input['player'], $playthroughId) : null;

        $newGame = $expectedType === self::SAVE_CREATED && ($input['new_game'] ?? false) === true;

        return new self($expectedType, $playthroughId, $gamets, $sessionId, $player, $newGame);
    }

    /**
     * Reads the optional "player" object; returns null, after one log line, when any part of it is malformed.
     *
     * Unknown keys are ignored. An empty text means unknown and is left out, like a missing key, so the stored
     * value is kept.
     *
     * @return array{name?: string, race?: string, voice_type?: string, level?: int, location?: string, save_file?: string}|null
     */
    private static function player(mixed $value, string $playthroughId): ?array
    {
        $problem = null;
        $player = [];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $problem = 'it is not an object';
        } else {
            foreach (self::PLAYER_TEXT as $key => $maxBytes) {
                if (!array_key_exists($key, $value)) {
                    continue;
                }
                $text = $value[$key];
                if (!is_string($text) || preg_match('//u', $text) !== 1) {
                    $problem = "{$key} is not UTF-8 text";
                    break;
                }
                $text = trim($text);
                if (strlen($text) > $maxBytes) {
                    $problem = "{$key} is longer than {$maxBytes} bytes";
                    break;
                }
                if (preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
                    $problem = "{$key} holds a control character";
                    break;
                }
                if ($text !== '') {
                    $player[$key] = $text;
                }
            }
            if ($problem === null && array_key_exists('level', $value)) {
                $level = $value['level'];
                if (!is_int($level) || $level < 1 || $level > self::PLAYER_LEVEL_MAX) {
                    $problem = 'level is not an integer from 1 to ' . self::PLAYER_LEVEL_MAX;
                } else {
                    $player['level'] = $level;
                }
            }
        }
        if ($problem !== null) {
            Logger::log(Logger::WARN, 'SaveState', sprintf(
                'The player object of %s was ignored because %s; the save or load runs without it.',
                $playthroughId,
                $problem
            ));

            return null;
        }

        return $player;
    }

    /**
     * Reads a UUID value and returns it trimmed and lowercase.
     *
     * @throws InvalidArgumentException When the value is missing or not a UUID.
     */
    private static function uuid(mixed $value, string $field): string
    {
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException("The {$field} field must be a UUID.");
        }

        return $uuid;
    }
}
