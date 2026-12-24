<?php

/**
 * core()->config(): reads and changes chim's Global settings.
 *
 * Every Global setting ConfigManager declares can be read and set, with the same checks as the settings pages. API
 * keys are not settings (they live in API badges), so they are out of reach. A plugin's own settings stay in its
 * manifest; read them with $context->setting(). Values set here are put back when the plugin is uninstalled, unless
 * the user or another plugin changed them since.
 *
 * getFor(), setFor() and clearFor() read and change a setting's override on one NPC or one NPC profile, as the NPC
 * editor's and the Profiles page's Settings tabs do, for settings whose scopes allow it. Those go back on uninstall
 * by the same rule.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\PluginManager\PluginChanges;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class ConfigAccess
{
    private const MAX_REASON_LENGTH = 200;
    // core_plugin_change.kind of a setting change.
    private const CHANGE_KIND = 'config';
    // core_plugin_change.kind of an NPC or profile override; the target is "<scope>:<id>:<key>".
    private const OVERRIDE_KIND = 'setting_override';
    // The records a setting can be overridden on: an NPC by character id, or an NPC profile by id.
    public const SCOPES = ['npc', 'profile'];

    /**
     * Keeps the plugin the changes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns the Global value of one setting: the stored value, or its default.
     *
     * @throws InvalidArgumentException When chim declares no setting with this key.
     */
    public function get(string $key): mixed
    {
        $key = ConfigManager::normalizeKey($key);
        Database::boot();

        return (new ConfigManager())->get($key);
    }

    /**
     * Sets one Global setting and returns the stored value.
     *
     * The value is checked as the settings pages check it (type, choices, ranges). The value before the plugin's
     * first change is kept. Uninstalling the plugin puts it back, unless the setting no longer holds the value this
     * plugin set. The reason goes to the plugin's log.
     *
     * @throws InvalidArgumentException When the key is unknown or has no Global scope, the value is not acceptable,
     *         or the reason is empty or too long.
     */
    public function set(string $key, mixed $value, string $reason): mixed
    {
        $key = ConfigManager::normalizeKey($key);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Give a reason of 1 to ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        Database::boot();
        // The setting and its change record commit together, so uninstall always knows what to put back.
        $set = PluginDataDAO::transactional(function () use ($key, $value): mixed {
            $stored = ConfigSetting::readValues([$key]);
            (new ConfigManager())->set($key, $value);
            // The value as stored, which ConfigManager may have normalised, is what uninstall compares against.
            $set = ConfigSetting::readValues([$key])[$key] ?? $value;
            PluginDataDAO::recordChange($this->pluginId, self::CHANGE_KIND, $key,
                ['present' => array_key_exists($key, $stored), 'value' => $stored[$key] ?? null], ['set' => $set],
                new DateTimeImmutable('now', new DateTimeZone('UTC')));

            return $set;
        });
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Setting {$key} set to " . json_encode($set, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ": {$reason}");

        return $set;
    }

    /**
     * Returns a setting's override on one NPC ("npc", by character id) or NPC profile ("profile"), and its effective
     * value there: {present, value, effective}. value is null when no override is set.
     *
     * @return array{present: bool, value: mixed, effective: mixed}
     * @throws InvalidArgumentException When the scope or key is unknown, or no such NPC or profile exists.
     */
    public function getFor(string $scope, int $id, string $key): array
    {
        $key = ConfigManager::normalizeKey($key);
        $record = self::record($scope, $id);
        $manager = new ConfigManager();
        $status = $manager->overrideStatus($key, $record['metadata'] ?? null);
        $effective = $scope === 'npc' ? $manager->explain($key, $id) : $manager->explainProfile($key, $id, $record['metadata'] ?? null);

        return ['present' => $status['present'], 'value' => $status['value'], 'effective' => $effective['value'] ?? null];
    }

    /**
     * Sets a setting's override on one NPC or NPC profile, with the settings pages' checks, and returns getFor().
     *
     * @return array{present: bool, value: mixed, effective: mixed}
     * @throws InvalidArgumentException When the scope, key or value is refused, the setting cannot be overridden
     *         there, or the reason is empty or too long.
     */
    public function setFor(string $scope, int $id, string $key, mixed $value, string $reason): array
    {
        return $this->changeOverride($scope, $id, $key, true, $value, $reason);
    }

    /**
     * Removes a setting's override from one NPC or NPC profile, so it inherits again, and returns getFor().
     *
     * @return array{present: bool, value: mixed, effective: mixed}
     * @throws InvalidArgumentException When the scope or key is refused, or the reason is empty or too long.
     */
    public function clearFor(string $scope, int $id, string $key, string $reason): array
    {
        return $this->changeOverride($scope, $id, $key, false, null, $reason);
    }

    /**
     * Writes or removes one override through the editor, records it for uninstall and writes the log line.
     *
     * @return array{present: bool, value: mixed, effective: mixed}
     */
    private function changeOverride(string $scope, int $id, string $key, bool $present, mixed $value, string $reason): array
    {
        $key = ConfigManager::normalizeKey($key);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Give a reason of 1 to ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        $before = $this->getFor($scope, $id, $key);
        self::writeOverride($scope, $id, $key, $present, $value);
        $after = $this->getFor($scope, $id, $key);
        if ([$before['present'], $before['value']] !== [$after['present'], $after['value']]) {
            PluginChanges::record($this->pluginId, self::OVERRIDE_KIND, "{$scope}:{$id}:{$key}",
                ['present' => $before['present'], 'value' => $before['value']], ['present' => $after['present'], 'value' => $after['value']]);
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Setting {$key} on {$scope} {$id} "
                . ($after['present'] ? 'set to ' . json_encode($after['value'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : 'cleared') . ": {$reason}");
        }

        return $after;
    }

    /**
     * Puts back the NPC and profile overrides a plugin changed, each that still holds the plugin's value.
     *
     * @internal Run by PluginManager::uninstall().
     */
    public static function undoOverrides(string $pluginId): void
    {
        PluginChanges::undoAll($pluginId, self::OVERRIDE_KIND,
            static function (string $target): array {
                [$scope, $id, $key] = explode(':', $target, 3);
                $status = (new ConfigManager())->overrideStatus($key, self::record($scope, (int) $id)['metadata'] ?? null);

                return ['present' => $status['present'], 'value' => $status['value']];
            },
            static function (string $target, mixed $original): void {
                [$scope, $id, $key] = explode(':', $target, 3);
                self::writeOverride($scope, (int) $id, $key, ($original['present'] ?? false) === true, $original['value'] ?? null);
            });
    }

    /**
     * Returns the NPC or profile row the editor reads, with its metadata.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the scope is unknown or the record does not exist.
     */
    private static function record(string $scope, int $id): array
    {
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('The scope is "npc" or "profile".');
        }
        Database::boot();
        try {
            return EntityEditor::createDefault()->read($scope, [(string) $id]);
        } catch (EditError $error) {
            throw new InvalidArgumentException("No {$scope} has id {$id}.", 0, $error);
        }
    }

    /**
     * Writes or removes one override at the revision stored now, through the editor's own setting write.
     */
    private static function writeOverride(string $scope, int $id, string $key, bool $present, mixed $value): void
    {
        $status = (new ConfigManager())->overrideStatus($key, self::record($scope, $id)['metadata'] ?? null);
        $input = ['present' => $present, 'expected' => $status['revision']] + ($present ? ['value' => $value] : []);
        try {
            EntityEditor::createDefault()->updateSetting($scope, [(string) $id], $key, $input);
        } catch (EditError $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }
    }

    /**
     * Puts back the settings a plugin changed, each that still holds the plugin's value, and forgets the changes.
     *
     * A setting another installed plugin changed after this one keeps that plugin's value. When that plugin's change
     * started from this plugin's value, it takes over this plugin's original, so removing it later puts back the
     * value from before both.
     *
     * @internal Run by PluginManager::uninstall().
     */
    public static function undoAll(string $pluginId): void
    {
        Database::boot();
        foreach (PluginDataDAO::changes($pluginId, self::CHANGE_KIND) as $change) {
            $key = $change['target'];
            $value = $change['value'];
            $stored = ConfigSetting::readValues([$key]);
            $later = PluginDataDAO::laterChange($pluginId, self::CHANGE_KIND, $key);
            try {
                if ($later !== null) {
                    if (($later['value']['present'] ?? false) === true && ($later['value']['value'] ?? null) === ($value['set'] ?? null)) {
                        PluginDataDAO::recordChange($later['plugin_id'], self::CHANGE_KIND, $key, [],
                            ['present' => $value['present'] ?? false, 'value' => $value['value'] ?? null],
                            new DateTimeImmutable('now', new DateTimeZone('UTC')));
                    }
                    Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' removed: setting {$key} kept as plugin '{$later['plugin_id']}' set it.");
                } elseif (array_key_exists($key, $stored) && $stored[$key] === ($value['set'] ?? null)) {
                    (new ConfigManager())->set($key, $value['value'] ?? null, null, ($value['present'] ?? false) === true);
                    Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' removed: setting {$key} put back.");
                } else {
                    Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' removed: setting {$key} changed since, kept as it is.");
                }
            } catch (Throwable $error) {
                Logger::log(Logger::ERROR, 'Plugins', "Plugin '{$pluginId}' removed: setting {$key} not put back (" . $error->getMessage() . ').');
            }
            PluginDataDAO::forgetChange($pluginId, self::CHANGE_KIND, $key);
        }
    }
}
