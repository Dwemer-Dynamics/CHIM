<?php

/**
 * Imports the factory NPC biographies into NPCs that are already registered, from the command line.
 *
 *   php bin/npc-biographies.php verify
 *   php bin/npc-biographies.php import [--csv=<file>] [--fill-null] [--apply] [--only=<npc_name>[,<npc_name>...]]
 *
 * "verify" checks the package and identity map offline. "import" loads
 * data/npc_biographies.json, checks its digest,
 * and reports matching placements, name candidates and rejected matches.
 * It is a dry run unless --apply is given. Only NULL columns, including Oghma
 * tags and stock sentiment seeds, are filled with --fill-null. The editor stores a cleared field
 * as NULL; a stored value, an empty one included, is always kept. Each NPC is
 * imported at most once, so running it again never refills a field. All rows
 * are written in one transaction, or none when anything fails. NPCs are never
 * created or registered. With --csv, the rows of that CHIM-format CSV are
 * imported in place of the catalog, by the same rules; the whole file is
 * checked first, and rows the identity map does not map are reported as
 * unmapped. See NpcBiographyImport for the rules.
 * Every command prints JSON lines (the rows, then a summary) and exits with 0
 * on success and 1 on failure.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\NpcBiographyImport;

require __DIR__ . '/../vendor/autoload.php';

const USAGE = 'Usage: php bin/npc-biographies.php verify | import [--csv=<file>] [--fill-null] [--apply] [--only=<npc_name>[,<npc_name>...]]';

$command = $argv[1] ?? '';
$options = array_slice($argv, 2);
// Prints one result line as JSON.
$print = static function (array $line): void {
    echo json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
};
// Reads one of the bundled data files.
$read = static function (string $path): string {
    $content = is_file($path) ? file_get_contents($path) : false;

    return $content === false ? throw new RuntimeException("Data file '{$path}' cannot be read.") : $content;
};

try {
    switch ($command) {
        case 'verify':
            if ($options !== []) {
                throw new InvalidArgumentException(USAGE);
            }
            $map = NpcBiographyImport::package();
            $fallback = count(array_column($map['unmappedRows'], 'fallback_race'));
            $print([
                'result' => 'valid', 'version' => NpcBiographyImport::CATALOG_VERSION,
                'profiles' => count($map['rows']), 'mapped' => count($map['rows']) - $map['unmatched'],
                'placements' => count($map['identities']), 'unmatched' => $map['unmatched'],
                'name_and_race_only' => $fallback, 'library_only' => $map['unmatched'] - $fallback,
            ]);
            break;
        case 'import':
            $apply = false;
            $fillNull = false;
            $only = null;
            $csvFile = null;
            foreach ($options as $option) {
                if ($option === '--apply') {
                    $apply = true;
                } elseif ($option === '--fill-null') {
                    $fillNull = true;
                } elseif (str_starts_with($option, '--only=') && $only === null && strlen($option) > 7) {
                    $only = explode(',', substr($option, 7));
                } elseif (str_starts_with($option, '--csv=') && $csvFile === null && strlen($option) > 6) {
                    $csvFile = substr($option, 6);
                } else {
                    throw new InvalidArgumentException(USAGE);
                }
            }
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            if ($csvFile !== null) {
                // At most one byte past the limit is read, so readCsv() rejects a larger file.
                $csv = is_file($csvFile) ? file_get_contents($csvFile, false, null, 0, NpcBiographyImport::MAX_CSV_BYTES + 1) : false;
                if ($csv === false) {
                    throw new RuntimeException("Data file '{$csvFile}' cannot be read.");
                }
                // The whole file is checked before the database is opened.
                $parsed = NpcBiographyImport::readCsv($csv);
                Database::boot();
                $result = NpcBiographyImport::runCsv($parsed, $read(NpcBiographyImport::IDENTITY_FILE), $only, $apply, $fillNull, $now);
            } else {
                Database::boot();
                $result = NpcBiographyImport::run($only, $apply, $fillNull, $now);
            }
            // Rows whose actor is not registered are only counted, unless they were asked for by name.
            foreach ($result['rows'] as $row) {
                if ($row['outcome'] !== 'not_registered' || $only !== null) {
                    $print($row);
                }
            }
            $print(['result' => $apply ? 'applied' : 'dry_run', ...$result['summary']]);
            break;
        default:
            throw new InvalidArgumentException(USAGE);
    }
} catch (Throwable $exception) {
    $print(['error' => $exception->getMessage()]);
    exit(1);
}
