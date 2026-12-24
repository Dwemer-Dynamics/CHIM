<?php

/**
 * Finds and starts the privileged helper (bin/chim-dbadmin) that restores backups and deletes kept databases.
 *
 * The web server cannot rename or create databases, so those jobs are written to the backup folder's .jobs directory
 * and the helper, run as root through one sudoers rule with no arguments of ours, picks them up. Readiness only checks
 * that the installed helper and its root configuration exist; it runs nothing, so opening the page stays cheap.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

final class RestoreHelper
{
    public const DEFAULT_PATH = '/usr/local/libexec/chim-dbadmin';

    public const CONFIG_FILE = '/etc/chim/dbadmin.json';

    private const SUDO = '/usr/bin/sudo';

    private const SETSID = '/usr/bin/setsid';

    /**
     * @param array<string, mixed> $config
     */
    public static function path(array $config): string
    {
        $path = $config['database_admin_helper'] ?? '';

        return is_string($path) && str_starts_with($path, '/') ? $path : self::DEFAULT_PATH;
    }

    /**
     * Whether the helper looks installed: the program, its root configuration ("database_admin_config", default
     * /etc/chim/dbadmin.json, which is also where the helper reads it), sudo and setsid exist.
     *
     * @param array<string, mixed> $config
     */
    public static function ready(array $config): bool
    {
        $path = self::path($config);

        $settings = $config['database_admin_config'] ?? '';
        $settings = is_string($settings) && str_starts_with($settings, '/') ? $settings : self::CONFIG_FILE;

        return is_file($path) && is_executable($path) && is_file($settings)
            && is_executable(self::SUDO) && is_executable(self::SETSID);
    }

    /**
     * Starts the helper in the background and returns at once. Whether it ran shows in the job's status file.
     *
     * @param array<string, mixed> $config
     */
    public static function start(array $config): void
    {
        $command = [self::SETSID, '-f', self::SUDO, '-n', self::path($config), 'run'];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['PATH' => '/usr/bin:/bin', 'LANG' => 'C']);
        if (is_resource($process)) {
            proc_close($process);
        }
    }
}
