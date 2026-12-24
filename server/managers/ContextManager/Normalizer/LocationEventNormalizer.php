<?php

/**
 * Handles a change of location of the player or the scene.
 *
 * The game describes the location in the payload with the fields it knows
 * (name, location_rid, cell_rid, interior, hold, weather); ContextEventInput
 * has already checked them, and a location with none of them is still a change.
 * The stable location_id comes from the LocationManager; the ContextManager
 * never works out locations itself, so until that manager exists location_id
 * stays empty unless a server caller supplies it.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager\Normalizer;

use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextEventType;

final class LocationEventNormalizer implements ContextEventNormalizer
{
    /**
     * Returns the location type.
     */
    public function eventType(): ContextEventType
    {
        return ContextEventType::Location;
    }

    /**
     * Requires nothing: a location with no field at all is still a change.
     */
    public function requirements(): array
    {
        return ['payload' => [], 'roles' => []];
    }

    /**
     * Accepts the change; the payload was checked when the event was read.
     */
    public function normalize(ContextEventInput $input): array
    {
        return ['dialogue_status' => null, 'metadata' => []];
    }
}
