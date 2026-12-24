<?php

/**
 * Checks the game's request for a vanilla quest decision: which offered quest line, if any, the player meant.
 *
 * The game sends it after it has reported an NPC's reply to the player as
 * played. It lists the quest lines the game's own dialogue menu would offer
 * that NPC right now (the first passing info of each quest topic, so speech
 * checks stay the game's), version 1:
 *
 *   {"type": "vanilla_quest.decide", "version": 1,
 *    "playthrough_id": UUID, "session_id": UUID, "message_id": int > 0,
 *    "speaker": {"plugin", "form_id", "rid", "name"},
 *    "options": [1..32 x {
 *      "info": {"plugin", "form_id"}, "topic": {"plugin", "form_id"},
 *      "quest": {"plugin", "form_id", "editor_id", "name", "type", "stage"},
 *      "prompt": text, "response"?: text,
 *      "speech_check": "none"|"persuade"|"bribe"|"intimidate",
 *      "fragment": "none"|"link"|"resolved"|"missing_function"|"unresolved",
 *      "sets_stages": [0..16 x {"quest": {"plugin", "form_id", "editor_id"}, "stage": int|null, "when": "begin"|"end"}]}]}
 *
 * A form is named by the plugin that first defines it and its local form ID
 * (1 to 8 hex digits, at most FFFFFF), so it is the same in every load order.
 * The speaker is the live actor the game resolved, alias-only speakers
 * included; its rid is the runtime ID the dialogue was recorded under, so the
 * server can check it is the NPC that spoke the reply. prompt and response are the text the player would see, with every
 * <Alias=...>, <Global=...> and <BaseName> tag already expanded by the game: a
 * tag left in either refuses the request, since an unexpanded tag misleads the
 * decision model. sets_stages lists the stages the info's fragment sets, read
 * from the fragment script's property values; a null stage means the script
 * names that quest but no stage value can be read, and the quest still counts
 * for the cross-quest rules. "link" opens follow-up choices without a script. "fragment"
 * says whether the fragment was found ("missing_function": it names a function
 * its script lacks, so running it changes nothing). Every key is required
 * except response, no other key is allowed, a key may not repeat, and two
 * options may not name the same info.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use JsonException;

final class VanillaQuestDecisionRequest
{
    public const TYPE = 'vanilla_quest.decide';
    public const VERSION = 1;

    public const MAX_OPTIONS = 32;
    public const MAX_STAGE_SETS = 16;
    public const MAX_PROMPT_CHARS = 300;
    public const MAX_RESPONSE_CHARS = 500;
    public const MAX_NAME_CHARS = 128;

    // The worst case: 32 options, each with a 300-character prompt, a 500-character response and 16
    // stage sets, every character four UTF-8 bytes, is about 210 KiB; 256 KiB covers it with room.
    public const MAX_BODY_BYTES = 262144;

    public const QUEST_TYPES = [
        'none', 'main', 'mages_guild', 'thieves_guild', 'dark_brotherhood', 'companions',
        'misc', 'daedric', 'side', 'civil_war', 'dawnguard', 'dragonborn',
    ];
    public const SPEECH_CHECKS = ['none', 'persuade', 'bribe', 'intimidate'];
    public const FRAGMENTS = ['none', 'link', 'resolved', 'missing_function', 'unresolved'];
    public const WHEN = ['begin', 'end'];

    // Request, speaker, option, its forms and stage sets nest five objects deep.
    private const MAX_JSON_DEPTH = 7;
    private const KEYS = ['type', 'version', 'playthrough_id', 'session_id', 'message_id', 'speaker', 'options'];
    private const OPTION_KEYS = ['info', 'topic', 'quest', 'prompt', 'speech_check', 'fragment', 'sets_stages'];
    private const QUEST_KEYS = ['plugin', 'form_id', 'editor_id', 'name', 'type', 'stage'];
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // A JSON string, escapes included, followed by a colon: one object key.
    private const KEY_TOKEN_PATTERN = '/"(?:[^"\\\\]|\\\\.)*"\s*:/s';
    private const PLUGIN_PATTERN = '/\A[^\x00-\x1F\x7F<>:"\/\\\\|?*]{1,251}\.(?:esm|esp|esl)\z/i';
    private const FORM_ID_PATTERN = '/\A[0-9A-Fa-f]{1,8}\z/';
    private const EDITOR_ID_PATTERN = '/\A[A-Za-z0-9_.\-]{1,128}\z/';
    // Text tags the game expands before showing a line; one left means the game sent raw record text.
    private const TEXT_TAG_PATTERN = '/<\s*(?:alias|global|basename)\b/i';
    private const MAX_STAGE = 65535;

    /**
     * Keeps one checked request.
     *
     * @param array{plugin: string, form_id: string, rid: string, name: string} $speaker
     * @param list<array<string, mixed>> $options Each option as checked, with form IDs normalized to six uppercase hex digits.
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly string $sessionId,
        public readonly int $messageId,
        public readonly array $speaker,
        public readonly array $options
    ) {
    }

    /**
     * Checks a raw JSON body and returns the request it describes.
     *
     * @throws InvalidArgumentException When the body is not exactly one valid version 1 request.
     */
    public static function fromJson(string $body): self
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw self::invalid();
        }
        try {
            $decoded = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }
        if (!self::isObject($decoded)) {
            throw self::invalid();
        }
        // json_decode keeps only the last copy of a repeated key, so the keys written are counted too.
        if (preg_match_all(self::KEY_TOKEN_PATTERN, $body) !== self::countKeys($decoded)) {
            throw self::invalid();
        }
        self::requireKeys($decoded, self::KEYS);
        if ($decoded['type'] !== self::TYPE || $decoded['version'] !== self::VERSION
            || !self::isUuid($decoded['playthrough_id']) || !self::isUuid($decoded['session_id'])
            || !is_int($decoded['message_id']) || $decoded['message_id'] < 1
        ) {
            throw self::invalid();
        }

        $speaker = $decoded['speaker'];
        if (!self::isObject($speaker)) {
            throw self::invalid();
        }
        self::requireKeys($speaker, ['plugin', 'form_id', 'rid', 'name']);
        $rid = RuntimeId::tryParse($speaker['rid']);
        if ($rid === null || $rid->value === RuntimeId::PLAYER) {
            throw self::invalid();
        }
        $speaker = self::form($speaker, ['rid', 'name']) + ['rid' => $rid->value, 'name' => self::name($speaker['name'], false)];

        $options = $decoded['options'];
        if (!is_array($options) || !array_is_list($options) || $options === [] || count($options) > self::MAX_OPTIONS) {
            throw self::invalid();
        }
        $checked = [];
        $infos = [];
        foreach ($options as $option) {
            $option = self::option($option);
            // Plugin names compare without regard to case, as the game loads them.
            $key = strtolower(self::formKey($option['info']));
            if (isset($infos[$key])) {
                throw self::invalid();
            }
            $infos[$key] = true;
            $checked[] = $option;
        }

        return new self($decoded['playthrough_id'], $decoded['session_id'], $decoded['message_id'], $speaker, $checked);
    }

    /**
     * Returns a form's key as stored and logged: "<plugin>:<six hex digits>", plugin in its sent case.
     *
     * @param array{plugin: string, form_id: string} $form
     */
    public static function formKey(array $form): string
    {
        return $form['plugin'] . ':' . $form['form_id'];
    }

    /**
     * Checks one option.
     *
     * @return array<string, mixed>
     */
    private static function option(mixed $option): array
    {
        if (!self::isObject($option)) {
            throw self::invalid();
        }
        $keys = self::OPTION_KEYS;
        if (array_key_exists('response', $option)) {
            $keys[] = 'response';
        }
        self::requireKeys($option, $keys);

        $quest = $option['quest'];
        if (!self::isObject($quest)) {
            throw self::invalid();
        }
        self::requireKeys($quest, self::QUEST_KEYS);
        if (!is_string($quest['type']) || !in_array($quest['type'], self::QUEST_TYPES, true) || !self::isStage($quest['stage'])) {
            throw self::invalid();
        }

        $stageSets = $option['sets_stages'];
        if (!is_array($stageSets) || !array_is_list($stageSets) || count($stageSets) > self::MAX_STAGE_SETS) {
            throw self::invalid();
        }
        $sets = [];
        foreach ($stageSets as $set) {
            if (!self::isObject($set)) {
                throw self::invalid();
            }
            self::requireKeys($set, ['quest', 'stage', 'when']);
            if (!self::isObject($set['quest']) || ($set['stage'] !== null && !self::isStage($set['stage']))
                || !is_string($set['when']) || !in_array($set['when'], self::WHEN, true)
            ) {
                throw self::invalid();
            }
            self::requireKeys($set['quest'], ['plugin', 'form_id', 'editor_id']);
            $sets[] = ['quest' => self::quest($set['quest']), 'stage' => $set['stage'], 'when' => $set['when']];
        }

        if (!is_string($option['speech_check']) || !in_array($option['speech_check'], self::SPEECH_CHECKS, true)
            || !is_string($option['fragment']) || !in_array($option['fragment'], self::FRAGMENTS, true)
            || ($option['fragment'] === 'link' && $option['speech_check'] !== 'none')
            // Only a found fragment can set a stage; any other one listing stages contradicts itself.
            || ($sets !== [] && $option['fragment'] !== 'resolved')
        ) {
            throw self::invalid();
        }
        foreach (['info', 'topic'] as $formKey) {
            if (!self::isObject($option[$formKey])) {
                throw self::invalid();
            }
            self::requireKeys($option[$formKey], ['plugin', 'form_id']);
        }

        $checked = [
            'info' => self::form($option['info']),
            'topic' => self::form($option['topic']),
            'quest' => self::quest($quest) + [
                'name' => self::name($quest['name'], true),
                'type' => $quest['type'],
                'stage' => $quest['stage'],
            ],
            'prompt' => self::text($option['prompt'], self::MAX_PROMPT_CHARS),
            'speech_check' => $option['speech_check'],
            'fragment' => $option['fragment'],
            'sets_stages' => $sets,
        ];
        if (array_key_exists('response', $option)) {
            $checked['response'] = self::text($option['response'], self::MAX_RESPONSE_CHARS);
        }

        return $checked;
    }

    /**
     * Checks a quest key: a form plus its editor ID.
     *
     * @param array<string, mixed> $quest
     * @return array{plugin: string, form_id: string, editor_id: string}
     */
    private static function quest(array $quest): array
    {
        $editorId = $quest['editor_id'] ?? null;
        if (!is_string($editorId) || preg_match(self::EDITOR_ID_PATTERN, $editorId) !== 1) {
            throw self::invalid();
        }

        return self::form($quest, ['editor_id', 'name', 'type', 'stage']) + ['editor_id' => $editorId];
    }

    /**
     * Checks a form key and returns it with its local form ID as six uppercase hex digits.
     *
     * @param array<string, mixed> $form
     * @param list<string> $otherKeys Keys of the same object checked elsewhere.
     * @return array{plugin: string, form_id: string}
     */
    private static function form(array $form, array $otherKeys = []): array
    {
        $plugin = $form['plugin'] ?? null;
        $formId = $form['form_id'] ?? null;
        if (array_diff(array_keys($form), ['plugin', 'form_id', ...$otherKeys]) !== []
            || !is_string($plugin) || preg_match(self::PLUGIN_PATTERN, $plugin) !== 1
            || !is_string($formId) || preg_match(self::FORM_ID_PATTERN, $formId) !== 1
        ) {
            throw self::invalid();
        }
        $local = hexdec($formId);
        if (!is_int($local) || $local < 1 || $local > 0xFFFFFF) {
            throw self::invalid();
        }

        return ['plugin' => $plugin, 'form_id' => sprintf('%06X', $local)];
    }

    /**
     * Checks a display name: one line of at most 128 characters; blank only where allowed.
     */
    private static function name(mixed $value, bool $mayBeBlank): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > self::MAX_NAME_CHARS
            || preg_match('/\p{Cc}/u', $value) !== 0 || (!$mayBeBlank && trim($value) === '')
        ) {
            throw self::invalid();
        }

        return $value;
    }

    /**
     * Checks a shown line: non-blank UTF-8 of at most $maxChars characters, no control characters, no unexpanded tag.
     */
    private static function text(mixed $value, int $maxChars): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || trim($value) === ''
            || mb_strlen($value) > $maxChars || preg_match('/\p{Cc}/u', $value) !== 0
            || preg_match(self::TEXT_TAG_PATTERN, $value) === 1
        ) {
            throw self::invalid();
        }

        return $value;
    }

    /**
     * Refuses an object whose keys are not exactly the given ones.
     *
     * @param array<string, mixed> $object
     * @param list<string> $keys
     */
    private static function requireKeys(array $object, array $keys): void
    {
        if (array_diff(array_keys($object), $keys) !== [] || array_diff($keys, array_keys($object)) !== []) {
            throw self::invalid();
        }
    }

    /**
     * Counts the keys of every object in a decoded value, at any depth.
     */
    private static function countKeys(mixed $value): int
    {
        if (!is_array($value)) {
            return 0;
        }
        $count = array_is_list($value) && $value !== [] ? 0 : count($value);
        foreach ($value as $child) {
            $count += self::countKeys($child);
        }

        return $count;
    }

    /**
     * Tells whether a decoded value is a non-empty JSON object.
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && $value !== [] && !array_is_list($value);
    }

    /**
     * Tells whether the value is a quest stage index.
     */
    private static function isStage(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_STAGE;
    }

    /**
     * Tells whether the value is a canonical lowercase UUID string.
     */
    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }

    /**
     * Builds the one refusal, which never repeats a sent value.
     */
    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('The vanilla quest decision request is not valid.');
    }
}
