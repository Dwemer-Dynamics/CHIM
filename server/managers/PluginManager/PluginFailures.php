<?php

/**
 * Where the host reports a failing plugin, and learns whether it must stop calling it.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

interface PluginFailures
{
    /**
     * Counts one failure of a plugin and tells whether it has now been switched off.
     */
    public function record(string $id, string $error): bool;
}
