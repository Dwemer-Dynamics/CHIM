<?php

/**
 * How an npc.add request asks for the NPC to be activated.
 *
 * Auto and Inactive are discovery modes. Manual and ManualOff are explicit key choices.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcRegistration;

enum NpcActivation: string
{
    case Auto = 'auto';
    case Inactive = 'inactive';
    case ManualOff = 'manual_off';
    case Manual = 'manual';
}
