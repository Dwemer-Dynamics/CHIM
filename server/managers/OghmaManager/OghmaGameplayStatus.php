<?php

/**
 * Describes Gameplay Dynamic Oghma for its admin page (Oghma Infinium → Gameplay Dynamic Oghma): whether it runs,
 * what this playthrough holds, how far the worker has read and every oghma.gameplay.* setting.
 *
 * Read only. Settings are edited in Settings → Context → Gameplay Dynamic Oghma; the rows are suppressed or restored
 * through the existing oghma-updates routes.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Workers\GameplayOghma\GameplayOghmaWorker;
use Chim\Workers\Supervisor\WorkerSupervisor;

final class OghmaGameplayStatus
{
    public const SETTINGS_PREFIX = 'oghma.gameplay.';

    /**
     * Returns the switches, this playthrough's counts, the worker's last run and the settings with their values.
     *
     * @return array<string, mixed>
     */
    public static function describe(ConfigManager $config = new ConfigManager()): array
    {
        $settings = [];
        foreach ($config->definitions() as $definition) {
            if (!str_starts_with($definition['key'], self::SETTINGS_PREFIX)) {
                continue;
            }
            $schema = $definition['json_schema'];
            $settings[] = [
                'key' => $definition['key'],
                'type' => $definition['type'],
                'value' => $config->get($definition['key']),
                'default' => $definition['default'],
                'minimum' => $schema['minimum'] ?? null,
                'maximum' => $schema['maximum'] ?? null,
                'scopes' => $definition['scopes'],
                'description' => $definition['description'],
            ];
        }

        return [
            'enabled' => $config->isOn(ConfigManager::OGHMA_GAMEPLAY_ENABLED),
            'shadow' => $config->isOn(ConfigManager::OGHMA_GAMEPLAY_SHADOW),
            'reaches_prompts' => OghmaGameplaySettings::reachesPrompts($config),
            'playthrough' => OghmaGameplayDAO::status(),
            'worker' => self::lastRun(),
            'settings' => $settings,
        ];
    }

    /**
     * Returns the worker's last run as the supervisor's heartbeat records it, or null when the supervisor has not run it.
     *
     * @return array<string, mixed>|null
     */
    private static function lastRun(): ?array
    {
        $raw = is_file(WorkerSupervisor::HEARTBEAT_FILE) ? file_get_contents(WorkerSupervisor::HEARTBEAT_FILE) : false;
        $heartbeat = is_string($raw) ? json_decode($raw, true) : null;
        $run = is_array($heartbeat) ? ($heartbeat['workers'][GameplayOghmaWorker::NAME] ?? null) : null;
        if (!is_array($run)) {
            return null;
        }
        $report = is_array($run['report'] ?? null) ? $run['report'] : [];

        return [
            'heartbeat_at' => is_string($heartbeat['updated_at'] ?? null) ? $heartbeat['updated_at'] : null,
            'finished_at' => is_string($run['finished_at'] ?? null) ? $run['finished_at'] : null,
            'next_run_at' => is_string($run['next_run_at'] ?? null) ? $run['next_run_at'] : null,
            'status' => is_string($report['status'] ?? null) ? $report['status'] : null,
            'units_done' => is_int($report['units_done'] ?? null) ? $report['units_done'] : null,
            'units_pending' => is_int($report['units_pending'] ?? null) ? $report['units_pending'] : null,
            'failed' => is_int($report['units_failed'] ?? null) ? $report['units_failed'] : 0,
        ];
    }
}
