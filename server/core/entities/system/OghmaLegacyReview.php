<?php

/** Converts legacy Oghma files without writing data or guessing replacement semantics. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Managers\OghmaManager\OghmaImporter;
use DateTimeImmutable;
use DateTimeZone;
use ErrorException;
use InvalidArgumentException;

final class OghmaLegacyReview
{
    public const MAX_DOCUMENT_BYTES = 67108864;
    public const MAX_BODY_BYTES = 136314880;

    /** Returns complete opaque conversion documents; existing reviewed native import owns every subsequent write. */
    public static function convert(array $body): array
    {
        if (array_diff(array_keys($body), ['document', 'format']) !== []
            || !is_string($body['document'] ?? null) || strlen($body['document']) > self::MAX_DOCUMENT_BYTES
            || !in_array($body['format'] ?? null, ['json', 'csv'], true)) {
            throw new InvalidArgumentException('Supply format json or csv and a UTF-8 document string up to 64 MiB.');
        }
        $raw = $body['document'];
        if (!mb_check_encoding($raw, 'UTF-8') || str_contains($raw, "\0")) {
            throw new InvalidArgumentException('Files to convert must be UTF-8 without NUL characters.');
        }
        $raw = preg_replace('/\A\xEF\xBB\xBF/', '', $raw);
        $decoded = $body['format'] === 'csv' ? self::csvRows($raw) : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if ($body['format'] === 'json' && $decoded !== json_decode($raw, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)) {
            throw new InvalidArgumentException('Integers must fit 64 bits; larger identifiers must be JSON strings.');
        }
        $pending = [$decoded];
        while ($pending !== []) {
            $value = array_pop($pending);
            if (is_string($value) && str_contains($value, "\0")) {
                throw new InvalidArgumentException('Files to convert cannot contain NUL characters.');
            }
            if (is_array($value)) {
                foreach ($value as $key => $child) {
                    $pending[] = $key;
                    $pending[] = $child;
                }
            }
        }
        $rows = is_array($decoded) && !array_is_list($decoded) ? ($decoded['rows'] ?? null) : $decoded;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > 20000) {
            throw new InvalidArgumentException('Files to convert must contain a list of at most 20000 rows.');
        }
        unset($decoded, $raw, $body);
        $package = self::catalogOperation(static fn (): array => OghmaImporter::loadPackage(OghmaImporter::BUNDLED_PACKAGE));
        $factory = array_column($package['rows'], null, 'topic');
        $blocked = [];
        // Classify immutable metadata before the native sorter can report these edits as unchanged.
        foreach ($rows as $index => $row) {
            $topic = is_array($row) && is_string($row['topic'] ?? null) ? OghmaValues::canonicalTopic($row['topic']) : null;
            $article = $factory[$topic ?? ''] ?? null;
            $reasons = [];
            if ($article !== null) {
                foreach (['aliases' => 'aliases', 'retrieval_phrases' => 'retrieval_phrases', 'tags' => 'keywords', 'category' => 'category'] as $field => $column) {
                    if (array_key_exists($field, $row) && $row[$field] !== $article[$column]) {
                        $reasons[] = 'unsupported_metadata_' . $field;
                    }
                }
            }
            if ($reasons !== []) {
                $blocked[$index] = ['topic' => $topic, 'legacy' => $row, 'factory_row_sha256' => $article['row_sha256'], 'reasons' => $reasons];
            }
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // Keep all rows in native sorting so duplicate topics retain its all-duplicates review rule.
        $legacyJson = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        unset($rows, $factory);
        // CSV rows repeat their header keys, so a valid file can still grow past the native reader's limit.
        if (strlen($legacyJson) > OghmaImporter::MAX_LEGACY_BYTES) {
            throw new InvalidArgumentException('The converted rows are larger than 64 MiB. Split the file and convert each part. No data was written.');
        }
        $sorted = self::catalogOperation(static fn (): array => OghmaImporter::reviewLegacy($legacyJson, OghmaImporter::BUNDLED_PACKAGE, $now));
        unset($legacyJson);
        $blockedTopics = [];
        foreach ($blocked as $entry) {
            $blockedTopics[$entry['topic']] = array_values(array_unique([...($blockedTopics[$entry['topic']] ?? []), ...$entry['reasons']]));
        }
        $reviewTopics = [];
        foreach ($sorted['review']['rows'] as &$review) {
            if (isset($blockedTopics[$review['topic'] ?? ''])) {
                $review['reasons'] = array_values(array_unique([...$review['reasons'], ...$blockedTopics[$review['topic']]]));
                $reviewTopics[$review['topic']] = true;
            }
        }
        unset($review);
        $importedIndices = [];
        $sorted['import']['rows'] = array_values(array_filter($sorted['import']['rows'], static function (array $row) use ($blocked, &$importedIndices): bool {
            $index = $row['provenance']['legacy_row_index'];
            if (isset($blocked[$index])) {
                $importedIndices[$index] = true;
                return false;
            }
            return true;
        }));
        foreach ($blocked as $index => $entry) {
            if (isset($reviewTopics[$entry['topic']])) {
                continue;
            }
            if (!isset($importedIndices[$index])) {
                $sorted['summary']['unchanged']--;
            }
            $sorted['review']['rows'][] = $entry;
        }
        $sorted['summary']['additions'] = count($sorted['import']['rows']);
        $sorted['summary']['review'] = count($sorted['review']['rows']);
        $encode = static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $document = $encode($sorted['import']);
        return ['converted' => true, 'summary' => $sorted['summary'], 'catalog_version' => $package['catalog_version'],
            'document' => $document, 'review_document' => $encode($sorted['review']),
            'native_import_within_limits' => count($sorted['import']['rows']) <= OghmaCustom::MAX_ROWS && strlen($document) <= OghmaCustomTransfer::MAX_DOCUMENT_BYTES];
    }

    /** Turns fixed package failures into a safe response without filesystem paths or warning output. */
    private static function catalogOperation(callable $operation): array
    {
        set_error_handler(static function (int $severity): never {
            throw new ErrorException('Bundled Oghma package cannot be read.', 0, $severity);
        }, E_WARNING);
        try {
            return $operation();
        } catch (InvalidArgumentException|ErrorException) {
            throw new InvalidArgumentException('The bundled Oghma package or complete conversion failed validation. No data was written.');
        } finally {
            restore_error_handler();
        }
    }

    /** Reads explicit named CSV columns with quoted multiline fields; ambiguous or incomplete layouts are refused. */
    private static function csvRows(string $raw): array
    {
        // fgetcsv tolerates malformed quoting; reject it before interpreting any fields.
        $state = 0; // 0: field start, 1: unquoted, 2: quoted, 3: after closing quote.
        for ($index = 0, $length = strlen($raw); $index < $length; $index++) {
            $char = $raw[$index];
            if ($state === 2) {
                if ($char === '"') {
                    if (($raw[$index + 1] ?? null) === '"') {
                        $index++;
                    } else {
                        $state = 3;
                    }
                }
            } elseif ($char === ',' || $char === "\n" || $char === "\r") {
                $state = 0;
            } elseif ($char === '"' && $state === 0) {
                $state = 2;
            } elseif ($state === 3 || $char === '"') {
                throw new InvalidArgumentException('The CSV has malformed quoting.');
            } else {
                $state = 1;
            }
        }
        if ($state === 2) {
            throw new InvalidArgumentException('The CSV has an unclosed quoted field.');
        }
        $stream = fopen('php://temp/maxmemory:1048576', 'w+');
        if ($stream === false) {
            throw new InvalidArgumentException('The CSV could not be read.');
        }
        try {
            if (fwrite($stream, $raw) !== strlen($raw) || !rewind($stream)) {
                throw new InvalidArgumentException('The complete CSV could not be read.');
            }
            $header = fgetcsv($stream, 0, ',', '"', '');
            $required = ['topic', 'topic_desc', 'knowledge_class', 'topic_desc_basic', 'knowledge_class_basic'];
            $allowed = [...$required, 'aliases', 'tags', 'category', 'retrieval_phrases'];
            if (!is_array($header)) {
                throw new InvalidArgumentException('The CSV needs named column headers.');
            }
            $header = array_map(static fn (?string $field): string => strtolower(trim($field ?? '')), $header);
            if (count(array_unique($header)) !== count($header) || array_diff($required, $header) !== [] || array_diff($header, $allowed) !== []) {
                throw new InvalidArgumentException('The CSV needs unique supported column names and all five topic/text/knowledge columns. Positional or unknown columns are not guessed.');
            }
            $rows = [];
            while (($cells = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                if ($cells === [null]) {
                    continue;
                }
                if (count($cells) !== count($header) || count($rows) >= 20000) {
                    throw new InvalidArgumentException('The CSV must have at most 20000 complete rows matching its header.');
                }
                $rows[] = array_combine($header, $cells);
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }
}
