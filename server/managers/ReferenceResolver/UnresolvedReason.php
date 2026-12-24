<?php

/**
 * Lists why a runtime reference could not be turned into a stable reference.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

enum UnresolvedReason: string
{
    // The rid is missing, not hexadecimal, or longer than eight digits.
    case InvalidRid = 'invalid_rid';

    // No active plugin uses the rid's load-order prefix.
    case UnknownPluginPrefix = 'unknown_plugin_prefix';

    // The plugin is known, but nothing stable is stored for its local FormID.
    case UnknownReference = 'unknown_reference';

    // More than one stored row matches, so picking one would be a guess.
    case AmbiguousReference = 'ambiguous_reference';

    // No resolver is registered for the requested reference type.
    case UnsupportedReferenceType = 'unsupported_reference_type';
}
