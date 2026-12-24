<?php

/**
 * Describes a runtime ID after it has been matched to an active plugin.
 *
 * It is the session-independent half of a reference: the plugin and the
 * FormID local to that plugin. Each reference type looks this pair up in its
 * own stable table.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

final class PluginFormId
{
    /**
     * Keeps the decoded parts together with the original runtime ID.
     *
     * @param string $plugin Canonical plugin name, such as skyrim.esm.
     * @param string $reportedPlugin Plugin name as the game reported it, such as Skyrim.esm.
     * @param string $baseId FormID local to the plugin, eight uppercase hexadecimal digits.
     */
    public function __construct(
        public readonly RuntimeId $rid,
        public readonly string $plugin,
        public readonly string $reportedPlugin,
        public readonly string $baseId,
        public readonly bool $isLight,
    ) {
    }
}
