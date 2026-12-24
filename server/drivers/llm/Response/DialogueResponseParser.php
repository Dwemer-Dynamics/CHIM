<?php

/**
 * Defines the JSON reply a model returns when an NPC speaks.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\ResponseParser;
use Chim\Managers\PluginManager\Api\ActionArgument;

final class DialogueResponseParser extends ResponseParser
{
    /**
     * The fields speech generation needs before it can start.
     */
    public const SPEECH_FIELDS = ['character', 'listener', 'emotion', 'emotion_intensity', 'message'];

    /**
     * Actions a reply may take without words, written as the action name or as its free-text intent.
     * The action field must come before the empty message; otherwise the empty message is rejected.
     */
    private const WORDLESS_ACTIONS = ['end_order'];

    /** The action the reply wrote so far, or null before its action field arrives. */
    private ?string $receivedAction = null;

    /**
     * Accepts extra optional text fields, such as those server plugins ask the model for.
     *
     * @param array<string, string> $extraFields Field name => what the model should put in it.
     * @param string|null $freeAction Two-step action resolution: the instruction for an "action" written as free
     *                                text; the argument fields (mode, action_target) are then left out, since a
     *                                second call resolves them. Null keeps the single-call fields.
     * @param string|null $onlyAction Speech-only replies stay without gesture, mode or a target. When set, the
     *                                 reply also has one optional action field with this instruction. Used for a
     *                                 Rechat continuation with an action offer.
     */
    public function __construct(
        private readonly array $extraFields = [],
        private readonly bool $speechOnly = false,
        private readonly ?string $freeAction = null,
        private readonly array $gestures = [],
        private readonly bool $tolerateNumericAmount = false,
        private readonly ?string $onlyAction = null,
    )
    {
        parent::__construct();
    }

    /**
     * Starts the copy without the action of the reply it was copied from.
     */
    public function __clone()
    {
        parent::__clone();
        $this->receivedAction = null;
    }

    /**
     * Tells whether an action, written as its name or as a free-text intent such as "end order", may go without words.
     */
    public static function allowsEmptyMessage(mixed $action): bool
    {
        if (!is_string($action)) {
            return false;
        }
        $key = trim(preg_replace('/[\s_-]+/u', '_', strtolower(trim($action))) ?? '', '_');

        return in_array($key, self::WORDLESS_ACTIONS, true);
    }

    /**
     * Returns the dialogue reply fields.
     *
     * The speech fields are required. The other fields are optional; when the model
     * includes one, an empty string means the NPC does nothing of that kind.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        $beforeSpeech = [
            'character' => FieldDefinition::requiredString('Name of the character who speaks.'),
            'listener' => FieldDefinition::requiredString('Name of the character being spoken to.', true),
            'emotion' => FieldDefinition::requiredString('Emotion of the speaker, such as "happy".', true),
            'emotion_intensity' => FieldDefinition::requiredString('Strength of the emotion, such as "strong".', true),
        ];
        $language = ['lang' => FieldDefinition::optionalString('Language code of the message, such as "en".')];
        // Outside speech-only replies the field may be empty for a wordless action; normalizeField() checks that.
        $message = ['message' => FieldDefinition::requiredString('The words the character says aloud.', !$this->speechOnly)];
        $extras = array_map(static fn (string $instruction): FieldDefinition => FieldDefinition::optionalString($instruction), $this->extraFields);
        if ($this->speechOnly) {
            // A qualified Rechat sleep continuation asks for that one action before the spoken line.
            // Gesture, mode, target and item stay off, so every other continuation parses as speech.
            $action = $this->onlyAction === null ? [] : [
                'action' => FieldDefinition::optionalString($this->onlyAction),
            ];

            return $beforeSpeech + $language + $action + $message + $extras;
        }

        if ($this->freeAction !== null) {
            // The intent comes before the message, so a reply that only talks is known before its first line.
            return $beforeSpeech + [
                'gesture' => FieldDefinition::requiredString('Gesture performed while speaking.', true, $this->gestures),
            ] + $language + ['action' => FieldDefinition::optionalString($this->freeAction)] + $message + $extras;
        }

        // The fields before the message are short, and lines can only be spoken once they are known.
        return $beforeSpeech + [
            'gesture' => FieldDefinition::requiredString(
                'Gesture performed while speaking.',
                true,
                $this->gestures
            ),
        ] + $language + [
            'action' => FieldDefinition::optionalString('Action the character performs, such as "talk".'),
        ] + $message + [
            'mode' => FieldDefinition::optionalString('Mode modifier for the action.'),
            'action_target' => FieldDefinition::optionalString('Target of the action.'),
            'action_item' => FieldDefinition::optionalString('Item used by the action.'),
        ] + $extras;
    }

    /** An unsupported model gesture is discarded while its speech is kept. */
    protected function normalizeField(string $name, mixed $value): mixed
    {
        if ($name === 'action') {
            $this->receivedAction = is_string($value) ? $value : null;
        }
        // An empty message is accepted only after an action that may go without words, such as end_order.
        if ($name === 'message' && $value === '' && !self::allowsEmptyMessage($this->receivedAction)) {
            $problem = 'Field "message" must not be empty.';
            throw new ResponseParseException("The reply is invalid: {$problem}", [$problem]);
        }

        if ($name === 'gesture' && $value !== '' && !in_array($value, $this->gestures, true)) {
            return '';
        }

        // A model may write the plugin action arguments as a JSON object; the action reads that form too. An empty object,
        // null or a lone number never fails the reply: the action then reads no values and keeps its defaults.
        if ($name === ActionArgument::REPLY_FIELD) {
            if (is_array($value)) {
                return $value === [] ? '' : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
            }
            if ($value === null || is_bool($value)) {
                return '';
            }
            if (is_int($value) || is_float($value)) {
                return (string) $value;
            }
        }

        // Keep the spoken line when a loose connector returns a number for the optional text field.
        // The owning action checks the original JSON value before accepting an amount.
        if ($this->tolerateNumericAmount && $name === 'amount' && (is_int($value) || is_float($value))) {
            return (string) $value;
        }

        return $value;
    }

    /**
     * Returns the schema name sent to providers.
     */
    public function getSchemaName(): string
    {
        return 'dialogue_response';
    }

    /**
     * Streams the spoken message so speech output can start before the reply is complete.
     *
     * @return array<int, string>
     */
    public function getStreamedFields(): array
    {
        return ['message'];
    }
}
