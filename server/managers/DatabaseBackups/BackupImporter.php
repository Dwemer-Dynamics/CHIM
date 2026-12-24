<?php

/**
 * Turns a completed upload into an "uploaded" backup after checking it.
 *
 * The file must be a .chim-backup archive this or another chim server made: exactly manifest.json and
 * database.dump, a format-1 manifest, a dump whose SHA-256 matches the manifest, a table of contents pg_restore can
 * read in full, the chim migration table, no schema other than public and the plugin schemas (plugin_<id>), no
 * extension outside a short list and none of the cluster-level object types a chim backup never holds. A backup from
 * a newer chim than this server is refused, because this server could not restore it. Nothing is restored here.
 *
 * These checks reject wrong and damaged files; they do not make a hostile archive safe. An uploaded dump is untrusted
 * input, so a restore must replay it as the application role, never as a superuser.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use Chim\Core\DbManager\ReleaseDatabase;
use InvalidArgumentException;
use RuntimeException;

final class BackupImporter
{
    public const ALLOWED_EXTENSIONS = ['plpgsql', 'vector'];

    private const FORBIDDEN_TYPES = [
        'EVENT TRIGGER', 'PUBLICATION', 'SUBSCRIPTION', 'FOREIGN DATA WRAPPER', 'SERVER', 'USER MAPPING',
        'PROCEDURAL LANGUAGE', 'LANGUAGE', 'ROLE', 'TABLESPACE',
    ];

    private const MANIFEST_MAX_BYTES = 65536;

    // The schema of each plugin (PluginSchemas::schemaOf()); chim-dbadmin accepts the same pattern.
    private const PLUGIN_SCHEMA = '/\Aplugin_[a-z][a-z0-9_]*\z/';

    public function __construct(private readonly BackupStore $store)
    {
    }

    /**
     * Checks and publishes one completed upload, and returns the new manifest. The upload is removed either way.
     *
     * @throws InvalidArgumentException When the file is not an acceptable chim backup; the message says why.
     * @throws BackupBusy When a backup is being made.
     */
    public function import(string $uploadId): array
    {
        $data = $this->store->completedUpload($uploadId);
        $lock = @fopen($this->store->directory() . '/.backup.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('The backup lock could not be opened.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new BackupBusy('Another backup is running.');
            }
            return $this->importLocked($data);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            $this->store->discardUpload($uploadId);
        }
    }

    private function importLocked(string $data): array
    {
        $id = BackupStore::newId('uploaded');
        $temporary = $this->store->createTemporary($id);
        try {
            BackupArchive::extract($data, $temporary);
            $source = $this->readSourceManifest($temporary . '/' . BackupStore::MANIFEST_FILE);
            $dump = $temporary . '/' . BackupStore::DUMP_FILE;
            $digest = hash_file('sha256', $dump);
            $bytes = filesize($dump);
            if ($digest === false || $bytes === false) {
                throw new RuntimeException('The uploaded dump could not be read back.');
            }
            if (!hash_equals($source['sha256'], $digest) || $source['bytes'] !== $bytes) {
                throw new InvalidArgumentException('The dump does not match its manifest: the file is damaged or was changed.');
            }
            try {
                $contents = PgTools::execute([PgTools::program('pg_restore'), '--list', $dump], 'pg_restore --list', null, true);
            } catch (RuntimeException) {
                throw new InvalidArgumentException('The dump inside the file cannot be read by pg_restore.');
            }
            self::checkContents($contents);
            if (!ReleaseDatabase::supportsBackup($source['migration_count'], $source['schema_version'])) {
                throw new InvalidArgumentException('This backup does not match a supported CHIM release. Check the server version.');
            }
            unlink($temporary . '/' . BackupStore::MANIFEST_FILE);
            $manifest = [
                'format' => BackupManifest::FORMAT,
                'id' => $id,
                'kind' => 'uploaded',
                'created_at' => $source['created_at'],
                'label' => BackupManifest::label($source['label']),
                'database' => $source['database'],
                'server_version' => $source['server_version'],
                'schema_version' => $source['schema_version'],
                'migration_count' => $source['migration_count'],
                'chim_build' => $source['chim_build'],
                'bytes' => $bytes,
                'sha256' => $digest,
                'verified' => true,
                'request_logs_included' => $source['request_logs_included'],
                'playthroughs' => $source['playthroughs'],
                'row_counts' => $source['row_counts'],
                'uploaded_at' => gmdate('Y-m-d\TH:i:s\Z'),
                'source_id' => $source['id'],
                'source_kind' => $source['kind'],
            ];
            PgTools::writeFile($temporary . '/' . BackupStore::MANIFEST_FILE, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $this->store->publish($temporary, $id);

            return $manifest;
        } catch (\Throwable $exception) {
            $this->store->discard($temporary);
            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readSourceManifest(string $file): array
    {
        $raw = (string) @file_get_contents($file, false, null, 0, self::MANIFEST_MAX_BYTES + 1);
        try {
            $manifest = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('The manifest in the file is not valid JSON.');
        }
        if (!is_array($manifest) || !is_string($manifest['id'] ?? null) || !BackupStore::isId($manifest['id'])
            || !BackupManifest::valid($manifest, $manifest['id'])) {
            throw new InvalidArgumentException('The manifest in the file is not a chim backup manifest this server understands.');
        }

        return $manifest;
    }

    /**
     * Checks pg_restore's table of contents for objects a chim backup never holds.
     */
    private static function checkContents(string $contents): void
    {
        $migrationTable = false;
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if ($line === '' || $line[0] === ';') {
                continue;
            }
            // "<id>; <tableoid> <oid> <TYPE ...> <schema|-> <name> <owner>"
            if (preg_match('/\A\d+; \d+ \d+ (.+)\z/', $line, $match) !== 1) {
                throw new InvalidArgumentException('The dump\'s table of contents could not be read.');
            }
            $entry = $match[1];
            foreach (self::FORBIDDEN_TYPES as $type) {
                if (str_starts_with($entry, $type . ' ')) {
                    throw new InvalidArgumentException('The dump holds a ' . strtolower($type) . ', which a chim backup never does.');
                }
            }
            // A downloaded pre-update backup is a whole-database dump: its CREATE DATABASE entry and leftover test
            // schemas are accepted here and left out when it is restored. Plugin schemas are restored.
            if (preg_match('/\ASCHEMA - (\S+)/', $entry, $schema) === 1 && $schema[1] !== 'public'
                && preg_match(self::PLUGIN_SCHEMA, $schema[1]) !== 1
                && preg_match('/\Achim_test_[a-z0-9_]+\z/', $schema[1]) !== 1) {
                throw new InvalidArgumentException('The dump holds the schema "' . $schema[1] . '"; a chim backup holds only public and plugin schemas.');
            }
            if (preg_match('/\AEXTENSION - (\S+)/', $entry, $extension) === 1 && !in_array($extension[1], self::ALLOWED_EXTENSIONS, true)) {
                throw new InvalidArgumentException('The dump needs the extension "' . $extension[1] . '", which chim does not use.');
            }
            if (str_starts_with($entry, 'TABLE public doctrine_migration_versions ')) {
                $migrationTable = true;
            }
        }
        if (!$migrationTable) {
            throw new InvalidArgumentException('The dump has no chim migration table, so it is not a chim database.');
        }
    }
}
