<?php

/**
 * Checks the load order (game files) sent by the DLL and stores it as the active one.
 *
 * Every entry is validated and normalized before the database is touched. The
 * FormID prefix is always derived from the load-order indices, and a prefix
 * sent by the DLL must agree with it, so a runtime ID can only ever point at
 * one plugin. Plugins that are no longer loaded keep their row and stable links.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

use Chim\Core\Entities\System\GameFile;
use DateTimeImmutable;
use InvalidArgumentException;

final class LoadOrderSynchronizer
{
    // 254 normal slots (00-FD) plus 4096 light slots (FE000-FEFFF).
    private const MAX_GAME_FILES = 4350;
    private const MAX_NORMAL_INDEX = 0xFD;
    private const MAX_LIGHT_INDEX = 0xFFF;
    private const MAX_NAME_LENGTH = 255;

    /**
     * Validates the load order and replaces the stored active load order with it.
     *
     * @param mixed $loadOrder The list of game file objects decoded from the DLL's JSON.
     * @return int The number of plugins stored as loaded.
     * @throws InvalidArgumentException When the load order or any entry is invalid; nothing is stored then.
     */
    public function synchronize(mixed $loadOrder, DateTimeImmutable $moment): int
    {
        if (!is_array($loadOrder) || !array_is_list($loadOrder) || $loadOrder === []) {
            throw new InvalidArgumentException('The load order must be a non-empty list of game files.');
        }
        if (count($loadOrder) > self::MAX_GAME_FILES) {
            throw new InvalidArgumentException('The load order has more game files than the game can load.');
        }

        $entries = [];
        $usedPrefixes = [];
        foreach ($loadOrder as $position => $entry) {
            $normalized = $this->normalizeEntry($entry, $position);
            if (isset($entries[$normalized['canonical_name']])) {
                throw new InvalidArgumentException("Game file entry {$position} repeats {$normalized['reported_name']}.");
            }
            if (isset($usedPrefixes[$normalized['formid_prefix']])) {
                throw new InvalidArgumentException(
                    "Game file entry {$position} reuses the FormID prefix {$normalized['formid_prefix']}."
                );
            }
            $entries[$normalized['canonical_name']] = $normalized;
            $usedPrefixes[$normalized['formid_prefix']] = true;
        }

        GameFile::synchronizeLoadOrder(array_values($entries), $moment);

        return count($entries);
    }

    /**
     * Returns the normalized name used as a plugin's key: trimmed and lowercased.
     */
    public static function canonicalName(string $reportedName): string
    {
        return mb_strtolower(trim($reportedName));
    }

    /**
     * Validates one load-order entry and returns the values stored for it.
     *
     * A plugin is light when the DLL says so or its file has the .esl extension.
     * Normal plugins need compile_index; light plugins need small_file_compile_index.
     *
     * @return array{canonical_name: string, reported_name: string, is_light: bool,
     *     compile_index: int, small_file_compile_index: int, partial_index: int,
     *     formid_prefix: string}
     */
    private function normalizeEntry(mixed $entry, int $position): array
    {
        if (!is_array($entry)) {
            throw new InvalidArgumentException("Game file entry {$position} must be an object.");
        }

        $name = $entry['name'] ?? null;
        if (
            !is_string($name)
            || trim($name) === ''
            || mb_strlen(trim($name)) > self::MAX_NAME_LENGTH
            || preg_match('/[\x00-\x1F\x7F]/', $name) === 1
        ) {
            throw new InvalidArgumentException("Game file entry {$position} needs a printable name of at most 255 characters.");
        }
        $reportedName = trim($name);

        $isLightFlag = $entry['is_light'] ?? false;
        if (!is_bool($isLightFlag)) {
            throw new InvalidArgumentException("Game file entry {$position} has a non-boolean is_light.");
        }
        $isLight = $isLightFlag || str_ends_with(self::canonicalName($reportedName), '.esl');

        $compileIndex = $this->readIndex($entry, 'compile_index', $position, !$isLight, self::MAX_NORMAL_INDEX);
        $smallFileCompileIndex = $this->readIndex(
            $entry,
            'small_file_compile_index',
            $position,
            $isLight,
            self::MAX_LIGHT_INDEX
        );
        if ($isLight) {
            $formidPrefix = sprintf('FE%03X', $smallFileCompileIndex);
        } else {
            $formidPrefix = sprintf('%02X', $compileIndex);
        }

        // The game's partial index equals the prefix read as a number: 05 or 0xFE001.
        $partialIndex = $entry['partial_index'] ?? hexdec($formidPrefix);
        if (!is_int($partialIndex) || $partialIndex < 0) {
            throw new InvalidArgumentException("Game file entry {$position} has an invalid partial_index.");
        }

        $sentPrefix = $entry['formid_prefix'] ?? null;
        if ($sentPrefix !== null && (!is_string($sentPrefix) || strtoupper(trim($sentPrefix)) !== $formidPrefix)) {
            throw new InvalidArgumentException(
                "Game file entry {$position} has a formid_prefix that does not match its load-order index ({$formidPrefix})."
            );
        }

        return [
            'canonical_name' => self::canonicalName($reportedName),
            'reported_name' => $reportedName,
            'is_light' => $isLight,
            'compile_index' => $compileIndex,
            'small_file_compile_index' => $smallFileCompileIndex,
            'partial_index' => $partialIndex,
            'formid_prefix' => $formidPrefix,
        ];
    }

    /**
     * Reads a load-order index; a required index must be present and within the slot range.
     *
     * An index that is not required for the plugin's layout may be left out and
     * then defaults to zero, but must still be a non-negative integer when sent.
     */
    private function readIndex(array $entry, string $field, int $position, bool $required, int $maximum): int
    {
        $value = $entry[$field] ?? null;
        if ($value === null && !$required) {
            return 0;
        }
        if (!is_int($value) || $value < 0 || ($required && $value > $maximum)) {
            throw new InvalidArgumentException("Game file entry {$position} has an invalid {$field}.");
        }

        return $value;
    }
}
