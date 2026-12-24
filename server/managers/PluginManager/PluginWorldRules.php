<?php

/**
 * World Oghma rules a plugin ships in its manifest's "content.world_rules" file.
 *
 * The file is {"rules": [{"id", "label", "note", "trigger", "appends"}, ...]}: rules in the format of the stock
 * package (OghmaUpdateRules), each checked here, plus an optional "label" that names the event on the World State
 * panel. Every rule ID starts with "<plugin id>." so plugins never share an ID with each other or a stock rule.
 * While the plugin is enabled, the compiled registry carries the rules and OghmaUpdateRules::current() adds them
 * after the stock package; disabling the plugin takes them away again. Nothing is written into the authored rules,
 * so a user's own rule of the same ID still wins.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Managers\OghmaManager\OghmaUpdateRules;
use InvalidArgumentException;

final class PluginWorldRules
{
    public const MAX_RULES = 500;
    public const MAX_LABEL_LENGTH = 80;

    /**
     * Reads and checks a world rules file, returning the rules as written (without labels) and their labels by rule ID.
     *
     * Every broken rule is described in $problems, so the manifest is refused instead of a rule silently dropping
     * out. A repeated rule ID is a problem as well.
     *
     * @param list<string> $problems
     * @return array{rules: list<array<string, mixed>>, labels: array<string, string>}
     */
    public static function read(string $file, string $where, string $pluginId, array &$problems): array
    {
        $data = json_decode((string) @file_get_contents($file), true, 16);
        $entries = is_array($data) ? ($data['rules'] ?? null) : null;
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::MAX_RULES) {
            $problems[] = "{$where} must hold {\"rules\": [...]} with at most " . self::MAX_RULES . ' rules.';
            return ['rules' => [], 'labels' => []];
        }
        $rules = [];
        $labels = [];
        $seen = [];
        foreach ($entries as $index => $entry) {
            $at = "{$where} rule {$index}";
            if (!is_array($entry) || array_is_list($entry)) {
                $problems[] = "{$at} must be an object.";
                continue;
            }
            $unknown = array_diff(array_keys($entry), ['id', 'label', 'note', 'trigger', 'appends']);
            if ($unknown !== []) {
                $problems[] = "{$at} has unknown fields: " . implode(', ', $unknown) . '; use id, label, note, trigger and appends.';
                continue;
            }
            $label = $entry['label'] ?? null;
            unset($entry['label']);
            if ($label !== null && (!is_string($label) || trim($label) === '' || mb_strlen($label) > self::MAX_LABEL_LENGTH)) {
                $problems[] = "{$at} \"label\" must be text of at most " . self::MAX_LABEL_LENGTH . ' characters.';
                continue;
            }
            try {
                $rule = OghmaUpdateRules::check($entry);
            } catch (InvalidArgumentException $exception) {
                $problems[] = "{$at}: {$exception->getMessage()}";
                continue;
            }
            if (!str_starts_with($rule['id'], $pluginId . '.')) {
                $problems[] = "{$at} needs an id that starts with \"{$pluginId}.\".";
                continue;
            }
            if (isset($seen[$rule['id']])) {
                $problems[] = "{$at} repeats the id {$rule['id']}.";
                continue;
            }
            $seen[$rule['id']] = true;
            $rules[] = $entry;
            if ($label !== null) {
                $labels[$rule['id']] = trim($label);
            }
        }

        return ['rules' => $rules, 'labels' => $labels];
    }
}
