<?php

/**
 * Optional one-time steps of a plugin: first install, upgrade to a new version, and removal.
 *
 * The host runs them from the plugin commands, never during a game request.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

interface InstallablePlugin
{
    /**
     * Prepares the plugin the first time it is found, for example by storing initial data.
     */
    public function install(PluginContext $context): void;

    /**
     * Converts the plugin's stored data when its folder holds a newer version than the installed one.
     */
    public function upgrade(PluginContext $context, string $fromVersion): void;

    /**
     * Removes the plugin; with $deleteData it also deletes everything it stored.
     */
    public function uninstall(PluginContext $context, bool $deleteData): void;
}
