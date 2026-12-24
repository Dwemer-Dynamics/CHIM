<?php

/**
 * Resolves actor references: plugin + local FormID -> NpcActor -> character_id.
 *
 * Actors created while the game runs (FF rids) have no plugin. Their link is
 * stored with an empty plugin and the full rid as refid, so they resolve as
 * ('', rid) -> NpcActor -> character_id.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

use Chim\Core\Entities\System\NpcActor;

final class ActorReferenceResolver implements ReferenceTypeResolver, RuntimeFormResolver
{
    public const REFERENCE_TYPE = 'actor';

    /**
     * Returns the actor reference type.
     */
    public function referenceType(): string
    {
        return self::REFERENCE_TYPE;
    }

    /**
     * Finds the NPC profile linked to the actor's plugin and local FormID.
     *
     * Several links for the same actor are reported as ambiguous instead of
     * choosing one, because any choice could attach dialogue to the wrong NPC.
     */
    public function resolve(PluginFormId $formId): ReferenceResolution
    {
        $actors = NpcActor::findByPluginAndRefId($formId->plugin, $formId->baseId);
        if ($actors === []) {
            return ReferenceResolution::unresolved(
                self::REFERENCE_TYPE,
                $formId->rid->value,
                UnresolvedReason::UnknownReference,
                $formId
            );
        }
        if (count($actors) > 1) {
            return ReferenceResolution::unresolved(
                self::REFERENCE_TYPE,
                $formId->rid->value,
                UnresolvedReason::AmbiguousReference,
                $formId
            );
        }

        $actor = $actors[0];

        return ReferenceResolution::resolved(self::REFERENCE_TYPE, $formId, $actor->getCharacterId(), [
            'name' => $actor->getName(),
            'gender' => $actor->getGender(),
            'race' => $actor->getRace(),
        ]);
    }

    /**
     * Finds the NPC profile of a runtime actor through its link stored under the empty plugin.
     */
    public function resolveRuntime(RuntimeId $rid): ReferenceResolution
    {
        $actors = NpcActor::findByPluginAndRefId(NpcActor::RUNTIME_PLUGIN, $rid->value);
        if ($actors === []) {
            return ReferenceResolution::unresolved(self::REFERENCE_TYPE, $rid->value, UnresolvedReason::UnknownReference);
        }
        if (count($actors) > 1) {
            return ReferenceResolution::unresolved(self::REFERENCE_TYPE, $rid->value, UnresolvedReason::AmbiguousReference);
        }

        $actor = $actors[0];

        return ReferenceResolution::resolvedRuntime(self::REFERENCE_TYPE, $rid, $actor->getCharacterId(), [
            'name' => $actor->getName(),
            'gender' => $actor->getGender(),
            'race' => $actor->getRace(),
        ]);
    }
}
