<?php

/**
 * The manifest.json written beside each database dump, format 1.
 *
 * It says what a backup holds without opening the dump: when and why it was made, the database and PostgreSQL server
 * version, the newest applied chim migration, the build stamp, the dump's size and SHA-256, the playthroughs and a few
 * row counts. A restore will compare schema_version with the running server before doing anything.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

final class BackupManifest
{
    public const FORMAT = 1;

    public const LABEL_MAX = 80;

    private const SHA256 = '/\A[0-9a-f]{64}\z/';

    /**
     * Checks a decoded manifest against the folder it was read from.
     */
    public static function valid(mixed $manifest, string $id): bool
    {
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ($manifest['id'] ?? null) !== $id) {
            return false;
        }
        if (!in_array($manifest['kind'] ?? null, BackupStore::KINDS, true) || !str_contains($id, '-' . $manifest['kind'] . '-')) {
            return false;
        }
        foreach (['created_at', 'label', 'database', 'schema_version', 'chim_build'] as $field) {
            if (!is_string($manifest[$field] ?? null)) {
                return false;
            }
        }
        foreach (['bytes', 'migration_count', 'server_version'] as $field) {
            if (!is_int($manifest[$field] ?? null) || $manifest[$field] < 0) {
                return false;
            }
        }

        return is_string($manifest['sha256'] ?? null) && preg_match(self::SHA256, $manifest['sha256']) === 1
            && ($manifest['verified'] ?? null) === true
            && is_bool($manifest['request_logs_included'] ?? null)
            && is_array($manifest['playthroughs'] ?? null) && is_array($manifest['row_counts'] ?? null);
    }

    /**
     * The fields the Control Panel shows. The checksum is included; nothing here names a file path.
     *
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    public static function publicFields(array $manifest): array
    {
        $playthroughs = [];
        foreach ($manifest['playthroughs'] as $playthrough) {
            if (is_array($playthrough) && is_string($playthrough['playthrough_id'] ?? null)) {
                $playthroughs[] = ['playthrough_id' => $playthrough['playthrough_id'], 'active' => ($playthrough['active'] ?? false) === true];
            }
        }
        $counts = [];
        foreach ($manifest['row_counts'] as $table => $count) {
            if (is_string($table) && is_int($count)) {
                $counts[$table] = $count;
            }
        }

        return [
            'kind' => $manifest['kind'],
            'created_at' => $manifest['created_at'],
            'label' => $manifest['label'],
            'schema_version' => $manifest['schema_version'],
            'migration_count' => $manifest['migration_count'],
            'chim_build' => $manifest['chim_build'],
            'bytes' => $manifest['bytes'],
            'sha256' => $manifest['sha256'],
            'request_logs_included' => $manifest['request_logs_included'],
            'playthroughs' => $playthroughs,
            'row_counts' => $counts,
            'uploaded_at' => is_string($manifest['uploaded_at'] ?? null) ? $manifest['uploaded_at'] : null,
            'source_kind' => is_string($manifest['source_kind'] ?? null) ? $manifest['source_kind'] : null,
        ];
    }

    /**
     * Normalizes a person's label: trimmed, one line, at most LABEL_MAX characters.
     *
     * @throws \InvalidArgumentException When it is not text or too long.
     */
    public static function label(mixed $value): string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            throw new \InvalidArgumentException('The label must be text.');
        }
        $label = trim((string) preg_replace(['/\s+/u', '/\p{Cc}/u'], [' ', ''], $value));
        if (mb_strlen($label) > self::LABEL_MAX) {
            throw new \InvalidArgumentException('The label can be at most ' . self::LABEL_MAX . ' characters.');
        }

        return $label;
    }
}
