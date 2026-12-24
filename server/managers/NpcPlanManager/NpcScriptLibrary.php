<?php

/**
 * Saved NPC scripts: a named program with typed parameters that the assistant can run again, with other arguments, in
 * any playthrough (npc_script save, npc_script list, npc_script show, npc_script delete, npc_script run with use).
 *
 * The program is kept as the assistant wrote it. {param: "name"} stands for an argument anywhere in it. Parameters
 * have a type (string, int, float, bool, actor, form, place) and a default. An actor or form parameter goes in as its
 * text where a name or form text is expected (the keys actor, target, actor_name, form and place) and as {actor: name}
 * or {form: text} anywhere else, so {param: "who"} works both as a step's actor and as a Papyrus argument.
 *
 * An actor parameter also takes {"role": "innkeeper"} as its argument or default: the nearest NPC with that role
 * around the player when the script starts (NpcRoles).
 *
 * Saving checks the whole program with the defaults (NpcScriptValidator against the active playthrough's NPCs and
 * places); each run checks it again with its own arguments. Every refusal is an InvalidArgumentException written for
 * the assistant to read.
 *
 * A plugin ships saved scripts in its "content.scripts" file (PluginScripts): they are stored here named
 * "<plugin id>.<name>" with the plugin as owner (plugin_id), run like the assistant's own, and are hidden while the
 * plugin is disabled. The assistant cannot save, overwrite or delete them. There is no limit on how many scripts are saved.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\GameProfile;
use Chim\Lib\Logger;
use Chim\Managers\GameRpc\GameRpcClient;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class NpcScriptLibrary
{
    public const MAX_PARAMS = 10;
    public const TYPES = ['string', 'int', 'float', 'bool', 'actor', 'form', 'place'];
    // Keys whose value is a name or a form's text: an actor or form parameter goes in there as that text.
    // Keys under which an actor parameter goes in as its name; a form parameter goes in as its text only under form.
    private const TEXT_KEYS = ['actor', 'target', 'actor_name', 'form', 'place'];

    /** Uses the application connection. */
    public function __construct(private readonly Connection $connection)
    {
    }

    /** Builds the library on the application database. */
    public static function create(): self
    {
        Database::boot();

        return new self(Database::getEntityManager()->getConnection());
    }

    /**
     * Checks and stores a saved script; a script of the same name is overwritten only with $replace.
     *
     * @return array{name: string, params: list<string>, replaced: bool}
     */
    public function save(mixed $name, mixed $description, mixed $params, mixed $program, bool $replace): array
    {
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('Saving checks the program against the game\'s NPCs and places; load a game first.');
        ['name' => $name, 'description' => $description, 'params' => $params] = self::check($name, $description, $params, $program, $this->connection, $playthrough);
        if (str_contains($name, '.')) {
            throw new InvalidArgumentException('A name with a dot belongs to a plugin\'s script; choose a name without one.');
        }
        $existing = $this->connection->fetchOne('SELECT def_id FROM core_npc_script_def WHERE lower(name) = lower(?)', [$name]);
        if ($existing !== false && !$replace) {
            throw new InvalidArgumentException("A saved script is already called \"{$name}\". Save with replace true to overwrite it.");
        }
        $json = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($existing !== false) {
            $this->connection->executeStatement(
                'UPDATE core_npc_script_def SET name = ?, description = ?, params = ?, program = ?, updated_at = now() WHERE def_id = ?',
                [$name, $description, $json($params), $json($program), $existing]
            );
        } else {
            $this->connection->executeStatement(
                'INSERT INTO core_npc_script_def (def_id, name, description, params, program) VALUES (gen_random_uuid(), ?, ?, ?, ?)',
                [$name, $description, $json($params), $json($program)]
            );
        }
        Logger::log(Logger::INFO, 'NpcScript', "npc_script_saved name={$name} params=" . count($params) . ' replaced=' . ($existing !== false ? 'yes' : 'no'));

        return ['name' => $name, 'params' => array_column($params, 'name'), 'replaced' => $existing !== false];
    }

    /**
     * Checks a saved script as save() stores it: its name, description, parameters and program, the program with the
     * parameters' defaults. Without a connection NPC and place names are checked only as names (a plugin's
     * "content.scripts", checked when its manifest is read).
     *
     * @return array{name: string, description: string, params: list<array<string, mixed>>, program: list<mixed>}
     */
    public static function check(mixed $name, mixed $description, mixed $params, mixed $program, ?Connection $connection, string $playthrough): array
    {
        $name = self::name($name);
        if ($description !== null && (!is_string($description) || mb_strlen($description) > 300)) {
            throw new InvalidArgumentException('description must be text of up to 300 characters.');
        }
        $params = self::params($params);
        if (!is_array($program) || !array_is_list($program) || $program === []) {
            throw new InvalidArgumentException('program must be a list of at least one node.');
        }
        try {
            (new NpcScriptValidator($connection, $playthrough))->normalize(self::bind($program, $params, self::arguments($params, null)));
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException("With the defaults: {$error->getMessage()}");
        }

        return ['name' => $name, 'description' => $description ?? '', 'params' => $params, 'program' => $program];
    }

    /**
     * The saved scripts, by name, with their description and parameters.
     *
     * A plugin's script names its plugin; those of a disabled plugin are left out.
     *
     * @return list<array{name: string, description: string, params: string, plugin: ?string}>
     */
    public function list(): array
    {
        return array_map(static fn (array $row): array => [
            'name' => $row['name'],
            'description' => $row['description'],
            'params' => implode(', ', array_map(static fn (array $param): string => "{$param['name']} ({$param['type']})",
                json_decode((string) $row['params'], true, 32, JSON_THROW_ON_ERROR))),
            'plugin' => $row['plugin_id'],
        ], $this->connection->fetchAllAssociative('SELECT name, description, params, plugin_id FROM core_npc_script_def WHERE NOT plugin_hidden ORDER BY lower(name)'));
    }

    /**
     * One saved script as stored: name, description, parameters and program.
     *
     * A disabled plugin's script is not found.
     *
     * @return array{def_id: string, name: string, description: string, params: list<array<string, mixed>>, program: list<mixed>, plugin: ?string}
     */
    public function show(mixed $name): array
    {
        $row = $this->connection->fetchAssociative('SELECT def_id, name, description, params, program, plugin_id FROM core_npc_script_def '
            . 'WHERE lower(name) = lower(?) AND NOT plugin_hidden',
            [self::name($name)]);
        if ($row === false) {
            throw new InvalidArgumentException('No saved script has that name; npc_script list lists them.');
        }

        return [
            'def_id' => (string) $row['def_id'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'params' => json_decode((string) $row['params'], true, 32, JSON_THROW_ON_ERROR),
            'program' => json_decode((string) $row['program'], true, 512, JSON_THROW_ON_ERROR),
            'plugin' => $row['plugin_id'] === null ? null : (string) $row['plugin_id'],
        ];
    }

    /**
     * Deletes a saved script and, in every playthrough, the triggers that run it.
     *
     * @return array{name: string, deleted: bool, triggers_removed: int}
     */
    public function delete(mixed $name): array
    {
        $script = $this->show($name);
        if ($script['plugin'] !== null) {
            throw new InvalidArgumentException("{$script['name']} comes with the plugin {$script['plugin']}. Disable the plugin to take it away, or remove its triggers with npc_trigger remove.");
        }
        $removed = $this->connection->transactional(function () use ($script): array {
            $removed = $this->connection->fetchAllAssociative('DELETE FROM core_npc_script_trigger WHERE def_id = ? RETURNING playthrough_id, state', [$script['def_id']]);
            $this->connection->executeStatement('DELETE FROM core_npc_script_def WHERE def_id = ?', [$script['def_id']]);

            return $removed;
        });
        // The removed triggers' condition watches are let go in the game, as npc_trigger remove does.
        $triggers = new NpcScriptTriggers($this->connection, GameRpcClient::fromConfig(require __DIR__ . '/../../config/config.inc.php'));
        foreach ($removed as $trigger) {
            $triggers->releaseWatch(json_decode((string) $trigger['state'], true) + ['playthrough_id' => (string) $trigger['playthrough_id']]);
        }
        Logger::log(Logger::INFO, 'NpcScript', "npc_script_deleted name={$script['name']} triggers=" . count($removed));

        return ['name' => $script['name'], 'deleted' => true, 'triggers_removed' => count($removed)];
    }

    /**
     * A saved script's program with $args put in for its parameters (defaults for those left out), ready for
     * npc_script run, and the script's name as a run's name: a plugin script's "<plugin id>." becomes "<plugin id> ",
     * because a running script's name takes no dot.
     *
     * @return array{name: string, program: list<mixed>}
     */
    public function program(mixed $name, mixed $args): array
    {
        $script = $this->show($name);

        return ['name' => str_replace('.', ' ', $script['name']), 'program' => self::withArguments($script['params'], $script['program'], $args)];
    }

    /**
     * A program with $args (checked against its parameters, defaults for those left out) put in for its parameters.
     *
     * @param list<array{name: string, type: string, default: mixed}> $params
     */
    public static function withArguments(array $params, mixed $program, mixed $args): mixed
    {
        return self::bind($program, $params, self::arguments($params, $args));
    }

    /**
     * Puts arguments in for every {param: name} of a program: an actor one as its name under TEXT_KEYS and a form one
     * as its text under form, otherwise as {actor: name} or {form: text} (so a form goes in whole as a step's target);
     * any other type as it is.
     *
     * @param list<array{name: string, type: string}> $params
     * @param array<string, mixed> $values Parameter name => argument.
     */
    public static function bind(mixed $program, array $params, array $values, ?string $key = null): mixed
    {
        if (!is_array($program)) {
            return $program;
        }
        if (count($program) === 1 && array_key_exists('param', $program)) {
            $wanted = is_string($program['param']) ? strtolower($program['param']) : '';
            $param = array_values(array_filter($params, static fn (array $item): bool => $item['name'] === $wanted))[0] ?? null;
            if ($param === null) {
                throw new InvalidArgumentException('{param: ' . json_encode($program['param']) . '} names no parameter; declare it in params.');
            }
            $value = $values[$wanted];
            $asText = $param['type'] === 'form' ? $key === 'form' : in_array($key, self::TEXT_KEYS, true);
            if (in_array($param['type'], ['actor', 'form'], true) && !$asText) {
                return [$param['type'] => $value];
            }

            return $value;
        }
        $bound = [];
        foreach ($program as $index => $item) {
            $bound[$index] = self::bind($item, $params, $values, is_string($index) ? $index : $key);
        }

        return $bound;
    }

    /**
     * Checks the parameter list: up to MAX_PARAMS of {name, type, default, description?}, each default of its type.
     *
     * @return list<array{name: string, type: string, default: mixed, description: string}>
     */
    private static function params(mixed $params): array
    {
        $params ??= [];
        if (!is_array($params) || !array_is_list($params) || count($params) > self::MAX_PARAMS) {
            throw new InvalidArgumentException('params must be a list of up to ' . self::MAX_PARAMS . ' {name, type, default, description?}.');
        }
        $checked = [];
        foreach ($params as $index => $param) {
            $label = "params[{$index}]";
            if (!is_array($param) || !is_string($param['name'] ?? null) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,31}\z/', $param['name']) !== 1) {
                throw new InvalidArgumentException("{$label}.name must be letters, digits and _ (up to 32).");
            }
            $name = strtolower($param['name']);
            if (isset($checked[$name])) {
                throw new InvalidArgumentException("{$label}: {$name} is declared twice.");
            }
            if (!in_array($param['type'] ?? null, self::TYPES, true)) {
                throw new InvalidArgumentException("{$label}.type must be one of " . implode(', ', self::TYPES) . '.');
            }
            if (!array_key_exists('default', $param)) {
                throw new InvalidArgumentException("{$label}.default is needed: the program is checked with it when saved, and it is used when a run leaves {$name} out.");
            }
            $description = $param['description'] ?? '';
            if (!is_string($description) || mb_strlen($description) > 200) {
                throw new InvalidArgumentException("{$label}.description must be text of up to 200 characters.");
            }
            $checked[$name] = ['name' => $name, 'type' => $param['type'], 'default' => self::typed($param['default'], $param['type'], "{$label}.default"),
                'description' => $description];
        }

        return array_values($checked);
    }

    /**
     * Every parameter's argument: the one given, of the parameter's type, or its default. Unknown names are refused.
     *
     * @param list<array{name: string, type: string, default: mixed}> $params
     * @return array<string, mixed>
     */
    private static function arguments(array $params, mixed $args): array
    {
        $args ??= [];
        if (!is_array($args) || ($args !== [] && array_is_list($args))) {
            throw new InvalidArgumentException('args must be an object of parameter name => value.');
        }
        $known = array_column($params, null, 'name');
        $values = [];
        foreach ($args as $name => $value) {
            $lower = strtolower((string) $name);
            if (!isset($known[$lower])) {
                throw new InvalidArgumentException("args.{$name}: this script has no such parameter; it takes " . (implode(', ', array_keys($known)) ?: 'none') . '.');
            }
            $values[$lower] = self::typed($value, $known[$lower]['type'], "args.{$name}");
        }
        foreach ($params as $param) {
            $values[$param['name']] ??= $param['default'];
        }

        return $values;
    }

    /**
     * A value of a parameter type; an int is taken as a float where a float is wanted, an actor may be a role, and a form
     * may be a whole form id as a number (as Papyrus GetFormID gives it in an event's payload), kept as that number.
     */
    private static function typed(mixed $value, string $type, string $label): mixed
    {
        if ($type === 'form' && is_int($value) && $value !== 0) {
            return $value;
        }
        if ($type === 'actor' && is_array($value)) {
            try {
                if (NpcRoles::of($value) !== null) {
                    return $value;
                }
            } catch (InvalidArgumentException $error) {
                throw new InvalidArgumentException("{$label}.{$error->getMessage()}");
            }
        }
        $ok = match ($type) {
            'int' => is_int($value),
            'float' => is_int($value) || is_float($value),
            'bool' => is_bool($value),
            'string' => is_string($value) && mb_strlen($value) <= NpcScriptValidator::MAX_TEXT,
            default => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 120,
        };
        if (!$ok) {
            throw new InvalidArgumentException("{$label} must be " . match ($type) {
                'int' => 'a whole number', 'float' => 'a number', 'bool' => 'true or false', 'string' => 'text',
                'actor' => 'an NPC\'s name, or {"role": "' . implode('" | "', NpcRoles::ROLES) . '"}', 'form' => 'a form such as "' . GameProfile::current()->formExample() . '"', default => 'a place name',
            } . '.');
        }

        return $type === 'float' ? (float) $value : $value;
    }

    /** A saved script's name: 1 to 40 letters, digits, spaces, _, \' or -; a plugin's script starts with "<plugin id>.". */
    private static function name(mixed $name): string
    {
        if (!is_string($name) || preg_match('/\A(?:[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.)?[\p{L}\p{N} _\'-]{1,40}\z/u', trim($name)) !== 1) {
            throw new InvalidArgumentException('name must be 1 to 40 letters, digits, spaces, _ or -.');
        }

        return trim($name);
    }
}
