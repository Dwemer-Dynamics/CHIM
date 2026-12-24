<?php

/**
 * Finds the stable reference of one reference type, such as actors, from a plugin and local FormID.
 *
 * Each type keeps its own stable table; RuntimeReferenceResolver only decodes
 * the runtime ID and hands the result to the resolver registered for the type.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

interface ReferenceTypeResolver
{
    /**
     * Returns the reference type this resolver handles, such as actor.
     */
    public function referenceType(): string;

    /**
     * Looks up the decoded FormID and returns a resolved or unresolved result.
     *
     * Implementations must report unknown_reference when nothing matches and
     * ambiguous_reference when several rows match, never picking one row.
     */
    public function resolve(PluginFormId $formId): ReferenceResolution;
}
