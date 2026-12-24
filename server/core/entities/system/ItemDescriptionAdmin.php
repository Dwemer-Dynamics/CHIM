<?php

/** Validates description administration without changing catalog imports or runtime lookup rules. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ItemDescriptionAdminDAO;
use Chim\Core\DbManager\Editor\EditError;
use InvalidArgumentException;

final class ItemDescriptionAdmin
{
    public const MAX_TRANSFER_BYTES = 4194304;
    public const MAX_TRANSFER_ROWS = 10000;

    /** Reads a bounded combined catalog page; custom fields remain distinct from prompt fallback. */
    public static function page(array $query): array
    {
        self::fields($query, ['q', 'letter', 'scope', 'source', 'limit', 'offset', 'order']);
        $options = ['q' => '', 'letter' => '', 'scope' => 'all', 'source' => '', 'limit' => 50, 'offset' => 0];
        foreach ($options as $key => $default) {
            $value = $query[$key] ?? $default;
            if (array_key_exists($key, $query) && $query[$key] === null) {
                throw new InvalidArgumentException('Description filters cannot be null.');
            }
            if ($key === 'limit' || $key === 'offset') {
                if ((!is_string($value) && !is_int($value)) || filter_var($value, FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => $key === 'limit' ? 1 : 0, 'max_range' => $key === 'limit' ? 200 : 1000000]]) === false) {
                    throw new InvalidArgumentException('Description limit must be 1–200 and offset 0–1000000.');
                }
                $options[$key] = (int) $value;
            } else {
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 128 || str_contains($value, "\0")) {
                    throw new InvalidArgumentException('Description filters must be bounded UTF-8 text.');
                }
                $options[$key] = $value;
            }
        }
        if (!in_array($options['scope'], ['all', 'custom'], true) || preg_match('/\A(?:[A-Z])?\z/', $options['letter']) !== 1
            || !in_array($options['source'], ['', 'stock', 'custom', 'manual'], true)) {
            throw new InvalidArgumentException('Scope must be all or custom, source empty, stock, custom or manual, and letter empty or A–Z.');
        }
        $order = $query['order'] ?? 'asc';
        if (array_key_exists('order', $query) && $query['order'] === null) {
            throw new InvalidArgumentException('Description filters cannot be null.');
        }
        if (!is_string($order) || ($order !== 'asc' && $order !== 'desc')) {
            throw new InvalidArgumentException('order must be asc or desc.');
        }
        $options['order'] = $order;
        return ItemDescriptionAdminDAO::page($options);
    }

    /** Reads the exact supplied and authored values, with a revision for a subsequent edit. */
    public static function entry(array $key): array
    {
        self::fields($key, ['plugin', 'baseid']);
        return ItemDescriptionAdminDAO::entry(ItemDescription::canonicalKey($key['plugin'] ?? null, $key['baseid'] ?? null));
    }

    /** Saves or removes one authored override only if the reviewed row is unchanged. */
    public static function change(array $body, bool $remove): array
    {
        self::fields($body, $remove ? ['plugin', 'baseid', 'expected_revision'] : ['plugin', 'baseid', 'name', 'description', 'tags', 'expected_revision']);
        if (!array_key_exists('expected_revision', $body) || ($body['expected_revision'] !== null
            && (!is_string($body['expected_revision']) || preg_match('/\A[0-9a-f]{64}\z/', $body['expected_revision']) !== 1))) {
            throw new InvalidArgumentException('Supply the reviewed expected_revision, or null for a new override.');
        }
        $key = ItemDescription::canonicalKey($body['plugin'] ?? null, $body['baseid'] ?? null);
        $row = $remove ? $key : self::row($body);
        return ItemDescriptionAdminDAO::change($row, $body['expected_revision'], $remove);
    }

    /** Exports every authored row or refuses the entire export; no paging or silent truncation. */
    public static function export(): array
    {
        return ['format' => 'chim-item-descriptions-1', 'rows' => ItemDescriptionAdminDAO::export()];
    }

    /** Reviews a complete bounded import/reset, then applies exactly that snapshot under a write lock. */
    public static function transfer(array $body, bool $apply, bool $reset = false): array
    {
        self::fields($body, $reset ? ($apply ? ['preview_digest'] : [])
            : ($apply ? ['format', 'rows', 'replace_manual', 'preview_digest'] : ['format', 'rows', 'replace_manual']));
        // Descriptions you typed (Manual) are kept unless the upload explicitly says to replace them.
        $replaceManual = $body['replace_manual'] ?? false;
        if (!is_bool($replaceManual)) {
            throw new InvalidArgumentException('replace_manual must be true or false.');
        }
        $rows = [];
        if (!$reset) {
            if (($body['format'] ?? null) !== 'chim-item-descriptions-1' || !isset($body['rows'])
                || !is_array($body['rows']) || !array_is_list($body['rows']) || $body['rows'] === []
                || count($body['rows']) > self::MAX_TRANSFER_ROWS) {
                throw new InvalidArgumentException('Supply format chim-item-descriptions-1 and 1–10000 rows.');
            }
            foreach ($body['rows'] as $input) {
                if (!is_array($input)) {
                    throw new InvalidArgumentException('Each description row must be an object.');
                }
                self::fields($input, ['plugin', 'baseid', 'name', 'description', 'tags']);
                $row = self::row($input, true);
                $id = $row['plugin'] . '|' . $row['baseid'];
                if (isset($rows[$id])) {
                    throw new InvalidArgumentException('Duplicate canonical description key in import.');
                }
                $rows[$id] = $row;
            }
            ksort($rows, SORT_STRING);
            $rows = array_values($rows);
            if (strlen(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_TRANSFER_BYTES) {
                throw new InvalidArgumentException('Description transfer exceeds 4 MiB.');
            }
        }
        $digest = $apply ? ($body['preview_digest'] ?? null) : null;
        if ($apply && (!is_string($digest) || preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1)) {
            throw new InvalidArgumentException('Apply requires the reviewed preview_digest.');
        }
        return ItemDescriptionAdminDAO::transfer($rows, $apply, $reset, $digest, $replaceManual && !$reset);
    }

    /** Keeps null/blank and authored whitespace intact while refusing unsupported or oversized text. */
    private static function row(array $input, bool $partial = false): array
    {
        $row = ItemDescription::canonicalKey($input['plugin'] ?? null, $input['baseid'] ?? null);
        foreach (['name' => 255, 'description' => 4000] as $field => $maximum) {
            if ($partial && !array_key_exists($field, $input)) {
                continue;
            }
            if (!array_key_exists($field, $input)) {
                throw new InvalidArgumentException('Supply both name and description, each text or null.');
            }
            $value = $input[$field];
            if ($value !== null && (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
                || mb_strlen($value) > $maximum || str_contains($value, "\0"))) {
                throw new InvalidArgumentException("Description {$field} must be UTF-8 text up to {$maximum} characters, or null.");
            }
            $row[$field] = $value;
        }
        if (array_key_exists('tags', $input)) {
            $tags = $input['tags'];
            if (!is_string($tags) || strlen($tags) > 120 || !mb_check_encoding($tags, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $tags)) {
                throw new InvalidArgumentException('Item tags must be single-line UTF-8 text up to 120 bytes.');
            }
            $row['tags'] = $tags;
        }
        return $row;
    }

    /** Rejects misspelled or unrelated fields rather than silently ignoring an intended change. */
    private static function fields(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw EditError::invalid('Unknown description fields.');
        }
    }
}
