<?php

/**
 * Actions plugins ship without PHP: offered on a dialogue turn and run in game by the plugin's own Papyrus script.
 *
 * They come from the "content.actions" file of each enabled plugin (owner = the plugin id), read with the plugin
 * registry, so their defaults follow the installed plugin version. The user's edits, settings included, live in
 * core_action_custom under the same owner and wire name, and survive plugin updates. When the NPC chooses one, the
 * server sends plugin.action to the game, which asks the player first when the action's confirmation is "ask", then
 * calls <script>.OnChimAction. The script answers with CHIM_API.CompleteRequest, and the result reaches the NPC's next
 * prompt through NpcActionOutcomes. The target and item the model chose, the typed arguments it wrote in action_args
 * (checked against the action's params), and the effective settings under "settings", travel in args_json; the game
 * passes the loaded actor near the player with the target's name as akTarget.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\ActionArgument;
use Chim\Managers\PluginManager\GameBridge;
use Chim\Managers\PluginManager\PluginManager;
use Throwable;

final class ContentActions
{
    /** The reply field each argument fills, as for plugin actions. */
    public const REPLY_FIELDS = ['target' => 'action_target', 'item' => 'action_item'];

    /** The longest argument value sent to the game, in bytes. */
    private const MAX_ARGUMENT_BYTES = 200;

    /** The game refuses an args_json longer than this (PluginActions MAX_ARGS_JSON_BYTES). */
    private const MAX_ARGS_JSON_BYTES = 4096;

    /**
     * Every content action, read once per process: null until the first read.
     *
     * @var list<array<string, mixed>>|null
     */
    private static ?array $actions = null;

    /**
     * Returns every content action of the enabled plugins with the plugin's values, in plugin load order.
     *
     * Each entry is one ContentActionFile action with its owner (the plugin id). A read that fails offers none.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        if (self::$actions !== null) {
            return self::$actions;
        }
        $actions = [];
        try {
            foreach (PluginManager::createDefault()->loadRegistry()->contentActions() as $owner => $definitions) {
                foreach ($definitions as $definition) {
                    $actions[] = ['owner' => (string) $owner] + $definition;
                }
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'ContentActions', 'Plugin content actions could not be read (' . $exception::class . ').');
        }
        // A wire name belongs to its first owner.
        $byName = [];
        foreach ($actions as $action) {
            // available_to is one of the plugin's offer rules; a rules object that names it wins.
            if (!isset($action['rules']['available_to']) && array_diff(ActionEligibility::AUDIENCES, $action['available_to']) !== []) {
                $action['rules']['available_to'] = $action['available_to'];
            }
            $byName[$action['id']] ??= $action;
        }
        self::$actions = array_values($byName);

        return self::$actions;
    }

    /**
     * Returns one content action by wire name, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $id): ?array
    {
        foreach (self::all() as $action) {
            if ($action['id'] === $id) {
                return $action;
            }
        }

        return null;
    }

    /**
     * Returns the built-ins these offered rows lose to a content action that replaces them, as built-in => label.
     *
     * A content action replaces only while it is offered on this line (it is among $offeredNames, so its switch, rules
     * and cooldown passed) and its replace_builtins switch is on. Only built-ins that are themselves offered are named.
     *
     * @param list<mixed> $offeredNames The names of the rows offered on this line.
     * @return array<string, string>
     */
    public static function replacements(array $offeredNames): array
    {
        $offered = array_flip(array_filter($offeredNames, 'is_string'));
        $replaced = [];
        foreach (self::all() as $action) {
            if (($action['replaces'] ?? []) === [] || !isset($offered[$action['id']])) {
                continue;
            }
            $values = ActionMetadata::effective($action['owner'], $action['id'])['values'] ?? [];
            if (($values[ActionMetadata::REPLACE_FIELD] ?? true) !== true) {
                continue;
            }
            $label = is_string($values['label'] ?? null) ? $values['label'] : $action['label'];
            foreach ($action['replaces'] as $builtin) {
                if (isset($offered[$builtin])) {
                    $replaced[$builtin] ??= $label;
                }
            }
        }

        return $replaced;
    }

    /**
     * Returns the plugin content actions that can replace a built-in, as built-in => list of {owner, id, label}, for
     * the Actions page. An action that is off, or whose replace_builtins switch is off, never replaces, so it is left out.
     *
     * @return array<string, list<array{owner: string, id: string, label: string}>>
     */
    public static function replacedBy(): array
    {
        $byBuiltin = [];
        foreach (self::all() as $action) {
            if (($action['replaces'] ?? []) === []) {
                continue;
            }
            $effective = ActionMetadata::effective($action['owner'], $action['id']);
            if ($effective === null || $effective['blocked'] || ($effective['values'][ActionMetadata::REPLACE_FIELD] ?? true) !== true) {
                continue;
            }
            $label = is_string($effective['values']['label'] ?? null) ? $effective['values']['label'] : $action['label'];
            foreach ($action['replaces'] as $builtin) {
                $byBuiltin[$builtin][] = ['owner' => $action['owner'], 'id' => $action['id'], 'label' => $label];
            }
        }

        return $byBuiltin;
    }

    /**
     * Forgets the read, between tests.
     */
    public static function forget(): void
    {
        self::$actions = null;
    }

    /**
     * Returns the prompt rows of the content actions that are enabled, with the user's text.
     *
     * With $rechat only the actions that opt in to Rechat follow-ups (on_rechat), or that $pinned names (actions the
     * stored scene mood pins, see SceneMoodActions), are returned. Who is offered each
     * one, when and where is decided afterwards by ActionEligibility, with the other rows.
     *
     * action_args holds the typed arguments' lines, as name => line, when the action declares any.
     *
     * @param list<string> $pinned
     * @return list<array{name: string, description: string, summary: string, arguments: array<string, string>, action_args?: array<string, string>}>
     */
    public static function offeredRows(bool $rechat = false, array $pinned = []): array
    {
        $rows = [];
        foreach (self::all() as $action) {
            if ($rechat && ($action['on_rechat'] ?? false) !== true && !in_array($action['id'], $pinned, true)) {
                continue;
            }
            $effective = ActionMetadata::effective($action['owner'], $action['id']);
            if ($effective === null || $effective['blocked']) {
                continue;
            }
            $typed = [];
            foreach (self::typedArguments($action) as $argument) {
                $typed[$argument->name] = $argument->promptText();
            }
            $rows[] = [
                'name' => $action['id'],
                'description' => (string) $effective['values']['description'],
                'summary' => (string) $effective['values']['summary'],
                'arguments' => $action['params'],
            ] + ($typed === [] ? [] : ['action_args' => $typed]);
        }

        return $rows;
    }

    /**
     * Returns the typed arguments one content action declares in its params, in file order.
     *
     * @param array<string, mixed> $action One all() entry.
     * @return list<ActionArgument>
     */
    private static function typedArguments(array $action): array
    {
        $arguments = [];
        foreach ($action['typed_params'] ?? [] as $name => $declaration) {
            $arguments[] = ActionArgument::fromArray((string) $name, $declaration);
        }

        return $arguments;
    }

    /**
     * Sends the content action the NPC chose to its game script; returns the request id, or null when it did not go.
     *
     * The arguments are the reply's target and item for the arguments the action declares, its checked typed
     * arguments from action_args, and the effective settings under "settings" when it declares any. A disabled
     * action, a typed argument that does not fit, arguments over the game's 4 KiB limit, a missing game or an
     * unknown NPC only logs: the spoken line still goes out.
     *
     * @param array<string, mixed> $reply The reconciled reply data.
     */
    public static function run(string $id, array $reply, int $actorCharacterId): ?string
    {
        $action = self::find($id);
        $effective = $action === null ? null : ActionMetadata::effective($action['owner'], $id);
        if ($action === null || $effective === null || $effective['blocked']) {
            return null;
        }
        $arguments = [];
        foreach (array_keys($action['params']) as $argument) {
            $value = $reply[self::REPLY_FIELDS[$argument] ?? ''] ?? null;
            if (is_string($value) && trim($value) !== '' && strlen(trim($value)) <= self::MAX_ARGUMENT_BYTES) {
                $arguments[$argument] = trim($value);
            }
        }
        $problem = null;
        $typed = ActionArgument::bindTyped(self::typedArguments($action), $reply[ActionArgument::REPLY_FIELD] ?? null, $problem);
        if ($typed === null) {
            Logger::log(Logger::INFO, 'ContentActions', "Content action '{$id}' was refused: {$problem}");

            return null;
        }
        $arguments += $typed;
        if ($action['settings'] !== []) {
            $arguments['settings'] = (object) array_intersect_key($effective['values'], $action['settings']);
        }
        if (strlen(json_encode((object) $arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_ARGS_JSON_BYTES) {
            Logger::log(Logger::INFO, 'ContentActions', "Content action '{$id}' was not sent: its arguments exceed 4 KiB.");

            return null;
        }
        $declaration = [
            'cooldown_seconds' => 0,
            'available_to' => $action['available_to'],
            'confirmation' => $effective['values']['confirmation'] === ActionMetadata::CONFIRM_ASK ? 'ask' : 'none',
            'script' => $action['script'],
        ];
        try {
            $requestId = (new GameBridge())->runAction($action['owner'], $id, $declaration, $actorCharacterId, null, 0.0, $arguments, 'dialogue');
            Logger::log(Logger::INFO, 'ContentActions', "Content action '{$id}' sent to the game as {$requestId}.");

            return $requestId;
        } catch (Throwable $exception) {
            Logger::log(Logger::INFO, 'ContentActions', "Content action '{$id}' did not reach the game: " . $exception->getMessage());

            return null;
        }
    }
}
