<?php

/**
 * Reads and writes NPC plans and NPC scripts (core_npc_plan).
 *
 * A plan is one row: its NPC, status, cursor (the step running now), the steps with their progress, the load
 * session it last ran in, the game time it was made, and "release", the game task a step still holds and that
 * must be let go. An active plan per NPC and playthrough is unique; creating a second one is refused unless the
 * caller asks to replace it.
 *
 * A script (kind 'script') has no single NPC: it keeps its program, threads, variables and checkpoints, the NPCs it
 * claims (actors) and the instructions it ran. Its "release" is set when it ends ({kind: script_end}) so the worker
 * lets its game tasks go and tidies up after it. See NpcScriptInterpreter.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;

final class NpcPlanStore
{
    public const ACTIVE = 'active';
    public const FINAL_STATES = ['completed', 'failed', 'cancelled', 'rewound'];
    public const SCRIPT = 'script';
    // Active scripts one playthrough may run at once.
    public const MAX_ACTIVE_SCRIPTS = 5;
    // The reason of a run endStale() ends, and how long a run of an earlier load must have stood still for it.
    public const GAME_CLOSED = 'game_closed';
    private const STALE_SECONDS = 120;

    /** Uses the application connection. */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Stores a new active plan and returns its id. With $replace an older active plan of the NPC is cancelled first,
     * and its held game task is returned in $replaced so the caller can let it go.
     *
     * @param list<array<string, mixed>> $steps
     * @param array<string, mixed>|null $replaced
     * @throws InvalidArgumentException When the NPC already has an active plan and $replace is false.
     */
    public function create(string $playthroughId, int $characterId, array $steps, int $gamets, string $origin, bool $replace, ?array &$replaced = null): string
    {
        return $this->connection->transactional(function () use ($playthroughId, $characterId, $steps, $gamets, $origin, $replace, &$replaced): string {
            $current = $this->connection->fetchAssociative(
                "SELECT plan_id, release, origin FROM core_npc_plan WHERE playthrough_id = ? AND character_id = ? AND status = 'active' FOR UPDATE",
                [$playthroughId, $characterId]
            );
            if ($current !== false) {
                if (!$replace) {
                    throw new InvalidArgumentException("This NPC already has an active plan ({$current['plan_id']}). Cancel it, or create with replace true.");
                }
                // The replaced plan's held task stays on its row so the worker still lets it go.
                $this->finish((string) $current['plan_id'], 'cancelled', 'replaced');
                $replaced = ['plan_id' => (string) $current['plan_id'], 'origin' => (string) $current['origin']];
            }
            $planId = self::uuid();
            try {
                $this->connection->executeStatement(
                    'INSERT INTO core_npc_plan (plan_id, playthrough_id, character_id, status, cursor, steps, created_gamets, origin) '
                    . "VALUES (?, ?, ?, 'active', 0, ?, ?, ?)",
                    [$planId, $playthroughId, $characterId, json_encode($steps, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $gamets, $origin]
                );
            } catch (UniqueConstraintViolationException) {
                throw new InvalidArgumentException('This NPC already has an active plan. Cancel it, or create with replace true.');
            }

            return $planId;
        });
    }

    /**
     * Returns one plan, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $planId): ?array
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $planId) !== 1) {
            return null;
        }
        $row = $this->connection->fetchAssociative('SELECT * FROM core_npc_plan WHERE plan_id = ?', [$planId]);

        return $row === false ? null : self::decode($row);
    }

    /**
     * Returns the NPC's newest plan in the playthrough: the active one, else the last one made.
     *
     * @return array<string, mixed>|null
     */
    public function findLatest(string $playthroughId, int $characterId): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT * FROM core_npc_plan WHERE playthrough_id = ? AND character_id = ? AND kind = 'plan' ORDER BY status = 'active' DESC, created_at DESC LIMIT 1",
            [$playthroughId, $characterId]
        );

        return $row === false ? null : self::decode($row);
    }

    /**
     * Returns the plans the worker has to look at in this playthrough: active ones and any still holding a game task,
     * least recently advanced first.
     *
     * @return list<array<string, mixed>>
     */
    public function pending(string $playthroughId, int $limit): array
    {
        return array_map(self::decode(...), $this->connection->fetchAllAssociative(
            "SELECT * FROM core_npc_plan WHERE playthrough_id = ? AND (status = 'active' OR release IS NOT NULL) ORDER BY updated_at LIMIT {$limit}",
            [$playthroughId]
        ));
    }

    /** Counts the plans pending() would return. */
    public function countPending(string $playthroughId): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT count(*) FROM core_npc_plan WHERE playthrough_id = ? AND (status = 'active' OR release IS NOT NULL)", [$playthroughId]
        );
    }

    /**
     * Writes a plan's progress: status, cursor, steps, session, created time and held task.
     * Only a row at the same revision is written, so a cancel made meanwhile is never overwritten. False when it moved.
     *
     * @param array<string, mixed> $plan
     */
    public function save(array $plan): bool
    {
        return $this->connection->executeStatement(
            'UPDATE core_npc_plan SET status = ?, cursor = ?, steps = ?, session_id = ?, created_gamets = ?, reason = ?, release = ?, '
            . 'revision = revision + 1, updated_at = now() WHERE plan_id = ? AND revision = ?',
            [
                $plan['status'], $plan['cursor'], json_encode($plan['steps'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $plan['session_id'], $plan['created_gamets'], $plan['reason'],
                $plan['release'] === null ? null : json_encode($plan['release'], JSON_THROW_ON_ERROR),
                $plan['plan_id'], $plan['revision'],
            ]
        ) === 1;
    }

    /** Ends an active plan with a final status and reason; the held task, if any, stays for the worker. False when it was not active. */
    public function finish(string $planId, string $status, ?string $reason): bool
    {
        return $this->connection->executeStatement(
            "UPDATE core_npc_plan SET status = ?, reason = ?, revision = revision + 1, updated_at = now() WHERE plan_id = ? AND status = 'active'",
            [$status, $reason, $planId]
        ) === 1;
    }

    /** Forgets a held task once it was let go, or once a new load made it meaningless. */
    public function clearRelease(string $planId, array $release): void
    {
        $this->connection->executeStatement(
            'UPDATE core_npc_plan SET release = NULL, updated_at = now() WHERE plan_id = ? AND release = ?::jsonb',
            [$planId, json_encode($release, JSON_THROW_ON_ERROR)]
        );
    }

    /**
     * Stores a new active script and returns its id. A script named like an active one of the playthrough replaces it
     * when $replace (the old one ends cancelled, and the worker lets its game tasks go), otherwise it is refused, as is
     * a sixth active script.
     *
     * @param array<string, mixed> $program
     * @param list<int> $actors
     * @throws InvalidArgumentException When the name is taken or too many scripts run.
     */
    public function createScript(string $playthroughId, ?string $name, array $program, array $threads, array $vars, array $checkpoints, array $actors,
        int $gamets, string $origin, bool $replace): string
    {
        return $this->connection->transactional(function () use ($playthroughId, $name, $program, $threads, $vars, $checkpoints, $actors, $gamets, $origin, $replace): string {
            // The playthrough row is locked so two scripts started at once cannot both pass the count.
            $this->connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ? FOR UPDATE', [$playthroughId]);
            if ($name !== null) {
                $same = $this->connection->fetchOne(
                    "SELECT plan_id FROM core_npc_plan WHERE playthrough_id = ? AND kind = 'script' AND status = 'active' AND name = ?",
                    [$playthroughId, $name]
                );
                if ($same !== false && !$replace) {
                    throw new InvalidArgumentException("A script named \"{$name}\" is already running ({$same}). Cancel it, or run with replace true.");
                }
                if ($same !== false) {
                    $this->finishScript((string) $same, 'cancelled', 'replaced');
                }
            }
            $active = (int) $this->connection->fetchOne(
                "SELECT count(*) FROM core_npc_plan WHERE playthrough_id = ? AND kind = 'script' AND status = 'active'", [$playthroughId]
            );
            if ($active >= self::MAX_ACTIVE_SCRIPTS) {
                throw new InvalidArgumentException('Already ' . self::MAX_ACTIVE_SCRIPTS . ' scripts are running. Cancel one first (npc_script status lists them).');
            }
            $scriptId = self::uuid();
            $this->connection->executeStatement(
                'INSERT INTO core_npc_plan (plan_id, playthrough_id, character_id, kind, name, status, cursor, steps, program, threads, vars, '
                . "checkpoints, actors, created_gamets, origin) VALUES (?, ?, NULL, 'script', ?, 'active', 0, '[]', ?, ?, ?, ?, ?::bigint[], ?, ?)",
                [$scriptId, $playthroughId, $name, self::json($program), self::json($threads), self::json((object) $vars), self::json($checkpoints),
                    '{' . implode(',', array_map('intval', $actors)) . '}', $gamets, $origin]
            );

            return $scriptId;
        });
    }

    /**
     * Writes a script's progress. Only a row at the same revision is written, so a cancel made meanwhile is never
     * overwritten. False when it moved.
     *
     * @param array<string, mixed> $script
     */
    public function saveScript(array $script): bool
    {
        return $this->connection->executeStatement(
            'UPDATE core_npc_plan SET status = ?, threads = ?, vars = ?, checkpoints = ?, executed = ?, session_id = ?, created_gamets = ?, '
            . 'reason = ?, release = ?, revision = revision + 1, updated_at = now() WHERE plan_id = ? AND revision = ?',
            [
                $script['status'], self::json($script['threads']), self::json((object) $script['vars']), self::json($script['checkpoints']),
                $script['executed'], $script['session_id'], $script['created_gamets'], $script['reason'],
                $script['release'] === null ? null : self::json($script['release']), $script['plan_id'], $script['revision'],
            ]
        ) === 1;
    }

    /**
     * Ends an active script with a final status and reason and marks it for the worker's tidy-up (script_end), which
     * lets its game tasks go in the load it last ran in. False when it was not active.
     */
    public function finishScript(string $scriptId, string $status, ?string $reason): bool
    {
        return $this->connection->executeStatement(
            "UPDATE core_npc_plan SET status = ?, reason = ?, release = CASE WHEN session_id IS NULL THEN NULL "
            . "ELSE jsonb_build_object('kind', 'script_end', 'session_id', session_id) END, revision = revision + 1, updated_at = now() "
            . "WHERE plan_id = ? AND kind = 'script' AND status = 'active'",
            [$status, $reason, $scriptId]
        ) === 1;
    }

    /**
     * Ends, as cancelled with reason game_closed, the active plans and scripts of the playthrough that last ran in
     * another load and have not moved for STALE_SECONDS: the game closed or went to the main menu while they ran, as
     * the worker moves every active one while a game answers. A quick load inside a running game stays a rewind. Their
     * held game tasks stay on the row for the worker, which drops those of an old load. Returns the ended rows.
     *
     * @return list<array<string, mixed>>
     */
    public function endStale(string $playthroughId, string $sessionId): array
    {
        $ids = $this->connection->fetchFirstColumn(
            "SELECT plan_id FROM core_npc_plan WHERE playthrough_id = ? AND status = 'active' AND session_id IS NOT NULL AND session_id <> ? "
            . 'AND updated_at < now() - make_interval(secs => ?) ORDER BY created_at LIMIT 100',
            [$playthroughId, $sessionId, self::STALE_SECONDS]
        );
        $ended = [];
        foreach ($ids as $id) {
            $row = $this->find((string) $id);
            $done = $row !== null && ($row['kind'] === self::SCRIPT ? $this->finishScript($row['plan_id'], 'cancelled', self::GAME_CLOSED)
                : $this->finish($row['plan_id'], 'cancelled', self::GAME_CLOSED));
            if ($done) {
                $ended[] = ['status' => 'cancelled', 'reason' => self::GAME_CLOSED] + $row;
            }
        }

        return $ended;
    }

    /**
     * The scripts of a playthrough, active ones first, then the newest, up to $limit.
     *
     * @return list<array<string, mixed>>
     */
    public function scripts(string $playthroughId, int $limit): array
    {
        return array_map(self::decode(...), $this->connection->fetchAllAssociative(
            "SELECT * FROM core_npc_plan WHERE playthrough_id = ? AND kind = 'script' ORDER BY status = 'active' DESC, created_at DESC LIMIT {$limit}",
            [$playthroughId]
        ));
    }

    /**
     * The active plans and scripts of a playthrough, oldest first, for the Automations page.
     *
     * @return list<array<string, mixed>>
     */
    public function active(string $playthroughId): array
    {
        return array_map(self::decode(...), $this->connection->fetchAllAssociative(
            "SELECT * FROM core_npc_plan WHERE playthrough_id = ? AND status = 'active' ORDER BY created_at LIMIT 100", [$playthroughId]
        ));
    }

    /**
     * Decodes the JSON columns of one row.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $row['steps'] = json_decode((string) $row['steps'], true, 512, JSON_THROW_ON_ERROR);
        $row['release'] = $row['release'] === null ? null : json_decode((string) $row['release'], true, 512, JSON_THROW_ON_ERROR);
        $row['cursor'] = (int) $row['cursor'];
        $row['character_id'] = $row['character_id'] === null ? null : (int) $row['character_id'];
        if (($row['kind'] ?? 'plan') === self::SCRIPT) {
            foreach (['program', 'threads', 'vars', 'checkpoints'] as $column) {
                $row[$column] = json_decode((string) $row[$column], true, 512, JSON_THROW_ON_ERROR);
            }
            $row['actors'] = array_map('intval', array_filter(explode(',', trim((string) $row['actors'], '{}')), 'strlen'));
            $row['executed'] = (int) $row['executed'];
        }
        $row['created_gamets'] = (int) $row['created_gamets'];
        $row['revision'] = (int) $row['revision'];

        return $row;
    }

    /** JSON for a jsonb column; objects stay objects. */
    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** A random version 4 UUID. */
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
