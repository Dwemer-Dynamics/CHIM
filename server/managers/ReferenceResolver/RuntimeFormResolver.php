<?php

/**
 * Resolves references created while the game runs (FF prefix), which no plugin owns.
 *
 * A reference type whose forms can be spawned at run time, such as actors,
 * implements this next to ReferenceTypeResolver. The database holds one
 * playthrough, so the full runtime FormID is enough to look one up.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

interface RuntimeFormResolver
{
    /**
     * Looks up the runtime rid and returns a resolved or unresolved result.
     *
     * Implementations report unknown_reference when nothing matches and
     * ambiguous_reference when several rows match, never picking one row.
     */
    public function resolveRuntime(RuntimeId $rid): ReferenceResolution;
}
