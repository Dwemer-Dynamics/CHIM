<?php

/** Exposes reviewed native authored transfers and portable recovery without replacing supplied Oghma content. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\OghmaCatalogStateDAO;
use Chim\Core\DbManager\Dao\OghmaCustomDAO;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Managers\OghmaManager\OghmaImporter;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

final class OghmaCustomTransfer
{
    public const MAX_DOCUMENT_BYTES = 16777216;
    public const MAX_BODY_BYTES = 34603008;

    /** Returns every authored row in a native JSON string, retaining 64-bit provenance numbers across browsers. */
    public static function export(): array
    {
        return OghmaCatalogStateDAO::withLock(static function (): array {
            $document = self::snapshot(new DateTimeImmutable('now', new DateTimeZone('UTC')));
            return ['document' => self::encode($document), 'rows' => count($document['rows'])];
        });
    }

    /** Uses native dry-run validation for both review and apply; conflicts never overwrite existing additions. */
    public static function import(array $body, bool $apply): array
    {
        self::fields($body, $apply ? ['document', 'preview_digest'] : ['document']);
        $raw = $body['document'] ?? null;
        $document = self::readDocument($raw);
        self::digestInput($body, $apply);
        try {
            return OghmaCatalogStateDAO::withLock(static function () use ($body, $document, $raw, $apply): array {
                $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                $saved = self::snapshot($now);
                $plan = OghmaImporter::importCustom($raw, $now, true);
                $rows = [];
                foreach ($plan['rows'] as $index => $row) {
                    foreach (['created_at', 'updated_at'] as $field) {
                        $row[$field] = $row[$field]->format('Y-m-d\TH:i:s.uP');
                    }
                    $rows[] = array_replace($document['rows'][$index], $row);
                }
                $normalized = [...$document, 'rows' => $rows];
                $encoded = self::encode($normalized);
                $known = array_column($saved['rows'], null, 'topic');
                $merged = $known;
                foreach ($rows as $row) {
                    if (!isset($merged[$row['topic']])) {
                        // Reserve a full checksum too, so the resulting complete native export still fits.
                        $merged[$row['topic']] = [...$row, 'factory_row_sha256' => str_repeat('0', 64)];
                    }
                }
                self::encode([...$saved, 'rows' => array_values($merged)]);
                // Missing timestamps are now frozen into the reviewed document, not regenerated during apply.
                $digest = self::revision(['import', $encoded], $saved);
                self::requireDigest($body, $digest, $apply);
                if ($apply) {
                    $result = OghmaImporter::importCustom($encoded, $now);
                    return ['applied' => true, 'preview_digest' => $digest, ...$result];
                }
                return ['applied' => false, 'preview_digest' => $digest, 'document' => $encoded,
                    'inserted' => $plan['inserted'], 'unchanged' => $plan['unchanged'],
                    'catalog_version' => $saved['catalog_version'], 'backup' => self::encode($saved),
                    'items' => array_map(static function (array $row) use ($known): array {
                        $item = self::reviewRow($row);
                        return ['action' => isset($known[$row['topic']]) ? 'unchanged' : 'insert',
                            'current_timestamps' => isset($known[$row['topic']]) ? array_intersect_key($known[$row['topic']], array_flip(['created_at', 'updated_at'])) : null, ...$item];
                    }, $rows)];
            });
        } catch (DomainException $exception) {
            throw EditError::conflict(str_starts_with($exception->getMessage(), OghmaCustom::CONFLICT)
                ? $exception->getMessage() : 'Authored import conflicts with saved rows, kinds or capacity. Nothing was imported.');
        } catch (RuntimeException $exception) {
            if (str_starts_with($exception->getMessage(), OghmaCatalogState::NOT_IMPORTED)) {
                throw EditError::conflict('Import the native Oghma catalog before importing authored additions.');
            }
            throw $exception;
        }
    }

    /** Reviews and removes one or every authored row, returning a native backup for explicit re-import. */
    public static function remove(array $body, bool $apply): array
    {
        self::fields($body, $apply ? ['operation', 'topic', 'preview_digest'] : ['operation', 'topic']);
        $operation = $body['operation'] ?? null;
        if (!in_array($operation, ['one', 'all'], true) || ($operation === 'all' && array_key_exists('topic', $body))) {
            throw new InvalidArgumentException('Removal needs operation one with an exact topic, or all without a topic.');
        }
        $topic = $operation === 'one' ? OghmaValues::validateTopic($body['topic'] ?? null) : null;
        self::digestInput($body, $apply);
        return OghmaCatalogStateDAO::withLock(static function () use ($body, $operation, $topic, $apply): array {
            $saved = self::snapshot(new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $rows = array_values(array_filter($saved['rows'], static fn (array $row): bool => $operation === 'all' || $row['topic'] === $topic));
            if ($rows === []) {
                throw $operation === 'one' ? EditError::notFound('No authored row exists for this topic.') : EditError::conflict('There are no authored rows to remove.');
            }
            $digest = self::revision(['remove', $operation, $topic], $saved);
            self::requireDigest($body, $digest, $apply);
            $backup = self::encode([...$saved, 'rows' => $rows]);
            // Refuse removal unless this exact backup is currently valid for native recovery.
            try {
                OghmaImporter::importCustom($backup, new DateTimeImmutable('now', new DateTimeZone('UTC')), true);
            } catch (DomainException|InvalidArgumentException) {
                throw EditError::conflict('These authored rows need manual recovery review. Nothing was removed.');
            } catch (RuntimeException $exception) {
                if (str_starts_with($exception->getMessage(), OghmaCatalogState::NOT_IMPORTED)) {
                    throw EditError::conflict('Import the native catalog before reviewing recoverable authored removal.');
                }
                throw $exception;
            }
            if ($apply) {
                foreach ($rows as $row) {
                    OghmaCustom::remove($row['topic']);
                }
            }
            return ['applied' => $apply, 'preview_digest' => $digest, 'removed' => count($rows),
                'topics' => array_column($rows, 'topic'), 'backup' => $backup,
                ...($apply ? [] : ['items' => array_map(self::reviewRow(...), $rows)])];
        });
    }

    /** Supplies review fields without exposing provenance numbers to browser numeric conversion. */
    private static function reviewRow(array $row): array
    {
        $item = $row;
        $item['provenance_json'] = json_encode((object) $row['provenance'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        unset($item['provenance']);
        return $item;
    }

    /** Preflights complete native exports under the caller's Oghma lock; nothing is paged or truncated. */
    private static function snapshot(DateTimeImmutable $now): array
    {
        OghmaCustomDAO::checkTransfer(OghmaCustom::MAX_ROWS, self::MAX_DOCUMENT_BYTES);
        $document = OghmaImporter::exportCustom($now);
        self::readDocument(self::encode($document));
        return $document;
    }

    /** Binds all saved authored content and precise catalog state, excluding the export's changing generation time. */
    private static function revision(array $operation, array $saved): string
    {
        unset($saved['exported_at']);
        $catalog = OghmaCatalogState::status();
        $catalog['imported_at'] = OghmaCatalogState::current()?->getImportedAt()?->format('Y-m-d\TH:i:s.uP');
        ksort($catalog['custom_rows'], SORT_STRING);
        return hash('sha256', json_encode([$operation, $saved, $catalog], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Rejects unknown/lossy fields before the existing native row validator normalizes authored values. */
    private static function readDocument(mixed $raw): array
    {
        if (!is_string($raw) || strlen($raw) > self::MAX_DOCUMENT_BYTES) {
            throw new InvalidArgumentException('Supply a native JSON document string up to 16 MiB.');
        }
        $document = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if ($document !== json_decode($raw, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)) {
            throw new InvalidArgumentException('Native provenance integers must fit 64 bits; larger identifiers must be JSON strings.');
        }
        if (!is_array($document) || array_is_list($document)) {
            throw new InvalidArgumentException('The native document must be an object.');
        }
        $pending = [$document];
        while ($pending !== []) {
            foreach (array_pop($pending) as $key => $value) {
                if ((is_string($key) && str_contains($key, "\0")) || (is_string($value) && str_contains($value, "\0"))) {
                    throw new InvalidArgumentException('Authored Oghma documents cannot contain NUL characters.');
                }
                if (is_array($value)) {
                    $pending[] = $value;
                }
            }
        }
        self::fields($document, ['format', 'format_version', 'exported_at', 'catalog_version', 'rows']);
        if (($document['format'] ?? null) !== OghmaImporter::CUSTOM_FORMAT || ($document['format_version'] ?? null) !== 1
            || !isset($document['rows']) || !is_array($document['rows']) || !array_is_list($document['rows'])
            || count($document['rows']) > OghmaCustom::MAX_ROWS) {
            throw new InvalidArgumentException('Supply a chim-oghma-custom version 1 native document with at most 5000 rows.');
        }
        foreach ($document['rows'] as $index => $row) {
            if (!is_array($row) || array_is_list($row)) {
                throw new InvalidArgumentException('Native authored rows must be objects.');
            }
            self::fields($row, ['topic', 'kind', 'source', 'provenance', 'created_at', 'updated_at', 'factory_row_sha256',
                ...array_keys(OghmaCustom::AUTHORED_FIELDS), ...array_keys(OghmaCustom::RETIRED_RETRIEVAL_FIELDS)]);
            if (isset($row['factory_row_sha256']) && (!is_string($row['factory_row_sha256']) || preg_match('/\A[a-f0-9]{64}\z/', $row['factory_row_sha256']) !== 1)) {
                throw new InvalidArgumentException('Factory row checksum must be null or a SHA-256 string.');
            }
            $document['rows'][$index] = array_diff_key($row, OghmaCustom::RETIRED_RETRIEVAL_FIELDS);
        }
        return $document;
    }

    /** Encodes native numbers on the server so browsers can download/apply the document as opaque text. */
    private static function encode(array $document): string
    {
        foreach ($document['rows'] as &$row) {
            if (($row['provenance'] ?? null) === []) {
                $row['provenance'] = (object) [];
            }
        }
        unset($row);
        $raw = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($raw) > self::MAX_DOCUMENT_BYTES) {
            throw new InvalidArgumentException('Complete authored Oghma document exceeds 16 MiB; no partial result is available.');
        }
        return $raw;
    }

    /** Ensures apply cannot omit or invent a malformed review digest. */
    private static function digestInput(array $body, bool $apply): void
    {
        if ($apply && (!is_string($body['preview_digest'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $body['preview_digest']) !== 1)) {
            throw new InvalidArgumentException('Apply requires the reviewed preview_digest.');
        }
    }

    /** Rejects stale snapshots before any existing native writer is invoked. */
    private static function requireDigest(array $body, string $digest, bool $apply): void
    {
        if ($apply && !hash_equals($digest, $body['preview_digest'])) {
            throw EditError::conflict('The reviewed document, catalog or authored data changed. Preview again.');
        }
    }

    /** Refuses typos and unsupported operations rather than silently dropping intended metadata. */
    private static function fields(array $value, array $allowed): void
    {
        if (array_diff(array_keys($value), $allowed) !== []) {
            throw new InvalidArgumentException('Unknown authored Oghma transfer fields.');
        }
    }
}
