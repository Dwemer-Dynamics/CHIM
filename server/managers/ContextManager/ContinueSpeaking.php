<?php

/**
 * Continue Speaking: the player presses the chat's Continue Speaking button, says nothing, and the NPC the game
 * chose carries on talking.
 *
 * The game posts dialogue/observe with input_mode "continue" and no dialogue.text or dialogue.observation. The
 * server writes the observation itself, so a client can never put words in the player's mouth or the NPC's: the
 * only scene data the NPC reads is that the player stayed silent and is waiting. It is an observation turn, so no
 * player line is recorded and no direct-line action is offered; the NPC's reply is stored and played like any other.
 *
 * Inject & Chat posts a Director scene note first and then sends this turn with dialogue.scene_note, the note's
 * chain_id. The server reads that note's text from its own store (never from the request), shows it as what just
 * happened in the scene and asks the NPC to react to it instead of only carrying on the conversation.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\PromptManager\PromptWording;
use Chim\Lib\PlayerName;
use InvalidArgumentException;

final class ContinueSpeaking
{
    /** The input_mode the game sends. */
    public const INPUT_MODE = 'continue';

    /** The dialogue field that names the scene note Inject & Chat just posted. */
    public const SCENE_NOTE_FIELD = 'scene_note';

    /** The prompt section the server-written observation is shown in. */
    public const SECTION = 'scene_observation';

    /** The turn that asks the NPC to go on; the observation follows it. */
    public const TURN = 'The player says nothing and waits for you to go on. Carry on the conversation in character: '
        . 'continue your last thought, add something new to the topic, or move it along naturally. '
        . 'Do not repeat what was already said and do not ask the player to speak first.';

    /** The turn of Inject & Chat: the NPC reacts to the scene note shown in the observation. */
    public const REACT_TURN = 'Something just happened in the scene, described in the observation below. '
        . 'React to it now, in character, as your very next line: say what you make of it or what you do about it. '
        . 'Do not just carry on the earlier topic as if nothing happened, and do not repeat the description word for word.';

    /**
     * Returns true when the request is a Continue Speaking turn.
     *
     * @param array<string, mixed> $input The dialogue request.
     */
    public static function isRequest(array $input): bool
    {
        $dialogue = $input['dialogue'] ?? null;

        return is_array($dialogue) && ($dialogue['input_mode'] ?? null) === self::INPUT_MODE;
    }

    /**
     * Returns the scene note chain_id an Inject & Chat turn names, lower-cased, or null for a plain Continue Speaking.
     *
     * @param array<string, mixed> $input The dialogue request.
     * @throws InvalidArgumentException When the field is present but is not a UUID.
     */
    public static function sceneNoteId(array $input): ?string
    {
        $dialogue = $input['dialogue'] ?? null;
        if (!self::isRequest($input) || !is_array($dialogue) || !array_key_exists(self::SCENE_NOTE_FIELD, $dialogue)) {
            return null;
        }
        $value = $dialogue[self::SCENE_NOTE_FIELD];
        $uuid = is_string($value) ? strtolower(trim($value)) : '';
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $uuid) !== 1) {
            throw new InvalidArgumentException('The dialogue.scene_note field must be a UUID.');
        }

        return $uuid;
    }

    /**
     * Returns the turn that asks the NPC to speak: a reaction for Inject & Chat, otherwise carrying on.
     *
     * @param array<string, mixed> $input The dialogue request.
     */
    public static function turn(array $input): string
    {
        return PromptWording::owned(self::sceneNoteId($input) !== null ? 'inject_react' : 'continue_speaking');
    }

    /**
     * Returns the observation the NPC reads for this turn, written by the server.
     *
     * The game sends no words for this turn; any text or observation it adds is refused, so nothing from the client
     * reaches the prompt as the player's speech or as scene data. For Inject & Chat the caller passes the text of the
     * stored scene note the request named.
     *
     * @param array<string, mixed> $dialogue The request's dialogue object.
     * @param string|null $sceneNote The stored scene note text the turn reacts to, or null for plain Continue Speaking.
     * @throws InvalidArgumentException When the dialogue carries text or an observation.
     */
    public static function observation(array $dialogue, ?string $sceneNote = null): string
    {
        if (array_key_exists('text', $dialogue) || array_key_exists('observation', $dialogue)) {
            throw new InvalidArgumentException('Continue Speaking carries no text and no observation.');
        }
        if ($sceneNote !== null) {
            return 'Just now, in the scene: ' . $sceneNote;
        }

        return PlayerName::forDisplay() . ' stays silent and waits for you to continue.';
    }
}
