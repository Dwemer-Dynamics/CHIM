<?php

/** Persists named profile settings presets and applies them to one profile in a single guarded transaction. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Core\Entities\System\ProfileSettingsPreset;
use Chim\Managers\ConfigManager\ConfigManager;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class ProfileSettingsPresetDAO
{
    private const TABLE = 'core_profile_settings_preset';

    private static ?EntityManagerInterface $entityManager = null;

    /** Uses the single configured connection. */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Lists every preset by name, without snapshots. */
    public static function catalog(): array
    {
        $rows = self::connection()->fetchAllAssociative('SELECT id, name, revision, updated_at FROM ' . self::TABLE
            . ' ORDER BY name_key, id LIMIT ' . (ProfileSettingsPreset::MAX_PRESETS + 1));
        if (count($rows) > ProfileSettingsPreset::MAX_PRESETS) {
            throw EditError::conflict('More than 500 profile presets are stored. The list was not returned.');
        }
        return ['items' => array_map(self::item(...), $rows), 'total' => count($rows)];
    }

    /** Reads one preset with its stored snapshot. */
    public static function read(int $id): array
    {
        $row = self::connection()->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE id = ?', [$id]);
        if ($row === false) {
            throw EditError::notFound('Profile preset not found.');
        }
        return self::item($row) + ['snapshot' => self::decode($row['snapshot'])];
    }

    /** Captures the saved profile settings and inserts them under a new unique name. */
    public static function saveNew(string $name, string $nameKey, int $profileId, array $expected, ConfigManager $manager): array
    {
        return self::write(static function (Connection $connection) use ($name, $nameKey, $profileId, $expected, $manager): array {
            $snapshot = ProfileSettingsPreset::capture(self::lockProfile($connection, $profileId, false)['metadata'], $expected, $manager);
            if (self::nameTaken($connection, $nameKey)) {
                throw EditError::conflict('A preset with that name already exists. Select it and use Overwrite.');
            }
            return ['preset' => self::insert($connection, $name, $nameKey, $snapshot)];
        });
    }

    /** Replaces an unchanged preset's snapshot with the saved settings of one profile. */
    public static function overwrite(int $id, int $revision, int $profileId, array $expected, ConfigManager $manager): array
    {
        return self::write(static function (Connection $connection) use ($id, $revision, $profileId, $expected, $manager): array {
            $preset = self::lockPreset($connection, $id, $revision);
            $snapshot = ProfileSettingsPreset::capture(self::lockProfile($connection, $profileId, false)['metadata'], $expected, $manager);
            $connection->update(self::TABLE, [
                'snapshot' => self::encode($snapshot), 'revision' => $preset['revision'] + 1, 'updated_at' => self::now(),
            ], ['id' => $id, 'revision' => $preset['revision']], ['updated_at' => PreciseDateTimeType::NAME]);
            return ['preset' => self::item($connection->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE id = ?', [$id]))];
        });
    }

    /** Applies an unchanged preset to an unchanged profile, writing only its metadata. */
    public static function apply(int $id, int $revision, int $profileId, array $expected, ConfigManager $manager): array
    {
        $changed = false;
        $result = self::write(static function (Connection $connection) use ($id, $revision, $profileId, $expected, $manager, &$changed): array {
            // Apply only reads the preset, so a shared lock is enough to keep Overwrite out.
            $preset = self::lockPreset($connection, $id, $revision, false);
            $snapshot = ProfileSettingsPreset::normalizeSnapshot(self::decode($preset['snapshot']), $manager);
            $profile = self::lockProfile($connection, $profileId, true);
            // The guard checks the profile exactly as read, before the preset's values are written.
            ProfileSettingsPreset::capture($profile['metadata'], $expected, $manager, 'applying a preset');
            $plan = ProfileSettingsPreset::applyPlan($profile['metadata'], $snapshot);
            $changed = $plan['changed'];
            if ($changed) {
                self::writeSettings($connection, $profileId, $plan);
            }
            $managed = array_merge(array_keys($snapshot['settings']), $snapshot['inherit']);
            return [
                'preset_id' => $id, 'preset_name' => $preset['name'], 'profile_id' => $profileId, 'profile_name' => $profile['label'],
                'settings_updated' => count($managed), 'changed' => $changed,
                'kept' => array_values(array_diff(ProfileSettingsPreset::profileKeys($manager), $managed)),
            ];
        });
        if ($changed) {
            $managedProfile = self::$entityManager?->getUnitOfWork()->tryGetById(['id' => $profileId], AbstractProfile::class);
            if ($managedProfile !== false && $managedProfile !== null) {
                self::$entityManager->refresh($managedProfile);
            }
        }
        return $result;
    }

    /** Stores an imported snapshot under the first free "(Imported)" name. */
    public static function import(string $name, array $snapshot): array
    {
        return self::write(static function (Connection $connection) use ($name, $snapshot): array {
            $imported = ProfileSettingsPreset::importedName($name, static fn (string $key): bool => self::nameTaken($connection, $key));
            return ['preset' => self::insert($connection, $imported, ProfileSettingsPreset::nameKey($imported), $snapshot)];
        });
    }

    /** Runs one write in its own transaction and reports a concurrent same-name insert as a conflict. */
    private static function write(callable $write): array
    {
        $connection = self::connection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Profile preset writes need their own transaction.');
        }
        try {
            return $connection->transactional(static function (Connection $connection) use ($write): array {
                if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
                    $connection->executeStatement("SET LOCAL lock_timeout = '3s'");
                } else {
                    // SQLite: take the write lock first so the reads below see a stable store.
                    $connection->executeStatement('UPDATE core_profiles SET metadata = metadata WHERE 0 = 1');
                }
                return $write($connection);
            });
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('A preset with that name already exists. Select it and use Overwrite.');
        }
    }

    /** Locks one profile row and returns its label and checked metadata. */
    private static function lockProfile(Connection $connection, int $profileId, bool $forUpdate): array
    {
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ($forUpdate ? ' FOR UPDATE' : ' FOR SHARE') : '';
        $row = $connection->fetchAssociative('SELECT id, label, metadata, settings_role FROM core_profiles WHERE id = ?' . $lock, [$profileId]);
        if ($row === false) {
            throw EditError::notFound('Profile not found.');
        }
        // Presets save and apply ordinary profiles only; the NPC defaults profile is edited one setting at a time.
        if ($row['settings_role'] !== null) {
            throw EditError::conflict('Presets cannot be saved from or applied to the NPC defaults profile. Nothing was changed.');
        }
        $metadata = is_string($row['metadata']) ? json_decode($row['metadata'], true, 64, JSON_THROW_ON_ERROR) : $row['metadata'];
        return ['label' => $row['label'], 'metadata' => ProfileSettingsPreset::checkMetadata($metadata)];
    }

    /**
     * Rewrites only the planned entries of a locked profile's settings object in the database, so other metadata
     * keeps its stored JSON exactly: empty and numeric-key objects, unknown settings and large numbers included.
     *
     * @param array{remove: list<string>, write: array<string, mixed>, empty: bool} $plan
     */
    private static function writeSettings(Connection $connection, int $profileId, array $plan): void
    {
        $field = ConfigManager::OVERRIDES_FIELD;
        $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
        if ($plan['empty']) {
            $connection->executeStatement($postgres ? 'UPDATE core_profiles SET metadata = metadata - CAST(? AS text) WHERE id = ?'
                : 'UPDATE core_profiles SET metadata = json_remove(metadata, ?) WHERE id = ?', [$postgres ? $field : self::path($field), $profileId]);
            return;
        }
        $encode = static fn (mixed $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
        if ($postgres) {
            $name = $connection->quote($field);
            $connection->executeStatement("UPDATE core_profiles SET metadata = jsonb_set("
                . "CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END, ARRAY[{$name}], "
                . "(CASE WHEN jsonb_typeof(metadata -> {$name}) = 'object' THEN metadata -> {$name} ELSE '{}'::jsonb END"
                . " - ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb)))) || CAST(? AS jsonb)) WHERE id = ?",
                [$encode($plan['remove']), $encode((object) $plan['write']), $profileId]);
            return;
        }
        $base = "CASE WHEN json_type(metadata) = 'object' THEN metadata ELSE '{}' END";
        $sql = "CASE WHEN json_type({$base}, ?) = 'object' THEN {$base} ELSE json_set({$base}, ?, json('{}')) END";
        $parameters = [self::path($field), self::path($field)];
        if ($plan['remove'] !== []) {
            $sql = 'json_remove(' . $sql . str_repeat(', ?', count($plan['remove'])) . ')';
            array_push($parameters, ...array_map(static fn (string $alias): string => self::path($field, $alias), $plan['remove']));
        }
        if ($plan['write'] !== []) {
            $sql = 'json_set(' . $sql . str_repeat(', ?, json(?)', count($plan['write'])) . ')';
            foreach ($plan['write'] as $key => $value) {
                array_push($parameters, self::path($field, (string) $key), $encode($value));
            }
        }
        $connection->executeStatement('UPDATE core_profiles SET metadata = ' . $sql . ' WHERE id = ?', [...$parameters, $profileId]);
    }

    /** Builds an SQLite JSON path of quoted object keys. */
    private static function path(string ...$keys): string
    {
        foreach ($keys as $key) {
            if (preg_match('/["\x00-\x1F]/', $key) === 1) {
                throw EditError::conflict('A stored setting name cannot be rewritten safely. Repair profile metadata before applying a preset. Nothing was changed.');
            }
        }
        return '$' . implode('', array_map(static fn (string $key): string => '."' . $key . '"', $keys));
    }

    /** Locks one preset and checks the revision the editor selected. */
    private static function lockPreset(Connection $connection, int $id, int $revision, bool $forUpdate = true): array
    {
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ($forUpdate ? ' FOR UPDATE' : ' FOR SHARE') : '';
        $row = $connection->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE id = ?' . $lock, [$id]);
        if ($row === false) {
            throw EditError::notFound('Profile preset not found.');
        }
        if ((int) $row['revision'] !== $revision) {
            throw EditError::conflict('This preset changed since the list was read. Reload the profile and select it again. Nothing was changed.');
        }
        return ['name' => $row['name'], 'revision' => (int) $row['revision'], 'snapshot' => $row['snapshot']];
    }

    /** Inserts a new preset after checking the store bound. */
    private static function insert(Connection $connection, string $name, string $nameKey, array $snapshot): array
    {
        if ($connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            // Inserts of different names would otherwise each count 499 and both commit. This lock is taken
            // last in every preset write and held to commit, so concurrent inserts count one after another.
            $connection->executeStatement("SELECT pg_advisory_xact_lock(hashtext('chim.profile_settings_preset'))");
        }
        $count = (int) $connection->fetchOne('SELECT count(*) FROM (SELECT 1 FROM ' . self::TABLE . ' LIMIT '
            . ProfileSettingsPreset::MAX_PRESETS . ') AS bounded');
        if ($count >= ProfileSettingsPreset::MAX_PRESETS) {
            throw EditError::conflict('No more than 500 profile presets can be stored.');
        }
        $now = self::now();
        $connection->insert(self::TABLE, [
            'name' => $name, 'name_key' => $nameKey, 'revision' => 1, 'snapshot' => self::encode($snapshot),
            'created_at' => $now, 'updated_at' => $now,
        ], ['created_at' => PreciseDateTimeType::NAME, 'updated_at' => PreciseDateTimeType::NAME]);
        $row = $connection->fetchAssociative('SELECT * FROM ' . self::TABLE . ' WHERE name_key = ?', [$nameKey]);
        return self::item($row);
    }

    /** Reports whether a case-insensitive name is already used. */
    private static function nameTaken(Connection $connection, string $nameKey): bool
    {
        return $connection->fetchOne('SELECT 1 FROM ' . self::TABLE . ' WHERE name_key = ?', [$nameKey]) !== false;
    }

    /** Shapes a stored row for the list and write answers. */
    private static function item(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'name' => $row['name'], 'description' => ProfileSettingsPreset::DESCRIPTION,
            'built_in' => false, 'revision' => (int) $row['revision'], 'updated_at' => (string) $row['updated_at'],
        ];
    }

    /** Decodes a stored snapshot; an unreadable one is refused rather than repaired. */
    private static function decode(mixed $snapshot): mixed
    {
        try {
            return is_string($snapshot) ? json_decode($snapshot, true, 64, JSON_THROW_ON_ERROR) : $snapshot;
        } catch (\JsonException) {
            throw EditError::conflict('The saved profile preset is invalid.');
        }
    }

    /** Encodes a snapshot with stable number forms. */
    private static function encode(array $snapshot): string
    {
        // An all-inheritance preset still stores its settings as a JSON object.
        if ($snapshot['settings'] === []) {
            $snapshot['settings'] = new \stdClass();
        }
        return json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
    }

    /** Returns the current UTC time. */
    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** Returns the configured connection. */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called before using profile presets.'))
            ->getConnection();
    }
}
