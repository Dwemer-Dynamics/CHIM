<?php

/**
 * Records the values a plugin changes through core() and puts them back when the plugin is uninstalled.
 *
 * Each change keeps the value from before the plugin's first change and the value it set last, in core_plugin_change.
 * On uninstall a value that still holds what the plugin set goes back; one the user or another plugin changed since
 * stays. When another plugin changed it later starting from this plugin's value, that plugin takes over this plugin's
 * original, so removing it later puts back the value from before both (the rule ConfigAccess uses for settings).
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class PluginChanges
{
    /**
     * Records one change of a value: $before is kept from the first change only, $after replaces the last value set.
     */
    public static function record(string $pluginId, string $kind, string $target, mixed $before, mixed $after): void
    {
        PluginDataDAO::recordChange($pluginId, $kind, $target, ['value' => $before], ['set' => $after],
            new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * Puts back every change of one kind a plugin made, where the value still holds what it set, and forgets them.
     *
     * Each target runs on its own, so one that cannot be put back never stops the others; the log says what happened.
     *
     * @param Closure(string): mixed $current Reads the target's value now; throws when the target is gone.
     * @param Closure(string, mixed): void $restore Writes the original value back.
     */
    public static function undoAll(string $pluginId, string $kind, Closure $current, Closure $restore): void
    {
        Database::boot();
        foreach (PluginDataDAO::changes($pluginId, $kind) as $change) {
            $target = $change['target'];
            $value = $change['value'];
            $later = PluginDataDAO::laterChange($pluginId, $kind, $target);
            try {
                if ($later !== null) {
                    if (array_key_exists('value', $later['value']) && $later['value']['value'] === ($value['set'] ?? null)) {
                        PluginDataDAO::recordChange($later['plugin_id'], $kind, $target, [], ['value' => $value['value'] ?? null],
                            new DateTimeImmutable('now', new DateTimeZone('UTC')));
                    }
                    $outcome = "kept as plugin '{$later['plugin_id']}' set it";
                } elseif (self::canonical($current($target)) === self::canonical($value['set'] ?? null)) {
                    $restore($target, $value['value'] ?? null);
                    $outcome = 'put back';
                } else {
                    $outcome = 'changed since, kept as it is';
                }
            } catch (Throwable $error) {
                $outcome = 'not put back (' . $error->getMessage() . ')';
            }
            Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' removed: {$kind} {$target} {$outcome}.");
            PluginDataDAO::forgetChange($pluginId, $kind, $target);
        }
    }

    /**
     * Returns a value with every object's keys sorted, so values read back from jsonb, which reorders keys, compare
     * equal to the same values in any order.
     */
    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::canonical(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
