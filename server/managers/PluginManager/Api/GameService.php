<?php

/**
 * What a plugin may send to the running game, returned by PluginContext::game().
 *
 * Every call goes through chim's game connection (notify-server, then chim.dll)
 * and is meant for the load the game is playing now. Nothing is kept across a
 * load or a disconnect, so a push never reaches the wrong save. Character ids
 * are chim ids; chim turns them into the game's actor references.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

interface GameService
{
    // The speaker of startTurn() and say() that is the narrator rather than an NPC.
    public const NARRATOR = 'narrator';
    // The lengths of a turn: one short line, or a full dialogue turn with the NPC's actions and Rechat.
    public const SHORT = 'short';
    public const FULL = 'full';
    // The sender of giveLetter() that is the game's courier rather than an NPC.
    public const COURIER = 'courier';
    // The player, as giveLetter()'s recipient.
    public const PLAYER = 'player';

    /**
     * Shows one HUD line, 1 to 160 characters; with ['chat' => true] also a system line in CHIM's chat. False when dropped.
     *
     * ['delay_seconds' => 1..3600] holds the line in chim and sends it later, unless the game loads or disconnects first.
     *
     * @param array{chat?: bool, delay_seconds?: int} $options
     * @throws \InvalidArgumentException When the text or an option is out of range.
     */
    public function notify(string $text, array $options = []): bool;

    /**
     * Starts a turn by an NPC or the narrator and returns its turn id: the one way a plugin makes the AI speak.
     *
     * $speaker is a character id or self::NARRATOR. $instruction (1 to 4,000 characters) says what the line is
     * about. The game asks for the turn when nobody else is speaking, and a newer player line, a cell change or a
     * load cancels it like any other reply. Every dialogue hook runs with turnKind plugin_turn, and how the turn
     * ended reaches this plugin's plugin.turn.completed with the same turn id.
     *
     * Options: 'length' => 'full' (the default for an NPC) runs the player-turn pipeline: a reply of normal length,
     * the actions the game offers that NPC, forced emotion and listener, and Rechat unless 'rechat' => false;
     * 'as_player' (1 to 1,000 characters) is shown and recorded first as the player's own line and answered.
     * 'length' => 'short' writes one short line with no actions, like a comment, at most 'max_words' (1 to 60,
     * default 60) words; it also takes 'as_player'. The narrator's turn is always short: one narration line.
     *
     * @param array{length?: string, as_player?: string, rechat?: bool, max_words?: int} $options
     * @throws GameNotConnectedException When no game is connected.
     * @throws \InvalidArgumentException When a text or an option is out of range, the NPC is unknown, or the plugin
     *     already started 4 turns in the last 10 seconds.
     */
    public function startTurn(int|string $speaker, string $instruction, array $options = []): string;

    /**
     * Starts a Director scene among 1 to 6 NPCs and returns its moment id; null when dropped.
     *
     * $instruction (1 to 1,000 characters) is the scene direction and $characterIds the cast in speaking order.
     * chim's Director plans the scene with each actor's offered actions and the game plays it when nobody else is
     * speaking, like a scene the player starts. Dropped when Director Mode is off, no Director model is set, or
     * the plugin called it more than twice in 10 seconds.
     *
     * @param list<int> $characterIds
     * @throws GameNotConnectedException When no game is connected or the game did not take the push.
     * @throws \InvalidArgumentException When the direction or the cast is out of range or an NPC is unknown.
     */
    public function director(string $instruction, array $characterIds): ?string;

    /**
     * Runs one of this plugin's actions in game (manifest actions.<Name>.game.script) and returns its request id.
     *
     * The result arrives in plugin.action.completed. $arguments is a small JSON object handed to the
     * script as argsJson.
     *
     * @param array<string, bool|int|float|string> $arguments
     * @throws GameNotConnectedException When no game is connected.
     * @throws \InvalidArgumentException When the action has no game script or an argument is invalid.
     */
    public function runAction(
        int $actorCharacterId,
        string $action,
        ?int $targetCharacterId = null,
        float $value = 0.0,
        array $arguments = [],
    ): string;

    /**
     * Sends the mod event CHIM_Plugin_<snake id>_<name> to Papyrus and C++ listeners. False when dropped.
     *
     * $json (at most 4 KiB once encoded) becomes strArg and $num numArg. ['delay_seconds' => 1..3600] holds it like notify().
     *
     * @param array<string, mixed> $json
     * @param array{delay_seconds?: int} $options
     * @throws \InvalidArgumentException When the name, the JSON or an option is out of range.
     */
    public function sendModEvent(string $name, array $json = [], float $num = 0.0, array $options = []): bool;

    /**
     * Starts a scoped override for an NPC, as CHIM_API.BeginOverride. False when dropped.
     *
     * Keys: mute ("true"), busy ("true"), listen_distance ("64" to "4096") and comment_cooldown
     * ("0" to "3600" seconds). $scopeId is 1 to 64 characters chosen by the plugin.
     *
     * @throws \InvalidArgumentException When the key, the value or the scope is not allowed.
     */
    public function beginOverride(int $characterId, string $key, string $value, string $scopeId): bool;

    /**
     * Ends every override of a scope, as CHIM_API.EndOverride. False when dropped.
     */
    public function endOverride(string $scopeId): bool;

    /**
     * Speaks one fixed line in game without the LLM. False when dropped.
     *
     * $speaker is a character id or self::NARRATOR, and $text 1 to 500 characters. chim voices the line with the
     * speaker's own voice (tts.text runs) and sends it as plugin.say; a line whose voice fails goes as text only. The
     * line is not written to the dialogue history; record it yourself with core()->recordEvent() when NPCs should
     * remember it. Synthesis blocks, so call it outside filters the game waits on.
     * ['voice' => false] sends the text only. ['delay_seconds' => 1..3600] holds the line like notify().
     *
     * @param array{delay_seconds?: int, voice?: bool} $options
     * @throws \InvalidArgumentException When the speaker, the text or an option is not acceptable.
     */
    public function say(int|string $speaker, string $text, array $options = []): bool;

    /**
     * Stops speech in game now and drops the lines still waiting to be spoken. False when dropped.
     *
     * $target is a character id, self::NARRATOR, or "all" for every speaker. Sent as plugin.interrupt.
     *
     * @throws \InvalidArgumentException When the target is not acceptable.
     */
    public function interrupt(int|string $target = 'all'): bool;

    /**
     * Gives the player a readable letter in game, sent as plugin.letter. False when dropped.
     *
     * $from is the NPC who wrote it, or self::COURIER for a letter with no NPC sender; $recipient is self::PLAYER.
     * $title is one line of 1 to 120 characters and $body 1 to 4,000 characters. The game shows a letter's text by its
     * title, so chim adds " 2", " 3"... to a title that a Background Life letter of this playthrough, or a plugin
     * letter of the last two days, already has. The game places the note with the courier, as Background Life letters
     * are carried; ['delivery' => 'hand'] has an NPC sender that is near the player hand it over instead.
     * ['delay_seconds' => 1..3600] holds it like notify(). Record the letter with core()->recordEvent() when NPCs
     * should remember it.
     *
     * @param array{delivery?: string, delay_seconds?: int} $options
     * @throws \InvalidArgumentException When the sender, the recipient, a text or an option is not acceptable.
     */
    public function giveLetter(int|string $from, string $recipient, string $title, string $body, array $options = []): bool;
}
