<?php

/** Provides bounded read-only response pages without changing dialogue or memory workers. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\DialogueResponseDAO;
use InvalidArgumentException;

final class DialogueResponses
{
    /** Validates the timeline and page before reading correlated provider attempts. */
    public static function page(string $scope, array $query = [], ?string $logId = null): ?array
    {
        if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1) {
            throw new InvalidArgumentException('Supply a canonical lowercase playthrough UUID.');
        }
        if (array_diff(array_keys($query), ['limit', 'offset']) !== [] || ($logId !== null && $query !== [])) {
            throw new InvalidArgumentException('Response pages accept only limit and offset; details accept no query options.');
        }
        $options = ['limit' => 50, 'offset' => 0];
        foreach ($options as $name => $default) {
            $raw = $query[$name] ?? $default;
            if ((!is_string($raw) && !is_int($raw)) || filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                throw new InvalidArgumentException($name . ' must be a nonnegative integer.');
            }
            $options[$name] = (int) $raw;
        }
        if ($options['limit'] < 1 || $options['limit'] > 200) {
            throw new InvalidArgumentException('limit must be from 1 to 200.');
        }
        if ($logId !== null && (preg_match('/\A[1-9][0-9]*\z/', $logId) !== 1 || filter_var($logId, FILTER_VALIDATE_INT) === false)) {
            throw new InvalidArgumentException('Supply a positive log ID within the supported integer range.');
        }

        return DialogueResponseDAO::page($scope, $logId === null ? $options['limit'] : 1, $logId === null ? $options['offset'] : 0, $logId);
    }
}
