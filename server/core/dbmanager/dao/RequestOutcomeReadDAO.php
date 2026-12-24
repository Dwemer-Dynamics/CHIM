<?php

/** Counts recorded request outcomes without reading prompts, responses, usage or prices. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class RequestOutcomeReadDAO
{
    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Uses one clock anchor and snapshot for every period; timestamps classify by request creation. */
    public static function read(?DateTimeImmutable $asOf = null): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) {
            throw new LogicException('Request outcome reads need their own transaction.');
        }
        $asOf = ($asOf ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        return $connection->transactional(static function (Connection $connection) use ($asOf): array {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Request outcome reads require PostgreSQL or SQLite.');
            }
            $periods = [];
            foreach (['24h' => '-24 hours', '72h' => '-72 hours', '1w' => '-7 days', 'lifetime' => null] as $period => $interval) {
                $start = $interval === null ? null : $asOf->modify($interval);
                $parameters = ['end' => $asOf];
                $types = ['end' => PreciseDateTimeType::NAME];
                $where = 'created_at <= :end';
                if ($start !== null) {
                    $where .= ' AND created_at >= :start';
                    $parameters['start'] = $start;
                    $types['start'] = PreciseDateTimeType::NAME;
                }
                $counts = ['completed' => 0, 'failed' => 0, 'cancelled' => 0, 'running' => 0, 'unknown' => 0];
                foreach ($connection->fetchAllAssociative("SELECT CASE WHEN status IN ('completed', 'failed', 'cancelled', 'running') THEN status ELSE 'unknown' END AS outcome, COUNT(*) AS requests FROM core_llm_request_log WHERE " . $where . ' GROUP BY outcome', $parameters, $types) as $row) {
                    $counts[$row['outcome']] = (int) $row['requests'];
                }
                $periods[$period] = ['from' => $start?->format('Y-m-d\TH:i:s.u\Z'), 'total' => array_sum($counts), ...$counts];
            }
            return ['scope' => 'server_recorded_requests', 'as_of' => $asOf->format('Y-m-d\TH:i:s.u\Z'), 'periods' => $periods];
        });
    }
}
