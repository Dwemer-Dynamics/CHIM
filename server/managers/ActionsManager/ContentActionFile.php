<?php

/**
 * Reads and checks a plugin's "content.actions" file: the actions a plugin ships without PHP, each run in game by
 * the plugin's own Papyrus script.
 *
 * The file is {"actions": [{...}]}; the keys of one action are listed in KEYS and documented for modders in
 * CHIM client/docs/plugins/actions.md. Each wire name is <plugin id with "-" as "_">_<id>. A file with any problem is refused
 * whole, so the manifest check reports every problem and the registry never holds half a file. The plugin's values
 * are the defaults; they follow the installed plugin version, and the user's edits live in core_action_custom.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\PluginManager\Api\ActionArgument;
use InvalidArgumentException;
use JsonException;

final class ContentActionFile
{
    /** Every key one action may have. */
    public const KEYS = [
        'id', 'label', 'summary', 'description', 'return_message', 'category', 'available_to', 'script', 'params',
        'confirmation', 'rules', 'enabled', 'settings', 'replaces', 'item_options', 'on_rechat',
    ];

    /** At most this many item choices an action with an item argument may list, each at most ITEM_OPTION_MAX characters. */
    public const MAX_ITEM_OPTIONS = 24;
    private const ITEM_OPTION_MAX = 60;

    /** At most this many built-ins one action may replace. */
    public const MAX_REPLACES = 8;

    /** The keys every action must have. */
    private const REQUIRED = ['id', 'description', 'script'];

    public const MAX_BYTES = 262144;
    public const MAX_ACTIONS = 64;

    /** At most this many author settings per action, each named like a PHP-free identifier. */
    public const MAX_SETTINGS = 8;
    private const SETTING_NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/';
    private const SETTING_TYPES = ['integer', 'number', 'boolean', 'string', 'enum'];
    private const SETTING_KEYS = ['type', 'default', 'min', 'max', 'options', 'label', 'description'];
    private const SETTING_STRING_MAX = 200;
    private const SETTING_LABEL_MAX = 60;
    private const SETTING_NOTE_MAX = 200;
    private const SETTING_OPTIONS_MAX = 16;
    private const SETTING_OPTION_MAX = 40;
    private const SETTING_SPAN_MAX = 1000000;
    /** Setting names that would hide one of the action's own fields. */
    private const RESERVED_SETTINGS = [
        'enabled', 'label', 'summary', 'description', 'return_message', 'category', 'confirmation', ActionMetadata::REPLACE_FIELD,
    ];

    /** The instruction an argument gets when the file gives it none. */
    private const DEFAULT_INSTRUCTIONS = [
        'target' => 'Who or what the action is aimed at, named exactly as in the conversation; empty when none.',
        'item' => 'The item the action uses, named exactly as in the conversation; empty when none.',
    ];

    /**
     * Reads one plugin's file and returns its checked actions; problems are added to $problems with $where in front.
     *
     * Each action holds id (the wire name), label, summary, description, return_message, category, available_to,
     * script, params (target and item => instruction), typed_params (any other argument => its ActionArgument::toArray()
     * declaration, which the model fills in action_args), confirmation (none or ask), rules, enabled, settings (name =>
     * the editable field ActionMetadata shows and checks), replaces (built-in wire names it hides while offered) and
     * on_rechat (also offered on Rechat follow-ups; false by default).
     *
     * @param list<string> $problems
     * @return list<array<string, mixed>>
     */
    public static function read(string $file, string $where, string $pluginId, array &$problems): array
    {
        $text = is_file($file) ? (string) file_get_contents($file, false, null, 0, self::MAX_BYTES + 1) : '';
        try {
            $data = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        $list = is_array($data) ? ($data['actions'] ?? null) : null;
        if (strlen($text) > self::MAX_BYTES || !is_array($list) || !array_is_list($list) || count($list) > self::MAX_ACTIONS) {
            $problems[] = "{$where} must hold {\"actions\": [...]} with at most " . self::MAX_ACTIONS . ' actions.';

            return [];
        }
        $prefix = str_replace('-', '_', $pluginId);
        $before = count($problems);
        $actions = [];
        $seen = [];
        foreach ($list as $index => $entry) {
            $at = "{$where} action " . ($index + 1);
            if (!is_array($entry) || array_is_list($entry)) {
                $problems[] = "{$at} must be an object.";
                continue;
            }
            $checked = self::checkAction($entry, $prefix, $at, $problems, $seen);
            if ($checked !== null) {
                $actions[] = $checked;
            }
        }

        return count($problems) === $before ? $actions : [];
    }

    /**
     * Checks one action object and returns it with its defaults filled in, or null after adding its problems.
     *
     * @param array<string, mixed> $entry
     * @param list<string> $problems
     * @param array<string, true> $seen Wire names already listed in this file.
     * @return array<string, mixed>|null
     */
    private static function checkAction(array $entry, string $prefix, string $where, array &$problems, array &$seen): ?array
    {
        $before = count($problems);
        foreach (array_diff(array_keys($entry), self::KEYS) as $unknown) {
            $problems[] = "{$where}: unknown key \"{$unknown}\". The keys are: " . implode(', ', self::KEYS) . '.';
        }
        foreach (array_diff(self::REQUIRED, array_keys($entry)) as $missing) {
            $problems[] = "{$where}: \"{$missing}\" is required.";
        }
        $text = static fn (string $key): string => is_string($entry[$key] ?? null) ? trim(preg_replace('/\s+/u', ' ', $entry[$key]) ?? '') : '';
        foreach (['id', 'label', 'summary', 'description', 'return_message', 'category', 'script', 'confirmation'] as $key) {
            if (array_key_exists($key, $entry) && !is_string($entry[$key])) {
                $problems[] = "{$where}: \"{$key}\" must be text.";
            }
        }
        $key = $text('id');
        $id = $prefix . '_' . $key;
        if (preg_match('/\A[a-z][a-z0-9_]{0,40}\z/', $key) !== 1 || strlen($id) > 64) {
            $problems[] = "{$where}: id must be 1 to 41 lowercase letters, digits or underscores, starting with a letter.";
        } elseif (isset($seen[$id])) {
            $problems[] = "{$where}: id {$key} is listed twice.";
        } else {
            $seen[$id] = true;
            if (in_array($id, ActionEligibility::actionIds(), true) || ActionRegistry::find($id) !== null) {
                $problems[] = "{$where}: the action name {$id} is already used by a built-in action.";
            }
        }
        $description = $text('description');
        if (!self::plainText($description, 1, ActionMetadata::DESCRIPTION_MAX)) {
            $problems[] = "{$where}: description must be 1 to " . ActionMetadata::DESCRIPTION_MAX . ' characters.';
        }
        $label = $text('label') !== '' ? $text('label') : ucfirst(str_replace('_', ' ', $key));
        if (!self::plainText($label, 1, ActionMetadata::LABEL_MAX)) {
            $problems[] = "{$where}: label must be 1 to " . ActionMetadata::LABEL_MAX . ' characters.';
        }
        $summary = $text('summary') !== '' ? $text('summary')
            : mb_substr(DialogueActions::summaryOf(['description' => $description]), 0, ActionMetadata::SUMMARY_MAX, 'UTF-8');
        if (!self::plainText($summary, 1, ActionMetadata::SUMMARY_MAX)) {
            $problems[] = "{$where}: summary must be 1 to " . ActionMetadata::SUMMARY_MAX . ' characters.';
        }
        $returnMessage = $text('return_message');
        if ($returnMessage !== '' && !self::plainText($returnMessage, 1, ActionMetadata::RETURN_MESSAGE_MAX)) {
            $problems[] = "{$where}: return_message must be at most " . ActionMetadata::RETURN_MESSAGE_MAX . ' characters.';
        }
        $category = $text('category') === '' ? 'custom' : $text('category');
        if (!in_array($category, ActionMetadata::CATEGORIES, true)) {
            $problems[] = "{$where}: category must be one of " . implode(', ', ActionMetadata::CATEGORIES) . '.';
        }
        $audience = $entry['available_to'] ?? ActionEligibility::AUDIENCES;
        if (!is_array($audience) || !array_is_list($audience) || $audience === [] || array_diff($audience, ActionEligibility::AUDIENCES) !== []) {
            $problems[] = "{$where}: available_to must be a list of npc and follower.";
            $audience = [];
        }
        $script = $text('script');
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $script) !== 1) {
            $problems[] = "{$where}: script must be a Papyrus script name.";
        }
        $typedParams = [];
        $params = self::params($entry['params'] ?? [], $where, $problems, $typedParams);
        $confirmation = $text('confirmation') === '' ? 'none' : $text('confirmation');
        if (!in_array($confirmation, ['none', ActionMetadata::CONFIRM_ASK], true)) {
            $problems[] = "{$where}: confirmation must be none or ask.";
        }
        $rules = [];
        if (array_key_exists('rules', $entry)) {
            try {
                $rules = ActionEligibility::normalize($id, $entry['rules'], true, ActionEligibility::CONTENT_FIELDS);
            } catch (InvalidArgumentException $exception) {
                $problems[] = "{$where}: rules: " . $exception->getMessage();
            }
        }
        $enabled = $entry['enabled'] ?? true;
        if (!is_bool($enabled)) {
            $problems[] = "{$where}: enabled must be true or false.";
        }
        $settings = self::settings($entry['settings'] ?? [], $where, $problems);
        $onRechat = $entry['on_rechat'] ?? false;
        if (!is_bool($onRechat)) {
            $problems[] = "{$where}: on_rechat must be true or false.";
        }
        // Built-ins hidden while this action is offered; only built-in wire names, never another plugin's action.
        $replaces = $entry['replaces'] ?? [];
        if (!is_array($replaces) || !array_is_list($replaces) || count($replaces) > self::MAX_REPLACES
            || count(array_unique($replaces, SORT_REGULAR)) !== count($replaces)) {
            $problems[] = "{$where}: replaces must be a list of up to " . self::MAX_REPLACES . ' different built-in action names.';
            $replaces = [];
        }
        foreach ($replaces as $builtin) {
            if (!is_string($builtin) || !in_array($builtin, ActionEligibility::actionIds(), true)) {
                $problems[] = "{$where}: replaces: " . (is_string($builtin) ? $builtin : '?') . ' is not a built-in action name.';
            }
        }
        // The items the decision model may pick for the item argument; without them it can only choose the action alone.
        $itemOptions = $entry['item_options'] ?? [];
        $validOptions = is_array($itemOptions) && array_is_list($itemOptions) && count($itemOptions) <= self::MAX_ITEM_OPTIONS
            && count(array_unique($itemOptions, SORT_REGULAR)) === count($itemOptions);
        foreach ($validOptions ? $itemOptions : [] as $option) {
            $validOptions = $validOptions && is_string($option) && self::plainText($option, 1, self::ITEM_OPTION_MAX);
        }
        if (!$validOptions) {
            $problems[] = "{$where}: item_options must be a list of up to " . self::MAX_ITEM_OPTIONS . ' different one-line texts of at most '
                . self::ITEM_OPTION_MAX . ' characters.';
        } elseif ($itemOptions !== [] && !array_key_exists('item', $params)) {
            $problems[] = "{$where}: item_options needs an item argument in params.";
        }
        if (count($problems) !== $before) {
            return null;
        }

        return [
            'id' => $id,
            'label' => $label,
            'summary' => $summary,
            'description' => $description,
            'return_message' => $returnMessage,
            'category' => $category,
            'available_to' => array_values(array_intersect(ActionEligibility::AUDIENCES, $audience)),
            'script' => $script,
            'params' => $params,
            'typed_params' => $typedParams,
            'confirmation' => $confirmation,
            'rules' => $rules,
            'enabled' => $enabled,
            'settings' => $settings,
            'replaces' => $replaces,
            'item_options' => $itemOptions,
            'on_rechat' => $onRechat,
        ];
    }

    /**
     * Reads "params": {"target": "instruction", "item": "", "speed": {"type": "integer", ...}}.
     *
     * target and item take an instruction text; an empty one takes the standard one. Any other name is a typed
     * argument ({type, description, required, default, min, max, max_length, options}), at most
     * ActionArgument::MAX_TYPED, returned in $typed as name => its declaration.
     *
     * @param list<string> $problems
     * @param array<string, array<string, mixed>> $typed
     * @return array<string, string> target and item => the instruction the resolver reads.
     */
    private static function params(mixed $value, string $where, array &$problems, array &$typed = []): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $problems[] = "{$where}: params must be an object such as {\"target\": \"\"}.";

            return [];
        }
        $params = [];
        foreach ($value as $name => $instruction) {
            $name = (string) $name;
            if (!isset(self::DEFAULT_INSTRUCTIONS[$name])) {
                $problem = null;
                try {
                    $argument = is_array($instruction) && !array_is_list($instruction) ? ActionArgument::fromArray($name, $instruction) : null;
                    $problem = $argument === null ? "params {$name} must be an object with type and description, or be target or item."
                        : $argument->rejection();
                } catch (InvalidArgumentException $exception) {
                    $problem = $exception->getMessage();
                }
                if ($problem !== null) {
                    $problems[] = "{$where}: {$problem}";
                } elseif (count($typed) === ActionArgument::MAX_TYPED) {
                    $problems[] = "{$where}: params may hold at most " . ActionArgument::MAX_TYPED . ' arguments besides target and item.';
                } else {
                    $typed[$name] = $argument->toArray();
                }
                continue;
            }
            $instruction = is_string($instruction) ? trim($instruction) : null;
            if ($instruction === null) {
                $problems[] = "{$where}: params target and item each take an instruction text.";
                continue;
            }
            if ($instruction !== '' && !self::plainText($instruction, 1, 200)) {
                $problems[] = "{$where}: the {$name} instruction must be at most 200 characters.";
                continue;
            }
            $params[$name] = $instruction === '' ? self::DEFAULT_INSTRUCTIONS[$name] : $instruction;
        }

        return $params;
    }

    /**
     * Reads "settings" and returns each one as the editable field ActionMetadata declares for it.
     *
     * A field holds type (boolean, integer, number or string), default, its bounds or options, label and note, and
     * setting => true. An enum is a string field with options; a string's min and max are its length.
     *
     * @param list<string> $problems
     * @return array<string, array<string, mixed>>
     */
    private static function settings(mixed $value, string $where, array &$problems): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value)) || count($value) > self::MAX_SETTINGS) {
            $problems[] = "{$where}: settings must be an object of at most " . self::MAX_SETTINGS . ' settings.';

            return [];
        }
        $fields = [];
        foreach ($value as $name => $setting) {
            $name = (string) $name;
            $at = "{$where}: setting {$name}";
            if (preg_match(self::SETTING_NAME_PATTERN, $name) !== 1 || in_array($name, self::RESERVED_SETTINGS, true)) {
                $problems[] = "{$at}: the name must be 1 to 32 lowercase letters, digits or underscores, starting with a letter, "
                    . 'and not ' . implode(', ', self::RESERVED_SETTINGS) . '.';
                continue;
            }
            if (!is_array($setting) || array_is_list($setting) || array_diff(array_keys($setting), self::SETTING_KEYS) !== []
                || !in_array($setting['type'] ?? null, self::SETTING_TYPES, true) || !array_key_exists('default', $setting)) {
                $problems[] = "{$at} must be an object with type (" . implode(', ', self::SETTING_TYPES) . ') and default, '
                    . 'and only ' . implode(', ', self::SETTING_KEYS) . '.';
                continue;
            }
            $label = $setting['label'] ?? ucfirst(str_replace('_', ' ', $name));
            // "description" in the file, as in plugin.json settings; the Actions tab shows it as the field's note.
            $note = $setting['description'] ?? '';
            if (!is_string($label) || !self::plainText($label, 1, self::SETTING_LABEL_MAX)
                || !is_string($note) || ($note !== '' && !self::plainText($note, 1, self::SETTING_NOTE_MAX))) {
                $problems[] = "{$at}: label must be 1 to " . self::SETTING_LABEL_MAX . ' characters and description at most '
                    . self::SETTING_NOTE_MAX . '.';
                continue;
            }
            $field = self::settingField($setting);
            if (is_string($field)) {
                $problems[] = "{$at}: {$field}";
                continue;
            }
            $fields[$name] = $field + ['label' => $label, 'note' => $note, 'setting' => true];
        }

        return $fields;
    }

    /**
     * Turns one checked setting into its field declaration, or returns why it cannot be one.
     *
     * @param array<string, mixed> $setting
     * @return array<string, mixed>|string
     */
    private static function settingField(array $setting): array|string
    {
        $default = $setting['default'];
        $min = $setting['min'] ?? null;
        $max = $setting['max'] ?? null;
        $options = $setting['options'] ?? null;
        if ($options !== null && $setting['type'] !== 'enum') {
            return 'only an enum has options.';
        }
        switch ($setting['type']) {
            case 'boolean':
                return is_bool($default) && $min === null && $max === null ? ['type' => 'boolean', 'default' => $default]
                    : 'a boolean has a true or false default and no min or max.';
            case 'integer':
                return is_int($default) && is_int($min) && is_int($max) && $min <= $default && $default <= $max
                    && $max - $min <= self::SETTING_SPAN_MAX
                    ? ['type' => 'integer', 'default' => $default, 'minimum' => $min, 'maximum' => $max]
                    : 'an integer needs whole-number min, max and default, min <= default <= max, at most '
                        . self::SETTING_SPAN_MAX . ' apart.';
            case 'number':
                $numeric = static fn (mixed $number): bool => (is_int($number) || is_float($number)) && is_finite((float) $number)
                    && abs((float) $number) <= self::SETTING_SPAN_MAX;
                return $numeric($default) && $numeric($min) && $numeric($max) && $min <= $default && $default <= $max
                    ? ['type' => 'number', 'default' => $default, 'minimum' => $min, 'maximum' => $max]
                    : 'a number needs min, max and default, min <= default <= max, each within ' . self::SETTING_SPAN_MAX . '.';
            case 'string':
                $min ??= 0;
                $max ??= self::SETTING_STRING_MAX;
                if (!is_int($min) || !is_int($max) || $min < 0 || $min > $max || $max > self::SETTING_STRING_MAX || !is_string($default)
                    || ($default === '' ? $min > 0 : !self::plainText($default, max(1, $min), $max))) {
                    return 'a string needs a one-line default whose length is within min and max (at most '
                        . self::SETTING_STRING_MAX . ').';
                }
                return ['type' => 'string', 'default' => $default, 'min_length' => max(1, $min), 'max_length' => $max]
                    + ($min === 0 ? ['optional' => true] : []);
            default:
                $valid = is_array($options) && array_is_list($options) && $options !== [] && count($options) <= self::SETTING_OPTIONS_MAX
                    && count(array_unique($options, SORT_REGULAR)) === count($options) && $min === null && $max === null;
                foreach ($valid ? $options : [] as $option) {
                    $valid = $valid && is_string($option) && self::plainText($option, 1, self::SETTING_OPTION_MAX);
                }
                return $valid && in_array($default, $options, true) ? ['type' => 'string', 'default' => $default, 'options' => $options]
                    : 'an enum needs 1 to ' . self::SETTING_OPTIONS_MAX . ' different option texts of at most '
                        . self::SETTING_OPTION_MAX . ' characters, and a default that is one of them.';
        }
    }

    /**
     * Tells whether a value is one line of text within the lengths, without control characters.
     */
    private static function plainText(string $value, int $min, int $max): bool
    {
        $length = mb_strlen($value, 'UTF-8');

        return $length >= $min && $length <= $max && preg_match('/\p{C}/u', $value) !== 1;
    }
}
