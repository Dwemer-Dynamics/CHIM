<?php

/**
 * Wraps a worker contributed by a plugin, so its failures count against the plugin like a failed hook.
 *
 * The worker is known on the command line as "<plugin id>:<worker name>".
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Throwable;

final class GuardedWorker implements WorkerInterface
{
    /**
     * Keeps the plugin's worker and the host that counts its failures.
     */
    public function __construct(
        private readonly PluginHost $host,
        private readonly string $pluginId,
        private readonly string $name,
        private readonly WorkerInterface $worker,
    ) {
    }

    /**
     * Returns "<plugin id>:<worker name>".
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * Returns the plugin worker's description, or a fallback when it fails.
     */
    public function description(): string
    {
        try {
            return $this->worker->description();
        } catch (Throwable $exception) {
            $this->host->reportFailure($this->pluginId, "worker {$this->name}", $exception->getMessage());
            return "Worker of the plugin '{$this->pluginId}'.";
        }
    }

    /**
     * Counts the plugin worker's pending units; a failure counts as nothing pending.
     */
    public function pendingUnits(): int
    {
        try {
            return $this->worker->pendingUnits();
        } catch (Throwable $exception) {
            $this->host->reportFailure($this->pluginId, "worker {$this->name}", $exception->getMessage());
            return 0;
        }
    }

    /**
     * Runs the plugin worker with the longer SQL timeout; an exception, or SQL stopped at that timeout, is a failure.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        PluginSchemas::takeTimeouts($this->pluginId);
        try {
            $report = PluginSchemas::withTimeout(PluginSchemas::BACKGROUND_TIMEOUT_MS, fn (): WorkerReport => $this->worker->run($limits));
        } catch (Throwable $exception) {
            PluginSchemas::takeTimeouts($this->pluginId);
            $message = $exception::class . ': ' . $exception->getMessage();
            $this->host->reportFailure($this->pluginId, "worker {$this->name}", $message);
            return WorkerReport::failed($this->name, $message);
        }
        if (PluginSchemas::takeTimeouts($this->pluginId) > 0) {
            $this->host->reportFailure($this->pluginId, "worker {$this->name}", 'its SQL ran past the '
                . PluginSchemas::BACKGROUND_TIMEOUT_MS . ' ms statement timeout and was stopped.');
        }

        return $report;
    }
}
