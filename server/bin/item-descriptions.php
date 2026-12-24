<?php

/**
 * Manages the item description catalog from the command line.
 *
 *   php bin/item-descriptions.php status
 *   php bin/item-descriptions.php verify
 *   php bin/item-descriptions.php import --bundled [--dry-run]
 *
 * "status" says how many supplied rows are stored, by catalog version, and
 * how many authored rows exist. "verify" checks the bundled package without
 * the database. "import --bundled" imports the bundled package: new and
 * changed rows together, or nothing when the package is wrong; --dry-run only
 * reports what would change. Repeating an import changes nothing, keys the
 * package no longer has are kept, and authored rows are never touched. Every
 * command prints one JSON line and exits with 0 on success and 1 on failure.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ItemDescription;
use Chim\Managers\WorldManager\ItemDescriptionImporter;

require __DIR__ . '/../vendor/autoload.php';

$command = $argv[1] ?? 'status';
$options = array_slice($argv, 2);
// Prints one result line as JSON.
$print = static function (array $line): void {
    echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
};

try {
    switch ($command) {
        case 'status':
            Database::boot();
            $print(ItemDescription::status());
            break;
        case 'verify':
            $package = ItemDescriptionImporter::loadPackage(ItemDescriptionImporter::BUNDLED_PACKAGE);
            $print([
                'result' => 'valid',
                'catalog_version' => $package['catalog_version'],
                'rows_sha256' => $package['rows_sha256'],
                'manifest_sha256' => $package['manifest_sha256'],
                'row_count' => $package['row_count'],
            ]);
            break;
        case 'import':
            if (!in_array('--bundled', $options, true)) {
                throw new InvalidArgumentException('Usage: php bin/item-descriptions.php import --bundled [--dry-run]');
            }
            Database::boot();
            $print(ItemDescriptionImporter::importCatalog(
                ItemDescriptionImporter::BUNDLED_PACKAGE,
                in_array('--dry-run', $options, true),
                new DateTimeImmutable('now', new DateTimeZone('UTC'))
            ));
            break;
        default:
            throw new InvalidArgumentException("Unknown command '{$command}'.");
    }
} catch (Throwable $exception) {
    $print(['error' => $exception->getMessage()]);
    exit(1);
}
