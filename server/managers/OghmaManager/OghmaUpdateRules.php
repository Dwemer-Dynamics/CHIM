<?php

/**
 * Reads the pinned dynamic Oghma rule package: which quest stages and actor deaths to watch, and what each one appends.
 *
 * The package is resources/oghma/updates/<package>/rules.json plus a
 * manifest holding its SHA-256, checked like the catalog package. A rule
 * names one trigger (a quest stage of a form, optionally one journal entry of
 * that stage and up to four other quest stages that must be held as well, an
 * actor's death, or a Civil War hold passing to one side) and one or more appends. An append adds
 * text and tags to one level of an existing catalog article; nothing in the
 * format replaces or removes text or tags, and denial tags are refused.
 * Advanced appends may not add "common", the same rule authored additions
 * follow (OghmaValues::validateTags()).
 *
 * The watch set the game is told to report is built from the rules alone:
 * a stage or actor no rule names is never watched, so background, radiant
 * and system quests never leave the game. The parsed package is kept per
 * process and keyed by its checksum.
 *
 * A hold_owner trigger names a hold location, the side that now holds it
 * ("imperial" or "sons", the game's CWOwner keyword data 1 and 2) and the side
 * that held it when the war began. It is stored as a milestone whose stage is
 * the side's number, so each side's hold of a hold is reached once and never
 * removed; a hold can change hands back and forth. Every hold_owner rule of one
 * hold must name the same starting side. The package may also list up to
 * MAX_HOLD_PROBES "hold_probes" quests (the sieges, the finale, the peace
 * council): any stage of one makes the game check the watched holds again.
 *
 * A house_owned trigger names a player house's interior cell. The game reports
 * it once the player owns the cell (the purchase scripts make PlayerFaction, or
 * the player, its owner); a house is never un-owned, so it is stored once.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\DbManager\Dao\OghmaUpdateRuleDAO;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\PluginHost;
use InvalidArgumentException;
use RuntimeException;

final class OghmaUpdateRules
{
    public const BUNDLED_PACKAGE = __DIR__ . '/../../resources/oghma/updates/skyrim-vanilla-v1';
    public const FORMAT = 'chim-oghma-updates';
    public const FORMAT_VERSION = 1;
    public const KIND_QUEST_STAGE = 'quest_stage';
    public const KIND_ACTOR_DEATH = 'actor_death';
    public const KIND_HOLD_OWNER = 'hold_owner';
    public const KIND_HOUSE_OWNED = 'house_owned';
    // A hold owner as the game's CWOwner keyword data holds it, and as the milestone stage stores it.
    public const HOLD_OWNERS = ['imperial' => 1, 'sons' => 2];
    // Quests whose stages make the game check the watched holds again; bounded so the check stays cheap.
    public const MAX_HOLD_PROBES = 16;
    // One rule adds at most this many appends, and one milestone at most MAX_APPENDS_PER_MILESTONE, so a milestone cannot flood articles.
    public const MAX_APPENDS = 6;
    public const MAX_APPENDS_PER_MILESTONE = 12;
    // A rule may require at most this many other quest stages to be held as well.
    public const MAX_REQUIRES = 4;
    public const MAX_APPEND_TEXT = 400;
    public const MAX_RULES = 2000;
    private const MAX_PACKAGE_BYTES = 2_000_000;
    private const RULE_ID_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,95}$/';
    private const PLUGIN_PATTERN = '/^[^\\\\\/:*?"<>|\x00-\x1F]{1,255}\.(esm|esp|esl)$/i';
    private const FORM_ID_PATTERN = '/^[0-9A-F]{6}$/';
    private const EDITOR_ID_PATTERN = '/^[A-Za-z0-9_]{1,128}$/';
    private const ALIAS_PATTERN = '/^[A-Za-z0-9_]{1,64}$/';

    /** @var array<string, self> Parsed packages by manifest checksum. */
    private static array $loaded = [];

    // The rule ID subject death appends were stored under before deaths moved to Gameplay Dynamic Oghma; still reserved.
    public const SUBJECT_DEATH_RULE = 'subject-death';
    // How many actors a game client accepts when it does not say (the plugin's limit before subject deaths).
    public const LEGACY_ACTOR_LIMIT = 512;

    public const SOURCE_BUNDLED = 'bundled';
    public const SOURCE_OVERRIDE = 'override';
    public const SOURCE_AUTHORED = 'authored';
    // A rule an enabled plugin ships ("content.world_rules"), unchanged or only turned off, and one a user replaced.
    public const SOURCE_PLUGIN = 'plugin';
    public const SOURCE_PLUGIN_OVERRIDE = 'plugin_override';

    /** @var array<string, self> Effective rule sets by package checksum, plugin rules and authored rows. */
    private static array $effective = [];

    /**
     * @param list<array<string, mixed>> $rules Validated rules that apply.
     * @param array<string, list<int>> $byKey Rule indexes by trigger key.
     * @param array<string, list<int>> $byRequirement Rule indexes by the key of each stage they require.
     * @param array<string, array{source: string, status: string, raw: array<string, mixed>}> $listing Every rule by ID, applying or not, as written.
     * @param array<string, array<string, mixed>> $bundled The bundled rules by ID, as written.
     * @param list<array{plugin: string, form_id: string, editor_id: string}> $holdProbes Quests whose stages make the game check the holds.
     * @param array<string, array{plugin: string, form_id: string, topic: string}> $subjectDeaths Watched NPC deaths by trigger key; see withSubjectDeaths().
     * @param array<string, array{plugin: string, rule: array<string, mixed>}> $pluginRules The rules enabled plugins ship by ID, as written.
     */
    private function __construct(
        public readonly string $package,
        public readonly string $version,
        public readonly string $rulesSha256,
        private readonly array $rules,
        private readonly array $byKey,
        private readonly array $byRequirement,
        private readonly array $listing = [],
        private readonly array $bundled = [],
        private readonly array $holdProbes = [],
        private readonly array $subjectDeaths = [],
        private readonly array $pluginRules = [],
    ) {
    }

    /**
     * Returns these rules plus a death watch on every NPC that has an Oghma article (its subject bindings).
     *
     * A bound base record's reported death is stored as a milestone like any other. Gameplay Dynamic Oghma writes the
     * death fact from it (GameplayOghmaBatch): the rules here no longer append anything for it. SUBJECT_DEATH_RULE
     * stays reserved, as appends written under it before the move remain. The bindings are part of the version, so
     * the game reads the watch again when they change. With no bindings the rules are returned unchanged. Rule
     * listings, topics and authoring are not affected.
     *
     * @param list<array{plugin: string, formid: string, topic: string}> $bindings Plugin as the game names it; FormID of eight hex digits.
     */
    public function withSubjectDeaths(array $bindings): self
    {
        $deaths = [];
        foreach ($bindings as $binding) {
            // Rules name a form by the six low hex digits of its FormID, as the game reports it.
            $formId = substr(strtoupper($binding['formid']), -6);
            $trigger = ['kind' => self::KIND_ACTOR_DEATH, 'plugin' => $binding['plugin'], 'form_id' => $formId];
            $deaths[self::triggerKey($trigger)] = ['plugin' => $binding['plugin'], 'form_id' => $formId, 'topic' => $binding['topic']];
        }
        if ($deaths === []) {
            return $this;
        }
        ksort($deaths);
        $version = substr(hash('sha256', $this->version . '|' . json_encode($deaths, JSON_THROW_ON_ERROR)), 0, 16);

        return new self($this->package, $version, $this->rulesSha256, $this->rules, $this->byKey, $this->byRequirement,
            $this->listing, $this->bundled, $this->holdProbes, $deaths, $this->pluginRules);
    }

    /**
     * Returns the death watch of withSubjectDeaths() without any rule: what the game is asked to report while Quest
     * Dynamic Oghma is off and Gameplay Dynamic Oghma is on. Nothing matches, so no quest append is written.
     */
    public function onlySubjectDeaths(): self
    {
        $version = substr(hash('sha256', 'subject-deaths-only|' . $this->version), 0, 16);

        return new self($this->package, $version, $this->rulesSha256, [], [], [], $this->listing, $this->bundled, [], $this->subjectDeaths,
            $this->pluginRules);
    }

    /**
     * Returns the name a subject death append gives an NPC, from its topic: "kodlak_whitemane" is "Kodlak Whitemane".
     *
     * Words are capitalized except the joining words "of" and "the" and the Orc "gro" / "gra" parts ("Batum gra-Bar");
     * the "_npc" ending of a topic shared with another article is dropped.
     */
    public static function subjectName(string $topic): string
    {
        $words = explode('_', (string) preg_replace('/_npc$/', '', $topic));
        foreach ($words as $index => $word) {
            $parts = explode('-', $word);
            foreach ($parts as $part => $piece) {
                $keepLower = in_array($piece, ['gro', 'gra'], true) || ($index > 0 && in_array($piece, ['of', 'the'], true));
                $parts[$part] = $keepLower ? $piece : mb_strtoupper(mb_substr($piece, 0, 1)) . mb_substr($piece, 1);
            }
            $words[$index] = implode('-', $parts);
        }

        return implode(' ', $words);
    }

    /**
     * Returns the parsed package at $directory, read once per process for each checksum.
     *
     * @throws RuntimeException When the package cannot be read or its checksum does not match.
     * @throws InvalidArgumentException When a rule is malformed.
     */
    public static function load(string $directory = self::BUNDLED_PACKAGE): self
    {
        $manifest = self::readJson($directory . '/manifest.json');
        if (($manifest['format'] ?? null) !== self::FORMAT || ($manifest['format_version'] ?? null) !== self::FORMAT_VERSION
            || !is_string($manifest['package'] ?? null) || !is_string($manifest['rules_sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/', $manifest['rules_sha256']) !== 1
        ) {
            throw new RuntimeException('oghma_updates_manifest_invalid');
        }
        if (isset(self::$loaded[$manifest['rules_sha256']])) {
            return self::$loaded[$manifest['rules_sha256']];
        }
        $raw = @file_get_contents($directory . '/rules.json', false, null, 0, self::MAX_PACKAGE_BYTES + 1);
        if (!is_string($raw) || strlen($raw) > self::MAX_PACKAGE_BYTES) {
            throw new RuntimeException('oghma_updates_rules_unreadable');
        }
        if (!hash_equals($manifest['rules_sha256'], hash('sha256', $raw))) {
            throw new RuntimeException('oghma_updates_checksum_mismatch');
        }
        $document = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($document) || ($document['package'] ?? null) !== $manifest['package'] || !is_array($document['rules'] ?? null)
            || !array_is_list($document['rules']) || count($document['rules']) > self::MAX_RULES
        ) {
            throw new InvalidArgumentException('rules.json must name the manifest package and hold a list of rules.');
        }
        if (($manifest['rule_count'] ?? null) !== count($document['rules'])) {
            throw new InvalidArgumentException('The manifest rule_count does not match rules.json.');
        }
        $holdProbes = self::holdProbes($document['hold_probes'] ?? []);

        $entries = [];
        $bundled = [];
        foreach ($document['rules'] as $index => $raw) {
            $rule = self::rule($raw, $index);
            if (isset($bundled[$rule['id']])) {
                throw new InvalidArgumentException("Rule {$rule['id']} appears more than once.");
            }
            $bundled[$rule['id']] = $raw;
            $entries[] = ['rule' => $rule, 'raw' => $raw, 'source' => self::SOURCE_BUNDLED, 'status' => 'active'];
        }

        return self::$loaded[$manifest['rules_sha256']] = self::build(
            $manifest['package'],
            substr($manifest['rules_sha256'], 0, 16),
            $manifest['rules_sha256'],
            $entries,
            $bundled,
            true,
            $holdProbes
        );
    }

    /**
     * Returns the rules that apply now: the bundled package, then the rules enabled plugins ship, with the user's
     * authored rows laid over both.
     */
    public static function current(): self
    {
        return self::effective(OghmaUpdateRuleDAO::all(), self::BUNDLED_PACKAGE, PluginHost::shared()->worldRules());
    }

    /**
     * Returns the rules that apply with these authored rows and plugin rules: the bundled package with an author's rows laid over it.
     *
     * An authored row with a bundled rule's ID replaces it, or turns it off
     * when disabled; any other active row is added. Plugin rules follow the
     * bundled ones in plugin order and are replaced or turned off by an
     * authored row the same way; one with a bundled rule's ID is ignored.
     * The version names all three, so the game re-reads its watch when an
     * author changes a rule or a plugin with rules is turned on or off. A stored
     * row that no longer passes the checks (or repeats another rule's trigger)
     * is listed but never applied, so one bad row cannot stop the rest.
     *
     * @param array<string, array{rule: array<string, mixed>, status: string}> $authored OghmaUpdateRuleDAO::all().
     * @param array<string, array{rules: list<array<string, mixed>>}> $plugins PluginHost::worldRules(): checked rules by plugin id.
     */
    public static function effective(array $authored, string $directory = self::BUNDLED_PACKAGE, array $plugins = []): self
    {
        $package = self::load($directory);
        $pluginRules = [];
        foreach ($plugins as $pluginId => $plugin) {
            foreach ($plugin['rules'] as $raw) {
                $id = (string) ($raw['id'] ?? '');
                if (!isset($package->bundled[$id]) && !isset($pluginRules[$id])) {
                    $pluginRules[$id] = ['plugin' => (string) $pluginId, 'rule' => $raw];
                }
            }
        }
        if ($authored === [] && $pluginRules === []) {
            return $package;
        }
        ksort($authored);
        $fingerprint = hash('sha256', $package->rulesSha256 . json_encode([$authored, $pluginRules], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (isset(self::$effective[$fingerprint])) {
            return self::$effective[$fingerprint];
        }
        // Bundled rules keep their package order, an override in its bundled rule's place; authored additions follow.
        $authoredEntry = static function (array $row, string $source): array {
            try {
                $rule = self::rule($row['rule'], 0);
            } catch (InvalidArgumentException) {
                $rule = null;
            }

            return ['rule' => $rule, 'raw' => $row['rule'], 'source' => $source, 'status' => $rule === null ? 'invalid' : $row['status'],
                'origin' => (string) ($row['origin'] ?? 'manual')];
        };
        $entries = [];
        foreach ($package->bundled as $id => $raw) {
            // A row that only turns a bundled rule off still shows as bundled; changed text shows as an override.
            $entries[] = isset($authored[$id])
                ? $authoredEntry($authored[$id], $authored[$id]['rule'] == $raw ? self::SOURCE_BUNDLED : self::SOURCE_OVERRIDE)
                : ['rule' => self::rule($raw, 0), 'raw' => $raw, 'source' => self::SOURCE_BUNDLED, 'status' => 'active'];
        }
        // A plugin rule is not malformed here: PluginWorldRules checked it when the registry was compiled.
        foreach ($pluginRules as $id => $owned) {
            $entries[] = (isset($authored[$id])
                ? $authoredEntry($authored[$id], $authored[$id]['rule'] == $owned['rule'] ? self::SOURCE_PLUGIN : self::SOURCE_PLUGIN_OVERRIDE)
                : ['rule' => self::rule($owned['rule'], 0), 'raw' => $owned['rule'], 'source' => self::SOURCE_PLUGIN, 'status' => 'active'])
                + ['plugin' => $owned['plugin']];
        }
        foreach ($authored as $id => $row) {
            if (!isset($package->bundled[$id]) && !isset($pluginRules[$id])) {
                $entries[] = $authoredEntry($row, self::SOURCE_AUTHORED);
            }
        }

        return self::$effective[$fingerprint] = self::build(
            $package->package,
            substr($fingerprint, 0, 16),
            $package->rulesSha256,
            $entries,
            $package->bundled,
            false,
            $package->holdProbes,
            $pluginRules
        );
    }

    /**
     * Checks one rule as an author wrote it and returns it in canonical form.
     *
     * @return array{id: string, trigger: array<string, mixed>, appends: list<array<string, ?string>>}
     * @throws InvalidArgumentException When the rule is malformed.
     */
    public static function check(mixed $raw): array
    {
        return self::rule($raw, 0);
    }

    /**
     * Returns every rule by ID with where it comes from and whether it applies, as written.
     *
     * @return array<string, array{source: string, status: string, raw: array<string, mixed>, origin: ?string, plugin: ?string}> origin is the
     *     authored row's origin (manual or import), null for a stock or unchanged plugin rule; plugin is the id of the plugin that ships it.
     */
    public function listing(): array
    {
        return $this->listing;
    }

    /**
     * Returns the bundled rule of an ID as written, or null.
     *
     * @return array<string, mixed>|null
     */
    public function bundledRule(string $id): ?array
    {
        return $this->bundled[$id] ?? null;
    }

    /**
     * Returns the rule an enabled plugin ships under an ID as written, or null.
     *
     * @return array<string, mixed>|null
     */
    public function pluginRule(string $id): ?array
    {
        return $this->pluginRules[$id]['rule'] ?? null;
    }

    /**
     * Returns the ID of an applying rule with exactly this trigger other than $exceptId, or null.
     *
     * @param array<string, mixed> $trigger A checked trigger.
     */
    public function sameTrigger(array $trigger, string $exceptId): ?string
    {
        foreach ($this->byKey[self::triggerKey($trigger)] ?? [] as $index) {
            $other = $this->rules[$index];
            if ($other['id'] !== $exceptId && $other['trigger']['log_entry'] === $trigger['log_entry']
                && $other['trigger']['requires'] === $trigger['requires'] && $other['trigger']['alias_match'] === $trigger['alias_match']
            ) {
                return $other['id'];
            }
        }

        return null;
    }

    /**
     * Indexes the rules that apply. Strict (the bundled package) refuses a repeated trigger; otherwise the later rule is listed as a conflict and not applied.
     *
     * @param list<array{rule: ?array<string, mixed>, raw: mixed, source: string, status: string}> $entries
     * @param array<string, array<string, mixed>> $bundled
     * @param list<array{plugin: string, form_id: string, editor_id: string}> $holdProbes
     * @param array<string, array{plugin: string, rule: array<string, mixed>}> $pluginRules
     */
    private static function build(string $package, string $version, string $sha, array $entries, array $bundled, bool $strict, array $holdProbes,
        array $pluginRules = []): self
    {
        $rules = [];
        $byKey = [];
        $byRequirement = [];
        $listing = [];
        // The starting side of each hold, from its first hold_owner rule; a rule naming another is not applied.
        $initial = [];
        foreach ($entries as $entry) {
            $rule = $entry['rule'];
            if ($rule !== null && $entry['status'] === 'active') {
                if ($rule['trigger']['kind'] === self::KIND_HOLD_OWNER) {
                    $hold = strtolower($rule['trigger']['plugin']) . ':' . $rule['trigger']['form_id'];
                    if (($initial[$hold] ?? $rule['trigger']['initial']) !== $rule['trigger']['initial']) {
                        if ($strict) {
                            throw new InvalidArgumentException("Rule {$rule['id']} names another starting side for its hold than an earlier rule.");
                        }
                        continue;
                    }
                    $initial[$hold] = $rule['trigger']['initial'];
                }
                $key = self::triggerKey($rule['trigger']);
                foreach ($byKey[$key] ?? [] as $other) {
                    if ($rules[$other]['trigger']['log_entry'] === $rule['trigger']['log_entry']
                        && $rules[$other]['trigger']['requires'] === $rule['trigger']['requires']
                        && $rules[$other]['trigger']['alias_match'] === $rule['trigger']['alias_match']
                    ) {
                        if ($strict) {
                            throw new InvalidArgumentException("Rules {$rules[$other]['id']} and {$rule['id']} have the same trigger.");
                        }
                        continue 2;
                    }
                }
                $byKey[$key][] = count($rules);
                foreach ($rule['trigger']['requires'] as $required) {
                    $byRequirement[self::triggerKey(['kind' => self::KIND_QUEST_STAGE] + $required)][] = count($rules);
                }
                $rules[] = $rule;
            }
        }
        $applied = array_fill_keys(array_column($rules, 'id'), true);
        foreach ($entries as $entry) {
            $id = is_array($entry['raw']) && is_string($entry['raw']['id'] ?? null) ? $entry['raw']['id'] : '';
            $status = $entry['status'] === 'active' && !isset($applied[$id]) ? 'conflict' : $entry['status'];
            $listing[$id] = ['source' => $entry['source'], 'status' => $status, 'raw' => is_array($entry['raw']) ? $entry['raw'] : [],
                'origin' => $entry['origin'] ?? null, 'plugin' => $entry['plugin'] ?? null];
        }

        return new self($package, $version, $sha, $rules, $byKey, $byRequirement, $listing, $bundled, $holdProbes, [], $pluginRules);
    }

    /**
     * Tells whether dynamic appends join articles in prompts: dynamic Oghma is on and not in shadow mode.
     */
    public static function appendsReachPrompts(ConfigManager $config): bool
    {
        return $config->isOn(ConfigManager::OGHMA_UPDATES_ENABLED) && !$config->isOn(ConfigManager::OGHMA_UPDATES_SHADOW);
    }

    /**
     * Returns every rule, in package order.
     *
     * @return list<array<string, mixed>>
     */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * Returns the canonical topics the package appends to, each once.
     *
     * @return list<string>
     */
    public function topics(): array
    {
        $topics = [];
        foreach ($this->rules as $rule) {
            foreach ($rule['appends'] as $append) {
                $topics[$append['topic']] = true;
            }
        }

        return array_keys($topics);
    }

    /**
     * Returns the watch set: watched stages per quest, the watched actors and the watched holds, in a stable order.
     *
     * A hold lists the sides some rule names and its starting side. The probe
     * quests are listed only when a hold is watched.
     *
     * $actorLimit is the most actors the game client accepts; subject deaths are left out when they would not fit.
     *
     * @return array{quests: list<array{plugin: string, form_id: string, editor_id: string, stages: list<int>, aliases: list<string>}>,
     *     actors: list<array{plugin: string, form_id: string}>,
     *     holds: list<array{plugin: string, form_id: string, editor_id: string, initial: string, owners: list<string>}>,
     *     hold_probes: list<array{plugin: string, form_id: string, editor_id: string}>,
     *     houses: list<array{plugin: string, form_id: string, editor_id: string}>}
     */
    public function watchSet(int $actorLimit = PHP_INT_MAX): array
    {
        $quests = [];
        $actors = [];
        $holds = [];
        $houses = [];
        foreach ($this->rules as $rule) {
            $trigger = $rule['trigger'];
            $form = strtolower($trigger['plugin']) . ':' . $trigger['form_id'];
            if ($trigger['kind'] === self::KIND_HOUSE_OWNED) {
                $houses[$form] = ['plugin' => $trigger['plugin'], 'form_id' => $trigger['form_id'], 'editor_id' => $trigger['editor_id']];
                continue;
            }
            if ($trigger['kind'] === self::KIND_ACTOR_DEATH) {
                $actors[$form] = ['plugin' => $trigger['plugin'], 'form_id' => $trigger['form_id']];
                continue;
            }
            if ($trigger['kind'] === self::KIND_HOLD_OWNER) {
                $hold = $holds[$form] ?? ['plugin' => $trigger['plugin'], 'form_id' => $trigger['form_id'], 'editor_id' => $trigger['editor_id'],
                    'initial' => $trigger['initial'], 'owners' => []];
                $hold['owners'][$trigger['owner']] = $trigger['owner'];
                $holds[$form] = $hold;
                continue;
            }
            $quest = $quests[$form] ?? [
                'plugin' => $trigger['plugin'], 'form_id' => $trigger['form_id'], 'editor_id' => $trigger['editor_id'],
                'stages' => [], 'aliases' => [],
            ];
            $quest['stages'][$trigger['stage']] = $trigger['stage'];
            foreach (array_keys($trigger['alias_match']) as $alias) {
                $quest['aliases'][$alias] = $alias;
            }
            $quests[$form] = $quest;
            // A required stage has to be reported too, or the rule could never fire.
            foreach ($trigger['requires'] as $required) {
                $requiredForm = strtolower($required['plugin']) . ':' . $required['form_id'];
                $requiredQuest = $quests[$requiredForm] ?? [
                    'plugin' => $required['plugin'], 'form_id' => $required['form_id'], 'editor_id' => $required['editor_id'],
                    'stages' => [], 'aliases' => [],
                ];
                $requiredQuest['stages'][$required['stage']] = $required['stage'];
                $quests[$requiredForm] = $requiredQuest;
            }
        }
        // Subject deaths are added only when every one of them fits the client's limit: an older plugin refuses the whole
        // watch when it lists more actors than it can hold, so it keeps the rules' own actors alone.
        $subjects = array_diff_key(array_map(
            static fn (array $death): array => ['plugin' => $death['plugin'], 'form_id' => $death['form_id']],
            array_combine(
                array_map(static fn (array $death): string => strtolower($death['plugin']) . ':' . $death['form_id'], $this->subjectDeaths),
                $this->subjectDeaths
            ) ?: []
        ), $actors);
        if ($subjects !== [] && count($actors) + count($subjects) <= $actorLimit) {
            $actors += $subjects;
        }
        ksort($quests);
        ksort($actors);
        ksort($holds);
        ksort($houses);
        foreach ($holds as &$hold) {
            // The game's order of the sides, imperial first.
            $hold['owners'] = array_values(array_filter(array_keys(self::HOLD_OWNERS), static fn (string $owner): bool => isset($hold['owners'][$owner])));
        }
        unset($hold);
        foreach ($quests as &$quest) {
            sort($quest['stages']);
            $quest['stages'] = array_values($quest['stages']);
            sort($quest['aliases']);
            $quest['aliases'] = array_values($quest['aliases']);
        }
        unset($quest);

        return ['quests' => array_values($quests), 'actors' => array_values($actors), 'holds' => array_values($holds),
            'hold_probes' => $holds === [] ? [] : $this->holdProbes, 'houses' => array_values($houses)];
    }

    /**
     * Returns the appends that newly stored milestones make, against everything the playthrough now holds.
     *
     * A rule is looked at when its trigger or one of its required stages is
     * among the new milestones. It matches when its trigger is held (with the
     * named journal entry and alias fills, if any) and every required stage is
     * held too, so the order the game reports them in never matters. Each
     * append belongs to the trigger's milestone and lists the required keys,
     * so it goes when its trigger or a requirement goes.
     *
     * @param list<string> $newKeys triggerKey() of each milestone stored by this report.
     * @param array<string, array{milestone_id: int, log_entry: ?int, aliases: array<string, mixed>}> $held Every milestone of the playthrough by triggerKey().
     * @return list<array{milestone_id: int, rule_id: string, append_index: int, append: array<string, ?string>, requires: list<string>}>
     */
    public function matches(array $newKeys, array $held): array
    {
        $candidates = [];
        foreach ($newKeys as $key) {
            foreach ([...($this->byKey[$key] ?? []), ...($this->byRequirement[$key] ?? [])] as $index) {
                $candidates[$index] = true;
            }
        }
        ksort($candidates);
        $matched = [];
        $perMilestone = [];
        foreach (array_keys($candidates) as $index) {
            $rule = $this->rules[$index];
            $trigger = $rule['trigger'];
            $milestone = $held[self::triggerKey($trigger)] ?? null;
            if ($milestone === null
                || ($trigger['log_entry'] !== null && $trigger['log_entry'] !== $milestone['log_entry'])
                || !self::aliasesMatch($trigger['alias_match'], $milestone['aliases'])
            ) {
                continue;
            }
            $requires = array_map(static fn (array $required): string => self::triggerKey(['kind' => self::KIND_QUEST_STAGE] + $required), $trigger['requires']);
            if (array_diff($requires, array_keys($held)) !== []) {
                continue;
            }
            foreach ($rule['appends'] as $appendIndex => $append) {
                $count = $perMilestone[$milestone['milestone_id']] ?? 0;
                if ($count >= self::MAX_APPENDS_PER_MILESTONE) {
                    break;
                }
                $perMilestone[$milestone['milestone_id']] = $count + 1;
                $matched[] = ['milestone_id' => $milestone['milestone_id'], 'rule_id' => $rule['id'], 'append_index' => $appendIndex,
                    'append' => $append, 'requires' => $requires];
            }
        }
        // A newly reported death of an NPC with an article is written by Gameplay Dynamic Oghma, not here.

        return $matched;
    }

    /**
     * Lists the problems that need the supplied catalog to see: appends to topics it does not have.
     *
     * @param array<string, true> $catalogTopics Canonical topics of the supplied catalog.
     * @return list<string>
     */
    public function missingTopics(array $catalogTopics): array
    {
        return array_values(array_filter($this->topics(), static fn (string $topic): bool => !isset($catalogTopics[$topic])));
    }

    /**
     * Returns the lookup key of a trigger or a reported milestone.
     *
     * @param array<string, mixed> $trigger
     */
    public static function triggerKey(array $trigger): string
    {
        $stage = match ($trigger['kind']) {
            self::KIND_QUEST_STAGE => (int) $trigger['stage'],
            // A rule as written names the side; a checked trigger or a milestone also carries it as the stage.
            self::KIND_HOLD_OWNER => (int) ($trigger['stage'] ?? self::HOLD_OWNERS[$trigger['owner'] ?? ''] ?? -1),
            default => -1,
        };

        return $trigger['kind'] . '|' . strtolower((string) $trigger['plugin']) . '|' . $trigger['form_id'] . '|' . $stage;
    }

    /**
     * Checks one rule and returns it in canonical form.
     *
     * @return array{id: string, trigger: array<string, mixed>, appends: list<array<string, ?string>>}
     */
    private static function rule(mixed $rule, int $index): array
    {
        if (!is_array($rule) || array_diff(array_keys($rule), ['id', 'note', 'trigger', 'appends']) !== []) {
            throw new InvalidArgumentException("Rule {$index} must hold only id, note, trigger and appends.");
        }
        $id = $rule['id'] ?? null;
        if (!is_string($id) || preg_match(self::RULE_ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException("Rule {$index} needs an id of lower-case letters, digits, _, . and -.");
        }
        if ($id === self::SUBJECT_DEATH_RULE) {
            throw new InvalidArgumentException('The rule ID ' . self::SUBJECT_DEATH_RULE . ' is reserved for the deaths of NPCs with an article.');
        }
        $trigger = self::trigger($rule['trigger'] ?? null, $id);
        $appends = $rule['appends'] ?? null;
        if (!is_array($appends) || !array_is_list($appends) || $appends === [] || count($appends) > self::MAX_APPENDS) {
            throw new InvalidArgumentException("Rule {$id} needs 1 to " . self::MAX_APPENDS . ' appends.');
        }

        return ['id' => $id, 'trigger' => $trigger, 'appends' => array_map(static fn (mixed $append): array => self::append($append, $id), $appends)];
    }

    /**
     * Checks a trigger and returns it with every key present.
     *
     * A hold_owner trigger carries its side's number as the stage, and its side and starting side; other kinds have null there.
     *
     * @return array{kind: string, plugin: string, form_id: string, editor_id: ?string, stage: ?int, log_entry: ?int, alias_match: array<string, array{plugin: string, form_id: string}>, requires: list<array{plugin: string, form_id: string, editor_id: string, stage: int}>, owner: ?string, initial: ?string}
     */
    private static function trigger(mixed $trigger, string $id): array
    {
        if (!is_array($trigger)) {
            throw new InvalidArgumentException("Rule {$id} needs a trigger.");
        }
        $kind = $trigger['kind'] ?? null;
        $allowed = match ($kind) {
            self::KIND_QUEST_STAGE => ['kind', 'plugin', 'form_id', 'editor_id', 'stage', 'log_entry', 'alias_match', 'requires'],
            self::KIND_HOLD_OWNER => ['kind', 'plugin', 'form_id', 'editor_id', 'owner', 'initial'],
            default => ['kind', 'plugin', 'form_id', 'editor_id'],
        };
        if (!in_array($kind, [self::KIND_QUEST_STAGE, self::KIND_ACTOR_DEATH, self::KIND_HOLD_OWNER, self::KIND_HOUSE_OWNED], true)
            || array_diff(array_keys($trigger), $allowed) !== []
        ) {
            throw new InvalidArgumentException("Rule {$id} has an unknown trigger kind or key.");
        }
        $plugin = $trigger['plugin'] ?? null;
        $formId = $trigger['form_id'] ?? null;
        $editorId = $trigger['editor_id'] ?? null;
        if (!is_string($plugin) || preg_match(self::PLUGIN_PATTERN, $plugin) !== 1
            || !is_string($formId) || preg_match(self::FORM_ID_PATTERN, $formId) !== 1 || $formId === '000000'
            || ($editorId !== null && (!is_string($editorId) || preg_match(self::EDITOR_ID_PATTERN, $editorId) !== 1))
        ) {
            throw new InvalidArgumentException("Rule {$id} needs a plugin file, a six-digit upper-case form ID and a valid editor ID.");
        }
        $stage = null;
        $logEntry = null;
        $aliasMatch = [];
        $requires = [];
        $owner = null;
        $initial = null;
        if ($kind === self::KIND_HOUSE_OWNED && !is_string($editorId)) {
            throw new InvalidArgumentException("Rule {$id} needs the house cell's editor ID.");
        }
        if ($kind === self::KIND_HOLD_OWNER) {
            $owner = $trigger['owner'] ?? null;
            $initial = $trigger['initial'] ?? null;
            if (!is_string($editorId) || !is_string($owner) || !isset(self::HOLD_OWNERS[$owner])
                || !is_string($initial) || !isset(self::HOLD_OWNERS[$initial])
            ) {
                throw new InvalidArgumentException("Rule {$id} needs a hold location editor ID, an owner and a starting owner of imperial or sons.");
            }
            $stage = self::HOLD_OWNERS[$owner];
        }
        if ($kind === self::KIND_QUEST_STAGE) {
            $stage = $trigger['stage'] ?? null;
            $logEntry = $trigger['log_entry'] ?? null;
            if (!is_int($stage) || $stage < 0 || $stage > 65535 || !is_string($editorId)
                || ($logEntry !== null && (!is_int($logEntry) || $logEntry < 0 || $logEntry > 255))
            ) {
                throw new InvalidArgumentException("Rule {$id} needs an editor ID, a stage of 0 to 65535 and an optional journal entry of 0 to 255.");
            }
            foreach (($trigger['alias_match'] ?? []) as $alias => $fill) {
                if (!is_string($alias) || preg_match(self::ALIAS_PATTERN, $alias) !== 1 || !is_array($fill)
                    || array_diff(array_keys($fill), ['plugin', 'form_id']) !== []
                    || !is_string($fill['plugin'] ?? null) || preg_match(self::PLUGIN_PATTERN, $fill['plugin']) !== 1
                    || !is_string($fill['form_id'] ?? null) || preg_match(self::FORM_ID_PATTERN, $fill['form_id']) !== 1
                ) {
                    throw new InvalidArgumentException("Rule {$id} has an alias match that is not a name and a form.");
                }
                $aliasMatch[$alias] = ['plugin' => $fill['plugin'], 'form_id' => $fill['form_id']];
            }
            $required = $trigger['requires'] ?? [];
            if (!is_array($required) || !array_is_list($required) || count($required) > self::MAX_REQUIRES) {
                throw new InvalidArgumentException("Rule {$id} may require at most " . self::MAX_REQUIRES . ' quest stages.');
            }
            foreach ($required as $need) {
                if (!is_array($need) || array_diff(array_keys($need), ['plugin', 'form_id', 'editor_id', 'stage']) !== []
                    || !is_string($need['plugin'] ?? null) || preg_match(self::PLUGIN_PATTERN, $need['plugin']) !== 1
                    || !is_string($need['form_id'] ?? null) || preg_match(self::FORM_ID_PATTERN, $need['form_id']) !== 1
                    || !is_string($need['editor_id'] ?? null) || preg_match(self::EDITOR_ID_PATTERN, $need['editor_id']) !== 1
                    || !is_int($need['stage'] ?? null) || $need['stage'] < 0 || $need['stage'] > 65535
                ) {
                    throw new InvalidArgumentException("Rule {$id} has a required stage that is not a quest form, editor ID and stage.");
                }
                $requires[] = ['plugin' => $need['plugin'], 'form_id' => $need['form_id'], 'editor_id' => $need['editor_id'], 'stage' => $need['stage']];
            }
        }

        return [
            'kind' => $kind, 'plugin' => $plugin, 'form_id' => $formId, 'editor_id' => $editorId,
            'stage' => $stage, 'log_entry' => $logEntry, 'alias_match' => $aliasMatch, 'requires' => $requires,
            'owner' => $owner, 'initial' => $initial,
        ];
    }

    /**
     * Checks the package's hold probe quests: at most MAX_HOLD_PROBES distinct quest forms with editor IDs.
     *
     * @return list<array{plugin: string, form_id: string, editor_id: string}>
     */
    private static function holdProbes(mixed $probes): array
    {
        if (!is_array($probes) || !array_is_list($probes) || count($probes) > self::MAX_HOLD_PROBES) {
            throw new InvalidArgumentException('hold_probes must list at most ' . self::MAX_HOLD_PROBES . ' quests.');
        }
        $checked = [];
        foreach ($probes as $probe) {
            if (!is_array($probe) || array_diff(array_keys($probe), ['plugin', 'form_id', 'editor_id']) !== []
                || !is_string($probe['plugin'] ?? null) || preg_match(self::PLUGIN_PATTERN, $probe['plugin']) !== 1
                || !is_string($probe['form_id'] ?? null) || preg_match(self::FORM_ID_PATTERN, $probe['form_id']) !== 1 || $probe['form_id'] === '000000'
                || !is_string($probe['editor_id'] ?? null) || preg_match(self::EDITOR_ID_PATTERN, $probe['editor_id']) !== 1
            ) {
                throw new InvalidArgumentException('A hold probe must be a quest form with an editor ID.');
            }
            $checked[strtolower($probe['plugin']) . ':' . $probe['form_id']] = ['plugin' => $probe['plugin'], 'form_id' => $probe['form_id'], 'editor_id' => $probe['editor_id']];
        }

        return array_values($checked);
    }

    /**
     * Checks one append: an existing topic and at least one value; text bounded, tags only added and never denied.
     *
     * @return array{topic: string, basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string}
     */
    private static function append(mixed $append, string $id): array
    {
        $keys = ['topic', 'basic_text', 'basic_tags_add', 'advanced_text', 'advanced_tags_add'];
        if (!is_array($append) || array_diff(array_keys($append), $keys) !== []) {
            throw new InvalidArgumentException("Rule {$id} has an append with an unknown key.");
        }
        $topic = OghmaValues::validateTopic($append['topic'] ?? null);
        $values = ['topic' => $topic];
        foreach ([OghmaValues::LEVEL_BASIC, OghmaValues::LEVEL_ADVANCED] as $level) {
            $text = OghmaValues::validateText($append[$level . '_text'] ?? null, $level . '_text');
            if ($text !== null && mb_strlen($text, 'UTF-8') > self::MAX_APPEND_TEXT) {
                throw new InvalidArgumentException("Rule {$id} has a {$level} text longer than " . self::MAX_APPEND_TEXT . ' characters.');
            }
            $tags = OghmaValues::validateTags($append[$level . '_tags_add'] ?? null, $level . '_tags_add', $level);
            foreach (OghmaValues::parseTags($tags) as $tag) {
                if ($tag[0] === '!') {
                    throw new InvalidArgumentException("Rule {$id} would add the denial tag {$tag}; dynamic appends only add knowledge.");
                }
            }
            $values[$level . '_text'] = $text;
            $values[$level . '_tags'] = $tags;
        }
        if ($values['basic_text'] === null && $values['basic_tags'] === null && $values['advanced_text'] === null && $values['advanced_tags'] === null) {
            throw new InvalidArgumentException("Rule {$id} has an append to {$topic} that adds nothing.");
        }

        return $values;
    }

    /**
     * Tells whether every alias fill a rule asks for was reported with that form.
     *
     * @param array<string, array{plugin: string, form_id: string}> $wanted
     * @param array<string, mixed> $reported
     */
    private static function aliasesMatch(array $wanted, array $reported): bool
    {
        foreach ($wanted as $alias => $fill) {
            $got = $reported[$alias] ?? null;
            if (!is_array($got) || strcasecmp((string) ($got['plugin'] ?? ''), $fill['plugin']) !== 0
                || ($got['form_id'] ?? null) !== $fill['form_id']
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reads a small JSON object file.
     *
     * @return array<string, mixed>
     */
    private static function readJson(string $path): array
    {
        $raw = @file_get_contents($path, false, null, 0, 65536);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new RuntimeException('oghma_updates_manifest_unreadable');
        }

        return $decoded;
    }
}
