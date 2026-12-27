<?php

/**
 * Synchronises and imports loose CSV and JSON content files placed in Data/CHIM/ by game mods.
 *
 * Mirrors CHIM 3's automatic Data/CHIM/ CSV drop-folder workflow while reusing CHIM 4's validated
 * importers and protecting user manual edits. Each imported file's SHA-256 hash is recorded per
 * database so unchanged files are never re-uploaded, while a fresh database or an updated file is
 * imported automatically on the next connection.
 */
declare(strict_types=1);

namespace Chim\Managers\AutoImport;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\GesturePack;
use Chim\Core\Entities\System\ItemDescriptionAdmin;
use Chim\Core\Entities\System\NpcBiographyTemplate;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Managers\OghmaManager\DynamicOghmaAdmin;
use Chim\Managers\PromptManager\PromptCsv;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;

final class AutoImportService
{
    public const HASH_SETTING_KEY = 'internal.auto_import.hashes';
    public const MAX_SYNC_BYTES = 65536;
    public const MAX_FILES = 128;
    public const MAX_FILE_BYTES = 4194304;
    private const MAX_STORED_HASHES = 512;
    private const HASH_PATTERN = '/\A[0-9a-f]{64}\z/';
    private const FILENAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._() -]{0,199}\.(?:csv|json)\z/i';

    // Filename suffixes accepted for each kind, matched without case.
    private const KIND_SUFFIXES = [
        'descriptions' => ['_descriptions.csv', '_descriptions.json'],
        'gestures' => ['_gestures.csv'],
        'prompts' => ['_prompts.csv'],
        'biographies' => ['_bios.csv', '_bios.json'],
        'oghma' => ['_oghma.csv', '_oghma.json'],
        'dynamic_oghma' => ['_dynamicoghma.json'],
    ];

    // Biography CSV columns in CHIM 3 / CHIM 4 batch upload order.
    private const BIO_COLUMNS = [
        'npc_name', 'core', 'oghma_knowledge_tags', 'npc_static_bio', 'personality',
        'appearance', 'sentiments', 'occupation', 'skills', 'speechstyle', 'goals',
        'voiceid', 'gender', 'race', 'refid',
    ];

    /**
     * Compares the game's scanned Data/CHIM/ files against already-imported hashes and returns which files to upload.
     *
     * @param array<string, mixed> $request Decoded JSON body with a "files" list.
     * @return array{type: string, need: list<string>, skipped: list<string>}
     */
    public function sync(array $request): array
    {
        $files = $request['files'] ?? null;
        if (!is_array($files) || !array_is_list($files) || count($files) > self::MAX_FILES) {
            throw new AutoImportException(400, 'bad_request', 'Give a "files" list of at most ' . self::MAX_FILES . ' entries.');
        }

        $stored = $this->readStoredHashes();
        $needByKind = [];
        $skipped = [];
        $seen = [];

        foreach ($files as $entry) {
            if (!is_array($entry)) {
                throw new AutoImportException(400, 'bad_request', 'Each file entry must be an object.');
            }
            $filename = $entry['filename'] ?? null;
            $kind = $entry['kind'] ?? null;
            $sha256 = $entry['sha256'] ?? null;
            $size = $entry['size'] ?? null;
            if (!is_string($filename) || !is_string($kind) || !is_string($sha256) || !is_int($size)) {
                throw new AutoImportException(400, 'bad_request', 'Each file entry needs filename, kind, sha256 and integer size.');
            }
            $this->validateDescriptor($kind, $filename, $sha256);
            if ($size < 1 || $size > self::MAX_FILE_BYTES) {
                throw new AutoImportException(400, 'bad_request', "File '{$filename}' exceeds the 4 MiB auto-import limit.");
            }
            $key = strtolower($filename);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if (($stored[$key] ?? null) === $sha256) {
                $skipped[] = $filename;
            } else {
                $needByKind[$kind][] = $filename;
            }
        }

        // Order Oghma lore ahead of Dynamic Oghma rules so new topics exist before rules reference them.
        $need = [];
        foreach (['oghma', 'dynamic_oghma', 'descriptions', 'biographies', 'gestures', 'prompts'] as $kind) {
            $batch = $needByKind[$kind] ?? [];
            sort($batch, SORT_STRING | SORT_FLAG_CASE);
            array_push($need, ...$batch);
        }

        return [
            'type' => 'imports.synced',
            'need' => $need,
            'skipped' => $skipped,
        ];
    }

    /**
     * Verifies and imports one uploaded Data/CHIM/ file, recording its hash once applied.
     *
     * @return array<string, mixed>
     */
    public function upload(string $kind, string $filename, string $sha256, string $bytes): array
    {
        $this->validateDescriptor($kind, $filename, $sha256);
        if ($bytes === '' || strlen($bytes) > self::MAX_FILE_BYTES) {
            throw new AutoImportException(413, 'too_large', 'Import files must be between 1 byte and 4 MiB.');
        }
        if (!hash_equals($sha256, hash('sha256', $bytes))) {
            throw new AutoImportException(422, 'hash_mismatch', "Uploaded bytes for '{$filename}' do not match sha256.");
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $isJson = str_ends_with(strtolower($filename), '.json');

        try {
            $result = match ($kind) {
                'descriptions' => $this->importDescriptions($bytes, $isJson),
                'gestures' => $this->importGestures($bytes),
                'prompts' => (new PromptCsv())->autoImport($bytes, $filename),
                'biographies' => $this->importBiographies($bytes, $isJson),
                'oghma' => $this->importOghma($bytes, $isJson, $filename, $now),
                'dynamic_oghma' => $this->importDynamicOghma($bytes),
            };
        } catch (AutoImportException $exception) {
            throw $exception;
        } catch (EditError $exception) {
            throw new AutoImportException($exception->status, 'import_refused', $exception->getMessage());
        } catch (InvalidArgumentException|JsonException $exception) {
            throw new AutoImportException(400, 'invalid_file', $exception->getMessage());
        }

        $status = ($result['deferred'] ?? false) === true ? 'deferred' : 'imported';
        unset($result['deferred']);

        if ($status === 'imported') {
            $this->recordHash($filename, $sha256);
        }

        return [
            'type' => 'imports.uploaded',
            'filename' => $filename,
            'kind' => $kind,
            'status' => $status,
            'summary' => $result,
        ];
    }

    /**
     * Checks that kind, filename, suffix and SHA-256 are well formed.
     */
    private function validateDescriptor(string $kind, string $filename, string $sha256): void
    {
        if (!isset(self::KIND_SUFFIXES[$kind])) {
            throw new AutoImportException(400, 'bad_request', "Unknown import kind '{$kind}'.");
        }
        if (preg_match(self::FILENAME_PATTERN, $filename) !== 1 || str_contains($filename, '..')) {
            throw new AutoImportException(400, 'bad_request', 'Filename must be a plain .csv or .json name.');
        }
        $lower = strtolower($filename);
        $matched = false;
        foreach (self::KIND_SUFFIXES[$kind] as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            throw new AutoImportException(400, 'bad_request', "Filename '{$filename}' does not match kind '{$kind}'.");
        }
        if (preg_match(self::HASH_PATTERN, $sha256) !== 1) {
            throw new AutoImportException(400, 'bad_request', 'sha256 must be 64 lowercase hexadecimal characters.');
        }
    }

    /**
     * Imports item descriptions from CHIM 3/4 CSV or native chim-item-descriptions-1 JSON without replacing Manual edits.
     *
     * @return array<string, mixed>
     */
    private function importDescriptions(string $bytes, bool $isJson): array
    {
        $text = $this->decodeUtf8($bytes);
        if ($isJson) {
            $payload = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($payload) || ($payload['format'] ?? null) !== 'chim-item-descriptions-1' || !is_array($payload['rows'] ?? null)) {
                throw new InvalidArgumentException('Item description JSON must use format chim-item-descriptions-1.');
            }
            $rows = $payload['rows'];
        } else {
            $rows = $this->parseDescriptionsCsv($text);
        }

        // Preview and apply under replace_manual=false; retry once if a concurrent edit moved the preview digest.
        $body = ['format' => 'chim-item-descriptions-1', 'rows' => $rows, 'replace_manual' => false];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $preview = ItemDescriptionAdmin::transfer($body, false);
            try {
                $applied = ItemDescriptionAdmin::transfer($body + ['preview_digest' => $preview['preview_digest']], true);

                return [
                    'inserted' => (int) $applied['inserted'],
                    'updated' => (int) $applied['updated'],
                    'unchanged' => (int) $applied['unchanged'],
                    'protected' => (int) $applied['protected'],
                ];
            } catch (EditError $exception) {
                if ($exception->status !== 409 || $attempt === 1) {
                    throw $exception;
                }
            }
        }

        throw new AutoImportException(409, 'conflict', 'Item descriptions changed during import.');
    }

    /**
     * Parses a CHIM 3 or CHIM 4 item descriptions CSV into chim-item-descriptions-1 rows.
     *
     * @return list<array<string, string>>
     */
    private function parseDescriptionsCsv(string $text): array
    {
        $records = $this->readCsvRecords($text, ',');
        if ($records === []) {
            throw new InvalidArgumentException('Item description CSV is empty.');
        }
        $header = array_map(static fn (string $col): string => strtolower(trim($col)), array_shift($records));
        $usesFormId = in_array('form_id', $header, true);
        $usesBaseId = in_array('baseid', $header, true);
        $allowed = ['plugin', 'baseid', 'form_id', 'name', 'description', 'tags'];
        if (!in_array('plugin', $header, true) || $usesFormId === $usesBaseId
            || count(array_unique($header)) !== count($header)
            || array_diff($header, $allowed) !== []) {
            throw new InvalidArgumentException('Item description CSV needs plugin and baseid (or form_id), plus optional name, description and tags.');
        }

        $rows = [];
        foreach ($records as $index => $record) {
            if ($record === [''] || array_filter($record, static fn (string $v): bool => trim($v) !== '') === []) {
                continue;
            }
            if (count($record) !== count($header)) {
                throw new InvalidArgumentException('Item description CSV row ' . ($index + 2) . ' does not match the header.');
            }
            $item = array_combine($header, $record);
            $plugin = trim($item['plugin']);
            $idField = $usesFormId ? 'form_id' : 'baseid';
            $baseId = $this->normalizeLocalFormId($item[$idField], $index + 2);
            $row = ['plugin' => $plugin, 'baseid' => $baseId];
            if (array_key_exists('name', $item) && (!$usesFormId || trim($item['name']) !== '')) {
                $row['name'] = $item['name'];
            }
            if (array_key_exists('description', $item)) {
                $row['description'] = $item['description'];
            }
            if (array_key_exists('tags', $item) && (!$usesFormId || trim($item['tags']) !== '')) {
                $row['tags'] = $item['tags'];
            }
            $rows[strtolower($plugin) . '|' . $baseId] = $row;
        }
        if ($rows === []) {
            throw new InvalidArgumentException('Item description CSV has no data rows.');
        }

        return array_values($rows);
    }

    /**
     * Normalises CHIM 3 (XX / FEXXX / 0x) and CHIM 4 local FormID strings into eight uppercase hex digits starting with 00.
     */
    private function normalizeLocalFormId(string $raw, int $lineNumber): string
    {
        $id = strtoupper(trim($raw));
        if (str_starts_with($id, '0X')) {
            $id = substr($id, 2);
        }
        if (preg_match('/\AXX([0-9A-F]{6})\z/', $id, $match) === 1) {
            $id = '00' . $match[1];
        } elseif (preg_match('/\AFEXXX([0-9A-F]{3})\z/', $id, $match) === 1) {
            $id = '00000' . $match[1];
        } elseif (preg_match('/\A[0-9A-F]{1,6}\z/', $id) === 1) {
            $id = str_pad($id, 8, '0', STR_PAD_LEFT);
        }
        if (preg_match('/\A00[0-9A-F]{6}\z/', $id) !== 1 || $id === '00000000') {
            throw new InvalidArgumentException("Item description CSV row {$lineNumber} needs a valid local FormID.");
        }

        return $id;
    }

    /**
     * Imports one animation pack CSV through GesturePack, keeping existing user enabled switches.
     *
     * @return array<string, mixed>
     */
    private function importGestures(string $bytes): array
    {
        $text = $this->decodeUtf8($bytes);
        $result = GesturePack::transfer(['action' => 'import', 'value' => $text]);

        return ['imported' => (int) ($result['count'] ?? 0)];
    }

    /**
     * Imports NPC biography templates from CHIM 3/4 CSV or native chim-npc-biography-templates-1 JSON.
     *
     * @return array<string, mixed>
     */
    private function importBiographies(string $bytes, bool $isJson): array
    {
        $text = $this->decodeTextFlexible($bytes);
        if ($isJson) {
            $payload = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($payload) || ($payload['format'] ?? null) !== NpcBiographyTemplate::TRANSFER_FORMAT
                || !is_array($payload['items'] ?? null)) {
                throw new InvalidArgumentException('Biography JSON must use format ' . NpcBiographyTemplate::TRANSFER_FORMAT . '.');
            }
            $items = $payload['items'];
        } else {
            $items = $this->parseBiographiesCsv($text);
        }

        return NpcBiographyTemplate::importAuto($items);
    }

    /**
     * Parses a CHIM 3 or CHIM 4 biography CSV into unbound, disabled template documents matching the web uploader.
     *
     * @return list<array<string, mixed>>
     */
    private function parseBiographiesCsv(string $text): array
    {
        // Try comma, semicolon and tab delimiters to match the web biography uploader.
        $bestRows = [];
        foreach ([',', ';', "\t"] as $delimiter) {
            $rows = $this->readCsvRecords($text, $delimiter);
            if ($rows !== [] && count($rows[0]) >= 2 && count($rows[0]) <= 16 && count($rows[0]) > count($bestRows[0] ?? [])) {
                $bestRows = $rows;
            }
        }
        if ($bestRows === []) {
            throw new InvalidArgumentException('Biography CSV needs at least npc_name and core columns.');
        }

        $firstRowLower = array_map(static fn (string $v): string => strtolower(trim($v)), $bestRows[0]);
        $hasHeader = in_array('npc_name', $firstRowLower, true);
        if ($hasHeader) {
            $names = $firstRowLower;
            array_shift($bestRows);
            $allowed = [...self::BIO_COLUMNS, 'relationships', 'tts_filter_preset'];
            if (count(array_unique($names)) !== count($names) || array_diff($names, $allowed) !== []) {
                throw new InvalidArgumentException('Biography CSV has an unknown or repeated column.');
            }
        } else {
            // Without a header, column 7 is CHIM sentiments JSON if any row starts it with '{', else legacy relationships.
            $hasSentimentJson = false;
            foreach ($bestRows as $row) {
                if (str_starts_with(trim((string) ($row[6] ?? '')), '{')) {
                    $hasSentimentJson = true;
                    break;
                }
            }
            $names = $hasSentimentJson
                ? [...self::BIO_COLUMNS, 'tts_filter_preset']
                : [...array_map(static fn (string $c): string => $c === 'sentiments' ? 'relationships' : $c, self::BIO_COLUMNS), 'tts_filter_preset'];
        }

        $items = [];
        $seen = [];
        foreach ($bestRows as $index => $row) {
            if ($row === [''] || array_filter($row, static fn (string $v): bool => trim($v) !== '') === []) {
                continue;
            }
            if (($hasHeader && count($row) !== count($names)) || count($row) < 2 || count($row) > count($names)) {
                throw new InvalidArgumentException('Biography CSV row ' . ($index + 1) . ' has an invalid column count.');
            }
            $source = [];
            foreach ($row as $colIndex => $value) {
                $source[$names[$colIndex]] = $value;
            }
            $name = trim((string) ($source['npc_name'] ?? ''));
            if ($name === '' || isset($seen[mb_strtolower($name)])) {
                continue;
            }
            $seen[mb_strtolower($name)] = true;

            $fields = [];
            foreach ($source as $key => $value) {
                if ($key === 'npc_name' || $key === 'relationships') {
                    continue;
                }
                $fields[$key] = $value === '' ? null : $value;
            }
            if (isset($fields['goals']) && is_string($fields['goals'])) {
                $goalsText = $fields['goals'];
                if (str_starts_with($goalsText, '* ')) {
                    $parts = preg_split('/\r?\n(?=\* )/', $goalsText) ?: [];
                    $goalTexts = array_map(static fn (string $line): string => substr($line, 2), $parts);
                } elseif (preg_match('/[\r\n]/', $goalsText) !== 1) {
                    $goalTexts = [$goalsText];
                } else {
                    $goalTexts = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $goalsText) ?: [])));
                }
                $fields['goals'] = array_map(static fn (string $goalText): array => [
                    'id' => 'goal-' . bin2hex(random_bytes(16)),
                    'text' => $goalText,
                    'status' => 'active',
                ], $goalTexts);
            }
            $items[] = [
                'name' => $name,
                'target' => null,
                'fields' => $fields,
                'enabled' => false,
            ];
        }
        if ($items === []) {
            throw new InvalidArgumentException('Biography CSV has no biography rows.');
        }

        return $items;
    }

    /**
     * Imports static Oghma articles from CHIM 3/4 CSV or CHIM 4 JSON, deferring until the base catalog is loaded.
     *
     * @return array<string, mixed>
     */
    private function importOghma(string $bytes, bool $isJson, string $filename, DateTimeImmutable $now): array
    {
        $text = $this->decodeUtf8($bytes);
        if ($isJson) {
            $payload = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
            $rawRows = is_array($payload) && array_is_list($payload) ? $payload : ($payload['rows'] ?? $payload['articles'] ?? null);
            if (!is_array($rawRows) || !array_is_list($rawRows) || $rawRows === []) {
                throw new InvalidArgumentException('Oghma JSON must hold a non-empty list of rows or articles.');
            }
            $articles = array_map($this->normalizeOghmaRow(...), $rawRows);
        } else {
            $articles = $this->parseOghmaCsv($text);
        }

        return OghmaCustom::importAutoRows($articles, $filename, $now);
    }

    /**
     * Parses a CHIM 3 or CHIM 4 Oghma CSV into OghmaCustom article entries.
     *
     * @return list<array<string, mixed>>
     */
    private function parseOghmaCsv(string $text): array
    {
        $records = $this->readCsvRecords($text, ',');
        if ($records === []) {
            throw new InvalidArgumentException('Oghma CSV is empty.');
        }
        $header = array_map(static fn (string $col): string => strtolower(trim($col)), array_shift($records));
        if (!in_array('topic', $header, true)) {
            throw new InvalidArgumentException('Oghma CSV needs a topic column.');
        }
        $articles = [];
        foreach ($records as $index => $record) {
            if ($record === [''] || array_filter($record, static fn (string $v): bool => trim($v) !== '') === []) {
                continue;
            }
            if (count($record) !== count($header)) {
                throw new InvalidArgumentException('Oghma CSV row ' . ($index + 2) . ' does not match the header.');
            }
            $articles[] = $this->normalizeOghmaRow(array_combine($header, $record));
        }
        if ($articles === []) {
            throw new InvalidArgumentException('Oghma CSV has no data rows.');
        }

        return $articles;
    }

    /**
     * Maps both CHIM 3 column names (topic_desc, knowledge_class) and CHIM 4 names to OghmaCustom fields.
     *
     * @param mixed $row
     * @return array<string, mixed>
     */
    private function normalizeOghmaRow(mixed $row): array
    {
        if (!is_array($row)) {
            throw new InvalidArgumentException('Each Oghma entry must be an object.');
        }
        $basicText = $row['basic_text'] ?? $row['topic_desc_basic'] ?? null;
        $basicTags = $row['basic_tags'] ?? $row['knowledge_class_basic'] ?? null;
        $advancedText = $row['advanced_text'] ?? $row['topic_desc'] ?? null;
        $advancedTags = $row['advanced_tags'] ?? $row['knowledge_class'] ?? null;

        return [
            'topic' => $row['topic'] ?? null,
            'basic_text' => is_string($basicText) && trim($basicText) !== '' ? $basicText : null,
            'basic_tags' => is_string($basicTags) && trim($basicTags) !== '' ? $basicTags : null,
            'advanced_text' => is_string($advancedText) && trim($advancedText) !== '' ? $advancedText : null,
            'advanced_tags' => is_string($advancedTags) && trim($advancedTags) !== '' ? $advancedTags : null,
        ];
    }

    /**
     * Imports CHIM 4 Dynamic Oghma rules JSON without overwriting user Manual rules.
     *
     * @return array<string, mixed>
     */
    private function importDynamicOghma(string $bytes): array
    {
        if (OghmaCatalogState::current()?->getCatalogVersion() === null) {
            return ['deferred' => true, 'added' => 0, 'replaced' => 0, 'kept' => 0];
        }
        $text = $this->decodeUtf8($bytes);
        $decoded = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
        $report = DynamicOghmaAdmin::import($decoded, false, false);

        return [
            'added' => count($report['added']),
            'replaced' => count($report['replaced']),
            'overrides' => count($report['overrides']),
            'kept' => count($report['kept']),
            'reapplied' => (int) ($report['reapplied'] ?? 0),
        ];
    }

    /**
     * Reads UTF-8 text and strips an optional UTF-8 BOM, rejecting invalid UTF-8 or NUL bytes.
     */
    private function decodeUtf8(string $bytes): string
    {
        if (!mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
            throw new InvalidArgumentException('Import files must be valid UTF-8 without NUL characters.');
        }

        return preg_replace('/\A\xEF\xBB\xBF/', '', $bytes) ?? $bytes;
    }

    /**
     * Reads UTF-8, UTF-16 or Windows-1252 biography files cleanly, matching the web biography uploader.
     */
    private function decodeTextFlexible(string $bytes): string
    {
        if (str_starts_with($bytes, "\xFF\xFE")) {
            $text = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($bytes, "\xFE\xFF")) {
            $text = mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        } elseif (mb_check_encoding($bytes, 'UTF-8')) {
            $text = preg_replace('/\A\xEF\xBB\xBF/', '', $bytes) ?? $bytes;
        } else {
            $text = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        if (!is_string($text) || str_contains($text, "\0")) {
            throw new InvalidArgumentException('Biography file contains invalid characters.');
        }

        return $text;
    }

    /**
     * Parses RFC 4180 CSV text into rows using PHP's memory stream so multiline quoted fields stay intact.
     *
     * @return list<list<string>>
     */
    private function readCsvRecords(string $text, string $delimiter): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new AutoImportException(500, 'server_error', 'Unable to open CSV parser buffer.');
        }
        try {
            fwrite($stream, $text);
            rewind($stream);
            $rows = [];
            while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                $rows[] = array_map(static fn (?string $cell): string => $cell ?? '', $row);
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Reads the map of already-imported lowercase filename => SHA-256 hash from core_config_setting.
     *
     * @return array<string, string>
     */
    private function readStoredHashes(): array
    {
        $value = ConfigSetting::readValues([self::HASH_SETTING_KEY])[self::HASH_SETTING_KEY] ?? null;
        if (!is_array($value)) {
            return [];
        }
        $hashes = [];
        foreach ($value as $name => $hash) {
            if (is_string($name) && is_string($hash) && preg_match(self::HASH_PATTERN, $hash) === 1) {
                $hashes[strtolower($name)] = $hash;
            }
        }

        return $hashes;
    }

    /**
     * Records a successfully imported filename and SHA-256 hash in core_config_setting.
     */
    private function recordHash(string $filename, string $sha256): void
    {
        $hashes = $this->readStoredHashes();
        $key = strtolower($filename);
        unset($hashes[$key]);
        $hashes[$key] = $sha256;
        while (count($hashes) > self::MAX_STORED_HASHES) {
            array_shift($hashes);
        }
        ConfigSetting::saveValue(self::HASH_SETTING_KEY, $hashes);
    }
}
