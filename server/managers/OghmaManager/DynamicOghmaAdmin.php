<?php

/**
 * Lets an author browse, write, override, turn off, import and export dynamic Oghma rules, and add one fact by hand.
 *
 * Rules an author writes live in core_oghma_update_rule beside the bundled
 * package and the rules enabled plugins ship (OghmaUpdateRules::current());
 * neither the package file nor a plugin's file is ever changed.
 * Every rule is checked exactly as the bundled ones are, its target topics
 * must be existing supplied or custom articles, and a rule may not repeat
 * another applying rule's trigger. After a change, the rules are matched
 * again against the milestones the active playthrough already holds, so a
 * new or changed rule applies to stages already reached. Appends already
 * made are never changed (append only).
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaUpdateDAO;
use Chim\Core\DbManager\Dao\OghmaUpdateRuleDAO;
use Chim\Core\DbManager\Dao\QuestMilestoneDAO;
use Chim\Core\Entities\System\OghmaValues;
use InvalidArgumentException;
use OutOfBoundsException;

final class DynamicOghmaAdmin
{
    public const EXPORT_FORMAT = 'chim-oghma-update-rules';
    public const MAX_IMPORT_RULES = 500;
    private const MAX_LIST = 200;
    // Where a rule comes from, as the library pages name it: shipped with the install, shipped by an enabled plugin,
    // uploaded in a file, or written in the form.
    public const SOURCE_STOCK = 'stock';
    public const SOURCE_PLUGIN = 'plugin';
    public const SOURCE_CUSTOM = 'custom';
    public const SOURCE_MANUAL = 'manual';
    public const SOURCES = [self::SOURCE_STOCK, self::SOURCE_PLUGIN, self::SOURCE_CUSTOM, self::SOURCE_MANUAL];

    /**
     * Returns what the rule form offers to pick from: every article topic, and the quests (with the stages rules
     * already use), characters and Civil War holds that the rules name, each with the applying rule that already
     * fires there without conditions (so the form can point to it instead of a refused save). Read only.
     *
     * @return array{topics: list<string>, quests: list<array<string, mixed>>, actors: list<array<string, string>>, holds: list<array<string, string>>}
     */
    public static function choices(): array
    {
        $topics = array_values(array_unique(array_map(static fn (array $row): string => $row['topic'], OghmaArticleDAO::searchIndex())));
        $quests = [];
        $actors = [];
        $holds = [];
        foreach (self::rules()->listing() as $ruleId => $entry) {
            $trigger = is_array($entry['raw']['trigger'] ?? null) ? $entry['raw']['trigger'] : [];
            $form = ['plugin' => (string) ($trigger['plugin'] ?? ''), 'form_id' => (string) ($trigger['form_id'] ?? ''), 'editor_id' => (string) ($trigger['editor_id'] ?? '')];
            $key = strtolower($form['plugin']) . ':' . $form['form_id'];
            if ($form['plugin'] === '' || $form['form_id'] === '') {
                continue;
            }
            $kind = $trigger['kind'] ?? '';
            // A trigger with conditions (required stages, a journal entry, aliases) does not block another rule there.
            $plain = ($trigger['requires'] ?? []) === [] && !isset($trigger['log_entry']) && ($trigger['alias_match'] ?? []) === [];
            $applies = ($entry['status'] ?? '') === 'active';
            if ($kind === OghmaUpdateRules::KIND_QUEST_STAGE) {
                $quests[$key] ??= $form + ['stages' => [], 'rules' => []];
                if (is_int($trigger['stage'] ?? null)) {
                    $quests[$key]['stages'][$trigger['stage']] = $trigger['stage'];
                    if ($plain && $applies) {
                        $quests[$key]['rules'][(string) $trigger['stage']] ??= (string) $ruleId;
                    }
                }
            } elseif ($kind === OghmaUpdateRules::KIND_ACTOR_DEATH) {
                $actors[$key] ??= $form + ['rule' => null];
                if ($applies) {
                    $actors[$key]['rule'] ??= (string) $ruleId;
                }
            } elseif ($kind === OghmaUpdateRules::KIND_HOLD_OWNER) {
                $holds[$key] ??= $form + ['initial' => (string) ($trigger['initial'] ?? ''), 'rules' => []];
                if ($applies && is_string($trigger['owner'] ?? null)) {
                    $holds[$key]['rules'][$trigger['owner']] ??= (string) $ruleId;
                }
            }
        }
        foreach ($quests as &$quest) {
            $quest['stages'] = array_values($quest['stages']);
            sort($quest['stages']);
            $quest['rules'] = (object) $quest['rules'];
        }
        unset($quest);
        foreach ($holds as &$hold) {
            $hold['rules'] = (object) $hold['rules'];
        }
        unset($hold);
        $byEditorId = static fn (array $a, array $b): int => strcasecmp($a['editor_id'], $b['editor_id']);
        $quests = array_values($quests);
        $actors = array_values($actors);
        $holds = array_values($holds);
        usort($quests, $byEditorId);
        usort($actors, $byEditorId);
        usort($holds, $byEditorId);

        return ['topics' => $topics, 'quests' => $quests, 'actors' => $actors, 'holds' => $holds];
    }

    /**
     * Lists the rules that apply or are kept, filtered and paged, with whether each has fired in the active playthrough.
     *
     * Each item's "source" is stock, plugin, custom or manual (source()); "overrides_stock" and "overrides_plugin" say
     * a custom or manual rule replaces the stock or plugin rule of its ID, and "plugin" names the plugin that ships it.
     *
     * @return array{items: list<array<string, mixed>>, total: int, has_more: bool, version: string, counts: array<string, int>}
     */
    public static function listRules(?string $query, ?string $source, ?string $state, int $limit, int $offset): array
    {
        $rules = self::rules();
        $use = QuestMilestoneDAO::activeRuleUse();
        $needle = $query === null ? '' : mb_strtolower(trim($query), 'UTF-8');
        $items = [];
        $counts = ['stock' => 0, 'plugin' => 0, 'custom' => 0, 'manual' => 0, 'overrides' => 0, 'off' => 0, 'reached' => 0];
        foreach ($rules->listing() as $id => $entry) {
            $raw = $entry['raw'];
            $trigger = is_array($raw['trigger'] ?? null) ? $raw['trigger'] : [];
            $appends = is_array($raw['appends'] ?? null) ? $raw['appends'] : [];
            $key = OghmaUpdateRules::triggerKey([
                'kind' => (string) ($trigger['kind'] ?? ''), 'plugin' => (string) ($trigger['plugin'] ?? ''),
                'form_id' => (string) ($trigger['form_id'] ?? ''), 'stage' => $trigger['stage'] ?? null, 'owner' => $trigger['owner'] ?? null,
            ]);
            $reached = isset($use['held'][$key]);
            $shown = self::source($entry);
            $item = [
                'id' => $id,
                'source' => $shown,
                'overrides_stock' => $entry['source'] === OghmaUpdateRules::SOURCE_OVERRIDE,
                'overrides_plugin' => $entry['source'] === OghmaUpdateRules::SOURCE_PLUGIN_OVERRIDE,
                'plugin' => $entry['plugin'] ?? null,
                'status' => $entry['status'],
                'reached' => $reached,
                'appended' => $use['appends'][$id] ?? 0,
                'rule' => $raw,
            ];
            $counts[$shown]++;
            $counts['overrides'] += $item['overrides_stock'] || $item['overrides_plugin'] ? 1 : 0;
            $counts['off'] += $entry['status'] === 'active' ? 0 : 1;
            $counts['reached'] += $reached ? 1 : 0;
            if ($source !== null && $shown !== $source) {
                continue;
            }
            if ($state !== null && !self::inState($item, $state)) {
                continue;
            }
            if ($needle !== '' && !str_contains(mb_strtolower(json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 'UTF-8'), $needle)) {
                continue;
            }
            $items[] = $item;
        }
        $limit = max(1, min(self::MAX_LIST, $limit));

        return [
            'items' => array_slice($items, $offset, $limit),
            'total' => count($items),
            'has_more' => count($items) > $offset + $limit,
            'version' => $rules->version,
            'counts' => $counts,
        ];
    }

    /**
     * Names where a listed rule comes from: stock (the bundled package, unchanged or only turned off), plugin (an
     * enabled plugin's rule, unchanged or only turned off), custom (stored from an uploaded rules file) or manual
     * (written in the rule form).
     *
     * @param array{source: string, origin?: ?string} $entry An OghmaUpdateRules::listing() entry.
     */
    private static function source(array $entry): string
    {
        if ($entry['source'] === OghmaUpdateRules::SOURCE_BUNDLED) {
            return self::SOURCE_STOCK;
        }
        if ($entry['source'] === OghmaUpdateRules::SOURCE_PLUGIN) {
            return self::SOURCE_PLUGIN;
        }

        return ($entry['origin'] ?? null) === OghmaUpdateRuleDAO::ORIGIN_IMPORT ? self::SOURCE_CUSTOM : self::SOURCE_MANUAL;
    }

    /**
     * Checks and stores one rule written in the rule form (new, or replacing the stock rule of the same ID), then applies it to stages already reached.
     *
     * @return array{rule: array<string, mixed>, source: string, overrides_stock: bool, overrides_plugin: bool, reapplied: int}
     * @throws InvalidArgumentException When the rule is malformed, names an unknown topic or repeats another rule's trigger.
     */
    public static function saveRule(mixed $raw): array
    {
        $rule = self::checkAgainst($raw, self::rules());
        OghmaUpdateRuleDAO::saveAll([$raw], [], OghmaUpdateRuleDAO::ORIGIN_MANUAL);
        $rules = self::rules();

        return [
            'rule' => $raw,
            'source' => self::SOURCE_MANUAL,
            'overrides_stock' => $rules->bundledRule($rule['id']) !== null,
            'overrides_plugin' => $rules->pluginRule($rule['id']) !== null,
            'reapplied' => self::reapply(),
        ];
    }

    /**
     * Turns one rule off or on. Turning a rule off keeps what it already appended; suppress those appends to hide them.
     *
     * @return array{id: string, status: string, reapplied: int}
     * @throws OutOfBoundsException When there is no such rule.
     */
    public static function setRuleStatus(string $id, bool $active): array
    {
        // A stock or plugin rule is turned off by storing it unchanged with the disabled status.
        $rules = self::rules();
        $shipped = $rules->bundledRule($id) ?? $rules->pluginRule($id);
        $status = $active ? OghmaUpdateRuleDAO::STATUS_ACTIVE : OghmaUpdateRuleDAO::STATUS_DISABLED;
        if (!OghmaUpdateRuleDAO::setStatus($id, $status, $shipped)) {
            throw new OutOfBoundsException('No such rule.');
        }

        return ['id' => $id, 'status' => $status, 'reapplied' => $active ? self::reapply() : 0];
    }

    /**
     * Deletes a custom or manual rule, or one that replaces a stock or plugin rule so that rule applies again.
     *
     * @return array{id: string, reverted_to: ?string, reapplied: int}
     * @throws OutOfBoundsException When the rule has no authored row.
     */
    public static function revertRule(string $id): array
    {
        if (!OghmaUpdateRuleDAO::delete($id)) {
            throw new OutOfBoundsException('No authored rule with this ID.');
        }
        $rules = self::rules();
        $revertedTo = null;
        if ($rules->bundledRule($id) !== null) {
            $revertedTo = self::SOURCE_STOCK;
        } elseif ($rules->pluginRule($id) !== null) {
            $revertedTo = self::SOURCE_PLUGIN;
        }

        return ['id' => $id, 'reverted_to' => $revertedTo, 'reapplied' => $revertedTo !== null ? self::reapply() : 0];
    }

    /**
     * Returns every authored rule (additions, overrides and turned-off rules) as one importable document.
     *
     * @return array{format: string, format_version: int, package: string, rules: list<array{rule: array<string, mixed>, status: string}>}
     */
    public static function export(): array
    {
        $rows = [];
        foreach (OghmaUpdateRuleDAO::all() as $row) {
            $rows[] = ['rule' => $row['rule'], 'status' => $row['status']];
        }

        return ['format' => self::EXPORT_FORMAT, 'format_version' => 1, 'package' => self::rules()->package, 'rules' => $rows];
    }

    /**
     * Checks an exported document, or a bare list of rules, and stores it all or none; preview only checks and reports.
     *
     * An upload never replaces a rule typed in the editor (Manual) unless $replaceManual is set: a rule of the file
     * with that ID is still checked, then listed under "kept" and not stored, so the typed rule and its on/off state
     * stay as they are, and other rules of the file may not share its trigger.
     *
     * @return array{preview: bool, added: list<string>, replaced: list<string>, overrides: list<string>, disabled: list<string>, kept: list<string>, reapplied?: int}
     * @throws InvalidArgumentException When the document or any rule is not valid; nothing is stored.
     */
    public static function import(mixed $document, bool $preview, bool $replaceManual = false): array
    {
        $entries = self::importEntries($document);
        $current = self::rules();
        $stored = OghmaUpdateRuleDAO::all();
        $seen = [];
        $fileTriggers = [];
        $report = ['preview' => $preview, 'added' => [], 'replaced' => [], 'overrides' => [], 'disabled' => [], 'kept' => []];
        $keptIds = [];
        foreach ($entries as $position => $entry) {
            try {
                $rule = OghmaUpdateRules::check($entry['rule']);
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException('Rule ' . ($position + 1) . ': ' . $error->getMessage());
            }
            if (isset($seen[$rule['id']])) {
                throw new InvalidArgumentException("Rule {$rule['id']} appears more than once in the file.");
            }
            $seen[$rule['id']] = true;
            self::requireTopics($rule);
            if (!$replaceManual && ($stored[$rule['id']]['origin'] ?? null) === OghmaUpdateRuleDAO::ORIGIN_MANUAL) {
                $report['kept'][] = $rule['id'];
                $keptIds[$rule['id']] = true;
                continue;
            }
            if ($entry['status'] === OghmaUpdateRuleDAO::STATUS_ACTIVE) {
                // A rule of the file replaces the stored one with its ID, unless that one is kept as typed.
                $other = $current->sameTrigger($rule['trigger'], $rule['id']);
                if ($other !== null && (!isset($seen[$other]) || isset($keptIds[$other]))) {
                    throw new InvalidArgumentException("Rule {$rule['id']} has the same trigger as the applying rule {$other}.");
                }
                // Two active rules of the file itself may not share a trigger either: the later one would never apply.
                $trigger = $rule['trigger'];
                $fingerprint = OghmaUpdateRules::triggerKey($trigger) . json_encode(
                    [$trigger['log_entry'] ?? null, $trigger['requires'] ?? [], $trigger['alias_match'] ?? []],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                );
                if (isset($fileTriggers[$fingerprint])) {
                    throw new InvalidArgumentException("Rule {$rule['id']} has the same trigger as rule {$fileTriggers[$fingerprint]} in the file.");
                }
                $fileTriggers[$fingerprint] = $rule['id'];
            }
            if ($entry['status'] !== OghmaUpdateRuleDAO::STATUS_ACTIVE) {
                $report['disabled'][] = $rule['id'];
            }
            if ($current->bundledRule($rule['id']) !== null) {
                $report['overrides'][] = $rule['id'];
            } elseif (isset($stored[$rule['id']])) {
                $report['replaced'][] = $rule['id'];
            } else {
                $report['added'][] = $rule['id'];
            }
        }
        if ($preview) {
            return $report;
        }
        // The rules and their on/off states go in one transaction, so the file is stored whole or not at all.
        // Rules kept as typed (Manual) are left out, so the upload never writes over them.
        $entries = array_values(array_filter($entries, static fn (array $entry): bool => !isset($keptIds[(string) $entry['rule']['id']])));
        $statuses = [];
        foreach ($entries as $entry) {
            $statuses[(string) $entry['rule']['id']] = $entry['status'];
        }
        OghmaUpdateRuleDAO::saveAll(array_map(static fn (array $entry): array => $entry['rule'], $entries), $statuses, OghmaUpdateRuleDAO::ORIGIN_IMPORT);
        $report['reapplied'] = self::reapply();

        return $report;
    }

    /**
     * Adds one fact by hand to an existing article for the active playthrough, at its current game time (OghmaUpdateDAO::addManual()).
     *
     * @return array{update_id: int}
     * @throws InvalidArgumentException When the values are not valid or the topic is not an article.
     * @throws OutOfBoundsException When no playthrough is active.
     */
    public static function addManual(mixed $input): array
    {
        if (!is_array($input) || array_diff(array_keys($input), ['topic', 'basic_text', 'basic_tags', 'advanced_text', 'advanced_tags']) !== []) {
            throw new InvalidArgumentException('Send topic and any of basic_text, basic_tags, advanced_text and advanced_tags.');
        }
        $topic = OghmaValues::validateTopic($input['topic'] ?? null);
        self::requireTopics(['appends' => [['topic' => $topic]]]);
        $values = ['topic' => $topic];
        foreach ([OghmaValues::LEVEL_BASIC, OghmaValues::LEVEL_ADVANCED] as $level) {
            $text = OghmaValues::validateText($input[$level . '_text'] ?? null, $level . '_text');
            if ($text !== null && mb_strlen($text, 'UTF-8') > OghmaUpdateRules::MAX_APPEND_TEXT) {
                throw new InvalidArgumentException("{$level}_text may hold at most " . OghmaUpdateRules::MAX_APPEND_TEXT . ' characters.');
            }
            $tags = OghmaValues::validateTags($input[$level . '_tags'] ?? null, $level . '_tags', $level);
            foreach (OghmaValues::parseTags($tags) as $tag) {
                if ($tag[0] === '!') {
                    throw new InvalidArgumentException('A dynamic fact only adds knowledge; it cannot add the denial tag ' . $tag . '.');
                }
            }
            $values[$level . '_text'] = $text;
            $values[$level . '_tags'] = $tags;
        }
        if ($values['basic_text'] === null && $values['basic_tags'] === null && $values['advanced_text'] === null && $values['advanced_tags'] === null) {
            throw new InvalidArgumentException('Give some text or tags to add.');
        }
        $id = OghmaUpdateDAO::addManual($values);
        if ($id === null) {
            throw new OutOfBoundsException('No playthrough is active. Load a save in the game first.');
        }

        return ['update_id' => $id];
    }

    /**
     * Returns the rules that apply now.
     */
    private static function rules(): OghmaUpdateRules
    {
        return OghmaUpdateRules::current();
    }

    /**
     * Matches the rules again against the active playthrough's milestones; returns how many appends were added.
     */
    private static function reapply(): int
    {
        $rules = self::rules();

        return QuestMilestoneDAO::reapply(static fn (array $keys, array $held): array => $rules->matches($keys, $held), $rules->version);
    }

    /**
     * Checks a rule, its topics and its trigger against the rules that apply now.
     *
     * @return array<string, mixed>
     */
    private static function checkAgainst(mixed $raw, OghmaUpdateRules $rules): array
    {
        $rule = OghmaUpdateRules::check($raw);
        self::requireTopics($rule);
        $other = $rules->sameTrigger($rule['trigger'], $rule['id']);
        if ($other !== null) {
            throw new InvalidArgumentException("This trigger is already used by the applying rule {$other}; edit or turn off that rule instead.");
        }

        return $rule;
    }

    /**
     * Check the same supplied and custom topics the rule editor offers.
     *
     * @param array{appends: list<array{topic: string}>} $rule
     */
    private static function requireTopics(array $rule): void
    {
        $topics = array_column($rule['appends'], 'topic');
        $articles = OghmaArticleDAO::findCombined($topics);
        foreach ($topics as $topic) {
            if (!isset($articles[$topic])) {
                throw new InvalidArgumentException("The topic {$topic} has no article. Dynamic facts only extend existing articles.");
            }
        }
    }

    /**
     * Reads an import document into rules with their status.
     *
     * @return list<array{rule: array<string, mixed>, status: string}>
     */
    private static function importEntries(mixed $document): array
    {
        if (is_array($document) && array_is_list($document)) {
            $list = array_map(static fn (mixed $rule): array => ['rule' => $rule, 'status' => OghmaUpdateRuleDAO::STATUS_ACTIVE], $document);
        } elseif (is_array($document) && ($document['format'] ?? null) === self::EXPORT_FORMAT && is_array($document['rules'] ?? null)
            && array_is_list($document['rules'])
        ) {
            $list = array_map(static fn (mixed $entry): array => is_array($entry) && isset($entry['rule'])
                ? ['rule' => $entry['rule'], 'status' => (string) ($entry['status'] ?? OghmaUpdateRuleDAO::STATUS_ACTIVE)]
                : ['rule' => $entry, 'status' => OghmaUpdateRuleDAO::STATUS_ACTIVE], $document['rules']);
        } elseif (is_array($document) && is_array($document['rules'] ?? null) && array_is_list($document['rules'])) {
            // A package rules.json: {"package", "rules": [...]}.
            $list = array_map(static fn (mixed $rule): array => ['rule' => $rule, 'status' => OghmaUpdateRuleDAO::STATUS_ACTIVE], $document['rules']);
        } else {
            throw new InvalidArgumentException('Upload an exported rules file, a rules.json, or a JSON list of rules.');
        }
        if ($list === [] || count($list) > self::MAX_IMPORT_RULES) {
            throw new InvalidArgumentException('A file holds 1 to ' . self::MAX_IMPORT_RULES . ' rules.');
        }
        foreach ($list as $entry) {
            if (!is_array($entry['rule']) || !in_array($entry['status'], [OghmaUpdateRuleDAO::STATUS_ACTIVE, OghmaUpdateRuleDAO::STATUS_DISABLED], true)) {
                throw new InvalidArgumentException('Every rule must be an object, with status active or disabled.');
            }
        }

        return $list;
    }

    /**
     * Tells whether a listed rule is in the asked state: applies, off, reached or not yet reached.
     *
     * @param array{status: string, reached: bool} $item
     */
    private static function inState(array $item, string $state): bool
    {
        return match ($state) {
            'applies' => $item['status'] === 'active',
            'off' => $item['status'] !== 'active',
            'reached' => $item['reached'],
            'waiting' => !$item['reached'] && $item['status'] === 'active',
            default => true,
        };
    }
}
