<?php

/**
 * Provides application-facing operations for game files (.esm, .esp, .esl) and the active load order.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\GameFileDAO;
use Chim\Core\Entities\Base\AbstractGameFile;
use DateTimeImmutable;

class GameFile extends AbstractGameFile
{
    use CopiesMappedEntity;

    /**
     * Finds a plugin by its normalized name, such as skyrim.esm.
     */
    public static function findByCanonicalName(string $canonicalName): ?self
    {
        $plugin = GameFileDAO::find($canonicalName);

        return $plugin === null ? null : self::copyOf($plugin);
    }

    /**
     * Finds plugins by the name the game reported, ignoring letter case.
     *
     * @return array<int, self>
     */
    public static function findByReportedName(string $reportedName): array
    {
        return array_map(self::copyOf(...), GameFileDAO::findByReportedName($reportedName));
    }

    /**
     * Finds the loaded plugins using a runtime FormID prefix, such as 05 or FE001.
     *
     * @return array<int, self>
     */
    public static function findByFormidPrefix(string $formidPrefix): array
    {
        return array_map(self::copyOf(...), GameFileDAO::findByFormidPrefix($formidPrefix));
    }

    /**
     * Stores a validated manifest as the active load order.
     *
     * @param array<int, array{canonical_name: string, reported_name: string, is_light: bool,
     *     compile_index: int, small_file_compile_index: int, partial_index: int,
     *     formid_prefix: string}> $entries
     */
    public static function synchronizeLoadOrder(array $entries, DateTimeImmutable $moment): void
    {
        GameFileDAO::synchronizeLoadOrder($entries, $moment);
    }
}
