<?php

/**
 * Automation templates: ready-made saved scripts with a trigger each (automation-starters.json), which the player picks
 * in the Automations page's New automation form and adds after naming the NPCs and places they use. A template names
 * no NPC or place of its own: those fields have no default and must be filled in.
 *
 * Adding one saves its script as the player's own (no plugin owner, as npc_script save does) with the player's values
 * as its defaults, and adds its trigger to the active playthrough through NpcScriptTriggers::add(), so every normal
 * check and cap applies. A saved script of the same name is reused when it is the same starter's program, so a
 * starter can be added again for another NPC; one that differs is refused, never overwritten.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Throwable;

final class NpcScriptStarters
{
    private const FILE = __DIR__ . '/automation-starters.json';
    // Field types a starter asks for: an NPC's name, a catalogue place, or a few words.
    private const FIELD_TYPES = ['actor', 'place', 'text'];

    /** Uses the application connection. */
    public function __construct(private readonly Connection $connection, private readonly NpcScriptTriggers $triggers)
    {
    }

    /**
     * The templates as the page shows them: id, title, description, the trigger's event, filter and rules, and the
     * fields to fill.
     *
     * @return list<array{id: string, title: string, description: string, event: string, filter: array<string, mixed>, once: bool, cooldown_minutes: int, fields: list<array<string, mixed>>, script: string}>
     */
    public static function list(): array
    {
        return array_map(static fn (array $starter): array => [
            'id' => $starter['id'], 'title' => $starter['title'], 'description' => $starter['description'], 'event' => $starter['trigger']['event'],
            'filter' => $starter['trigger']['filter'], 'once' => $starter['trigger']['once'], 'cooldown_minutes' => $starter['trigger']['cooldown_minutes'], 'fields' => $starter['fields'], 'script' => $starter['script']['name'],
        ], self::all());
    }

    /**
     * Saves a starter's script (or reuses the same one) and adds its trigger with $args, field name => value; a field
     * left out or empty takes its default, and one without a default (every NPC and place) is refused.
     *
     * @return array{script: string, trigger_id: string, when: string, reused: bool}
     */
    public function add(mixed $id, mixed $args): array
    {
        $starter = array_values(array_filter(self::all(), static fn (array $item): bool => $item['id'] === $id))[0]
            ?? throw new InvalidArgumentException('id must name a starter from the list.');
        $args ??= [];
        if (!is_array($args) || ($args !== [] && array_is_list($args))) {
            throw new InvalidArgumentException('args must be an object of field name => value.');
        }
        $values = [];
        foreach ($starter['fields'] as $field) {
            $value = $args[$field['name']] ?? '';
            $value = is_string($value) && trim($value) !== '' ? trim($value) : ($field['default'] ?? throw new InvalidArgumentException("Fill in {$field['label']}."));
            if (!is_string($value) || mb_strlen($value) > 120) {
                throw new InvalidArgumentException("{$field['label']} must be text of up to 120 characters.");
            }
            $values[$field['name']] = $value;
        }
        $script = $starter['script'];
        // The player's values become the script's defaults, so saving checks it against their game.
        $params = array_map(static fn (array $param): array => array_key_exists($param['name'], $values) ? ['default' => $values[$param['name']]] + $param : $param,
            $script['params']);
        $library = new NpcScriptLibrary($this->connection);
        $reused = false;
        try {
            $existing = $library->show($script['name']);
        } catch (InvalidArgumentException) {
            $existing = null;
        }
        if ($existing !== null) {
            $sameParams = array_map(static fn (array $param): array => [$param['name'], $param['type']], $existing['params'])
                === array_map(static fn (array $param): array => [$param['name'], $param['type']], $script['params']);
            // != : the stored program comes back from jsonb, which keeps no key order.
            if ($existing['plugin'] !== null || $existing['program'] != $script['program'] || !$sameParams) {
                throw new InvalidArgumentException("You already have a saved script called \"{$script['name']}\" that does something else. Rename or delete it first.");
            }
            $reused = true;
        } else {
            $library->save($script['name'], $script['description'], $params, $script['program'], false);
        }
        $filter = self::filled($starter['trigger']['filter'], $values);
        $scriptArgs = array_intersect_key($values, array_flip(array_column($script['params'], 'name'))) + ($starter['trigger']['args'] ?? []);
        try {
            $trigger = $this->triggers->add($starter['trigger']['event'], $filter, $script['name'], $scriptArgs, $starter['trigger']['once'],
                $starter['trigger']['cooldown_minutes'], true);
        } catch (Throwable $error) {
            // A refused trigger leaves no new script behind.
            if (!$reused) {
                $library->delete($script['name']);
            }
            throw $error;
        }

        return ['script' => $script['name'], 'trigger_id' => $trigger['trigger_id'], 'when' => $trigger['when'], 'reused' => $reused];
    }

    /**
     * Every starter from the data file, with its fields checked.
     *
     * @return list<array<string, mixed>>
     */
    private static function all(): array
    {
        $data = json_decode((string) file_get_contents(self::FILE), true, 64, JSON_THROW_ON_ERROR);
        foreach ($data['starters'] as $starter) {
            foreach ($starter['fields'] as $field) {
                if (!in_array($field['type'], self::FIELD_TYPES, true)) {
                    throw new \LogicException("Starter {$starter['id']}: field {$field['name']} has an unknown type.");
                }
            }
        }

        return $data['starters'];
    }

    /**
     * A trigger filter with each {field: name} replaced by the player's value.
     *
     * @param array<string, string> $values
     */
    private static function filled(mixed $filter, array $values): mixed
    {
        if (!is_array($filter)) {
            return $filter;
        }
        if (count($filter) === 1 && is_string($filter['field'] ?? null)) {
            return $values[$filter['field']];
        }

        return array_map(static fn (mixed $item): mixed => self::filled($item, $values), $filter);
    }
}
