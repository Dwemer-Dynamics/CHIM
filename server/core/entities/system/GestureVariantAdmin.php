<?php

/**
 * Accepts an explicit enabled switch for one shipped gesture variant.
 *
 * The body is still only a variant key and a boolean. The write changes the
 * stored switch and leaves qualification, record fields and the column
 * default untouched. Custom transfer is retired; rows outside the shipped
 * donor band are not updated.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\GestureVariantAdminDAO;
use Chim\Core\DbManager\Editor\EditError;

final class GestureVariantAdmin
{
    // Catalog rules shared with the enabled-mapping check. Custom transfer no longer uses them.
    public const PLUGIN_PATTERN = '^[A-Za-z0-9][A-Za-z0-9 ._-]{0,118}\\.(esm|esp|esl)$';

    public const EDITOR_ID_PATTERN = '^[A-Za-z_][A-Za-z0-9_]{0,63}$';

    public const EVENT_PATTERN = '^[A-Za-z_][A-Za-z0-9_]{0,63}$';

    public const FORM_ID_PATTERN = '^00[0-9A-F]{6}$';

    /**
     * Accepts a deliberate, strict boolean toggle for one catalog variant.
     *
     * @param array<string, mixed> $body
     * @return array{key: string, enabled: bool, chosen: bool}
     */
    public static function setEnabled(array $body): array
    {
        self::fields($body, ['key', 'enabled']);
        $key = $body['key'] ?? null;
        $enabled = $body['enabled'] ?? null;
        if (!is_string($key) || preg_match('/\\A(?:[A-Za-z][A-Za-z0-9_]{0,63}|custom:[A-Za-z0-9][A-Za-z0-9_.:-]{0,63})\\z/', $key) !== 1
            || !is_bool($enabled)) {
            throw EditError::invalid('Supply a valid variant key and a boolean enabled value.');
        }

        return GestureVariantAdminDAO::setEnabled($key, $enabled);
    }

    /**
     * Rejects misspelled or extra fields so a playback flag cannot hide in the body.
     *
     * @param array<mixed> $input
     * @param list<string> $allowed
     */
    private static function fields(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw EditError::invalid('Unknown gesture transfer fields.');
        }
    }
}
