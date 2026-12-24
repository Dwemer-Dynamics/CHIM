<?php

/**
 * The one place that checks, reads, saves and lays out a plugin's settings.
 *
 * The manifest reader checks each declared default with it, the plugin manager saves with it, the registry and the
 * install context read effective values with it, and the API builds the settings form (web and game) with it. A value
 * fits a declaration when it has the declared type, is within "min" and "max" and is one of the "options"; a value
 * being saved must also be within the setting's text length ("max_length").
 *
 * Saved values live in core_plugins.settings; defaults come from the manifest. A setting declared with
 * "renamed_from" reads an old key's saved value until it has its own, and migrate() moves that value once and drops
 * saved keys the manifest no longer declares.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

final class PluginSettings
{
    // The section a setting without "group" goes in.
    public const DEFAULT_GROUP = 'General';
    // The section of the include_<event type> switches chim derives.
    public const EVENT_SWITCH_GROUP = 'Events In Prompts';
    public const CONNECTOR_TYPES = [
        'llm_connector' => 'llm',
        'decision_connector' => 'decision',
        'tts_connector' => 'tts',
        'stt_connector' => 'stt',
        'vision_connector' => 'vision',
    ];
    // The longest text a text-like setting takes when it declares no "max_length".
    public const DEFAULT_MAX_LENGTH = ['string' => 500, 'text' => 8000, 'secret' => 4096];
    public const MAX_MAX_LENGTH = 8000;

    /**
     * Tells whether a value fits a declaration: its type, "min" and "max", and "options".
     *
     * The text length is not checked, so a value saved before a smaller "max_length" still reads.
     *
     * @param array<string, mixed> $setting
     */
    public static function fits(mixed $value, array $setting): bool
    {
        return match ($setting['type'] ?? null) {
            'string', 'text', 'secret' => is_string($value),
            'integer' => is_int($value) && self::inRange($value, $setting),
            'number' => (is_int($value) || is_float($value)) && self::inRange($value, $setting),
            'boolean' => is_bool($value),
            'llm_connector', 'decision_connector', 'tts_connector', 'stt_connector', 'vision_connector' => is_int($value) && $value >= 0,
            'enum' => is_array($setting['options'] ?? null) && in_array($value, $setting['options'], true),
            default => false,
        };
    }

    /**
     * Returns the longest text a string, text or secret setting takes, or null for other types.
     *
     * @param array<string, mixed> $setting
     */
    public static function maxLength(array $setting): ?int
    {
        $default = self::DEFAULT_MAX_LENGTH[$setting['type'] ?? ''] ?? null;

        return $default === null ? null : (int) ($setting['max_length'] ?? $default);
    }

    /**
     * Says what is wrong with a value being saved for a setting, as a sentence for the form, or null when it is fine.
     *
     * @param array<string, mixed> $setting
     */
    public static function problem(mixed $value, array $setting): ?string
    {
        $type = $setting['type'] ?? null;
        $maxLength = self::maxLength($setting);
        if ($maxLength !== null) {
            if (!is_string($value)) {
                return 'Must be text.';
            }
            return mb_strlen($value) > $maxLength ? "Must be at most {$maxLength} characters." : null;
        }
        if (self::fits($value, $setting)) {
            return null;
        }

        return match ($type) {
            'integer' => 'Must be a whole number' . self::rangeText($setting) . '.',
            'number' => 'Must be a number' . self::rangeText($setting) . '.',
            'boolean' => 'Must be true or false.',
            'enum' => 'Must be one of: ' . implode(', ', array_map(
                static fn (mixed $option): string => (string) $option,
                is_array($setting['options'] ?? null) ? $setting['options'] : []
            )) . '.',
            default => 'Must be a connector ID, or 0 for the global default.',
        };
    }

    /**
     * Checks changes sent for a plugin's settings and returns a message per refused key, or [] when all may be saved.
     *
     * null resets a setting to its default (it clears a secret), so it is fine for every declared key.
     *
     * @param array<string, array<string, mixed>> $declarations The manifest's settings.
     * @param array<array-key, mixed> $changes Setting name => new value or null.
     * @return array<string, string>
     */
    public static function validate(array $declarations, array $changes): array
    {
        $fields = [];
        foreach ($changes as $name => $value) {
            $name = (string) $name;
            $setting = $declarations[$name] ?? null;
            if ($setting === null) {
                $fields[$name] = 'This plugin has no setting with this name.';
                continue;
            }
            $problem = $value === null ? null : self::problem($value, $setting);
            if ($problem !== null) {
                $fields[$name] = $problem;
            }
        }

        return $fields;
    }

    /**
     * Returns the value of every declared setting: the saved one when it fits, else a fitting saved value of one of
     * its "renamed_from" keys, else the default.
     *
     * @param array<string, array<string, mixed>> $declarations
     * @param array<string, mixed> $saved
     * @return array<string, mixed>
     */
    public static function effective(array $declarations, array $saved): array
    {
        $values = [];
        foreach ($declarations as $name => $setting) {
            $values[$name] = $setting['default'];
            foreach ([$name, ...($setting['renamed_from'] ?? [])] as $key) {
                if (array_key_exists($key, $saved) && self::fits($saved[$key], $setting)) {
                    $values[$name] = $saved[$key];
                    break;
                }
            }
        }

        return $values;
    }

    /**
     * Moves saved values of renamed keys to their new names and drops saved keys the manifest no longer declares.
     *
     * A renamed value moves only when the new key has nothing saved and the value fits the new declaration; otherwise
     * it is dropped and the default applies. Returns the cleaned saved values and each move made, as [old, new].
     *
     * @param array<string, array<string, mixed>> $declarations
     * @param array<string, mixed> $saved
     * @return array{0: array<string, mixed>, 1: list<array{0: string, 1: string}>}
     */
    public static function migrate(array $declarations, array $saved): array
    {
        $kept = array_intersect_key($saved, $declarations);
        $moves = [];
        foreach ($declarations as $name => $setting) {
            if (array_key_exists($name, $kept)) {
                continue;
            }
            foreach ($setting['renamed_from'] ?? [] as $old) {
                if (array_key_exists($old, $saved) && self::fits($saved[$old], $setting)) {
                    $kept[$name] = $saved[$old];
                    $moves[] = [$old, $name];
                    break;
                }
            }
        }

        return [$kept, $moves];
    }

    /**
     * Applies checked changes to the saved values and returns them with the keys whose effective value changed.
     *
     * null deletes the saved value, so the default applies again. The saved values are migrated first.
     *
     * @param array<string, array<string, mixed>> $declarations
     * @param array<string, mixed> $saved
     * @param array<string, mixed> $changes Already checked with validate().
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function apply(array $declarations, array $saved, array $changes): array
    {
        $before = self::effective($declarations, $saved);
        [$next] = self::migrate($declarations, $saved);
        foreach ($changes as $name => $value) {
            if ($value === null) {
                unset($next[$name]);
            } else {
                $next[$name] = $value;
            }
        }
        $after = self::effective($declarations, $next);
        $changed = [];
        foreach ($after as $name => $value) {
            if ($value !== $before[$name]) {
                $changed[] = (string) $name;
            }
        }

        return [$next, $changed];
    }

    /**
     * Lays out the settings form: sections in the order their first setting is declared, each with its settings.
     *
     * Every setting carries what a form needs to draw and check it; a secret carries only whether it is set. With
     * $forGame the settings declared "ingame": false are left out, and so is a section left empty.
     *
     * @param array<string, array<string, mixed>> $declarations
     * @param array<string, mixed> $saved
     * @return list<array{title: string, settings: list<array<string, mixed>>}>
     */
    public static function form(array $declarations, array $saved, bool $forGame): array
    {
        $values = self::effective($declarations, $saved);
        $sections = [];
        foreach ($declarations as $name => $setting) {
            if ($forGame && ($setting['ingame'] ?? true) === false) {
                continue;
            }
            $type = (string) $setting['type'];
            $secret = $type === 'secret';
            $field = [
                'key' => (string) $name,
                'type' => $type,
                'label' => is_string($setting['label'] ?? null) ? $setting['label'] : self::labelOf((string) $name),
                'description' => is_string($setting['description'] ?? null) ? $setting['description'] : '',
                'value' => $secret ? null : $values[$name],
                'default' => $setting['default'],
                'visible_if' => $setting['visible_if'] ?? null,
                'ingame' => ($setting['ingame'] ?? true) !== false,
            ];
            if ($secret) {
                $field['is_set'] = is_string($values[$name]) && $values[$name] !== '';
            }
            if (in_array($type, ['integer', 'number'], true)) {
                $field += ['min' => $setting['min'] ?? null, 'max' => $setting['max'] ?? null, 'step' => $setting['step'] ?? null];
            }
            if (self::maxLength($setting) !== null) {
                $field['max_length'] = self::maxLength($setting);
            }
            if ($type === 'enum') {
                $labels = is_array($setting['option_labels'] ?? null) ? $setting['option_labels'] : [];
                $field['options'] = array_map(
                    static fn (mixed $option): array => ['value' => $option, 'label' => (string) ($labels[(string) $option] ?? $option)],
                    array_values($setting['options'])
                );
            }
            if (isset(self::CONNECTOR_TYPES[$type])) {
                $field['connector_kind'] = self::CONNECTOR_TYPES[$type];
            }
            $group = is_string($setting['group'] ?? null) ? $setting['group'] : self::DEFAULT_GROUP;
            $sections[$group] ??= ['title' => $group, 'settings' => []];
            $sections[$group]['settings'][] = $field;
        }

        return array_values($sections);
    }

    /**
     * Returns the connector kinds ("llm", "tts", ...) the plugin's connector settings use, for the form's choices.
     *
     * @param array<string, array<string, mixed>> $declarations
     * @return list<string>
     */
    public static function connectorKinds(array $declarations): array
    {
        $kinds = [];
        foreach ($declarations as $setting) {
            $kind = self::CONNECTOR_TYPES[$setting['type'] ?? ''] ?? null;
            if ($kind !== null) {
                $kinds[$kind] = $kind;
            }
        }

        return array_values($kinds);
    }

    /**
     * Turns a setting name such as "reply_language" into a Title Case label ("Reply Language").
     */
    public static function labelOf(string $name): string
    {
        return ucwords(str_replace('_', ' ', $name));
    }

    /**
     * Lists the declared labels, groups and option labels that are not in Title Case (a word starts in lower case).
     *
     * The author kit's "pack" and "link" print these as warnings; the plugin still loads.
     *
     * @param array<string, array<string, mixed>> $declarations
     * @return list<string>
     */
    public static function labelWarnings(array $declarations): array
    {
        $warnings = [];
        foreach ($declarations as $name => $setting) {
            $texts = ['label' => $setting['label'] ?? null, 'group' => $setting['group'] ?? null];
            foreach ($setting['option_labels'] ?? [] as $option => $label) {
                $texts["option_labels.{$option}"] = $label;
            }
            foreach ($texts as $field => $text) {
                // A word's first letter, after any opening bracket or quote.
                $pattern = '/(^|\s)([("\'\[]*)(\p{Ll})/u';
                if (is_string($text) && preg_match($pattern, $text) === 1) {
                    $fixed = preg_replace_callback($pattern, static fn (array $m): string => $m[1] . $m[2] . mb_strtoupper($m[3]), $text);
                    $warnings[] = "Setting \"{$name}\" {$field} \"{$text}\" is not in Title Case; capitalize each word, such as \"{$fixed}\".";
                }
            }
        }

        return $warnings;
    }

    // True when a number is within the setting's optional "min" and "max".
    private static function inRange(int|float $value, array $setting): bool
    {
        return (!isset($setting['min']) || $value >= $setting['min']) && (!isset($setting['max']) || $value <= $setting['max']);
    }

    // " from 1 to 720", " of at least 1", " of at most 720" or "" for a setting's range.
    private static function rangeText(array $setting): string
    {
        $min = $setting['min'] ?? null;
        $max = $setting['max'] ?? null;

        return match (true) {
            $min !== null && $max !== null => " from {$min} to {$max}",
            $min !== null => " of at least {$min}",
            $max !== null => " of at most {$max}",
            default => '',
        };
    }
}
