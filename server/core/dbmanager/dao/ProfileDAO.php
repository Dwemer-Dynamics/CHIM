<?php

declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractProfile;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Managers\ConfigManager\ConfigManager;
use InvalidArgumentException;

class ProfileDAO
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    public static function find(int $id): ?AbstractProfile
    {
        return self::getInstance()->getRepository()->find($id);
    }

    /** @return array<int, AbstractProfile> */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    /** Says whether an ordinary profile (not the NPC defaults row) is stored with this ID, read past the entity cache. */
    public static function ordinaryExists(int $id): bool
    {
        return self::getInstance()->entityManager->getConnection()
            ->fetchOne('SELECT 1 FROM core_profiles WHERE id = ? AND settings_role IS NULL', [$id]) !== false;
    }

    /** Returns the protected NPC defaults profile. */
    public static function findNpcDefaults(): ?AbstractProfile
    {
        return self::getInstance()->getRepository()->findOneBy(['settingsRole' => ConfigManager::NPC_DEFAULTS_ROLE]);
    }

    /** Serializes the reviewed profile set while changing only the chosen settings key. */
    public static function copySetting(int $sourceId, string $setting, ConfigManager $manager, ?string $expectedDigest): array
    {
        $entityManager = self::getInstance()->entityManager;
        $connection = $entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            throw new \LogicException('Profile setting copy needs its own transaction.');
        }
        $changedIds = [];
        $result = $connection->transactional(static function (Connection $connection) use ($sourceId, $setting, $manager, $expectedDigest, &$changedIds): array {
            $apply = $expectedDigest !== null;
            $postgres = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
            if ($postgres && $apply) {
                $connection->executeStatement("SET LOCAL lock_timeout = '3s'");
                $connection->executeStatement('LOCK TABLE core_profiles IN SHARE ROW EXCLUSIVE MODE');
            } elseif ($postgres) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif ($apply) {
                $connection->executeStatement('UPDATE core_profiles SET metadata = metadata WHERE 0 = 1');
            }
            // The NPC defaults row is edited one setting at a time only: never a source or a destination of a copy.
            $ordinary = 'settings_role IS NULL';
            $count = (int) $connection->fetchOne("SELECT count(*) FROM (SELECT 1 FROM core_profiles WHERE {$ordinary} LIMIT 2001) AS bounded");
            if ($count > 2000) {
                throw EditError::invalid('Complete profile copy exceeds 2000 profiles. No partial batch was changed.');
            }
            $length = $postgres ? 'octet_length(metadata::text)' : 'length(CAST(metadata AS BLOB))';
            $labelLength = $postgres ? 'octet_length(label)' : 'length(CAST(label AS BLOB))';
            if ((int) $connection->fetchOne('SELECT coalesce(sum(coalesce(' . $length . ',0) + coalesce('
                . $labelLength . ",0)),0) FROM core_profiles WHERE {$ordinary}") > 4194304) {
                throw EditError::invalid('Profile review data exceeds the 4 MiB copy budget. No partial batch was changed.');
            }
            $rows = $connection->fetchAllAssociative("SELECT id, label, metadata FROM core_profiles WHERE {$ordinary} ORDER BY id");
            $metadata = [];
            $items = [];
            $source = null;
            foreach ($rows as $row) {
                $stored = is_string($row['metadata']) ? json_decode($row['metadata'], true, 64, JSON_THROW_ON_ERROR) : $row['metadata'];
                if (($stored !== null && (!is_array($stored) || ($stored !== [] && array_is_list($stored))))
                    || (array_key_exists(ConfigManager::OVERRIDES_FIELD, $stored ?? [])
                        && (!is_array($stored[ConfigManager::OVERRIDES_FIELD])
                            || ($stored[ConfigManager::OVERRIDES_FIELD] !== [] && array_is_list($stored[ConfigManager::OVERRIDES_FIELD]))))) {
                    throw EditError::conflict('Repair malformed profile metadata before copying settings. No profiles were changed.');
                }
                $metadata[(int) $row['id']] = $stored;
                $item = ['id' => (int) $row['id'], 'label' => $row['label'], 'override' => $manager->overrideStatus($setting, $stored),
                    'metadata_revision' => hash('sha256', json_encode($stored, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))];
                if ($item['id'] === $sourceId) {
                    $source = $item;
                } else {
                    $items[] = $item;
                }
            }
            if ($source === null) {
                throw EditError::notFound('Source profile not found.');
            }
            if (!$source['override']['valid']) {
                throw EditError::conflict('The saved source override is invalid. Repair it before copying.');
            }
            $present = $source['override']['present'];
            $value = $present ? $manager->explainProfile($setting, $sourceId, $metadata[$sourceId])['value'] : null;
            if ($present) {
                // Validate the selected value alone; unrelated legacy keys and aliases must remain byte-for-byte values.
                $validated = $manager->validateMetadata('profile', [ConfigManager::OVERRIDES_FIELD => [$setting => $value]], null);
                $value = $validated[ConfigManager::OVERRIDES_FIELD][$setting];
            }
            $preview = ['setting' => $setting, 'source' => $source, 'copy' => ['present' => $present, 'value' => $value], 'items' => $items];
            $digest = hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            if (!$apply) {
                return $preview + ['preview_digest' => $digest];
            }
            if ($digest !== $expectedDigest || $items === []) {
                throw EditError::conflict('The reviewed profile set changed or has no destinations. Preview it again. No profiles were changed.');
            }
            foreach ($items as $item) {
                $next = $metadata[$item['id']] ?? [];
                $overrides = $next[ConfigManager::OVERRIDES_FIELD] ?? [];
                foreach (array_keys($overrides) as $alias) {
                    try {
                        if (ConfigManager::normalizeKey((string) $alias) === $setting && (!$present || $alias !== $setting)) {
                            unset($overrides[$alias]);
                        }
                    } catch (InvalidArgumentException) {
                        // An unrelated legacy key is preserved.
                    }
                }
                if ($present) {
                    $overrides[$setting] = $value;
                }
                if ($overrides === []) {
                    unset($next[ConfigManager::OVERRIDES_FIELD]);
                } else {
                    $next[ConfigManager::OVERRIDES_FIELD] = $overrides;
                }
                if ($next === ($metadata[$item['id']] ?? [])) {
                    continue;
                }
                $connection->executeStatement('UPDATE core_profiles SET metadata = ? WHERE id = ?',
                    [json_encode($next, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $item['id']]);
                $changedIds[] = $item['id'];
            }
            return ['setting' => $setting, 'source_id' => $sourceId, 'destinations' => count($items), 'changed' => count($changedIds)];
        });
        foreach ($changedIds as $id) {
            $managed = $entityManager->getUnitOfWork()->tryGetById(['id' => $id], AbstractProfile::class);
            if ($managed !== false) {
                $entityManager->refresh($managed);
            }
        }
        return $result;
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying profiles.'
        );
    }

    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractProfile::class);
    }
}
