<?php

/**
 * Makes a plugin's classes loadable and creates its entry class.
 *
 * Each plugin gets a PSR-4 autoloader limited to its own namespaces and
 * folders, so it can only load classes from its own package.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Managers\PluginManager\Api\PluginInterface;
use RuntimeException;

final class PluginLoader
{
    /** @var array<string, true> Plugin copies (id and folders) whose autoloader is already registered in this process. */
    private static array $autoloaded = [];

    /**
     * Registers the plugin's autoloader once and returns a new instance of its entry class, or null for a
     * plugin that ships only content and has no entry class.
     *
     * @param array<string, string> $autoload PSR-4 prefix => absolute directory.
     * @throws RuntimeException When the entry class is missing or is not a plugin.
     */
    public static function create(string $id, string $entry, array $autoload): ?PluginInterface
    {
        if ($entry === '') {
            return null;
        }
        // A new copy installed during this process gets its own autoloader; classes already loaded stay as they are.
        $copy = $id . "\0" . implode("\0", $autoload);
        if (!isset(self::$autoloaded[$copy])) {
            spl_autoload_register(static function (string $class) use ($autoload): void {
                foreach ($autoload as $prefix => $directory) {
                    if (!str_starts_with($class, $prefix)) {
                        continue;
                    }
                    $file = $directory . DIRECTORY_SEPARATOR
                        . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
                    if (is_file($file)) {
                        require $file;
                        return;
                    }
                }
            }, true, true);
            self::$autoloaded[$copy] = true;
        }

        if (!class_exists($entry)) {
            throw new RuntimeException("Entry class {$entry} was not found in the plugin's autoload folders.");
        }
        $plugin = new $entry();
        if (!$plugin instanceof PluginInterface) {
            throw new RuntimeException("Entry class {$entry} does not implement PluginInterface.");
        }

        return $plugin;
    }
}
