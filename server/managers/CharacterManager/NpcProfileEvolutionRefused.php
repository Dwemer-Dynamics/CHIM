<?php

/**
 * Says why an NPC profile evolution report was not written.
 *
 * Nothing is stored, and no model is asked, for either reason.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use RuntimeException;

final class NpcProfileEvolutionRefused extends RuntimeException
{
    public const NO_CONNECTOR = 'no_connector';
    public const INSUFFICIENT_VERSIONS = 'insufficient_versions';

    private const MESSAGES = [
        self::NO_CONNECTOR => 'The Recollections connector is off, or neither it nor the large tasks model can be used.',
        self::INSUFFICIENT_VERSIONS => 'At least two saved biography and personality versions are required.',
    ];

    /**
     * Creates the refusal for one of the reason constants.
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason] ?? 'The evolution report was not written.');
    }
}
