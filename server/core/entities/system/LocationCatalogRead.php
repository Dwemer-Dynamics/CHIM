<?php

/** Validates read-only location-catalog scope and bounded page options. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\LocationCatalogReadDAO;
use InvalidArgumentException;

final class LocationCatalogRead
{
    public static function read(array $query, bool $status = false): array
    {
        if (array_diff(array_keys($query), $status ? ['playthrough'] : ['playthrough', 'limit', 'offset']) !== []) {
            throw new InvalidArgumentException('Unknown location catalog query options.');
        }
        $scope = $query['playthrough'] ?? null;
        if (array_key_exists('playthrough', $query) && (!is_string($scope) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1)) {
            throw new InvalidArgumentException('Supply a canonical lowercase playthrough UUID, or omit it for shared locations.');
        }
        $page = ['limit' => 50, 'offset' => 0];
        foreach ($page as $key => $default) {
            $value = array_key_exists($key, $query) ? $query[$key] : $default;
            if ((!is_string($value) && !is_int($value)) || filter_var($value, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => $key === 'limit' ? 1 : 0, 'max_range' => $key === 'limit' ? 200 : 1000000]]) === false) {
                throw new InvalidArgumentException('Location limit must be 1–200 and offset 0–1000000.');
            }
            $page[$key] = (int) $value;
        }
        return LocationCatalogReadDAO::read($scope, $status ? null : $page);
    }
}
