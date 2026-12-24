<?php

/** Validates read-only load-order status and page options. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\LoadOrderReadDAO;
use InvalidArgumentException;

final class LoadOrderRead
{
    public static function read(array $query, bool $status = false): array
    {
        if (array_diff(array_keys($query), $status ? [] : ['limit', 'offset']) !== []) {
            throw new InvalidArgumentException('Unknown load-order query options.');
        }
        $page = ['limit' => 50, 'offset' => 0];
        foreach ($page as $key => $default) {
            $value = array_key_exists($key, $query) ? $query[$key] : $default;
            $min = $key === 'limit' ? 1 : 0;
            $max = $key === 'limit' ? 200 : 1000000;
            if ((!is_string($value) && !is_int($value)) || filter_var($value, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => $min, 'max_range' => $max]]) === false) {
                throw new InvalidArgumentException('Load-order limit must be 1–200 and offset 0–1000000.');
            }
            $page[$key] = (int) $value;
        }
        return LoadOrderReadDAO::read($status ? null : $page);
    }
}
