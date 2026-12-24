<?php

/** Validates the required timeline and bounded event-type page. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\EventTypeReadDAO;
use InvalidArgumentException;

final class EventTypeRead
{
    public static function read(array $query): array
    {
        if (array_diff(array_keys($query), ['playthrough', 'limit', 'offset']) !== []) {
            throw new InvalidArgumentException('Unknown event type query options.');
        }
        $scope = $query['playthrough'] ?? null;
        if (!is_string($scope) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1) {
            throw new InvalidArgumentException('Supply a canonical lowercase playthrough UUID.');
        }
        $page = ['limit' => 50, 'offset' => 0];
        foreach ($page as $key => $default) {
            $value = array_key_exists($key, $query) ? $query[$key] : $default;
            if ((!is_string($value) && !is_int($value)) || filter_var($value, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => $key === 'limit' ? 1 : 0, 'max_range' => $key === 'limit' ? 200 : 1000000]]) === false) {
                throw new InvalidArgumentException('Event type limit must be 1–200 and offset 0–1000000.');
            }
            $page[$key] = (int) $value;
        }
        return EventTypeReadDAO::read($scope, $page['limit'], $page['offset']);
    }
}
