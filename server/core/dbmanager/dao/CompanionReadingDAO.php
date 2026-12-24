<?php

/** Locks and stores a playthrough's single transient companion reading. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class CompanionReadingDAO
{
    private static ?Connection $connection = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$connection = $entityManager->getConnection();
    }

    /** Call within the active-playthrough transaction, before touching its messages. */
    public static function lock(string $playthroughId, bool $create = false): ?array
    {
        $connection = self::connection();
        if ($create) {
            $connection->executeStatement(
                "INSERT INTO core_companion_reading (playthrough_id, state) VALUES (?, '{}') ON CONFLICT DO NOTHING",
                [$playthroughId]
            );
        }
        $state = $connection->fetchOne(
            'SELECT state FROM core_companion_reading WHERE playthrough_id = ? FOR UPDATE',
            [$playthroughId]
        );

        return $state === false ? null : json_decode((string) $state, true, 32, JSON_THROW_ON_ERROR);
    }

    /** Confirms that the selected connectors still exist before persisting a new speech snapshot. */
    public static function lockSpeechConnectors(array $speech): bool
    {
        if ($speech['llm_connector_id'] === null) {
            return false;
        }
        $connection = self::connection();

        // The model is needed for comments; a missing voice must not prevent text reading.
        return ConnectorReferences::lock($connection, 'llm', $speech['llm_connector_id']);
    }

    public static function store(string $playthroughId, array $state): void
    {
        self::connection()->executeStatement(
            'UPDATE core_companion_reading SET state = CAST(? AS jsonb) WHERE playthrough_id = ?',
            [json_encode((object) $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $playthroughId]
        );
    }

    /** Load discards all transient reading work, including a turn still resolving its title. */
    public static function clearForLoad(): void
    {
        self::connection()->executeStatement('DELETE FROM core_companion_reading');
    }

    private static function connection(): Connection
    {
        return self::$connection ?? throw new LogicException('Companion reading database is not configured.');
    }
}
