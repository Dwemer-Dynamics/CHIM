<?php

/**
 * The PluginDatabase of one plugin: SQL in its own schema on chim's connection, through PluginSchemas' guard.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\PluginData;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\Api\PluginDatabase;
use InvalidArgumentException;
use Throwable;

final class HostDatabase implements PluginDatabase
{
    /**
     * Keeps the id whose schema this database uses.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns the schema-qualified name of a table, such as "plugin_shrine_blessings"."log".
     *
     * @throws InvalidArgumentException When the name is not lowercase snake_case of at most 63 bytes.
     */
    public function table(string $name): string
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,62}\z/', $name) !== 1) {
            throw new InvalidArgumentException("'{$name}' is not a table name; use lowercase snake_case of at most 63 characters.");
        }

        return '"' . PluginSchemas::schemaOf($this->pluginId) . '"."' . $name . '"';
    }

    /**
     * Runs a query and returns every row.
     *
     * @param array<int|string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $parameters = []): array
    {
        return $this->run(static fn (): array => PluginData::fetchAll($sql, $parameters));
    }

    /**
     * Runs a query and returns its first row, or null.
     *
     * @param array<int|string, mixed> $parameters
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $parameters = []): ?array
    {
        return $this->fetchAll($sql, $parameters)[0] ?? null;
    }

    /**
     * Runs a statement and returns the number of rows changed.
     *
     * @param array<int|string, mixed> $parameters
     */
    public function execute(string $sql, array $parameters = []): int
    {
        return $this->run(static fn (): int => PluginData::execute($sql, $parameters));
    }

    /**
     * Runs a callable in one transaction. Its SQL through this database runs as plugin SQL; core helpers it calls do not.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transactional(callable $work): mixed
    {
        Database::boot();

        return PluginData::transactional($work);
    }

    /**
     * Runs one statement as plugin SQL; a statement stopped at its timeout is logged and noted as a failure.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function run(callable $work): mixed
    {
        Database::boot();
        $timeout = PluginSchemas::timeoutMs();
        try {
            return PluginData::asPlugin($this->pluginId, PluginSchemas::schemaOf($this->pluginId), PluginSchemas::role(), $timeout, $work);
        } catch (Throwable $exception) {
            if (PluginData::isStatementTimeout($exception)) {
                PluginSchemas::noteTimeout($this->pluginId);
                Logger::log(Logger::ERROR, 'Plugins', "Plugin '{$this->pluginId}': SQL stopped after its {$timeout} ms statement timeout."
                    . ' Move slow queries to a deferred event or a worker, or add an index.');
            }
            throw $exception;
        }
    }
}
