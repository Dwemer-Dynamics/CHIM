<?php

/**
 * Lets a web request tell the worker supervisor that one worker has new work now, through a file under cache/worker-wake/.
 *
 * The web server and the supervisor are separate processes, often of
 * different users, so the signal is an empty file named after the worker.
 * The supervisor checks for it between runs, removes it and makes that
 * worker due at once. A lost or extra signal only changes when the worker
 * runs, never what it does.
 */
declare(strict_types=1);

namespace Chim\Workers\Supervisor;

final class WorkerWake
{
    // Worker names that may be signalled, core's or a plugin's "<id>:<name>"; anything else is refused,
    // so no path can be built from caller text.
    private const NAME_PATTERN = '/\A[a-z][a-z0-9-]{0,63}(?::[a-z0-9]+(?:-[a-z0-9]+)*)?\z/';

    /**
     * Uses the installation's cache directory unless a test names another.
     */
    public function __construct(private readonly string $directory = __DIR__ . '/../../cache/worker-wake')
    {
    }

    /**
     * Asks the supervisor to run a worker soon; returns whether the signal was written.
     */
    public function signal(string $worker): bool
    {
        if (preg_match(self::NAME_PATTERN, $worker) !== 1) {
            return false;
        }
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return false;
        }

        return @touch("{$this->directory}/{$worker}");
    }

    /**
     * Removes a worker's signal and tells whether one was waiting.
     */
    public function consume(string $worker): bool
    {
        if (preg_match(self::NAME_PATTERN, $worker) !== 1) {
            return false;
        }
        $path = "{$this->directory}/{$worker}";
        if (!is_file($path)) {
            return false;
        }
        // A signal the supervisor cannot remove still wakes the worker; it then wakes it once per check until removed.
        @unlink($path);

        return true;
    }
}
