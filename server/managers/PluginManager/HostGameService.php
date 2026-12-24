<?php

/**
 * One plugin's GameService: checks each call against the spec's limits and rates, then hands it to GameBridge.
 *
 * Rates are counted from the stored push rows, so they hold across PHP
 * processes: notify and startTurn 4, sendModEvent 8, giveLetter 2, director 2 per 10 seconds. A call over
 * the rate, or one with no game loaded, returns false (startTurn and
 * runAction throw GameNotConnectedException instead, and startTurn over its rate throws InvalidArgumentException).
 * Turns the game asked for (CHIM_API.RequestTurn) are paced by the game and do not count against startTurn's rate.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglLetter;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\GameService;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class HostGameService implements GameService
{
    // Pushes allowed per plugin in RATE_WINDOW_SECONDS, by kind. "turn" counts every turn the plugin started,
    // including followUp() turns, because each one waits up to GameBridge::TURN_LIFETIME_SECONDS and runs a model reply.
    private const RATES = [
        'notify' => 4, 'mod_event' => 8, 'say' => 4, 'interrupt' => 4, 'letter' => 2, 'director' => 2, 'turn' => 4,
    ];
    // interrupt()'s target for every speaker.
    public const INTERRUPT_ALL = 'all';
    private const RATE_WINDOW_SECONDS = 10;
    private const MAX_DELAY_SECONDS = 3600;
    private const MAX_NOTIFY_CHARACTERS = 160;
    private const MAX_MOD_EVENT_BYTES = 4096;
    private const MAX_INSTRUCTION_CHARACTERS = 4000;
    // as_player in Unicode characters, not bytes; the game checks plugin.turn's as_player and line by the same rule.
    private const MAX_AS_PLAYER_CHARACTERS = 1000;
    // A Director scene direction, as the scene route takes it.
    private const MAX_DIRECTION_CHARACTERS = 1000;
    private const MAX_DIRECTOR_CAST = 6;
    private const MAX_ARGUMENTS_BYTES = 1024;
    private const MOD_EVENT_NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/';
    // giveLetter() limits: the Background Life letter title, and a body well inside the game's 16,000 bytes.
    private const MAX_LETTER_TITLE_CHARACTERS = 120;
    private const MAX_LETTER_BODY_CHARACTERS = 4000;
    private const LETTER_DELIVERIES = ['courier', 'hand'];
    // The longest line of a short turn, in words, and its default; a full turn uses the NPC's own reply length.
    public const MAX_TURN_WORDS = 60;

    private ?HostTtsService $tts = null;

    /**
     * @param array<string, array{cooldown_seconds: int, cooldown_scope?: string, available_to: list<string>, confirmation: string, script: ?string}> $actions
     *     The plugin's manifest "actions".
     */
    public function __construct(
        private readonly string $pluginId,
        private readonly array $actions = [],
        private readonly GameBridge $bridge = new GameBridge(),
    ) {
    }

    /**
     * Shows one HUD line, and with "chat" a system line in CHIM's chat.
     */
    public function notify(string $text, array $options = []): bool
    {
        $text = trim($text);
        if ($text === '' || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_NOTIFY_CHARACTERS) {
            throw new InvalidArgumentException('notify() takes 1 to ' . self::MAX_NOTIFY_CHARACTERS . ' characters of valid UTF-8.');
        }
        $chat = $options['chat'] ?? false;
        if (!is_bool($chat) || array_diff(array_keys($options), ['chat', 'delay_seconds']) !== []) {
            throw new InvalidArgumentException('notify() options are "chat" (bool) and "delay_seconds".');
        }

        return $this->send('notify', ['text' => $text, 'chat' => $chat], self::delay($options));
    }

    /**
     * Starts a short or full turn by an NPC, or a narration line; the game asks for it when the floor is free.
     */
    public function startTurn(int|string $speaker, string $instruction, array $options = []): string
    {
        if (is_string($speaker) && $speaker !== self::NARRATOR) {
            throw new InvalidArgumentException('The speaker is a character id or GameService::NARRATOR.');
        }
        $instruction = trim($instruction);
        if ($instruction === '' || !mb_check_encoding($instruction, 'UTF-8') || mb_strlen($instruction) > self::MAX_INSTRUCTION_CHARACTERS) {
            throw new InvalidArgumentException('The instruction takes 1 to ' . self::MAX_INSTRUCTION_CHARACTERS . ' characters of valid UTF-8.');
        }
        if (array_diff(array_keys($options), ['length', 'as_player', 'rechat', 'max_words']) !== []) {
            throw new InvalidArgumentException('startTurn() options are "length", "as_player", "rechat" and "max_words".');
        }
        // The narrator speaks one narration line, so its turn is short.
        $length = $options['length'] ?? ($speaker === self::NARRATOR ? self::SHORT : self::FULL);
        if (!in_array($length, [self::SHORT, self::FULL], true) || ($speaker === self::NARRATOR && $length !== self::SHORT)) {
            throw new InvalidArgumentException("'length' is 'short' or 'full'; the narrator's turn is always short.");
        }
        $rechat = $options['rechat'] ?? true;
        $maxWords = $options['max_words'] ?? self::MAX_TURN_WORDS;
        if (!is_bool($rechat) || ($length === self::SHORT && array_key_exists('rechat', $options))) {
            throw new InvalidArgumentException("'rechat' is a boolean, and only a full turn takes it.");
        }
        if (!is_int($maxWords) || $maxWords < 1 || $maxWords > self::MAX_TURN_WORDS || ($length === self::FULL && array_key_exists('max_words', $options))) {
            throw new InvalidArgumentException("'max_words' is 1 to " . self::MAX_TURN_WORDS . ', and only a short turn takes it.');
        }
        $asPlayer = $options['as_player'] ?? null;
        if ($asPlayer !== null) {
            $asPlayer = is_string($asPlayer) ? trim($asPlayer) : '';
            if ($asPlayer === '' || !mb_check_encoding($asPlayer, 'UTF-8') || mb_strlen($asPlayer) > self::MAX_AS_PLAYER_CHARACTERS) {
                throw new InvalidArgumentException('as_player takes 1 to ' . self::MAX_AS_PLAYER_CHARACTERS . ' characters of valid UTF-8.');
            }
        }

        // startTurn() returns a turn id, so a call over the rate is refused like a bad argument rather than answering null.
        if ($this->overRate('turn')) {
            throw new InvalidArgumentException('startTurn() is over its rate of ' . self::RATES['turn'] . ' turns per '
                . self::RATE_WINDOW_SECONDS . ' seconds; the turn was not started.');
        }

        return $this->bridge->startTurn(
            $this->pluginId, $speaker, $instruction, $asPlayer, $maxWords, 'start_turn', full: $length === self::FULL, rechat: $rechat
        );
    }

    /**
     * Offers a Director scene among the given NPCs; the game starts it through the Director scene route.
     */
    public function director(string $instruction, array $characterIds): ?string
    {
        $instruction = trim($instruction);
        if ($instruction === '' || !mb_check_encoding($instruction, 'UTF-8') || mb_strlen($instruction) > self::MAX_DIRECTION_CHARACTERS
            || preg_match('/\p{Cc}/u', $instruction) === 1) {
            throw new InvalidArgumentException('The direction takes 1 to ' . self::MAX_DIRECTION_CHARACTERS . ' characters of one-line UTF-8.');
        }
        if ($characterIds === [] || !array_is_list($characterIds) || count($characterIds) > self::MAX_DIRECTOR_CAST
            || count(array_unique($characterIds, SORT_REGULAR)) !== count($characterIds)) {
            throw new InvalidArgumentException('The cast is a list of 1 to ' . self::MAX_DIRECTOR_CAST . ' different character ids.');
        }
        foreach ($characterIds as $characterId) {
            if (!is_int($characterId) || $characterId < 1) {
                throw new InvalidArgumentException('The cast is a list of character ids.');
            }
        }
        if (GameBridge::session() === null) {
            throw new GameNotConnectedException('No game is connected, so the scene cannot start.');
        }
        if ($this->overRate('director')) {
            return null;
        }

        return $this->bridge->director($this->pluginId, $instruction, $characterIds);
    }

    /**
     * Runs one of this plugin's actions in game, outside dialogue.
     */
    public function runAction(int $actorCharacterId, string $action, ?int $targetCharacterId = null, float $value = 0.0, array $arguments = []): string
    {
        $declaration = $this->actions[$action] ?? null;
        if ($declaration === null || $declaration['script'] === null) {
            throw new InvalidArgumentException("Action '{$action}' has no \"actions.{$action}.game.script\" in plugin.json.");
        }
        foreach ($arguments as $name => $argument) {
            if (!is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $name) !== 1 || !is_scalar($argument)) {
                throw new InvalidArgumentException('Action arguments are snake_case names with a bool, number or string value.');
            }
        }
        if (strlen(json_encode((object) $arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_ARGUMENTS_BYTES) {
            throw new InvalidArgumentException('Action arguments must be at most ' . self::MAX_ARGUMENTS_BYTES . ' bytes once encoded.');
        }
        if (GameBridge::session() === null) {
            throw new GameNotConnectedException('No game is connected, so the action cannot run.');
        }

        return $this->bridge->runAction($this->pluginId, $action, $declaration, $actorCharacterId, $targetCharacterId, $value, $arguments, 'run_action');
    }

    /**
     * Sends CHIM_Plugin_<snake id>_<name> with a JSON object and a number.
     */
    public function sendModEvent(string $name, array $json = [], float $num = 0.0, array $options = []): bool
    {
        if (preg_match(self::MOD_EVENT_NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('A mod event name is lowercase snake_case of at most 32 characters.');
        }
        if (array_diff(array_keys($options), ['delay_seconds']) !== []) {
            throw new InvalidArgumentException('sendModEvent() options are "delay_seconds".');
        }
        $encoded = json_encode((object) $json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($encoded) > self::MAX_MOD_EVENT_BYTES) {
            throw new InvalidArgumentException('The mod event JSON must be at most ' . self::MAX_MOD_EVENT_BYTES . ' bytes once encoded.');
        }
        $event = 'CHIM_Plugin_' . str_replace('-', '_', $this->pluginId) . '_' . $name;

        return $this->send('mod_event', ['event' => $event, 'str_arg' => $encoded, 'num_arg' => $num], self::delay($options));
    }

    /**
     * Starts a scoped override for an NPC in game, and records it so core's speaker choice respects it.
     */
    public function beginOverride(int $characterId, string $key, string $value, string $scopeId): bool
    {
        $value = ActorOverrides::checkedValue($key, $value);
        if (preg_match(ActorOverrides::SCOPE_PATTERN, $scopeId) !== 1) {
            throw new InvalidArgumentException('A scope id is 1 to 64 letters, digits, "_", ".", ":" or "-".');
        }
        $actor = GameBridge::actorReference($characterId);
        $session = GameBridge::session();
        if ($actor === null || $session === null || $this->bridge->push($this->pluginId, 'override', [
            'op' => 'begin', 'scope_id' => $scopeId, 'actor' => $actor, 'character_id' => $characterId, 'key' => $key, 'value' => $value,
        ], $characterId) === null) {
            return false;
        }
        ActorOverrides::begin($session['playthrough_id'], $session['session_id'], $scopeId, $characterId, $key, $value, 'server', $this->pluginId);

        return true;
    }

    /**
     * Ends every override of a scope in game and in the server's record.
     */
    public function endOverride(string $scopeId): bool
    {
        if (preg_match(ActorOverrides::SCOPE_PATTERN, $scopeId) !== 1) {
            throw new InvalidArgumentException('A scope id is 1 to 64 letters, digits, "_", ".", ":" or "-".');
        }
        $session = GameBridge::session();
        if ($session === null) {
            return false;
        }
        ActorOverrides::end($session['session_id'], $scopeId);

        return $this->bridge->push($this->pluginId, 'override', ['op' => 'end', 'scope_id' => $scopeId]) !== null;
    }

    /**
     * Voices a fixed line and sends it as plugin.say; a line whose voice fails is sent as text only.
     */
    public function say(int|string $speaker, string $text, array $options = []): bool
    {
        $text = HostTtsService::checkedText($text);
        $voice = $options['voice'] ?? true;
        if (!is_bool($voice) || array_diff(array_keys($options), ['voice', 'delay_seconds']) !== []) {
            throw new InvalidArgumentException('say() options are "voice" (bool) and "delay_seconds".');
        }
        $delay = self::delay($options);
        $target = $this->speakerWire($speaker);
        // Checked before the voice is made, so a dropped line costs no TTS call.
        if ($target === null || GameBridge::session() === null || $this->overRate('say')) {
            return false;
        }
        $this->tts ??= new HostTtsService($this->pluginId, fn (): GameService => $this);
        $audio = $voice ? $this->tts->synthesize($speaker, $text) : null;

        return $this->send('say', [
            'speaker' => $target,
            'text' => $text,
            'audio_file' => $audio['file'] ?? '',
        ], $delay, is_int($speaker) ? $speaker : null);
    }

    /**
     * Asks the game to stop one speaker, the narrator or everyone, and to drop their waiting lines.
     */
    public function interrupt(int|string $target = self::INTERRUPT_ALL): bool
    {
        if ($target === self::INTERRUPT_ALL) {
            return $this->send('interrupt', ['target' => ['all' => true]], 0);
        }
        $wire = $this->speakerWire($target);

        return $wire !== null && $this->send('interrupt', ['target' => $wire], 0, is_int($target) ? $target : null);
    }

    /**
     * Sends the player a letter as plugin.letter, from an NPC or the courier, under a title no other letter of the playthrough has.
     */
    public function giveLetter(int|string $from, string $recipient, string $title, string $body, array $options = []): bool
    {
        if ($recipient !== self::PLAYER) {
            throw new InvalidArgumentException('A letter goes to GameService::PLAYER.');
        }
        $title = mb_check_encoding($title, 'UTF-8') ? trim(preg_replace('/\s+/u', ' ', $title) ?? '') : '';
        if ($title === '' || mb_strlen($title) > self::MAX_LETTER_TITLE_CHARACTERS) {
            throw new InvalidArgumentException('A letter title is one line of 1 to ' . self::MAX_LETTER_TITLE_CHARACTERS . ' characters of valid UTF-8.');
        }
        $body = trim($body);
        if ($body === '' || !mb_check_encoding($body, 'UTF-8') || mb_strlen($body) > self::MAX_LETTER_BODY_CHARACTERS) {
            throw new InvalidArgumentException('A letter body takes 1 to ' . self::MAX_LETTER_BODY_CHARACTERS . ' characters of valid UTF-8.');
        }
        $delivery = $options['delivery'] ?? 'courier';
        if (!in_array($delivery, self::LETTER_DELIVERIES, true) || array_diff(array_keys($options), ['delivery', 'delay_seconds']) !== []) {
            throw new InvalidArgumentException('giveLetter() options are "delivery" ("courier" or "hand") and "delay_seconds".');
        }
        $delay = self::delay($options);
        if ($from === self::COURIER) {
            if ($delivery === 'hand') {
                throw new InvalidArgumentException('Only an NPC sender can hand a letter over.');
            }
            $sender = ['courier' => true];
        } elseif (is_int($from) && $from > 0) {
            $actor = GameBridge::actorReference($from);
            $npc = Npc::findByCharacterId($from);
            if ($actor === null || $npc === null) {
                return false;
            }
            $sender = ['actor' => $actor, 'character_id' => $from, 'name' => $npc->getCanonicalName()];
        } else {
            throw new InvalidArgumentException('The sender is a character id or GameService::COURIER.');
        }
        $session = GameBridge::session();
        if ($session === null) {
            return false;
        }

        return $this->send('letter', [
            'from' => $sender,
            'recipient' => ['player' => true],
            'title' => self::freeLetterTitle($session['playthrough_id'], $title),
            'body' => $body,
            'delivery' => $delivery,
        ], $delay, is_int($from) ? $from : null);
    }

    /**
     * Returns the title, with " 2", " 3"... added while a Background Life or a kept plugin letter of the playthrough has it.
     */
    private static function freeLetterTitle(string $playthroughId, string $title): string
    {
        $base = mb_substr($title, 0, self::MAX_LETTER_TITLE_CHARACTERS - 4);
        $free = $title;
        for ($n = 2; $n < 100 && (BglLetter::titleTaken($playthroughId, $free) || PluginGameDAO::letterTitleTaken($playthroughId, $free)); $n++) {
            $free = "{$base} {$n}";
        }

        return $free;
    }

    /**
     * Returns how the wire names a speaker: {narrator: true}, or the NPC's actor and character id; null for an NPC the game does not know.
     *
     * @return array<string, mixed>|null
     * @throws InvalidArgumentException When the speaker is neither a character id nor GameService::NARRATOR.
     */
    private function speakerWire(int|string $speaker): ?array
    {
        if ($speaker === self::NARRATOR) {
            return ['narrator' => true];
        }
        if (is_string($speaker) || $speaker < 1) {
            throw new InvalidArgumentException('The speaker is a character id or GameService::NARRATOR.');
        }
        $actor = GameBridge::actorReference($speaker);

        return $actor === null ? null : ['actor' => $actor, 'character_id' => $speaker];
    }

    /**
     * Sends one rated push; false when the plugin is over its rate or the game did not take it.
     *
     * @param array<string, mixed> $wire
     */
    private function send(string $kind, array $wire, int $delaySeconds, ?int $characterId = null): bool
    {
        if ($this->overRate($kind)) {
            return false;
        }

        return $this->bridge->push($this->pluginId, $kind, $wire, $characterId, delaySeconds: $delaySeconds) !== null;
    }

    /**
     * Tells whether the plugin already sent its allowed pushes of this kind in the rate window, and logs it.
     */
    private function overRate(string $kind): bool
    {
        Database::boot();
        $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . self::RATE_WINDOW_SECONDS . ' seconds');
        if (PluginGameDAO::countSince($this->pluginId, $kind, $since) < self::RATES[$kind]) {
            return false;
        }
        Logger::log(Logger::INFO, 'Plugins', "Plugin '{$this->pluginId}' is over its {$kind} rate; the push was dropped.");

        return true;
    }

    /**
     * Returns the delay_seconds option, 0 when absent.
     *
     * @param array<string, mixed> $options
     * @throws InvalidArgumentException When it is not 1 to 3600.
     */
    private static function delay(array $options): int
    {
        if (!array_key_exists('delay_seconds', $options)) {
            return 0;
        }
        $delay = $options['delay_seconds'];
        if (!is_int($delay) || $delay < 1 || $delay > self::MAX_DELAY_SECONDS) {
            throw new InvalidArgumentException('delay_seconds must be from 1 to ' . self::MAX_DELAY_SECONDS . '.');
        }

        return $delay;
    }
}
