<?php

/** Validates one explicit favorite choice and its reviewed flag, never an implicit server toggle. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcFavoriteDAO;
use InvalidArgumentException;

final class NpcFavorite
{
    public static function set(string $id, array $values): array
    {
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1 || (int) $id > 2147483647) {
            throw new InvalidArgumentException('Supply a canonical positive NPC character ID.');
        }
        $keys = array_keys($values);
        sort($keys);
        if ($keys !== ['expected', 'favorite'] || !is_bool($values['favorite']) || !is_bool($values['expected'])) {
            throw new InvalidArgumentException('Supply exactly favorite and expected as booleans.');
        }
        return NpcFavoriteDAO::set((int) $id, $values['favorite'], $values['expected']);
    }
}
