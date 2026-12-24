<?php

/** Previews a donor CSV or JSON export, and can print a plan from local metadata files. */
declare(strict_types=1);

use Chim\Managers\ActionsManager\DonorActionMigrationPreview;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$format = $argv[1] ?? '';
$path = $argv[2] ?? '';
$snapshotPath = $argv[3] ?? '';
$appliedPath = $argv[4] ?? '';
$argumentCount = count($argv);
if (
    ($argumentCount < 3 || $argumentCount > 5)
    || !in_array($format, ['csv', 'records'], true)
    || $path === ''
    || ($argumentCount >= 4 && $snapshotPath === '')
    || ($argumentCount === 5 && $appliedPath === '')
) {
    fwrite(STDERR, "Usage: php bin/action-migration-preview.php csv <file.csv> [<snapshots.json> [<applied.json>]] | records <file.json> [<snapshots.json> [<applied.json>]]\n");
    exit(2);
}

$max = DonorActionMigrationPreview::MAX_BYTES;
$input = is_file($path) && is_readable($path) ? @file_get_contents($path, false, null, 0, $max + 1) : false;
if ($argumentCount === 3) {
    if (!is_string($input)) {
        $result = [
            'kind' => 'donor_action_migration_preview',
            'outcome' => 'refused',
            'side_effects' => false,
            'apply' => false,
            'problems' => [['code' => 'unreadable', 'reason' => 'The input file could not be read.']],
            'records' => [],
            'proposals' => [],
        ];
    } else {
        $filename = migrationFilename($path);
        $result = $format === 'csv'
            ? DonorActionMigrationPreview::previewCsv($input, $filename)
            : DonorActionMigrationPreview::previewRecords($input, $filename);
    }
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit($result['outcome'] === 'refused' ? 1 : 0);
}
if (!is_string($input)) {
    fwrite(STDERR, "The input file could not be read.\n");
    exit(1);
}

try {
    $snapshots = migrationLocalJson($snapshotPath, 'snapshot', 'list');
    $applied = $argumentCount === 5 ? migrationLocalJson($appliedPath, 'apply response', 'object') : null;
    $plan = DonorActionMigrationPreview::plan($input, $format, $snapshots, $applied, migrationFilename($path));
} catch (InvalidArgumentException | JsonException $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
echo json_encode($plan, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit(0);

/**
 * Reads one bounded local JSON file and returns the decoded value when it is an array.
 *
 * Shape checks that belong to DonorActionMigrationPreview::plan() stay there. This only
 * keeps the read inside MAX_BYTES and rejects a value that cannot be passed as an array.
 *
 * @return array<mixed>
 */
function migrationLocalJson(string $path, string $name, string $shape): array
{
    $max = DonorActionMigrationPreview::MAX_BYTES;
    $json = is_file($path) && is_readable($path) ? @file_get_contents($path, false, null, 0, $max + 1) : false;
    if (!is_string($json)) {
        throw new InvalidArgumentException('The ' . $name . ' file could not be read.');
    }
    if (strlen($json) > $max) {
        throw new InvalidArgumentException('The ' . $name . ' file is larger than ' . $max . ' bytes.');
    }
    try {
        $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('The ' . $name . ' file is not valid JSON.');
    }
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('The ' . $name . ' file is not a JSON ' . $shape . '.');
    }

    return $decoded;
}

function migrationFilename(string $path): string
{
    return basename(str_replace('\\', '/', $path));
}
