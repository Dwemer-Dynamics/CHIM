<?php

/** Validates the active-timeline query for the Home summary read. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\HomeSummaryReadDAO;
use InvalidArgumentException;

final class HomeSummaryRead
{
    public static function read(array $query, bool $showDiary = false): array
    {
        if (array_diff(array_keys($query), ['playthrough_id']) !== []) {
            throw new InvalidArgumentException('Home summary accepts only playthrough_id.');
        }
        $scope = $query['playthrough_id'] ?? null;
        if (!is_string($scope) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1) {
            throw new InvalidArgumentException('Supply a canonical lowercase playthrough UUID.');
        }

        return HomeSummaryReadDAO::read($scope, $showDiary);
    }
}
