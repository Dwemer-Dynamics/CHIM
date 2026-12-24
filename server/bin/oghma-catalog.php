<?php

/**
 * Manages the Oghma knowledge catalog and authored additions from the command line.
 *
 *   php bin/oghma-catalog.php status
 *   php bin/oghma-catalog.php verify
 *   php bin/oghma-catalog.php verify-updates
 *   php bin/oghma-catalog.php import --bundled [--dry-run]
 *   php bin/oghma-catalog.php export-custom <file>
 *   php bin/oghma-catalog.php import-custom <file>
 *   php bin/oghma-catalog.php review-legacy <legacy.json> <additions-out.json> <review-out.json>
 *
 * "status" says whether a catalog was imported, which one, and how many rows
 * are stored. "verify" checks the bundled packages without the database:
 * the primary catalog and every supplement (such as the NPC articles), and
 * that no two share a topic or a subject's base record.
 * "verify-updates" checks the bundled dynamic Oghma rule package the same way
 * (manifest, checksum, every rule) and that every topic it appends to is an
 * article of a bundled package.
 * "import --bundled" imports the primary package, then each supplement: each
 * package's articles, subject bindings and import record together, or nothing
 * when it is wrong or one of its topics is an authored custom-only topic or
 * belongs to the other package; --dry-run only reports what would change.
 * Authored additions are never changed by an import. "export-custom" writes
 * every authored addition to a new file that "import-custom" reads back
 * unchanged, all rows or none. "import-custom" is refused until a catalog is
 * imported; "export-custom" works before that too.
 * "review-legacy" sorts rows exported from an
 * older installation, without the database, into an additions file for
 * "import-custom" and a review file for a person; it never guesses.
 * Output files are never overwritten; "review-legacy" checks both before
 * writing either. Every command prints JSON lines and
 * exits with 0 on success and 1 on failure.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Managers\OghmaManager\OghmaImporter;
use Chim\Managers\OghmaManager\OghmaUpdateRules;

require __DIR__ . '/../vendor/autoload.php';

$command = $argv[1] ?? 'status';
$arguments = array_values(array_filter(array_slice($argv, 2), static fn (string $argument): bool => !str_starts_with($argument, '--')));
$options = array_values(array_filter(array_slice($argv, 2), static fn (string $argument): bool => str_starts_with($argument, '--')));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
// Prints one result line as JSON.
$print = static function (array $line): void {
    echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
};
// Fails unless an output file is given and does not exist yet.
$requireNew = static function (string $path): void {
    if ($path === '' || file_exists($path)) {
        throw new InvalidArgumentException("Output file '{$path}' must be given and must not exist yet.");
    }
};
// Writes a JSON document to a file that must not exist yet; creating it fails if another process made it first.
$writeNew = static function (string $path, array $document) use ($requireNew): void {
    $requireNew($path);
    $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $handle = @fopen($path, 'x');
    if ($handle === false) {
        throw new RuntimeException("Output file '{$path}' cannot be created.");
    }
    $written = fwrite($handle, $json . PHP_EOL);
    if (!fclose($handle) || $written !== strlen($json . PHP_EOL)) {
        throw new RuntimeException("Output file '{$path}' cannot be written.");
    }
};
// Reads an input file given on the command line.
$readInput = static function (string $path): string {
    $content = $path === '' || !is_file($path) ? false : file_get_contents($path);

    return $content === false ? throw new InvalidArgumentException("Input file '{$path}' must be given and readable.") : $content;
};

try {
    switch ($command) {
        case 'status':
            Database::boot();
            $print(OghmaCatalogState::status());
            break;
        case 'verify':
            $bundled = OghmaImporter::loadBundled();
            $package = $bundled['primary'];
            $print([
                'result' => 'valid',
                'catalog_version' => $package['catalog_version'],
                'articles_sha256' => $package['articles_sha256'],
                'manifest_sha256' => $package['manifest_sha256'],
                'row_count' => $package['row_count'],
                'supplements' => array_map(static fn (array $supplement): array => [
                    'catalog_version' => $supplement['catalog_version'],
                    'articles_sha256' => $supplement['articles_sha256'],
                    'row_count' => $supplement['row_count'],
                    'subjects' => count($supplement['subjects']),
                ], $bundled['supplements']),
            ]);
            break;
        case 'verify-updates':
            $rules = OghmaUpdateRules::load();
            $bundled = OghmaImporter::loadBundled();
            $catalogTopics = array_column($bundled['primary']['rows'], 'topic');
            foreach ($bundled['supplements'] as $supplement) {
                $catalogTopics = array_merge($catalogTopics, array_column($supplement['rows'], 'topic'));
            }
            $missing = $rules->missingTopics(array_fill_keys($catalogTopics, true));
            if ($missing !== []) {
                throw new InvalidArgumentException('The update rules append to topics the catalog lacks: ' . implode(', ', $missing));
            }
            $watch = $rules->watchSet();
            $print([
                'result' => 'valid',
                'package' => $rules->package,
                'version' => $rules->version,
                'rules' => count($rules->rules()),
                'watched_quests' => count($watch['quests']),
                'watched_stages' => array_sum(array_map(static fn (array $quest): int => count($quest['stages']), $watch['quests'])),
                'watched_actors' => count($watch['actors']),
                'watched_holds' => count($watch['holds']),
                'topics' => count($rules->topics()),
            ]);
            break;
        case 'import':
            if (!in_array('--bundled', $options, true)) {
                throw new InvalidArgumentException('Usage: php bin/oghma-catalog.php import --bundled [--dry-run]');
            }
            Database::boot();
            $dryRun = in_array('--dry-run', $options, true);
            $print(OghmaImporter::importCatalog(OghmaImporter::BUNDLED_PACKAGE, $dryRun, $now));
            // Supplements follow the primary catalog, each in its own transaction and recorded under its name.
            foreach (OghmaImporter::BUNDLED_SUPPLEMENTS as $name => $directory) {
                $print(['supplement' => $name, ...OghmaImporter::importCatalog($directory, $dryRun, $now, $name)]);
            }
            break;
        case 'export-custom':
            $requireNew($arguments[0] ?? '');
            Database::boot();
            $document = OghmaImporter::exportCustom($now);
            $writeNew($arguments[0] ?? '', $document);
            $print(['result' => 'exported', 'file' => $arguments[0], 'rows' => count($document['rows'])]);
            break;
        case 'import-custom':
            $json = $readInput($arguments[0] ?? '');
            Database::boot();
            $print(['result' => 'imported', ...OghmaImporter::importCustom($json, $now)]);
            break;
        case 'review-legacy':
            if (count($arguments) !== 3) {
                throw new InvalidArgumentException('Usage: php bin/oghma-catalog.php review-legacy <legacy.json> <additions-out.json> <review-out.json>');
            }
            // Both outputs are checked before either is written, so a refusal never leaves one file behind.
            $requireNew($arguments[1]);
            $requireNew($arguments[2]);
            $directory = realpath(dirname($arguments[1]));
            if ($directory !== false && $directory === realpath(dirname($arguments[2])) && basename($arguments[1]) === basename($arguments[2])) {
                throw new InvalidArgumentException('The additions and review files must be different files.');
            }
            $sorted = OghmaImporter::reviewLegacy($readInput($arguments[0]), OghmaImporter::BUNDLED_PACKAGE, $now);
            $writeNew($arguments[1], $sorted['import']);
            try {
                $writeNew($arguments[2], $sorted['review']);
            } catch (Throwable $exception) {
                // The additions file was created by this run alone, so it is removed rather than left without its review.
                unlink($arguments[1]);
                throw $exception;
            }
            $print(['result' => 'sorted', ...$sorted['summary']]);
            break;
        default:
            throw new InvalidArgumentException("Unknown command '{$command}'.");
    }
} catch (Throwable $exception) {
    $print(['error' => $exception->getMessage()]);
    exit(1);
}
