<?php

/**
 * The states of an installed plugin, as stored in core_plugins.state.
 *
 * Only an enabled plugin runs. Every other state says why it does not.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

enum PluginState: string
{
    // Installed and allowed to run.
    case Enabled = 'enabled';
    // Installed but switched off; new plugins start here.
    case Disabled = 'disabled';
    // Switched off by chim after failing too often; enabling it again resets the count.
    case AutoDisabled = 'auto_disabled';
    // Its folder holds a newer version that must be upgraded before it can run.
    case NeedsUpgrade = 'needs_upgrade';
    // Its plugin.json breaks a rule, or the folder holds an older version than the installed one.
    case Invalid = 'invalid';
    // It was written for another plugin API or PHP version.
    case Incompatible = 'incompatible';
    // Its folder is gone; the row keeps its settings in case it comes back.
    case Missing = 'missing';

    /**
     * Tells whether the user may switch the plugin on from this state.
     */
    public function canBeEnabled(): bool
    {
        return $this === self::Disabled || $this === self::AutoDisabled;
    }
}
