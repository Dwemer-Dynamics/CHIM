<?php

/**
 * Provides application-facing operations for the navmesh graphs the game uploads for Background Life travel times.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\BglNavDAO;
use Chim\Core\Entities\Base\AbstractBglNavGraph;

class BglNavGraph extends AbstractBglNavGraph
{
    /**
     * Notes that a game reported the graph now; false when the server does not have it.
     */
    public static function touch(string $signature): bool
    {
        return BglNavDAO::touchGraph($signature);
    }

    /**
     * Stores an uploaded graph, or notes it seen again, and deletes the oldest past BglNavDAO::KEEP_GRAPHS.
     *
     * @param array{signature: string, plugins: list<string>, frames: list<?array>, graph: string, node_count: int, edge_count: int} $row
     */
    public static function store(array $row): void
    {
        BglNavDAO::storeGraph($row);
    }

    /**
     * Returns the signature of the graph a game reported last, or null when there is none.
     */
    public static function newestSignature(): ?string
    {
        return BglNavDAO::findNewestSignature();
    }

    /**
     * Returns one graph's frames and its graph text, or null.
     *
     * @return array{signature: string, frames: list<?array>, graph: string}|null
     */
    public static function find(string $signature): ?array
    {
        return BglNavDAO::findGraph($signature);
    }
}
