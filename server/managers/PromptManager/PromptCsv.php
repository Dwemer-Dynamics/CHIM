<?php

/**
 * Transfers editable prompt wording between Prompts Manager and Data/CHIM packs.
 * Only catalog entries participate. Fixed instructions, limits and profile settings stay separate.
 */
declare(strict_types=1);

namespace Chim\Managers\PromptManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Managers\AutoImport\AutoImportService;
use InvalidArgumentException;
use RuntimeException;

final class PromptCsv {
    private const HEADER = ['id', 'name', 'default_prompt', 'custom_prompt'];
    private const OWNERS = 'internal.auto_import.prompt_revisions';

    /** Use the same catalog and revision checks as an individual save. */
    public function __construct(
        private readonly PromptTemplateCatalog $catalog = new PromptTemplateCatalog(),
        private readonly PromptTemplateOverrides $store = new PromptTemplateOverrides(),
    ) {
    }

    /** Only the main wording is portable. Never accept a synthetic fixed or token slot by ID. */
    private function entries(): array {
        $templates = array_filter($this->catalog->catalog()['templates'],
            static fn (array $row): bool => $row['editable'] && $row['available'] && is_string($row['source']));

        return array_column($templates, null, 'id');
    }

    /** Protect spreadsheet formula prefixes and escape an existing leading apostrophe reversibly. */
    private static function cell(string $value): string {
        return preg_match("/^\s*[=+@'-]/u", $value) ? "'" . $value : $value;
    }

    /** Undo only the prefix added by cell(), leaving ordinary quoted prose alone. */
    private static function text(string $value): string {
        if (str_starts_with($value, "'") && self::cell(substr($value, 1)) === $value) {
            $value = substr($value, 1);
        }

        return str_replace(["\r\n", "\r"], "\n", $value);
    }

    /** Inactive wording and old append-only notes must never turn into active replacements on import. */
    public function export(): string {
        $entries = $this->entries();
        $saved = $this->store->readMany(array_keys($entries));
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new RuntimeException('Cannot open the prompt CSV buffer.');
        }
        try {
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, self::HEADER, ',', '"', '', "\r\n");
            foreach ($entries as $id => $entry) {
                $row = $saved[$id];
                $custom = $row['state'] === 'active' && $row['wording_mode'] === 'replace' ? $row['addition'] : '';
                fputcsv($stream, [$id, self::cell($entry['label']), self::cell($entry['source']), self::cell($custom)], ',', '"', '', "\r\n");
            }
            rewind($stream);
            $csv = stream_get_contents($stream);
            if ($csv === false || strlen($csv) > AutoImportService::MAX_FILE_BYTES) {
                throw new InvalidArgumentException('The prompt export exceeds 4 MiB.');
            }

            return $csv;
        } finally {
            fclose($stream);
        }
    }

    /** Require four complete fields. PHP alone accepts an unfinished final quote as valid text. */
    private static function records(string $csv): iterable {
        $offset = str_starts_with($csv, "\xEF\xBB\xBF") ? 3 : 0;
        $number = 0;
        $field = '(?:"(?:[^"]++|"")*+"|[^,"\r\n]*+)';
        $record = '/\G(?:' . $field . ',){3}' . $field . '(?:\r?\n|\z)/';
        while ($offset < strlen($csv)) {
            ++$number;
            if ($number > 1 && preg_match('/\G\r?\n/', $csv, $match, 0, $offset) === 1) {
                $offset += strlen($match[0]);
                continue;
            }
            if (preg_match($record, $csv, $match, 0, $offset) !== 1) {
                throw new InvalidArgumentException("Row {$number} needs four columns and matching quotes.");
            }
            $offset += strlen($match[0]);
            $row = str_getcsv($match[0], ',', '"', '');
            if ($number === 1) {
                if ($row !== self::HEADER) {
                    throw new InvalidArgumentException('Expected columns: ' . implode(', ', self::HEADER) . '.');
                }
                continue;
            }

            yield $number => $row;
        }
    }

    /** Parse quoted multiline records and validate the entire pack before offering any writes. */
    public function preview(string $csv): array {
        if ($csv === '' || $csv === "\xEF\xBB\xBF" || str_contains($csv, "\0")
            || strlen($csv) > AutoImportService::MAX_FILE_BYTES || !mb_check_encoding($csv, 'UTF-8')) {
            throw new InvalidArgumentException('Choose a UTF-8 prompt CSV up to 4 MiB.');
        }
        $entries = $this->entries();
        $saved = $this->store->readMany(array_keys($entries));
        $seen = [];
        $changes = [];
        foreach (self::records($csv) as $number => $row) {
            [$id, , $default, $custom] = $row;
            if (!isset($entries[$id]) || isset($seen[$id])) {
                throw new InvalidArgumentException("Row {$number} has an unknown, unavailable or repeated prompt ID.");
            }
            $seen[$id] = true;
            $entry = $entries[$id];
            [$text, $error] = PromptTemplateOverrides::validate(self::text($custom), $entry['placeholders']);
            if ($error === 'blank') {
                continue;
            }
            if ($error !== null) {
                throw new InvalidArgumentException("Row {$number} ({$id}): " . PromptTemplateOverrides::INVALID[$error]);
            }
            // A pack for an older template must not silently reactivate outdated wording.
            if (self::text($default) !== str_replace(["\r\n", "\r"], "\n", $entry['source'])) {
                throw new InvalidArgumentException("Row {$number} ({$id}) has a different default. Use a fresh export.");
            }
            $current = $saved[$id];
            if ($current['state'] === 'active' && $current['wording_mode'] === 'replace' && $current['addition'] === $text) {
                continue;
            }
            $changes[$id] = [
                'name' => $entry['label'], 'text' => $text, 'current' => $current['addition'],
                'revision' => $current['revision'], 'etag' => $this->store->etag($id, $current['revision']),
            ];
        }

        return $changes;
    }

    /** Revalidate the selected rows against their preview revisions before saving them together. */
    public function apply(string $csv, array $selected): array {
        $changes = $this->preview($csv);
        if ($selected === []) {
            throw new InvalidArgumentException('Select at least one prompt.');
        }
        foreach ($selected as $id => $etag) {
            if (!is_string($etag) || ($changes[$id]['etag'] ?? null) !== $etag) {
                throw new InvalidArgumentException('A selected prompt changed. Review the CSV again.');
            }
        }
        $rows = array_intersect_key($changes, $selected);
        $connection = Database::getEntityManager()->getConnection();

        return $connection->transactional(fn (): array => ['imported' => count($this->save($rows))]);
    }

    /** Only the same pack may update its previous revision. A manual edit or Clear breaks ownership. */
    public function autoImport(string $csv, string $filename): array {
        $connection = Database::getEntityManager()->getConnection();

        return $connection->transactional(function () use ($csv, $filename): array {
            $owners = ConfigSetting::findLockedValues([self::OWNERS])[self::OWNERS] ?? [];
            $changes = $this->preview($csv);
            $file = strtolower($filename);
            $rows = [];
            foreach ($changes as $id => $row) {
                if ($row['revision'] === 0 || ($owners[$id] ?? null) === [$file, $row['revision']]) {
                    $rows[$id] = $row;
                }
            }
            if ($rows !== []) {
                foreach ($this->save($rows) as $id => $revision) {
                    $owners[$id] = [$file, $revision];
                }
                ConfigSetting::saveValue(self::OWNERS, $owners);
            }

            return ['imported' => count($rows), 'protected' => count($changes) - count($rows)];
        });
    }

    /** Use a stable lock order and roll the caller's transaction back on a concurrent edit. */
    private function save(array $rows): array {
        ksort($rows);
        $written = [];
        foreach ($rows as $id => $row) {
            $revision = $this->store->save($id, $row['text'], $row['revision']);
            if ($revision === null) {
                throw new InvalidArgumentException('A prompt changed during import. Review the CSV again.');
            }
            $written[$id] = $revision;
        }

        return $written;
    }
}
