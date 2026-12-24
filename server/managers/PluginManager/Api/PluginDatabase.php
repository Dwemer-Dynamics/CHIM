<?php

/**
 * Access to a plugin's own tables, in its own PostgreSQL schema plugin_<id in snake_case>.
 *
 * The tables are created by the SQL files in the plugin's migrations/
 * folder, run on install and upgrade. They are not part of the save
 * timeline: rows that depend on the game should carry the playthrough_id
 * and gamets, and the plugin removes what a loaded save made untrue
 * (save.loaded). Use parameters, never values pasted into SQL.
 *
 * Plugin SQL runs with its schema first on the search path, so plain
 * table names find the plugin's own tables, and with a statement timeout
 * (2 s in hooks, routes and pages, 30 s in deferred events and workers).
 * When the server can, it also runs as a database role that may only read
 * chim's core tables, so a mistake cannot change them. This guards against
 * mistakes; it is not a security sandbox.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use InvalidArgumentException;

interface PluginDatabase
{
    /**
     * Returns the schema-qualified name of one of the plugin's tables, such as "plugin_shrine_blessings"."log" for "log".
     *
     * @throws InvalidArgumentException When the name is not lowercase snake_case of at most 63 characters.
     */
    public function table(string $name): string;

    /**
     * Runs a query and returns every row as column => value.
     *
     * @param array<int|string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $parameters = []): array;

    /**
     * Runs a query and returns its first row, or null.
     *
     * @param array<int|string, mixed> $parameters
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $parameters = []): ?array;

    /**
     * Runs an INSERT, UPDATE or DELETE and returns the number of rows changed.
     *
     * @param array<int|string, mixed> $parameters
     */
    public function execute(string $sql, array $parameters = []): int;

    /**
     * Runs a callable in one transaction: everything it wrote is kept, or nothing when it throws.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transactional(callable $work): mixed;
}
