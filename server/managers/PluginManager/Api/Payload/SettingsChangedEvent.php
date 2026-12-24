<?php

/**
 * Sent with plugin.settings.changed: some of the plugin's own settings were saved with new values.
 *
 * Only the plugin that owns the settings hears it, once per save, in the request that saved them, after the new
 * values are in place: $context->setting() already returns them. Handlers run while that request waits, so they only
 * do quick work such as clearing a cache. A disabled plugin hears nothing; it reads its values when it is enabled.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

final class SettingsChangedEvent
{
    /**
     * @param list<string> $changed The settings whose value changed, in manifest order; secret ones included.
     * @param array<string, mixed> $old The values before the save, by name, for the changed settings that are not secret.
     * @param array<string, mixed> $new The values after the save, by name, for the changed settings that are not secret.
     */
    public function __construct(
        public readonly array $changed,
        public readonly array $old,
        public readonly array $new,
    ) {
    }
}
