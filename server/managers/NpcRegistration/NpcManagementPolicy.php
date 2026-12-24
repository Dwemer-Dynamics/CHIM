<?php

/**
 * Decides who manages a registered NPC and whether it is activated automatically.
 *
 * The client classifies actors. Explicit key choices override discovery.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcRegistration;

use Chim\Managers\ReferenceResolver\ReferenceResolution;

class NpcManagementPolicy
{
    public const MANAGED_BY_PLUGIN = 'plugin';

    // How an active NPC was activated, sent as npc.activation_reason.
    public const ACTIVATED_BY_POLICY = 'policy';
    public const ACTIVATED_MANUALLY = 'manual';

    /**
     * Returns who manages the NPC; currently always the plugin.
     */
    public function managerFor(ReferenceResolution $actor, NpcRegistrationRequest $request): string
    {
        return self::MANAGED_BY_PLUGIN;
    }

    // Manual discovery registers the actor without enabling AI.
    public function inactiveReasonFor(ReferenceResolution $actor, NpcRegistrationRequest $request): ?string
    {
        return $request->activation === NpcActivation::Inactive ? 'inactive' : null;
    }
}
