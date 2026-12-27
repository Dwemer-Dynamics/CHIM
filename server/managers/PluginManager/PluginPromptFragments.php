<?php

/**
 * Prompt text a plugin ships without PHP: its manifest's "content.prompt_fragments" file.
 *
 * The file is {"fragments": [{"id", "anchor", "file", "when", "kinds"}, ...]}. Each fragment is a Markdown file under
 * assets/ that a prompt shows as its own section, placed after the core section "anchor" names (one of the anchors
 * PluginRegistrar::promptSection() accepts). "kinds" lists the TurnKind kinds it is written into; without it, the
 * full prompts of player, Rechat and plugin turns (DEFAULT_KINDS). The short prompts core writes by hand (a short
 * plugin turn, comments, barks, Director lines) get a fragment only when it names their kind. A background kind (TurnKind::BACKGROUND) such as profile_update
 * gets a fragment only when it names it. "when" holds the context rules of plugin content actions
 * (ActionEligibility::CONTENT_FIELDS without the cooldown) and is checked by the same evaluator, so a fragment shows
 * only for the NPCs, places, hours, factions, knowledge tags and states it names. The text may use {{npc}},
 * {{player}} and {{location}}.
 *
 * The registry reads the files once while the plugin is enabled. Each fragment is a Prompts Manager entry, so the
 * server owner can replace its wording or reset it; disabling the plugin takes the fragments and their entries away.
 * At most MAX_TURN_CHARACTERS characters of one plugin's fragments go into one prompt, so prompts stay small.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Lib\Logger;
use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\ActionsManager\SceneMoodActions;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PromptManager\PromptWording;
use InvalidArgumentException;
use Throwable;

final class PluginPromptFragments
{
    public const MAX_FRAGMENTS = 8;
    // The longest fragment file, and the most text of one plugin's fragments in one prompt, in characters.
    public const MAX_CHARACTERS = 1200;
    public const MAX_TURN_CHARACTERS = 1200;
    // The values a fragment's text may use.
    public const PLACEHOLDERS = ['npc', 'player', 'location'];
    // Every Prompts Manager ID of a fragment starts with this, then the plugin id with "_" for "-", "__" and the fragment id.
    public const TEMPLATE_PREFIX = 'plugin_';
    private const MAX_TEMPLATE_ID = 80;
    private const ID_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/';
    private const FILE_PATTERN = '#\Aassets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.md\z#';
    private const KEYS = ['id', 'anchor', 'file', 'when', 'kinds'];
    // The turn kinds a fragment without "kinds" is written into.
    public const DEFAULT_KINDS = [TurnKind::PLAYER, TurnKind::RECHAT, TurnKind::PLUGIN_TURN];

    /**
     * The fragments of the enabled plugins, read once per process: null until the first read.
     *
     * @var array<string, array{name: string, fragments: list<array<string, mixed>>}>|null
     */
    private static ?array $plugins = null;

    /**
     * Reads and checks one plugin's fragments file and the Markdown files it names; problems go to $problems.
     *
     * $path is the fragments file relative to the plugin folder $directory. A file with any problem is refused whole,
     * as content action files are.
     *
     * @param list<string> $problems
     * @return list<array{id: string, anchor: string, text: string, when: array<string, mixed>, kinds: list<string>|null}>
     */
    public static function read(string $directory, string $path, string $where, string $pluginId, array &$problems): array
    {
        $data = json_decode((string) @file_get_contents($directory . DIRECTORY_SEPARATOR . $path), true, 16);
        $entries = is_array($data) ? ($data['fragments'] ?? null) : null;
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::MAX_FRAGMENTS) {
            $problems[] = "{$where} must hold {\"fragments\": [...]} with at most " . self::MAX_FRAGMENTS . ' fragments.';
            return [];
        }
        $root = realpath($directory);
        $before = count($problems);
        $fragments = [];
        foreach ($entries as $index => $entry) {
            $at = "{$where} fragment " . ($index + 1);
            if (!is_array($entry) || array_is_list($entry)) {
                $problems[] = "{$at} must be an object.";
                continue;
            }
            foreach (array_diff(array_keys($entry), self::KEYS) as $unknown) {
                $problems[] = "{$at}: unknown key \"{$unknown}\". The keys are: " . implode(', ', self::KEYS) . '.';
            }
            $id = $entry['id'] ?? null;
            if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1 || in_array($id, ContextSectionsPayload::ANCHORS, true)) {
                $problems[] = "{$at}: id must be 1 to 32 lowercase letters, digits or underscores, starting with a letter, and not a core section name.";
                continue;
            }
            if (isset($fragments[$id])) {
                $problems[] = "{$at}: id {$id} is listed twice.";
                continue;
            }
            if (strlen(self::templateId($pluginId, $id)) > self::MAX_TEMPLATE_ID) {
                $problems[] = "{$at}: the plugin id and the fragment id together are too long; shorten the fragment id.";
            }
            $anchor = $entry['anchor'] ?? 'character';
            if (!in_array($anchor, ContextSectionsPayload::ANCHORS, true)) {
                $problems[] = "{$at}: anchor must be one of " . implode(', ', ContextSectionsPayload::ANCHORS) . '.';
            }
            $text = self::readText($entry['file'] ?? null, $root, $at, $problems);
            $when = [];
            if (array_key_exists('when', $entry)) {
                try {
                    $when = ActionEligibility::normalize('', $entry['when'], true, self::gateFields());
                } catch (InvalidArgumentException $exception) {
                    $problems[] = "{$at}: when: " . $exception->getMessage();
                }
            }
            $kinds = $entry['kinds'] ?? self::DEFAULT_KINDS;
            if (!is_array($kinds) || $kinds === [] || !array_is_list($kinds) || array_filter($kinds, 'is_string') !== $kinds
                || array_diff($kinds, TurnKind::ALL) !== []) {
                $problems[] = "{$at}: kinds must be a list of one or more of " . implode(', ', TurnKind::ALL) . '.';
                $kinds = [];
            }
            if ($text !== null) {
                // Null kinds: the fragment named none and goes into the DEFAULT_KINDS full prompts.
                $fragments[$id] = ['id' => $id, 'anchor' => (string) $anchor, 'text' => $text, 'when' => $when,
                    'kinds' => array_key_exists('kinds', $entry) ? array_values(array_unique($kinds)) : null];
            }
        }

        return count($problems) === $before ? array_values($fragments) : [];
    }

    /**
     * Returns the Prompts Manager ID of one fragment.
     */
    public static function templateId(string $pluginId, string $fragmentId): string
    {
        return self::TEMPLATE_PREFIX . str_replace('-', '_', $pluginId) . '__' . $fragmentId;
    }

    /**
     * Returns the fragments of the enabled plugins by plugin id, in load order, each with the plugin's name.
     *
     * A registry that cannot be read gives none.
     *
     * @return array<string, array{name: string, fragments: list<array<string, mixed>>}>
     */
    public static function all(): array
    {
        if (self::$plugins !== null) {
            return self::$plugins;
        }
        try {
            self::$plugins = PluginManager::createDefault()->loadRegistry()->promptFragments();
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'PluginPromptFragments', 'Plugin prompt fragments could not be read (' . $exception::class . ').');
            self::$plugins = [];
        }

        return self::$plugins;
    }

    /**
     * Uses these fragments instead of the registry's until forget(); tests and probes call it.
     *
     * @param array<string, array{name: string, fragments: list<array<string, mixed>>}> $plugins
     */
    public static function use(array $plugins): void
    {
        self::$plugins = $plugins;
    }

    /**
     * Forgets the fragments read, so the next call reads the registry again.
     */
    public static function forget(): void
    {
        self::$plugins = null;
    }

    /**
     * Returns one fragment by its Prompts Manager ID, with its plugin's id and name, or null.
     *
     * @return array{plugin_id: string, plugin_name: string, id: string, anchor: string, text: string, when: array<string, mixed>, kinds: list<string>|null}|null
     */
    public static function find(string $templateId): ?array
    {
        if (!str_starts_with($templateId, self::TEMPLATE_PREFIX)) {
            return null;
        }
        foreach (self::all() as $pluginId => $plugin) {
            foreach ($plugin['fragments'] as $fragment) {
                if (self::templateId((string) $pluginId, $fragment['id']) === $templateId) {
                    return ['plugin_id' => (string) $pluginId, 'plugin_name' => $plugin['name']] + $fragment;
                }
            }
        }

        return null;
    }

    /**
     * Returns the plugin sections of the fragments for this kind of turn whose rules it passes, for sections['plugins'].
     *
     * $turn is ActionEligibility::turnContext() of the line. The server owner's wording replaces a fragment's text when
     * saved. A fragment is left out when its name is already a section of this turn, or when it would take its plugin
     * past MAX_TURN_CHARACTERS.
     *
     * @param array<string, mixed> $turn
     * @param array{npc: string, player: string, location: string} $names
     * @param list<string> $taken Section names already used this turn.
     * @param string $turnKind One of TurnKind's kinds.
     * @param bool $namedOnly True for a short prompt core writes by hand: only fragments that name $turnKind go in.
     * @return list<array{name: string, after: string, lines: list<string>}>
     */
    public static function sections(?int $npcId, array $turn, array $names, array $taken, string $turnKind, bool $namedOnly = false): array
    {
        $plugins = self::all();
        if ($plugins === []) {
            return [];
        }
        $subject = $npcId === null ? null : ActionEligibility::subject($npcId);
        $values = [];
        foreach (self::PLACEHOLDERS as $placeholder) {
            $values['{{' . $placeholder . '}}'] = $names[$placeholder] ?? '';
        }
        $sections = [];
        foreach ($plugins as $pluginId => $plugin) {
            $used = 0;
            foreach ($plugin['fragments'] as $fragment) {
                if (in_array($fragment['id'], $taken, true)
                    || !in_array($turnKind, $fragment['kinds'] ?? ($namedOnly ? [] : self::DEFAULT_KINDS), true)
                    || !ActionEligibility::evaluate('', $fragment['when'], $subject, $turn)['eligible']) {
                    continue;
                }
                $text = trim(PromptWording::resolve(self::templateId((string) $pluginId, $fragment['id']), $fragment['text'], $values));
                $length = mb_strlen($text, 'UTF-8');
                if ($text === '' || $used + $length > self::MAX_TURN_CHARACTERS) {
                    continue;
                }
                $used += $length;
                $taken[] = $fragment['id'];
                $sections[] = ['name' => $fragment['id'], 'after' => $fragment['anchor'], 'lines' => explode("\n", $text)];
            }
        }

        return $sections;
    }

    /**
     * The rule fields "when" accepts: those of a content action, without its cooldown, which no prompt has.
     *
     * @return list<string>
     */
    public static function gateFields(): array
    {
        return array_values(array_diff(ActionEligibility::CONTENT_FIELDS, ['cooldown_seconds', SceneMoodActions::FIELD]));
    }

    /**
     * Reads one fragment's Markdown file under assets/, or returns null after noting why it cannot be used.
     *
     * @param string|false $root The plugin folder's real path.
     * @param list<string> $problems
     */
    private static function readText(mixed $path, string|false $root, string $at, array &$problems): ?string
    {
        $file = is_string($path) && preg_match(self::FILE_PATTERN, $path) === 1 && !str_contains($path, '..') && $root !== false
            ? realpath($root . DIRECTORY_SEPARATOR . $path) : false;
        $text = $file !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file)
            ? file_get_contents($file, false, null, 0, self::MAX_CHARACTERS * 4 + 1) : false;
        if ($text === false) {
            $problems[] = "{$at}: file must name a .md file under assets/.";
            return null;
        }
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (!mb_check_encoding($text, 'UTF-8') || $text === '' || mb_strlen($text, 'UTF-8') > self::MAX_CHARACTERS
            || preg_match('/[^\P{Cc}\t\n]/u', $text) === 1) {
            $problems[] = "{$at}: the file must hold 1 to " . self::MAX_CHARACTERS . ' characters of UTF-8 text.';
            return null;
        }
        preg_match_all('/\{\{([^{}]*)\}\}/', $text, $matches);
        foreach (array_unique(array_diff($matches[1], self::PLACEHOLDERS)) as $unknown) {
            $problems[] = "{$at}: unknown placeholder {{{$unknown}}}; use {{npc}}, {{player}} or {{location}}.";
        }

        return $text;
    }
}
