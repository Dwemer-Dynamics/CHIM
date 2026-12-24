<?php

/**
 * Compares the hooks a plugin's manifest declares with the hooks its entry class registers.
 *
 * A declared hook acts even when no handler is registered: core reads the manifest to decide whether to prepare
 * a hook's value and which plugins to load for it, so "pack" and "link" only warn about it. A registered hook the
 * manifest leaves out stops the plugin when chim loads it, so "pack" fails on it ("link" still warns). The entry class is
 * loaded in this process, with every hook allowed, and only registers; no handler runs and no database is used.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Managers\PluginManager\Api\Hooks;

final class PluginHookCheck
{
    /**
     * Returns every finding about one plugin's hooks (warnings and errors together), or none when they agree.
     *
     * @return list<string>
     */
    public static function warnings(PluginManifest $manifest): array
    {
        $check = self::check($manifest);

        return [...$check['errors'], ...$check['warnings']];
    }

    /**
     * Splits the findings into errors (the plugin would be stopped at load) and warnings (it still runs).
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function check(PluginManifest $manifest): array
    {
        $errors = [];
        $warnings = [];
        $registered = self::registeredHooks($manifest);
        if ($registered === null) {
            return ['errors' => $errors, 'warnings' => $warnings];
        }
        if (is_string($registered)) {
            $warnings[] = "The entry class could not be loaded to check its hooks: {$registered}";
            return ['errors' => $errors, 'warnings' => $warnings];
        }
        foreach (array_diff($manifest->hooks, $registered) as $hook) {
            $warnings[] = "Hook \"{$hook}\" is declared in plugin.json, but the entry class never registers it. "
                . 'Core still prepares its value for this plugin; remove it from "hooks" if it is not needed.';
        }
        foreach (array_diff($registered, $manifest->hooks) as $hook) {
            $errors[] = "The entry class registers hook \"{$hook}\", which plugin.json does not declare. "
                . 'chim would stop the plugin when it loads it; add "' . $hook . '" to "hooks" in plugin.json.';
        }

        return ['errors' => array_values($errors), 'warnings' => array_values($warnings)];
    }

    /**
     * Loads the entry class on a host of its own, with every hook declared, and returns the hooks it registered.
     *
     * Returns the error text when the class could not register, and null when the registry could not be built.
     *
     * @return list<string>|string|null
     */
    private static function registeredHooks(PluginManifest $manifest): array|string|null
    {
        // The registry is compiled to a temporary file, as chim compiles its own, then loaded with every hook declared,
        // so registering an undeclared hook is recorded here instead of stopping the plugin.
        $file = (string) tempnam(sys_get_temp_dir(), 'chim-hook-check-');
        try {
            PluginRegistry::build([$manifest], [], dirname($manifest->directory))->writeTo($file);
            $compiled = include $file;
            if (!is_array($compiled) || !isset($compiled['plugins'][$manifest->id])) {
                return null;
            }
            $compiled['plugins'][$manifest->id]['hooks'] = array_keys(Hooks::KINDS);
            file_put_contents($file, '<?php return ' . var_export($compiled, true) . ";\n");
            $registry = PluginRegistry::load($file);
        } finally {
            @unlink($file);
        }

        $failures = new class () implements PluginFailures {
            // Keeps the plugin on: the check only wants the error text, which the host keeps as its last failure.
            public function record(string $id, string $error): bool
            {
                return false;
            }
        };
        $host = new PluginHost($registry, dirname($manifest->directory), $failures, PHP_INT_MAX);
        $hooks = $host->registeredHooks($manifest->id);

        return $host->lastFailure() ?? $hooks;
    }
}
