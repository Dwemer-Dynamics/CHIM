<?php

/**
 * Runs, reports and cancels NPC scripts for the assistant tools (npc_script run, npc_script status, npc_script cancel),
 * and answers npc_script help and papyrus_describe.
 *
 * A script runs in the active load. Running one checks the whole program first (NpcScriptValidator), stores it and
 * wakes the npc-plan worker, which carries it out (NpcScriptInterpreter). Every refusal is an InvalidArgumentException
 * written for the assistant to read and act on.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Workers\NpcPlan\NpcPlanWorker;
use Chim\Workers\Supervisor\WorkerWake;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class NpcScripts
{
    private const HELP_FILE = __DIR__ . '/script-help.md';
    private const HELP_TOPICS = ['language', 'powers', 'papyrus', 'examples', 'saved', 'triggers', 'share'];

    private NpcPlanStore $store;

    /** Uses the application connection. */
    public function __construct(private readonly Connection $connection)
    {
        $this->store = new NpcPlanStore($connection);
    }

    /** Builds the scripts service on the application database. */
    public static function create(): self
    {
        Database::boot();

        return new self(Database::getEntityManager()->getConnection());
    }

    /**
     * Checks and stores a new script and wakes the worker. $actors names extra NPCs to claim (their schedules wait),
     * beside those the program names.
     *
     * @return array{script_id: string, name: ?string, nodes: int, npcs: list<string>}
     */
    public function run(mixed $program, mixed $actors, mixed $name, bool $replace, bool $cleanup, string $origin): array
    {
        $session = Playthrough::findActiveSession() ?? throw new InvalidArgumentException('No game load is active. A script runs only while the player is in a loaded game.');
        if ($name !== null && (!is_string($name) || preg_match('/\A[\p{L}\p{N} _\'-]{1,60}\z/u', $name) !== 1)) {
            throw new InvalidArgumentException('name must be 1 to 60 letters, digits, spaces, _ or -.');
        }
        // A role actor becomes the nearest NPC with that role around the player now; the game is asked only for one.
        $program = NpcRoles::resolve($program);
        $validator = new NpcScriptValidator($this->connection, $session['playthrough_id']);
        $checked = $validator->normalize($program);
        $claimed = $checked['actors'];
        if ($actors !== null) {
            if (!is_array($actors) || !array_is_list($actors) || count($actors) > 10) {
                throw new InvalidArgumentException('actors must be a list of up to 10 NPC names.');
            }
            foreach ($actors as $index => $actor) {
                try {
                    [$characterId, $canonical] = NpcPlans::npc($actor);
                } catch (InvalidArgumentException $error) {
                    throw new InvalidArgumentException("actors[{$index}]: {$error->getMessage()}");
                }
                $claimed[$characterId] = $canonical;
            }
        }
        // The game clock is read on the script's first run (NpcScriptInterpreter::advance), so its start time and first
        // checkpoint use the same clock the rewind compares against.
        $state = NpcScriptInterpreter::initialState($cleanup, 0);
        $scriptId = $this->store->createScript($session['playthrough_id'], $name, $checked['program'], $state['threads'],
            $state['vars'], [$state['checkpoint']], array_keys($claimed), 0, $origin, $replace);
        (new WorkerWake())->signal(NpcPlanWorker::NAME);
        Logger::log(Logger::INFO, 'NpcScript', "npc_script_created script={$scriptId} name=" . ($name ?? '-') . ' npcs=' . implode(',', array_keys($claimed))
            . " origin={$origin}");

        return ['script_id' => $scriptId, 'name' => $name, 'nodes' => self::countNodes($checked['program']), 'npcs' => array_values($claimed)];
    }

    /**
     * Reports one script by id or name, or lists the playthrough's scripts when neither is given.
     *
     * @return array<string, mixed>
     */
    public function report(mixed $scriptId, mixed $name): array
    {
        if (($scriptId === null || $scriptId === '') && ($name === null || $name === '')) {
            $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active.');

            return ['scripts' => array_map(static fn (array $script): array => [
                'script_id' => $script['plan_id'], 'name' => $script['name'], 'status' => $script['status'], 'reason' => $script['reason'],
            ], $this->store->scripts($playthrough, 10))];
        }
        $script = $this->find($scriptId, $name);
        $vars = array_filter($script['vars'], static fn (string $key): bool => !str_starts_with($key, '$'), ARRAY_FILTER_USE_KEY);
        $threads = [];
        foreach ($script['threads'] as $thread) {
            $frame = $thread['frames'] === [] ? null : $thread['frames'][count($thread['frames']) - 1];
            $threads[] = ['thread' => $thread['id'], 'state' => $thread['state']]
                + ($frame === null ? [] : ['at' => self::pathText($frame['list'], $frame['i'])])
                + ($thread['op'] === null ? [] : ['waiting_on' => $thread['op']['kind'] . (isset($thread['op']['step']) ? " {$thread['op']['step']['type']}: "
                    . ($thread['op']['step']['reason'] ?? $thread['op']['step']['state']) : '')])
                + ($thread['reason'] === null ? [] : ['reason' => $thread['reason']]);
        }

        return [
            'script_id' => $script['plan_id'],
            'name' => $script['name'],
            'status' => $script['status'],
            'reason' => $script['reason'],
            'instructions' => $script['executed'],
            'threads' => $threads,
            'variables' => $vars,
            'placed' => count($script['vars']['$spawned'] ?? []),
            'log' => $script['vars']['$log'] ?? [],
        ];
    }

    /**
     * Cancels an active script; the worker lets its game tasks go and tidies up on its next run.
     *
     * @return array{script_id: string, cancelled: bool}
     */
    public function cancel(mixed $scriptId, mixed $name): array
    {
        $script = $this->find($scriptId, $name);
        if (!$this->store->finishScript($script['plan_id'], 'cancelled', 'cancelled')) {
            throw new InvalidArgumentException("That script is already {$script['status']}.");
        }
        (new WorkerWake())->signal(NpcPlanWorker::NAME);
        Logger::log(Logger::INFO, 'NpcScript', "npc_script_cancelled script={$script['plan_id']}");
        CoreEvents::planFinished(['status' => 'cancelled', 'reason' => 'cancelled'] + $script);

        return ['script_id' => $script['plan_id'], 'cancelled' => true];
    }

    /** One topic of the script language reference (script-help.md): language, powers, papyrus, examples, saved or triggers. */
    public static function help(mixed $topic): string
    {
        $topic = $topic === null || $topic === '' ? 'language' : $topic;
        if (!in_array($topic, self::HELP_TOPICS, true)) {
            throw new InvalidArgumentException('topic must be one of ' . implode(', ', self::HELP_TOPICS) . '.');
        }
        $text = (string) file_get_contents(self::HELP_FILE);
        $sections = preg_split('/^# (?=\w)/m', $text) ?: [];
        foreach ($sections as $section) {
            if (str_starts_with($section, "{$topic}\n")) {
                return '# ' . trim($section);
            }
        }

        return $text;
    }

    /**
     * The live Papyrus signature of one function, or every function a script declares, from the running game.
     *
     * @return array<string, mixed>
     */
    public function describe(mixed $script, mixed $function): array
    {
        $session = Playthrough::findActiveSession() ?? throw new InvalidArgumentException('No game load is active; the game answers signature lookups.');
        foreach (['script' => $script, 'function' => $function] as $field => $value) {
            if (($value !== null || $field === 'script') && (!is_string($value) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $value) !== 1)) {
                throw new InvalidArgumentException("{$field} must be a Papyrus name.");
            }
        }
        $config = require __DIR__ . '/../../config/config.inc.php';
        try {
            $answer = GameRpcClient::fromConfig($config)->call('script.describe', [
                'playthrough_id' => $session['playthrough_id'], 'session_id' => $session['session_id'], 'script' => $script, 'function' => $function,
            ], 3000);
        } catch (GameCallFailedException $error) {
            throw new InvalidArgumentException(preg_replace('/^The game answered [a-z_]+: /', '', $error->getMessage()) ?? $error->getMessage());
        } catch (GameRpcException) {
            throw new InvalidArgumentException('The game did not answer; it must be running with a loaded save.');
        }

        return ['script' => $answer['script'] ?? $script, 'parent' => $answer['parent'] ?? null, 'functions' => $answer['functions'] ?? []];
    }

    /**
     * Finds a script by id, or the newest one of that name in the active playthrough.
     *
     * @return array<string, mixed>
     */
    private function find(mixed $scriptId, mixed $name): array
    {
        if (is_string($scriptId) && $scriptId !== '') {
            $script = $this->store->find(strtolower(trim($scriptId)));
            if ($script === null || ($script['kind'] ?? 'plan') !== NpcPlanStore::SCRIPT) {
                throw new InvalidArgumentException('No script has that script_id.');
            }

            return $script;
        }
        $playthrough = Playthrough::findActiveId() ?? throw new InvalidArgumentException('No playthrough is active.');
        foreach ($this->store->scripts($playthrough, 50) as $script) {
            if (is_string($name) && strcasecmp((string) $script['name'], trim($name)) === 0) {
                return $script;
            }
        }
        throw new InvalidArgumentException('No script of this playthrough has that name; give script_id, or call npc_script status with nothing to list them.');
    }

    /** "program[2].then[0]" for a frame's list and index. */
    private static function pathText(array $list, int $index): string
    {
        $text = 'program';
        foreach ([...$list, $index] as $key) {
            $text .= is_int($key) ? "[{$key}]" : ".{$key}";
        }

        return $text;
    }

    /** Counts the nodes of a stored program, blocks included. */
    private static function countNodes(array $nodes): int
    {
        $count = 0;
        foreach ($nodes as $node) {
            $count++;
            foreach (['then', 'else', 'body'] as $list) {
                $count += isset($node[$list]) ? self::countNodes($node[$list]) : 0;
            }
            foreach ($node['branches'] ?? [] as $branch) {
                $count += self::countNodes($branch);
            }
        }

        return $count;
    }
}
