<?php

/**
 * Reads and checks the item description catalog package, and hands it to the ItemDescription entity.
 *
 * The whole package is checked before anything is written: manifest format,
 * file size and SHA-256, row count, every row checksum and key, and the
 * license and not-shipped files it names. A package with one wrong row is
 * refused as a whole. Importing is always an explicit command; nothing here
 * runs while a request is served. The not-shipped file (spell and faction
 * rows, and donor rows that could not be shipped safely) is checked but never
 * imported.
 */
declare(strict_types=1);

namespace Chim\Managers\WorldManager;

use Chim\Core\Entities\System\ItemDescription;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

final class ItemDescriptionImporter
{
    // The catalog package shipped with the server.
    public const BUNDLED_PACKAGE = __DIR__ . '/../../resources/item-descriptions/herikaserver-5fe38b7-items-20260611005';

    private const PACKAGE_FORMAT = 'chim-item-description-catalog';
    private const FORMAT_VERSION = 2;

    // The fields of a package row, in the order its row checksum covers them. tags may be empty.
    private const ROW_FIELDS = ['plugin', 'baseid', 'name', 'description', 'tags'];

    // Largest files read.
    private const MAX_MANIFEST_BYTES = 1048576;
    private const MAX_ROWS_BYTES = 16777216;
    private const MAX_SIDE_FILE_BYTES = 4194304;

    private const SHA256_PATTERN = '/^[a-f0-9]{64}$/D';
    private const VERSION_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';

    /**
     * Reads a catalog package and checks it completely.
     *
     * @return array{catalog_version: string, rows_sha256: string, manifest_sha256: string, row_count: int,
     *     rows: list<array{plugin: string, baseid: string, reported_plugin: string, name: string, description: string, tags: string, row_sha256: string}>}
     * @throws InvalidArgumentException When anything in the package is wrong; nothing is half read.
     */
    public static function loadPackage(string $directory): array
    {
        $manifestRaw = self::readFile($directory . '/manifest.json', self::MAX_MANIFEST_BYTES);
        $manifest = self::decode($manifestRaw, 'manifest.json');
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::PACKAGE_FORMAT || ($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new InvalidArgumentException('manifest.json is not a ' . self::PACKAGE_FORMAT . ' version ' . self::FORMAT_VERSION . ' manifest.');
        }
        $version = $manifest['catalog_version'] ?? null;
        if (!is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException('manifest.json has no valid catalog_version.');
        }
        if (($manifest['rows_file'] ?? null) !== 'descriptions.json' || !is_int($manifest['rows_bytes'] ?? null)
            || !is_int($manifest['row_count'] ?? null) || ($manifest['row_fields'] ?? null) !== self::ROW_FIELDS) {
            throw new InvalidArgumentException('manifest.json does not describe descriptions.json with its size, row count and row fields.');
        }
        // The rows, the license notice and the not-shipped review file must each match their size or checksum.
        $rowsRaw = self::readChecked($directory, 'descriptions.json', $manifest['rows_sha256'] ?? null, self::MAX_ROWS_BYTES);
        if (strlen($rowsRaw) !== $manifest['rows_bytes']) {
            throw new InvalidArgumentException('descriptions.json does not have the size manifest.json gives.');
        }
        self::readChecked($directory, (string) ($manifest['license_file'] ?? ''), $manifest['license_sha256'] ?? null, self::MAX_SIDE_FILE_BYTES);
        self::readChecked($directory, (string) ($manifest['not_shipped_file'] ?? ''), $manifest['not_shipped_sha256'] ?? null, self::MAX_SIDE_FILE_BYTES);

        $decoded = self::decode($rowsRaw, 'descriptions.json');
        if (!is_array($decoded) || !array_is_list($decoded) || count($decoded) !== $manifest['row_count']) {
            throw new InvalidArgumentException('descriptions.json does not hold the ' . $manifest['row_count'] . ' rows manifest.json gives.');
        }
        $rows = [];
        foreach ($decoded as $index => $entry) {
            $row = self::packageRow($entry, $index);
            $key = $row['plugin'] . '|' . $row['baseid'];
            if (isset($rows[$key])) {
                throw new InvalidArgumentException("descriptions.json row {$index} repeats the key {$key}, ignoring letter case.");
            }
            $rows[$key] = $row;
        }
        ksort($rows, SORT_STRING);

        return [
            'catalog_version' => $version,
            'rows_sha256' => hash('sha256', $rowsRaw),
            'manifest_sha256' => hash('sha256', $manifestRaw),
            'row_count' => count($rows),
            'rows' => array_values($rows),
        ];
    }

    /**
     * Imports a checked package into the database, or with dryRun only tells what the import would do.
     *
     * @return array<string, mixed>
     */
    public static function importCatalog(string $directory, bool $dryRun, DateTimeImmutable $now): array
    {
        $package = self::loadPackage($directory);
        if ($dryRun) {
            return ['dry_run' => true, ...ItemDescription::planImport($package)];
        }

        return ['dry_run' => false, ...ItemDescription::importCatalog($package, $now)];
    }

    /**
     * Checks one package row: its text fields, its checksum and its key; returns it as the tables store it.
     *
     * The name and description are kept exactly, and must not be blank; tags may be. The
     * plugin name the package wrote is kept as reported_plugin.
     *
     * @return array{plugin: string, baseid: string, reported_plugin: string, name: string, description: string, tags: string, row_sha256: string}
     */
    private static function packageRow(mixed $entry, int $index): array
    {
        if (!is_array($entry) || array_is_list($entry)) {
            throw new InvalidArgumentException("descriptions.json row {$index} is not an object.");
        }
        $ordered = [];
        foreach (self::ROW_FIELDS as $field) {
            if (!is_string($entry[$field] ?? null)) {
                throw new InvalidArgumentException("descriptions.json row {$index} has no text field {$field}.");
            }
            $ordered[$field] = $entry[$field];
        }
        $checksum = hash('sha256', json_encode($ordered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (!is_string($entry['row_sha256'] ?? null) || !hash_equals($checksum, $entry['row_sha256'])) {
            throw new InvalidArgumentException("descriptions.json row {$index} does not match its row_sha256.");
        }
        if (trim($ordered['name']) === '' || trim($ordered['description']) === '') {
            throw new InvalidArgumentException("descriptions.json row {$index} has a blank name or description.");
        }
        try {
            $key = ItemDescription::canonicalKey($ordered['plugin'], $ordered['baseid']);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException("descriptions.json row {$index}: " . $exception->getMessage());
        }
        if ($key['baseid'] !== $ordered['baseid']) {
            throw new InvalidArgumentException("descriptions.json row {$index} must write its baseid in uppercase.");
        }

        return [
            'plugin' => $key['plugin'],
            'baseid' => $key['baseid'],
            'reported_plugin' => $ordered['plugin'],
            'name' => $ordered['name'],
            'description' => $ordered['description'],
            'tags' => $ordered['tags'],
            'row_sha256' => $checksum,
        ];
    }

    /**
     * Reads a package file named by the manifest and checks it against its SHA-256.
     */
    private static function readChecked(string $directory, string $name, mixed $sha256, int $maxBytes): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name) !== 1 || !is_string($sha256) || preg_match(self::SHA256_PATTERN, $sha256) !== 1) {
            throw new InvalidArgumentException("manifest.json does not name the file '{$name}' with its SHA-256.");
        }
        $raw = self::readFile($directory . '/' . $name, $maxBytes);
        if (!hash_equals($sha256, hash('sha256', $raw))) {
            throw new InvalidArgumentException("{$name} does not match the SHA-256 in manifest.json.");
        }

        return $raw;
    }

    /**
     * Reads a whole file of at most maxBytes.
     */
    private static function readFile(string $path, int $maxBytes): string
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > $maxBytes) {
            throw new InvalidArgumentException("The package file {$path} is missing or larger than {$maxBytes} bytes.");
        }
        $content = file_get_contents($path);
        if ($content === false) {
            throw new InvalidArgumentException("The package file {$path} cannot be read.");
        }

        return $content;
    }

    /**
     * Decodes JSON text, turning a syntax error into a refusal that names the file.
     */
    private static function decode(string $json, string $what): mixed
    {
        try {
            return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("{$what} is not valid JSON: " . $exception->getMessage());
        }
    }
}
