<?php

/**
 * Resolves location references: plugin + local FormID of a BGSLocation -> game location -> location_id.
 *
 * Only game rows are found this way; curated and player rows have no FormID of
 * their own. A location created while the game runs (FF rid) is not part of
 * the catalog, so this resolver does not handle runtime forms.
 */
declare(strict_types=1);

namespace Chim\Managers\LocationManager;

use Chim\Core\Entities\System\Location;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\ReferenceTypeResolver;
use Chim\Managers\ReferenceResolver\UnresolvedReason;

final class LocationReferenceResolver implements ReferenceTypeResolver
{
    public const REFERENCE_TYPE = 'location';

    /**
     * Returns the location reference type.
     */
    public function referenceType(): string
    {
        return self::REFERENCE_TYPE;
    }

    /**
     * Finds the game location stored for the decoded FormID.
     *
     * The unique index allows one game row per FormID; more than one is still
     * reported as ambiguous rather than picking one.
     */
    public function resolve(PluginFormId $formId): ReferenceResolution
    {
        $ids = Location::findGameLocationIds($formId->plugin, $formId->baseId);
        if ($ids === []) {
            return ReferenceResolution::unresolved(self::REFERENCE_TYPE, $formId->rid->value, UnresolvedReason::UnknownReference, $formId);
        }
        if (count($ids) > 1) {
            return ReferenceResolution::unresolved(self::REFERENCE_TYPE, $formId->rid->value, UnresolvedReason::AmbiguousReference, $formId);
        }
        $location = Location::findRow($ids[0]);

        return ReferenceResolution::resolved(self::REFERENCE_TYPE, $formId, $ids[0], [
            'name' => $location['name'] ?? null,
        ]);
    }
}
