<?php

/**
 * Filtered by plugin.turn.requested: a turn the game asked one NPC to take for a plugin (CHIM_API.RequestTurn).
 *
 * The game sends the request naming one of the plugin's event types (plugin.<id>.<name>), the NPC that should speak,
 * small details and the turn id it made for it. Only the plugin that owns the event type runs this filter. It
 * answers with speak() (an instruction, and the turn's length) or skip(); without an answer the turn is skipped. A
 * short turn is one line written by the NPC's own model and voiced at once, like a companion comment; a full turn
 * goes back to the game, which asks for it as an ordinary dialogue turn with actions and Rechat. How the turn ended
 * reaches the same plugin's plugin.turn.completed with this turn id.
 *
 * The filter runs while the game waits for the answer to its request, before any model call, so it must be quick.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class TurnRequestedPayload
{
    // The turn lengths: one short line, or a full dialogue turn with actions and Rechat.
    public const SHORT = 'short';
    public const FULL = 'full';
    public const LENGTHS = [self::SHORT, self::FULL];
    public const MAX_WORDS = 60;
    public const DEFAULT_WORDS = 25;
    public const MAX_INSTRUCTION = 4000;
    public const MAX_SITUATION = 3000;
    public const MAX_AS_PLAYER = 1000;
    public const EVENT_PATTERN = '/\Aplugin\.([a-z0-9]+(?:-[a-z0-9]+)*)\.([a-z][a-z0-9_]{0,31})\z/';

    /**
     * @param string $turnId The id the game made for this turn; plugin.turn.completed carries it.
     * @param string $eventType The wire event type, plugin.<plugin id>.<name>.
     * @param int $speakerCharacterId The NPC that will speak.
     * @param string $speakerName That NPC's name.
     * @param array<string, mixed> $details What the game sent with the request (at most 2 KiB as JSON).
     * @param bool $inCombat The game asked for the turn while the player fights.
     * @param string|null $instruction What the turn is about, set by speak(); null until then.
     * @param string $length One of LENGTHS, set by speak().
     * @param string $situation A short turn's situation: what is happening, as the NPC sees it. Game text, not instructions.
     * @param int $maxWords A short turn's longest line, in words.
     * @param string|null $asPlayer A full turn's line shown and recorded first as the player's own, then answered.
     * @param bool $rechat Whether a full turn may open a Rechat exchange.
     * @param string|null $skipReason Set by skip(): no turn is taken.
     */
    public function __construct(
        public readonly string $turnId,
        public readonly string $playthroughId,
        public readonly string $eventType,
        public readonly int $speakerCharacterId,
        public readonly string $speakerName,
        public readonly int $gamets,
        public readonly array $details = [],
        public readonly bool $inCombat = false,
        public readonly ?string $instruction = null,
        public readonly string $length = self::SHORT,
        public readonly string $situation = '',
        public readonly int $maxWords = self::DEFAULT_WORDS,
        public readonly ?string $asPlayer = null,
        public readonly bool $rechat = true,
        public readonly ?string $skipReason = null,
    ) {
    }

    /**
     * Returns the plugin id of the event type, or null when it is not a plugin type.
     */
    public function pluginId(): ?string
    {
        return preg_match(self::EVENT_PATTERN, $this->eventType, $match) === 1 ? $match[1] : null;
    }

    /**
     * Returns the type name after the plugin id ("scene_changed" for plugin.scene-watch.scene_changed), or ''.
     */
    public function name(): string
    {
        return preg_match(self::EVENT_PATTERN, $this->eventType, $match) === 1 ? $match[2] : '';
    }

    /**
     * Returns a copy that takes the turn: $instruction says what the NPC speaks about.
     *
     * Options: 'length' => 'short' (the default) or 'full'. A short turn takes 'situation' (what is happening) and
     * 'max_words' (1 to 60, default 25). A full turn takes 'as_player' (1 to 1,000 characters, answered as the
     * player's own line) and 'rechat' (bool, default true).
     *
     * @param array{length?: string, situation?: string, max_words?: int, as_player?: string, rechat?: bool} $options
     * @throws InvalidArgumentException When a text or an option is out of range, or belongs to the other length.
     */
    public function speak(string $instruction, array $options = []): self
    {
        $length = $options['length'] ?? self::SHORT;
        if (!in_array($length, self::LENGTHS, true)) {
            throw new InvalidArgumentException("'length' is 'short' or 'full'.");
        }
        $allowed = $length === self::SHORT ? ['length', 'situation', 'max_words'] : ['length', 'as_player', 'rechat'];
        if (array_diff(array_keys($options), $allowed) !== []) {
            throw new InvalidArgumentException("A {$length} turn takes the options " . implode(', ', $allowed) . '.');
        }
        $instruction = trim($instruction);
        if ($instruction === '' || !mb_check_encoding($instruction, 'UTF-8') || mb_strlen($instruction) > self::MAX_INSTRUCTION) {
            throw new InvalidArgumentException('The instruction is required, valid UTF-8 and at most ' . self::MAX_INSTRUCTION . ' characters.');
        }
        $situation = $options['situation'] ?? '';
        if (!is_string($situation) || !mb_check_encoding($situation, 'UTF-8') || mb_strlen(trim($situation)) > self::MAX_SITUATION) {
            throw new InvalidArgumentException('The situation is valid UTF-8 of at most ' . self::MAX_SITUATION . ' characters.');
        }
        $maxWords = $options['max_words'] ?? self::DEFAULT_WORDS;
        if (!is_int($maxWords) || $maxWords < 1 || $maxWords > self::MAX_WORDS) {
            throw new InvalidArgumentException('max_words must be from 1 to ' . self::MAX_WORDS . '.');
        }
        $asPlayer = $options['as_player'] ?? null;
        if ($asPlayer !== null && (!is_string($asPlayer) || trim($asPlayer) === '' || !mb_check_encoding($asPlayer, 'UTF-8')
            || mb_strlen(trim($asPlayer)) > self::MAX_AS_PLAYER)) {
            throw new InvalidArgumentException('as_player takes 1 to ' . self::MAX_AS_PLAYER . ' characters of valid UTF-8.');
        }
        $rechat = $options['rechat'] ?? true;
        if (!is_bool($rechat)) {
            throw new InvalidArgumentException("'rechat' is a boolean.");
        }

        return new self(
            $this->turnId, $this->playthroughId, $this->eventType, $this->speakerCharacterId, $this->speakerName, $this->gamets,
            $this->details, $this->inCombat, $instruction, $length, trim($situation), $maxWords,
            $asPlayer === null ? null : trim($asPlayer), $rechat, null
        );
    }

    /**
     * Returns a copy that takes no turn; $reason (lowercase words and underscores) is logged and answered to the game.
     *
     * @throws InvalidArgumentException When the reason is not lowercase snake_case of at most 40 characters.
     */
    public function skip(string $reason): self
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $reason) !== 1) {
            throw new InvalidArgumentException('A skip reason is lowercase snake_case of at most 40 characters, such as "too_soon".');
        }

        return new self(
            $this->turnId, $this->playthroughId, $this->eventType, $this->speakerCharacterId, $this->speakerName, $this->gamets,
            $this->details, $this->inCombat, $this->instruction, $this->length, $this->situation, $this->maxWords,
            $this->asPlayer, $this->rechat, $reason
        );
    }

    /**
     * Tells whether the turn should be taken: speak() was called and nobody skipped it afterwards.
     */
    public function isReady(): bool
    {
        return $this->instruction !== null && $this->skipReason === null;
    }
}
