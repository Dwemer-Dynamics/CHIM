<?php

/**
 * Checks an NPC script the assistant wrote and turns it into the stored program.
 *
 * A script is a list of nodes. Leaves: the plan steps (travel, stay, wait, say, approach, give, follow_player) for a
 * named NPC, sit (the NPC uses one piece of furniture and stays until stand or the script's end), stand, papyrus (any
 * Papyrus function, global or on a form), console, set, log, and wait with seconds. approach also walks to a world
 * object ({form} or {var}) instead of an actor. Blocks:
 * if/else, repeat (times or until), wait_until and parallel. Power leaves use CHIM's own services: decide (a decision
 * model picks one option), ask (a short model answer), remember (a memory for an NPC), event (a context event),
 * narrate (a narrator line) and state (an actor state fact). Conditions compare values (literals, variables or Papyrus
 * calls) and join with all/any/not. Values name NPCs ({actor}), forms ({form: "Plugin.esp:0xID"}), the player
 * ({ref: "player"}), variables ({var}) or nothing ({none: true}).
 *
 * NPC names and forms are resolved here once; every NPC a script names is claimed, so its daily schedule waits while
 * the script runs. The caps keep one script bounded; the deny-list holds only calls that end the game or break the
 * player for good. Every refusal is an InvalidArgumentException that names the node by its path
 * (program[2].then[0].args[1]) and the fix, for the assistant to read.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Core\Entities\System\Npc;
use Chim\Lib\GameProfile;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\EventTypeRegistry;
use Chim\Managers\ContextManager\NearbyActorCustomState;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\PluginManager\ActorStates;
use Chim\Managers\PluginManager\PluginAsks;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class NpcScriptValidator
{
    public const MAX_NODES = 200;
    public const MAX_DEPTH = 6;
    public const MAX_BRANCHES = 6;
    public const MAX_TIMES = 100;
    public const MAX_UNTIL = 500;
    public const MAX_CONDITION_DEPTH = 3;
    public const MAX_CONDITION_CALLS = 8;
    public const MAX_VARS = 50;
    public const MAX_ARGS = 16;
    public const MAX_WAIT_SECONDS = 3600;
    public const MAX_CALL_SECONDS = 600;
    public const DEFAULT_CALL_SECONDS = 30;
    public const MIN_POLL_MS = 250;
    public const MAX_WATCH_SECONDS = 3600;
    public const MAX_TEXT = 2000;
    public const PLAN_LEAVES = ['travel', 'stay', 'wait', 'say', 'approach', 'give', 'follow_player', 'sit'];
    public const POWER_LEAVES = ['decide', 'ask', 'remember', 'event', 'narrate', 'state'];
    public const TYPES = [...self::PLAN_LEAVES, 'stand', 'papyrus', 'console', 'set', 'log', 'if', 'repeat', 'wait_until', 'parallel', ...self::POWER_LEAVES];
    // Nodes whose NPC may be one the script holds in a variable ({actor: {var}}).
    private const VAR_ACTOR_NODES = ['approach', 'follow_player', 'sit', 'stand'];
    public const MIN_OPTIONS = 2;
    public const MAX_OPTIONS = 8;
    public const MAX_PROMPT = 1000;
    public const DEFAULT_ASK_WORDS = 40;
    public const MAX_NARRATION = 500;
    public const MAX_STATE_MINUTES = 60;
    public const MAX_EVENT_FIELDS = 16;
    public const MAX_EVENT_ACTORS = 8;
    // Core event types a script may record, with the payload field and the character role each needs.
    public const SCRIPT_EVENTS = ['npc.action' => ['action', 'actor'], 'player.action' => ['action', null]];
    // The player's reference, the calls refused on the player or outright, and the form examples come from the
    // game's profile (GameProfile::current()).
    private const OPERATORS = ['==', '!=', '<', '<=', '>', '>='];
    private const ON_FAIL = ['abort', 'skip', 'retry'];

    private int $nodes = 0;
    /** @var array<int, string> Character id => name of every NPC the script names. */
    private array $actors = [];
    /** @var array<string, true> */
    private array $vars = [];

    /**
     * Reads NPCs and places from the same database the scripts are stored in. Without a connection NPC and place names
     * are only checked as names (a plugin's script, checked when its manifest is read); every run checks them again.
     */
    public function __construct(private readonly ?Connection $connection, private readonly string $playthroughId)
    {
    }

    /**
     * Returns the stored program and the NPCs it claims.
     *
     * @return array{program: list<array<string, mixed>>, actors: array<int, string>}
     * @throws InvalidArgumentException When a node is not usable; the message names its path and the fix.
     */
    public function normalize(mixed $program): array
    {
        $this->nodes = 0;
        $this->actors = [];
        $this->vars = [];
        $nodes = $this->block($program, 'program', 1);
        if ($nodes === []) {
            throw new InvalidArgumentException('program must be a list of at least one node.');
        }

        return ['program' => $nodes, 'actors' => $this->actors];
    }

    /**
     * The deny-list check on a call as it is about to run, with self resolved: null when allowed, else why not.
     *
     * @param array<string, mixed>|null $self The resolved form the method runs on, or null for a global call.
     */
    public static function deniedCall(string $script, string $function, ?array $self): ?string
    {
        $name = strtolower($function);
        $denied = GameProfile::current()->deniedCalls();
        if ($self === null && in_array(strtolower($script) . '.' . $name, $denied['global'], true)) {
            return "{$script}.{$function} would end the game.";
        }
        if ($self !== null && in_array($name, $denied['player'], true) && self::isPlayer($self)) {
            return "{$function} on the player would break the game for good.";
        }

        return null;
    }

    /** The deny-list check on a console line, with the selected reference resolved: null when allowed, else why not. */
    public static function deniedConsole(string $command, ?array $self): ?string
    {
        $first = strtolower((string) strtok(trim($command), " \t"));
        $dot = strrpos($first, '.');
        $prefix = $dot === false ? '' : substr($first, 0, $dot);
        $verb = $dot === false ? $first : substr($first, $dot + 1);
        $denied = GameProfile::current()->deniedCalls();
        if (in_array($verb, $denied['console'], true)) {
            return "The console command {$verb} is not allowed in a script (it quits, saves or loads the game).";
        }
        if (in_array($verb, $denied['console_player'], true) && ($prefix === 'player' || ($prefix === '' && $self !== null && self::isPlayer($self)))) {
            return "{$verb} on the player would break the game for good.";
        }

        return null;
    }

    /**
     * The player's reference in its {plugin, id} form, from the game's profile.
     *
     * @return array{plugin: string, id: string}
     */
    public static function player(): array
    {
        return GameProfile::current()->playerForm();
    }

    /** True for the player's reference in its {plugin, id} form. */
    public static function isPlayer(array $form): bool
    {
        $player = self::player();

        return strcasecmp((string) ($form['plugin'] ?? ''), $player['plugin']) === 0 && strcasecmp((string) ($form['id'] ?? ''), $player['id']) === 0;
    }

    /**
     * A list of nodes at $path, nested $depth blocks deep.
     *
     * @return list<array<string, mixed>>
     */
    private function block(mixed $list, string $path, int $depth): array
    {
        if (!is_array($list) || !array_is_list($list)) {
            throw new InvalidArgumentException("{$path} must be a list of nodes.");
        }
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException("{$path}: blocks may nest at most " . self::MAX_DEPTH . ' deep.');
        }
        $nodes = [];
        foreach ($list as $index => $node) {
            $nodes[] = $this->node($node, "{$path}[{$index}]", $depth);
        }

        return $nodes;
    }

    /**
     * One node: its type's fields, checked and resolved, plus its path and on_fail.
     *
     * @return array<string, mixed>
     */
    private function node(mixed $node, string $path, int $depth): array
    {
        if (++$this->nodes > self::MAX_NODES) {
            throw new InvalidArgumentException('A script may have at most ' . self::MAX_NODES . ' nodes.');
        }
        if (!is_array($node) || !is_string($node['type'] ?? null) || !in_array($node['type'], self::TYPES, true)) {
            throw new InvalidArgumentException("{$path}: type must be one of " . implode(', ', self::TYPES) . '.');
        }
        $type = $node['type'];
        if ($type === 'wait' && array_key_exists('seconds', $node)) {
            return ['type' => 'sleep', 'path' => $path, 'seconds' => $this->number($node['seconds'], "{$path}.seconds", 1, self::MAX_WAIT_SECONDS)];
        }
        $fields = match ($type) {
            'papyrus' => $this->papyrus($node, $path),
            'console' => $this->console($node, $path),
            'set' => $this->set($node, $path),
            'log' => ['text' => $this->text($node['text'] ?? null, "{$path}.text", self::MAX_TEXT)],
            'if' => [
                'cond' => $this->condition($node['cond'] ?? null, "{$path}.cond", 1),
                'then' => $this->block($node['then'] ?? null, "{$path}.then", $depth + 1),
                'else' => array_key_exists('else', $node) ? $this->block($node['else'], "{$path}.else", $depth + 1) : [],
            ],
            'repeat' => $this->repeat($node, $path, $depth),
            'wait_until' => $this->waitUntil($node, $path),
            'parallel' => $this->parallel($node, $path, $depth),
            'decide' => $this->decide($node, $path),
            'ask' => [
                'prompt' => $this->text($node['prompt'] ?? null, "{$path}.prompt", self::MAX_PROMPT),
                'max_words' => array_key_exists('max_words', $node)
                    ? $this->number($node['max_words'], "{$path}.max_words", 1, PluginAsks::MAX_WORDS) : self::DEFAULT_ASK_WORDS,
                'into' => $this->varName($node['into'] ?? null, "{$path}.into", true),
            ],
            'remember' => [
                'npc' => $this->named($node['npc'] ?? null, "{$path}.npc", false),
                'text' => $this->text($node['text'] ?? null, "{$path}.text", self::MAX_TEXT),
            ],
            'event' => $this->event($node, $path),
            'narrate' => $this->narrate($node, $path),
            'state' => $this->state($node, $path),
            'stand' => ['actor' => $this->stepActor($node, $path)],
            default => $this->planLeaf($node, $path),
        };
        $onFail = $node['on_fail'] ?? ($type === 'wait_until' ? 'skip' : 'abort');
        if (!in_array($onFail, self::ON_FAIL, true)) {
            throw new InvalidArgumentException("{$path}.on_fail must be abort, skip or retry.");
        }
        if (in_array($type, self::PLAN_LEAVES, true)) {
            // A plan step keeps the plan's own retry rules (see NpcPlanValidator); on_fail retry means its retries.
            return ['type' => $type, 'path' => $path] + $fields;
        }

        return ['type' => $type, 'path' => $path] + $fields + ['on_fail' => $onFail === 'retry' ? 'abort' : $onFail];
    }

    /**
     * A plan step for one named NPC (wait needs none): the plan's own checks, its path in place of "Step 1".
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function planLeaf(array $node, string $path): array
    {
        $fields = ['step' => null, 'actor' => $node['type'] === 'wait' ? null : $this->stepActor($node, $path)];
        $step = array_diff_key($node, ['actor' => true, 'target' => true, 'furniture' => true]);
        // A world object to walk to, or the furniture to sit on: {form} or {var}, read when the step starts. sit runs as
        // an approach for the plan's own rules (on_fail, retries, timeout), then takes its own type back.
        $object = match (true) {
            $node['type'] === 'sit' => $this->objectRef($node['furniture'] ?? null, "{$path}.furniture"),
            $node['type'] === 'approach' && is_array($node['target'] ?? null) => $this->objectRef($node['target'], "{$path}.target"),
            default => null,
        };
        if ($object !== null) {
            $step = ['type' => 'approach', 'actor_name' => 'object'] + $step;
        } elseif (isset($node['target']) && !isset($node['actor_name'])) {
            $step['actor_name'] = $node['target'];
        }
        // An actor parameter given by character id (a trigger's {{actor.<role>}}): the game finds a target by its name.
        if ($this->connection !== null && is_string($step['actor_name'] ?? null) && ctype_digit(trim($step['actor_name']))) {
            try {
                $step['actor_name'] = NpcPlans::npc(trim($step['actor_name']))[1];
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException("{$path}.target: {$error->getMessage()}");
            }
        }
        try {
            $fields['step'] = (new NpcPlanValidator($this->connection))->normalize([$step], $this->playthroughId)[0];
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException(preg_replace('/^Step 1:/', "{$path}:", $error->getMessage()) ?? $error->getMessage());
        }
        if ($object !== null) {
            unset($fields['step']['actor_name']);
            $fields['step'] = ['type' => $node['type'], 'target' => $object] + $fields['step'];
        }

        return $fields;
    }

    /**
     * The NPC who does a plan step, sit or stand: a named NPC (claimed), or for approach, follow_player, sit and stand
     * any actor a variable holds, such as an NPC the script placed, read when the node runs.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function stepActor(array $node, string $path): array
    {
        if (in_array($node['type'], self::VAR_ACTOR_NODES, true) && is_array($node['actor'] ?? null) && array_key_exists('var', $node['actor'])) {
            return ['var' => $this->varName($node['actor']['var'], "{$path}.actor.var", false)];
        }

        return $this->npc($node['actor'] ?? null, "{$path}.actor");
    }

    /**
     * A placed world object a step walks to or sits on: {form: "Plugin.esp:0xID"} or "0xFF..." for one made in game, or
     * {var} holding a reference (one PlaceAtMe or another call returned).
     *
     * @return array<string, mixed>
     */
    private function objectRef(mixed $value, string $path): array
    {
        if (is_array($value) && (array_key_exists('form', $value) || array_key_exists('var', $value)) && count($value) === 1) {
            return $this->value($value, $path);
        }
        throw new InvalidArgumentException("{$path} must be a placed object: {form: \"" . GameProfile::current()->formExample()
            . '"} or {form: "0xFF000ABC"} for one made in game, or {var: name} holding a reference.');
    }

    /**
     * papyrus {script, function, self?, args?, into?, timeout_s?}: a global function when self is left out.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function papyrus(array $node, string $path): array
    {
        $call = $this->call($node, $path);
        $call['into'] = array_key_exists('into', $node) ? $this->varName($node['into'], "{$path}.into", true) : null;
        $call['timeout_s'] = array_key_exists('timeout_s', $node)
            ? $this->number($node['timeout_s'], "{$path}.timeout_s", 1, self::MAX_CALL_SECONDS)
            : self::DEFAULT_CALL_SECONDS;

        return $call;
    }

    /**
     * The call part of a papyrus node or a condition operand, with the deny-list applied to a literal self.
     *
     * @param array<mixed> $call
     * @return array{script: string, function: string, self: mixed, args: list<mixed>}
     */
    private function call(array $call, string $path): array
    {
        foreach (['script', 'function'] as $field) {
            if (!is_string($call[$field] ?? null) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $call[$field]) !== 1) {
                throw new InvalidArgumentException("{$path}.{$field} must be a Papyrus name such as Actor or StartCombat.");
            }
        }
        $args = $call['args'] ?? [];
        if (!is_array($args) || !array_is_list($args) || count($args) > self::MAX_ARGS) {
            throw new InvalidArgumentException("{$path}.args must be a list of at most " . self::MAX_ARGS . ' values, in the order of the function\'s parameters.');
        }
        $self = array_key_exists('self', $call) && $call['self'] !== null ? $this->value($call['self'], "{$path}.self") : null;
        $resolved = is_array($self['form'] ?? null) ? $self['form'] : null;
        $denied = self::deniedCall($call['script'], $call['function'], $self === null ? null : ($resolved ?? []));
        if ($denied !== null) {
            throw new InvalidArgumentException("{$path}: {$denied}");
        }

        return [
            'script' => $call['script'],
            'function' => $call['function'],
            'self' => $self,
            'args' => array_map(fn (mixed $arg, int $index): mixed => $this->value($arg, "{$path}.args[{$index}]"), $args, array_keys($args)),
        ];
    }

    /**
     * console {command, self?}: one console line, with an optional selected reference.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function console(array $node, string $path): array
    {
        $command = $this->text($node['command'] ?? null, "{$path}.command", 200);
        $self = array_key_exists('self', $node) && $node['self'] !== null ? $this->value($node['self'], "{$path}.self") : null;
        $denied = self::deniedConsole($command, is_array($self['form'] ?? null) ? $self['form'] : null);
        if ($denied !== null) {
            throw new InvalidArgumentException("{$path}: {$denied}");
        }

        return ['command' => $command, 'self' => $self];
    }

    /**
     * set {var, value, add?}: stores a value, or adds a number to the variable's number.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function set(array $node, string $path): array
    {
        $fields = ['var' => $this->varName($node['var'] ?? null, "{$path}.var", true), 'value' => null, 'add' => null];
        if (array_key_exists('add', $node)) {
            if (!is_int($node['add']) && !is_float($node['add'])) {
                throw new InvalidArgumentException("{$path}.add must be a number.");
            }
            $fields['add'] = $node['add'];
        } else {
            $fields['value'] = $this->value($node['value'] ?? null, "{$path}.value");
        }

        return $fields;
    }

    /**
     * repeat {times | until, body}: until is checked before every round.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function repeat(array $node, string $path, int $depth): array
    {
        if (array_key_exists('times', $node) === array_key_exists('until', $node)) {
            throw new InvalidArgumentException("{$path}: repeat takes either times (1 to " . self::MAX_TIMES . ') or until (a condition).');
        }

        return [
            'times' => array_key_exists('times', $node) ? $this->number($node['times'], "{$path}.times", 1, self::MAX_TIMES) : null,
            'until' => array_key_exists('until', $node) ? $this->condition($node['until'], "{$path}.until", 1) : null,
            'body' => $this->block($node['body'] ?? null, "{$path}.body", $depth + 1),
        ];
    }

    /**
     * wait_until {cond, timeout_s, poll_ms?}: the game checks cond every poll_ms; on_fail decides what a timeout does
     * (skip by default: the script goes on).
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function waitUntil(array $node, string $path): array
    {
        return [
            'cond' => $this->condition($node['cond'] ?? null, "{$path}.cond", 1),
            'timeout_s' => $this->number($node['timeout_s'] ?? null, "{$path}.timeout_s", 1, self::MAX_WATCH_SECONDS),
            'poll_ms' => array_key_exists('poll_ms', $node) ? $this->number($node['poll_ms'], "{$path}.poll_ms", self::MIN_POLL_MS, 60000) : 500,
        ];
    }

    /**
     * parallel {branches, join}: each branch runs as its own thread; join all waits for every branch, any for the first.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function parallel(array $node, string $path, int $depth): array
    {
        $branches = $node['branches'] ?? null;
        if (!is_array($branches) || !array_is_list($branches) || count($branches) < 2 || count($branches) > self::MAX_BRANCHES) {
            throw new InvalidArgumentException("{$path}.branches must be a list of 2 to " . self::MAX_BRANCHES . ' lists of nodes.');
        }
        $join = $node['join'] ?? 'all';
        if (!in_array($join, ['all', 'any'], true)) {
            throw new InvalidArgumentException("{$path}.join must be all or any.");
        }

        return [
            'branches' => array_map(fn (mixed $branch, int $index): array => $this->block($branch, "{$path}.branches[{$index}]", $depth + 1), $branches, array_keys($branches)),
            'join' => $join,
        ];
    }

    /**
     * decide {question, options, about?, into}: a decision model picks one of 2 to 8 options into a variable; the first
     * option when no model gives a usable answer.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function decide(array $node, string $path): array
    {
        $options = $node['options'] ?? null;
        $valid = is_array($options) && array_is_list($options) && count($options) >= self::MIN_OPTIONS && count($options) <= self::MAX_OPTIONS;
        $seen = [];
        foreach ($valid ? $options : [] as $option) {
            $valid = $valid && is_string($option) && $option !== '' && trim($option) === $option && mb_strlen($option) <= PluginAsks::MAX_CHOICE_LENGTH
                && strcasecmp($option, ChoiceQuestion::NONE) !== 0 && preg_match('/\p{C}/u', $option) !== 1 && !isset($seen[mb_strtolower($option)]);
            $seen[mb_strtolower(is_string($option) ? $option : '')] = true;
        }
        if (!$valid) {
            throw new InvalidArgumentException("{$path}.options must be a list of " . self::MIN_OPTIONS . ' to ' . self::MAX_OPTIONS
                . ' different one-line choices of at most ' . PluginAsks::MAX_CHOICE_LENGTH . ' characters (not "none"); the first is the fallback.');
        }

        return [
            'question' => $this->text($node['question'] ?? null, "{$path}.question", self::MAX_PROMPT),
            'options' => $options,
            'about' => array_key_exists('about', $node) ? $this->named($node['about'], "{$path}.about", false) : null,
            'into' => $this->varName($node['into'] ?? null, "{$path}.into", true),
        ];
    }

    /**
     * event {event_type, text?, fields?, actors?}: a context event of a core type a script may record (SCRIPT_EVENTS)
     * or of a type an enabled plugin declared (plugin.<id>.<name>). actors are {npc, role?}: role actor by default, npc
     * may be "player".
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function event(array $node, string $path): array
    {
        $type = $node['event_type'] ?? null;
        if (!is_string($type) || (!isset(self::SCRIPT_EVENTS[$type]) && !EventTypeRegistry::isPluginTypeName($type))) {
            throw new InvalidArgumentException("{$path}.event_type must be " . implode(', ', array_keys(self::SCRIPT_EVENTS))
                . ' or a plugin event type plugin.<plugin id>.<name>.');
        }
        $fields = $node['fields'] ?? [];
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields)) || count($fields) > self::MAX_EVENT_FIELDS) {
            throw new InvalidArgumentException("{$path}.fields must be an object of at most " . self::MAX_EVENT_FIELDS . ' fields.');
        }
        foreach ($fields as $name => $value) {
            if (!is_string($name) || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $name) !== 1) {
                throw new InvalidArgumentException("{$path}.fields: a field name is lowercase letters, digits and _ (up to 32).");
            }
            if (is_string($value)) {
                $fields[$name] = $this->text($value, "{$path}.fields.{$name}", self::MAX_TEXT, true);
            } elseif (!is_int($value) && !is_float($value) && !is_bool($value)) {
                throw new InvalidArgumentException("{$path}.fields.{$name} must be text, a number or true/false.");
            }
        }
        if (array_key_exists('text', $node)) {
            $fields['text'] = $this->text($node['text'], "{$path}.text", self::MAX_TEXT);
        }
        $actors = $node['actors'] ?? [];
        if (!is_array($actors) || !array_is_list($actors) || count($actors) > self::MAX_EVENT_ACTORS) {
            throw new InvalidArgumentException("{$path}.actors must be a list of at most " . self::MAX_EVENT_ACTORS . ' {npc, role?}.');
        }
        $characters = [];
        foreach ($actors as $index => $actor) {
            $at = "{$path}.actors[{$index}]";
            $role = is_array($actor) ? ($actor['role'] ?? 'actor') : null;
            if (!is_string($role) || preg_match('/\A[a-z][a-z_]{0,31}\z/', $role) !== 1) {
                throw new InvalidArgumentException("{$at} must be {npc, role?}; role is lowercase letters and _ (actor by default).");
            }
            $npc = $actor['npc'] ?? null;
            $npc = is_array($npc) && count($npc) === 1 && array_key_exists('actor', $npc) ? $npc['actor'] : $npc;
            $characters[] = is_string($npc) && strcasecmp(trim($npc), 'player') === 0
                ? ['player' => true, 'role' => $role]
                : ['character_id' => $this->named($npc, "{$at}.npc", false)['character_id'], 'role' => $role];
        }
        if (isset(self::SCRIPT_EVENTS[$type])) {
            [$field, $role] = self::SCRIPT_EVENTS[$type];
            if (!is_string($fields[$field] ?? null) || trim($fields[$field]) === '') {
                throw new InvalidArgumentException("{$path}.fields.{$field}: a {$type} event needs it, as text.");
            }
            if ($role !== null && !in_array($role, array_column($characters, 'role'), true)) {
                throw new InvalidArgumentException("{$path}.actors: a {$type} event needs an actor with the role {$role}.");
            }
        } elseif ($this->connection !== null) {
            // The live check: an enabled plugin declares the type, and the fields and roles fit its declaration.
            $registry = EventTypeRegistry::createDefault();
            if ($registry->find($type) === null) {
                throw new InvalidArgumentException("{$path}.event_type: no enabled plugin declares the event type {$type}.");
            }
            try {
                ContextEventInput::fromArray([
                    'playthrough_id' => '00000000-0000-0000-0000-000000000000', 'event_type' => $type, 'gamets' => 0, 'gametm' => 0,
                    'payload' => $fields,
                    'characters_present' => array_map(static fn (array $character): array => isset($character['player'])
                        ? ['rid' => RuntimeId::PLAYER, 'role' => $character['role']] : $character, $characters),
                ], $registry);
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException("{$path}: {$error->getMessage()}");
            }
        }

        return ['event_type' => $type, 'fields' => $fields, 'actors' => $characters];
    }

    /**
     * narrate {text, mode?}: a narrator line, said as written (mode line, the default) or in the narrator's own words
     * about the text (improvise).
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function narrate(array $node, string $path): array
    {
        $mode = $node['mode'] ?? 'line';
        if ($mode !== 'line' && $mode !== 'improvise') {
            throw new InvalidArgumentException("{$path}.mode must be line or improvise.");
        }

        return ['text' => $this->text($node['text'] ?? null, "{$path}.text", $mode === 'line' ? self::MAX_NARRATION : self::MAX_PROMPT), 'mode' => $mode];
    }

    /**
     * state {npc, key, value?, minutes?}: sets a short public fact about an NPC or the player for prompts and content
     * action rules, or clears it without a value. A bare key is stored as script.<key>; minutes (1 to 60, real time)
     * make it expire, otherwise it stays until cleared.
     *
     * @param array<mixed> $node
     * @return array<string, mixed>
     */
    private function state(array $node, string $path): array
    {
        $key = $node['key'] ?? null;
        if (is_string($key) && preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $key) === 1) {
            $key = "script.{$key}";
        }
        if (!is_string($key) || preg_match(ActorStates::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException("{$path}.key must be a name (lowercase letters, digits and _, stored as script.<name>) or <plugin id>.<name>.");
        }

        return [
            'npc' => $this->named($node['npc'] ?? null, "{$path}.npc", true),
            'key' => $key,
            'value' => ($node['value'] ?? null) === null ? '' : $this->text($node['value'], "{$path}.value", NearbyActorCustomState::MAX_CHARS, true),
            'minutes' => array_key_exists('minutes', $node) ? $this->number($node['minutes'], "{$path}.minutes", 1, self::MAX_STATE_MINUTES) : null,
        ];
    }

    /**
     * An NPC a power node only names: resolved like a step's actor but not claimed, so its daily schedule goes on.
     * $placed also needs its one placed actor (for state), and then also takes "player".
     *
     * @return array{character_id: int, name: string, form?: array{plugin: string, id: string}}
     */
    private function named(mixed $name, string $path, bool $placed): array
    {
        // {actor: name}, as a saved script's actor parameter reads outside the name keys.
        if (is_array($name) && array_key_exists('actor', $name) && count($name) === 1) {
            $name = $name['actor'];
        }
        $role = $this->role($name, $path);
        if ($role !== null) {
            return $role;
        }
        if ($placed && is_string($name) && strcasecmp(trim($name), 'player') === 0) {
            return ['character_id' => 0, 'name' => 'player', 'form' => self::player()];
        }
        if ($placed) {
            $claimed = $this->actors;
            $npc = $this->npc($name, $path);
            $this->actors = $claimed;

            return $npc;
        }
        if ($this->connection === null) {
            if (!is_int($name) && (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120)) {
                throw new InvalidArgumentException("{$path}: npc must name an NPC (or give its character id).");
            }

            return ['character_id' => 0, 'name' => trim((string) $name)];
        }
        try {
            [$characterId, $canonical] = NpcPlans::npc($name);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("{$path}: {$error->getMessage()}");
        }

        return ['character_id' => $characterId, 'name' => $canonical];
    }

    /**
     * A condition: {left, op, right}, {left} alone (true when left is true), {all: [...]}, {any: [...]} or {not: ...}.
     * An operand is a value or {call: {script, function, self?, args?}}.
     *
     * @return array<string, mixed>
     */
    private function condition(mixed $cond, string $path, int $depth, ?int &$calls = null): array
    {
        $calls ??= 0;
        if ($depth > self::MAX_CONDITION_DEPTH) {
            throw new InvalidArgumentException("{$path}: conditions may nest at most " . self::MAX_CONDITION_DEPTH . ' deep.');
        }
        if (!is_array($cond) || array_is_list($cond)) {
            throw new InvalidArgumentException("{$path} must be a condition object: {left, op, right}, {all: [...]}, {any: [...]} or {not: {...}}.");
        }
        foreach (['all', 'any'] as $join) {
            if (array_key_exists($join, $cond)) {
                if (!is_array($cond[$join]) || !array_is_list($cond[$join]) || $cond[$join] === []) {
                    throw new InvalidArgumentException("{$path}.{$join} must be a list of conditions.");
                }
                $items = [];
                foreach ($cond[$join] as $index => $item) {
                    $items[] = $this->condition($item, "{$path}.{$join}[{$index}]", $depth + 1, $calls);
                }

                return [$join => $items];
            }
        }
        if (array_key_exists('not', $cond)) {
            return ['not' => $this->condition($cond['not'], "{$path}.not", $depth + 1, $calls)];
        }
        if (array_key_exists('call', $cond) && !array_key_exists('left', $cond)) {
            $cond = ['left' => ['call' => $cond['call']]];
        }
        if (!array_key_exists('left', $cond)) {
            throw new InvalidArgumentException("{$path} needs left (a value or {call: ...}), and op and right to compare.");
        }
        $op = $cond['op'] ?? null;
        if ($op !== null && !in_array($op, self::OPERATORS, true)) {
            throw new InvalidArgumentException("{$path}.op must be one of " . implode(' ', self::OPERATORS) . '.');
        }
        $normalized = ['left' => $this->operand($cond['left'], "{$path}.left", $calls), 'op' => $op, 'right' => null];
        if ($op !== null) {
            $normalized['right'] = $this->operand($cond['right'] ?? null, "{$path}.right", $calls);
        }
        if ($calls > self::MAX_CONDITION_CALLS) {
            throw new InvalidArgumentException("{$path}: a condition may make at most " . self::MAX_CONDITION_CALLS . ' Papyrus calls.');
        }

        return $normalized;
    }

    /**
     * One side of a comparison: {call: {...}} or a value.
     *
     * @return array<string, mixed>
     */
    private function operand(mixed $operand, string $path, int &$calls): array
    {
        if (is_array($operand) && array_key_exists('call', $operand)) {
            if (!is_array($operand['call'])) {
                throw new InvalidArgumentException("{$path}.call must be {script, function, self?, args?}.");
            }
            $calls++;

            return ['call' => $this->call($operand['call'], "{$path}.call")];
        }

        return $this->value($operand, $path);
    }

    /**
     * A value: a literal, a list, {actor: name}, {form: "Plugin.esp:0xID"}, {ref: "player"}, {var: name} or {none: true}.
     * Stored as {lit}, {list}, {form, label}, {var} or {none}.
     *
     * @return array<string, mixed>
     */
    private function value(mixed $value, string $path): array
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value === null ? ['none' => true] : ['lit' => $value];
        }
        if (is_string($value)) {
            return ['lit' => $this->text($value, $path, self::MAX_TEXT, true)];
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException("{$path} is not a value.");
        }
        if (array_is_list($value)) {
            if (count($value) > 128) {
                throw new InvalidArgumentException("{$path}: a list may hold at most 128 values.");
            }

            return ['list' => array_map(fn (mixed $item, int $index): array => $this->value($item, "{$path}[{$index}]"), $value, array_keys($value))];
        }
        if (array_key_exists('var', $value)) {
            return ['var' => $this->varName($value['var'], "{$path}.var", false)];
        }
        if (($value['none'] ?? null) === true) {
            return ['none' => true];
        }
        if (($value['ref'] ?? null) === 'player') {
            return ['form' => self::player(), 'label' => 'player'];
        }
        if (array_key_exists('actor', $value)) {
            if (is_string($value['actor']) && strcasecmp(trim($value['actor']), 'player') === 0) {
                return ['form' => self::player(), 'label' => 'player'];
            }
            $npc = $this->npc($value['actor'], "{$path}.actor");

            return ['form' => $npc['form'], 'label' => $npc['name']];
        }
        if (array_key_exists('form', $value)) {
            return ['form' => $this->form($value['form'], "{$path}.form"), 'label' => (string) $value['form']];
        }
        throw new InvalidArgumentException("{$path} must be a number, text, true/false, a list, {actor: name}, {form: \"Plugin.esp:0xID\"}, "
            . '{ref: "player"}, {var: name} or {none: true}.');
    }

    /**
     * "Plugin.esp:0x0001A66E" (a form of that plugin; its load order digits are ignored), "0xFF000ABC" (a form made
     * while the game runs), or a whole form id as a number (as an event's payload gives it), looked up as loaded.
     *
     * @return array{plugin: string, id: string}
     */
    private function form(mixed $text, string $path): array
    {
        if (is_int($text) && ($id = RuntimeId::tryParse(sprintf('%08X', $text & 0xFFFFFFFF))) !== null) {
            return ['plugin' => '', 'id' => $id->value];
        }
        if (!is_string($text) || preg_match('/\A(?:(?<plugin>[^:\/\\\\]{1,120}\.(?:esp|esm|esl)):)?(?:0x)?(?<id>[0-9A-Fa-f]{1,8})\z/i', trim($text), $match) !== 1) {
            throw new InvalidArgumentException("{$path} must look like \"" . GameProfile::current()->formExample()
                . '" (plugin and form id), or "0xFF000ABC" for a form made in game.');
        }
        $id = RuntimeId::tryParse($match['id']);
        $plugin = $match['plugin'] ?? '';
        if ($plugin === '' && !$id->isRuntime()) {
            throw new InvalidArgumentException("{$path}: name the plugin, as in \"" . GameProfile::current()->formExample($id->value)
                . '"; only forms made in game (FF...) go without one.');
        }

        return ['plugin' => $plugin, 'id' => $plugin === '' ? $id->value : $id->localFormId()];
    }

    /**
     * An NPC by name (or character id) with exactly one placed actor: its id, name and form; claimed by the script.
     *
     * @return array{character_id: int, name: string, form: array{plugin: string, id: string}}
     */
    private function npc(mixed $name, string $path): array
    {
        $role = $this->role($name, $path);
        if ($role !== null) {
            return $role;
        }
        if ($this->connection === null) {
            if (!is_int($name) && (!is_string($name) || trim($name) === '' || mb_strlen($name) > 120)) {
                throw new InvalidArgumentException("{$path}: npc must name an NPC (or give its character id).");
            }

            return ['character_id' => 0, 'name' => trim((string) $name), 'form' => ['plugin' => '', 'id' => '00000000']];
        }
        try {
            [$characterId, $canonical] = NpcPlans::npc($name);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("{$path}: {$error->getMessage()}");
        }
        $actors = $this->connection->fetchAllAssociative(
            "SELECT plugin, refid FROM core_npc_actor WHERE character_id = ? AND plugin <> '' AND refid ~ '^00[0-9A-Fa-f]{6}$' ORDER BY plugin, refid LIMIT 2",
            [$characterId]
        );
        if (count($actors) !== 1) {
            throw new InvalidArgumentException("{$path}: {$canonical} is not one placed NPC of the game; name a spawned one by {form: \"0xFF...\"} instead.");
        }
        $this->actors[$characterId] = $canonical;

        return ['character_id' => $characterId, 'name' => $canonical, 'form' => ['plugin' => (string) $actors[0]['plugin'], 'id' => strtoupper((string) $actors[0]['refid'])]];
    }

    /**
     * A role actor ({"role": "innkeeper"}) as a stand-in NPC, or null for any other value. Only a save or a trigger's
     * check sees one: NpcScripts::run puts the real NPC in first (NpcRoles).
     *
     * @return array{character_id: int, name: string, form: array{plugin: string, id: string}}|null
     */
    private function role(mixed $name, string $path): ?array
    {
        try {
            $role = NpcRoles::of($name);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("{$path}.{$error->getMessage()}");
        }

        return $role === null ? null : ['character_id' => 0, 'name' => NpcRoles::label($role), 'form' => ['plugin' => '', 'id' => '00000000']];
    }

    /** A variable name, in lower case; $assign counts it toward MAX_VARS. A variable read before it is set is none. */
    private function varName(mixed $name, string $path, bool $assign): string
    {
        if (!is_string($name) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,31}\z/', $name) !== 1) {
            throw new InvalidArgumentException("{$path} must be a variable name (letters, digits and _, up to 32).");
        }
        $name = strtolower($name);
        if ($assign) {
            $this->vars[$name] = true;
            if (count($this->vars) > self::MAX_VARS) {
                throw new InvalidArgumentException('A script may use at most ' . self::MAX_VARS . ' variables.');
            }
        }

        return $name;
    }

    /** A whole number from $min to $max. */
    private function number(mixed $value, string $path, int $min, int $max): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new InvalidArgumentException("{$path} must be a whole number from {$min} to {$max}.");
        }

        return $value;
    }

    /** One line of UTF-8 text, 1 to $max characters (0 allowed for a value). */
    private function text(mixed $value, string $path, int $max, bool $allowEmpty = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}]/u', $value) === 1
            || mb_strlen($value) > $max || (!$allowEmpty && trim($value) === '')) {
            throw new InvalidArgumentException("{$path} must be one line of 1 to {$max} characters.");
        }

        return $allowEmpty ? $value : trim($value);
    }
}
