<?php

/**
 * Describes one event type: what it means, what its payload holds, who records it and who may see it.
 *
 * EventTypeRegistry builds the core types from the enum, the normalizers and
 * ContextManager's visibility lists. A plugin type comes from the
 * plugin's manifest, and its payload is checked against the declared
 * fields here, because the game or another program sends it.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ContextManager\Normalizer\TimeSkipEventNormalizer;
use InvalidArgumentException;

final class EventTypeDefinition
{
    // Who has an event of the type in its history.
    public const VISIBLE_PRESENT = 'present';
    public const VISIBLE_PRESENT_OR_PARTY = 'present_or_party';
    public const VISIBLE_EVERYONE = 'everyone';
    public const VISIBLE_OWN_NPC = 'own_npc';
    public const VISIBLE_NEVER = 'never';

    public const RECORDED_BY_GAME = 'game';
    public const RECORDED_BY_SERVER = 'server';

    // The types a payload field can be declared with; "list" only describes core fields, plugins cannot declare it.
    public const FIELD_TYPES = ['string', 'integer', 'number', 'boolean', 'enum'];
    // Longest narrative text, and longest text field, of a plugin event, in characters.
    public const MAX_TEXT_LENGTH = 2000;
    // Longest lifetime of an event, in game hours: the month that is also the longest time skip.
    public const MAX_LIFETIME_HOURS = TimeSkipEventNormalizer::MAX_HOURS;
    // The field every plugin event carries: the line the prompt shows.
    public const TEXT_FIELD = 'text';
    // The longest "text_template" of a plugin type, in characters, and the name every template may use.
    public const MAX_TEMPLATE_LENGTH = 500;
    public const TEMPLATE_PLAYER = 'player';

    /**
     * Keeps an already checked description; EventTypeRegistry and fromPlugin() create them.
     *
     * @param list<array{name: string, type: string, required: bool, description: string, options?: list<string>}> $fields
     * @param list<string> $roles Roles some character of the event must have.
     * @param string|null $includeSwitch The setting that takes the type out of prompts: a ConfigManager key, or a setting of the plugin.
     * @param float|null $lifetimeHours Game hours after which an event of the type is no longer offered to prompts.
     * @param string|null $pluginId The plugin that declared the type; null for a core type.
     * @param bool $included For a plugin type, whether its switch is on; a core switch is resolved per NPC by ConfigManager.
     * @param string|null $textTemplate For a plugin type, the Markdown line the server writes when an event brings no text.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $recordedBy,
        public readonly array $fields,
        public readonly array $roles,
        public readonly string $visibleTo,
        public readonly ?string $includeSwitch,
        public readonly ?float $lifetimeHours = null,
        public readonly ?string $pluginId = null,
        public readonly bool $included = true,
        public readonly ?string $textTemplate = null,
    ) {
    }

    /**
     * Builds the definition of a type an enabled plugin declared in its manifest.
     *
     * The declaration was checked by ManifestReader when the plugin was
     * enabled, so it is only read here. Every plugin event carries the
     * narrative text, which is added as the first field. It is optional
     * when the type has a text_template, which the server fills in instead.
     *
     * @param array<string, mixed> $declaration One entry of the manifest's "event_types".
     */
    public static function fromPlugin(string $pluginId, string $name, array $declaration, bool $included): self
    {
        $template = is_string($declaration['text_template'] ?? null) ? $declaration['text_template'] : null;
        $fields = [[
            'name' => self::TEXT_FIELD,
            'type' => 'string',
            'required' => $template === null,
            'description' => $template === null ? 'The line the prompt shows for the event.'
                : 'The line the prompt shows for the event; when left out, the server writes it from the text template.',
        ]];
        foreach ($declaration['fields'] ?? [] as $fieldName => $field) {
            $entry = [
                'name' => (string) $fieldName,
                'type' => (string) $field['type'],
                'required' => ($field['required'] ?? false) === true,
                'description' => (string) ($field['description'] ?? ''),
            ];
            if ($entry['type'] === 'enum') {
                $entry['options'] = array_values($field['options']);
            }
            $fields[] = $entry;
        }
        $lifetime = $declaration['lifetime_hours'] ?? null;

        return new self(
            self::pluginTypeName($pluginId, $name),
            (string) ($declaration['description'] ?? ''),
            self::RECORDED_BY_GAME,
            $fields,
            array_values($declaration['roles'] ?? []),
            ($declaration['visible_to_npcs'] ?? true) === true ? self::VISIBLE_PRESENT_OR_PARTY : self::VISIBLE_NEVER,
            self::includeSettingName($name),
            $lifetime === null ? null : (float) $lifetime,
            $pluginId,
            $included,
            $template
        );
    }

    /**
     * Checks a plugin type's "text_template": Markdown of at most MAX_TEMPLATE_LENGTH characters whose {{name}}
     * placeholders are its declared fields, its declared roles (the name of that character) or {{player}}.
     *
     * @param list<string> $fieldNames
     * @param list<mixed> $roles
     * @param list<string> $problems
     */
    public static function checkTextTemplate(mixed $template, array $fieldNames, array $roles, string $where, array &$problems): void
    {
        if (!is_string($template) || trim($template) === '' || mb_strlen($template) > self::MAX_TEMPLATE_LENGTH
            || preg_match('/[^\P{Cc}\t\n]/u', $template) === 1) {
            $problems[] = "{$where} needs \"text_template\" as a text of 1 to " . self::MAX_TEMPLATE_LENGTH . ' characters.';
            return;
        }
        $roles = array_filter($roles, 'is_string');
        foreach (array_intersect($fieldNames, [...$roles, self::TEMPLATE_PLAYER]) as $clash) {
            $problems[] = "{$where} has a field \"{$clash}\" that has the name of a role or of {{player}}; rename it to use a text_template.";
        }
        $allowed = [...$fieldNames, ...$roles, self::TEMPLATE_PLAYER];
        preg_match_all('/\{\{([^{}]*)\}\}/', $template, $matches);
        foreach (array_unique(array_diff($matches[1], $allowed)) as $unknown) {
            $problems[] = "{$where} has \"text_template\" with an unknown placeholder {{{$unknown}}}; use "
                . implode(', ', array_map(static fn (string $name): string => '{{' . $name . '}}', $allowed)) . '.';
        }
    }

    /**
     * Writes the event's line from the type's text template, or returns null when the type has none.
     *
     * Each field placeholder takes the payload value (true or false for a boolean, nothing when an optional field is
     * missing); $names gives the player's name and the name of the character with each role, when known.
     *
     * @param array<string, mixed> $payload A checked payload.
     * @param array<string, string|null> $names Placeholder => name, for {{player}} and the roles.
     */
    public function textFromTemplate(array $payload, array $names): ?string
    {
        if ($this->textTemplate === null) {
            return null;
        }
        $values = [];
        foreach ($this->fields as $field) {
            $value = $payload[$field['name']] ?? '';
            $values['{{' . $field['name'] . '}}'] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        foreach ($names as $name => $value) {
            $values['{{' . $name . '}}'] ??= $value ?? '';
        }
        $text = trim(strtr($this->textTemplate, $values));

        return $text === '' ? null : mb_substr($text, 0, self::MAX_TEXT_LENGTH);
    }

    /**
     * Returns the wire name of a plugin's type: "plugin.", the plugin id, a dot and the type's own name.
     */
    public static function pluginTypeName(string $pluginId, string $name): string
    {
        return "plugin.{$pluginId}.{$name}";
    }

    /**
     * Returns the name of the boolean plugin setting that switches a type in or out of prompts.
     */
    public static function includeSettingName(string $name): string
    {
        return 'include_' . $name;
    }

    /**
     * Tells whether prompts are offered events of the type now: some NPC may see it and its plugin switch is on.
     */
    public function isOffered(): bool
    {
        return $this->visibleTo !== self::VISIBLE_NEVER && $this->included;
    }

    /**
     * Checks the payload of a plugin event against the declared fields.
     *
     * The text and every required field must be there, each field must have
     * its declared type, and a field nobody declared is refused, so nothing
     * unchecked is stored or shown to a model.
     *
     * @param array<string, mixed> $payload
     * @throws InvalidArgumentException When the payload does not fit the declaration.
     */
    public function checkPayload(array $payload): void
    {
        $declared = array_column($this->fields, null, 'name');
        foreach (array_keys($payload) as $key) {
            if (!isset($declared[$key])) {
                throw new InvalidArgumentException("A {$this->name} event has no payload field \"{$key}\".");
            }
        }
        foreach ($this->fields as $field) {
            $name = $field['name'];
            if (!array_key_exists($name, $payload)) {
                if ($field['required']) {
                    throw new InvalidArgumentException("A {$this->name} event needs payload.{$name}.");
                }
                continue;
            }
            $problem = self::fieldProblem($payload[$name], $field);
            if ($problem !== null) {
                throw new InvalidArgumentException("payload.{$name} of a {$this->name} event must be {$problem}.");
            }
        }
    }

    /**
     * Describes the type for the reference: every key is always present, so the output is the same shape for every type.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => $this->description,
            'source' => $this->pluginId === null ? 'core' : 'plugin',
            'plugin_id' => $this->pluginId,
            'recorded_by' => $this->recordedBy,
            'stored' => true,
            'fields' => $this->fields,
            'roles' => $this->roles,
            'visible_to' => $this->visibleTo,
            'include_switch' => $this->includeSwitch,
            'included' => $this->pluginId === null ? null : $this->included,
            'lifetime_hours' => $this->lifetimeHours,
            'text_template' => $this->textTemplate,
        ];
    }

    /**
     * Returns what a field value should have been, or null when it fits its declaration.
     *
     * @param array{name: string, type: string, required: bool, description: string, options?: list<string>} $field
     */
    private static function fieldProblem(mixed $value, array $field): ?string
    {
        switch ($field['type']) {
            case 'string':
                $fits = is_string($value) && mb_strlen($value) <= self::MAX_TEXT_LENGTH && (!$field['required'] || trim($value) !== '');

                return $fits ? null : 'text of at most ' . self::MAX_TEXT_LENGTH . ' characters' . ($field['required'] ? ', not empty' : '');
            case 'integer':
                return is_int($value) ? null : 'a whole number';
            case 'number':
                return (is_int($value) || is_float($value)) && is_finite((float) $value) ? null : 'a number';
            case 'boolean':
                return is_bool($value) ? null : 'true or false';
            case 'enum':
                return in_array($value, $field['options'] ?? [], true) ? null : 'one of: ' . implode(', ', $field['options'] ?? []);
            default:
                return 'left out: its type is not supported';
        }
    }
}
