<?php

/** Reads calendar counts or bounded stored narrative previews without changing event producers. */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\DialogueStatus;
use Chim\Managers\WorldManager\WorldManager;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use RuntimeException;

final class EventCalendarReadDAO
{
    public const EXPORT_EVENTS = 5000;
    private const EXPORT_PEOPLE = 10000;
    private const EXPORT_SOURCE_BYTES = 8388608;
    private static ?EntityManagerInterface $entityManager = null;

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /** Keeps scope existence, totals and any requested page in one read-only snapshot. */
    public static function read(string $scope, array $window, ?array $page = null): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) throw new LogicException('Calendar reads need their own transaction.');
        return $connection->transactional(static function (Connection $connection) use ($scope, $window, $page): array {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Calendar reads require PostgreSQL or SQLite.');
            }
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$scope]) === false) {
                throw EditError::notFound('The selected playthrough does not exist.');
            }
            $types = array_map(static fn (ContextEventType $type): string => $type->value,
                array_values(array_filter(ContextEventType::cases(), static fn (ContextEventType $type): bool => $type !== ContextEventType::MemoryRecall)));
            $column = $window['clock'] === 'game' ? 'gamets' : 'recorded_at';
            $export = ($page['export'] ?? false) === true;
            $all = $export && ($window['range'] ?? null) === 'all';
            $where = ' WHERE playthrough_id = :scope'
                . ($all ? '' : ' AND ' . $column . ' >= :from AND ' . $column . ' < :before')
                . ' AND event_type IN (:types) AND (dialogue_status IS NULL OR dialogue_status = :spoken)';
            $parameters = ['scope' => $scope, 'types' => $types, 'spoken' => DialogueStatus::Spoken->value];
            if (!$all) $parameters += ['from' => $window['from'], 'before' => $window['before']];
            $parameterTypes = ['types' => ArrayParameterType::STRING];
            if ($page !== null) {
                $peopleLimit = $export ? '' : ' LIMIT 12';
                $text = $platform instanceof PostgreSQLPlatform
                    ? "CASE WHEN jsonb_typeof(payload->'text') = 'string' THEN payload->>'text' ELSE '' END"
                    : "CASE WHEN json_type(payload, '$.text') = 'text' THEN json_extract(payload, '$.text') ELSE '' END";
                if ($platform instanceof PostgreSQLPlatform) {
                    $peopleAvailable = "CASE WHEN jsonb_typeof(characters_present) = 'array' THEN 1 ELSE 0 END";
                    $peopleArray = "CASE WHEN jsonb_typeof(characters_present) = 'array' THEN characters_present ELSE '[]'::jsonb END";
                    $peopleCount = 'jsonb_array_length(' . $peopleArray . ')';
                    $roleText = $export ? "p.value->>'role'" : "SUBSTR(p.value->>'role', 1, 64)";
                    $peoplePreview = "(SELECT COALESCE(jsonb_agg(jsonb_build_object("
                        . "'character_id', CASE WHEN jsonb_typeof(p.value->'character_id') IN ('string', 'number') THEN SUBSTR(p.value->>'character_id', 1, 20) ELSE NULL END, "
                        . "'player', CASE WHEN p.value->'player' = 'true'::jsonb THEN 1 ELSE 0 END, "
                        . "'role', CASE WHEN jsonb_typeof(p.value->'role') = 'string' THEN " . $roleText . " ELSE NULL END, "
                        . "'role_length', CASE WHEN jsonb_typeof(p.value->'role') = 'string' THEN LENGTH(p.value->>'role') ELSE 0 END"
                        . ") ORDER BY p.ordinality), '[]'::jsonb) FROM (SELECT value, ordinality FROM jsonb_array_elements("
                        . $peopleArray . ') WITH ORDINALITY ORDER BY ordinality' . $peopleLimit . ') p)';
                } else {
                    $peopleAvailable = "CASE WHEN json_type(characters_present) = 'array' THEN 1 ELSE 0 END";
                    $peopleArray = "CASE WHEN json_type(characters_present) = 'array' THEN characters_present ELSE '[]' END";
                    $peopleCount = 'json_array_length(' . $peopleArray . ')';
                    $roleText = $export ? "json_extract(person, '$.role')" : "SUBSTR(json_extract(person, '$.role'), 1, 64)";
                    $peoplePreview = "(SELECT json_group_array(json_object("
                        . "'character_id', CASE WHEN json_type(person, '$.character_id') IN ('text', 'integer') THEN SUBSTR(CAST(json_extract(person, '$.character_id') AS TEXT), 1, 20) ELSE NULL END, "
                        . "'player', CASE WHEN json_type(person, '$.player') = 'true' THEN 1 ELSE 0 END, "
                        . "'role', CASE WHEN json_type(person, '$.role') = 'text' THEN " . $roleText . " ELSE NULL END, "
                        . "'role_length', CASE WHEN json_type(person, '$.role') = 'text' THEN LENGTH(json_extract(person, '$.role')) ELSE 0 END"
                        . ")) FROM (SELECT CASE WHEN type = 'object' THEN value ELSE '{}' END AS person FROM json_each("
                        . $peopleArray . ') ORDER BY CAST(key AS INTEGER)' . $peopleLimit . '))';
                }
                $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM core_context_event' . $where, $parameters, $parameterTypes);
                $remaining = self::EXPORT_SOURCE_BYTES;
                if ($export) {
                    if ($total > self::EXPORT_EVENTS) throw EditError::conflict('The complete export exceeds 5000 events. Choose a day.');
                    $bytes = $platform instanceof PostgreSQLPlatform
                        ? 'OCTET_LENGTH(CAST(payload AS TEXT)) + OCTET_LENGTH(CAST(characters_present AS TEXT))'
                        : 'LENGTH(CAST(payload AS BLOB)) + LENGTH(CAST(characters_present AS BLOB))';
                    $budget = $connection->fetchAssociative('SELECT COALESCE(SUM(' . $bytes . '), 0) AS bytes, COALESCE(SUM(' . $peopleCount . '), 0) AS people FROM core_context_event'
                        . $where, $parameters, $parameterTypes);
                    $remaining -= (int) $budget['bytes'];
                    if ($remaining < 0 || (int) $budget['people'] > self::EXPORT_PEOPLE) throw EditError::conflict('The complete export exceeds 8 MiB of source/labels or 10000 participant entries. Choose a smaller export.');
                }
                $order = $window['clock'] === 'game' ? 'gamets, gametm, id' : 'recorded_at, id';
                $rows = $connection->fetchAllAssociative('SELECT id, event_type, gamets, gametm, recorded_at, location_id, '
                    . ($export ? '(' . $text . ')' : 'SUBSTR((' . $text . '), 1, 4000)') . ' AS text, LENGTH((' . $text . ')) AS text_length'
                    . ', ' . $peopleAvailable . ' AS people_available, ' . $peopleCount . ' AS people_count, ' . $peoplePreview . ' AS people_preview'
                    . ' FROM core_context_event' . $where . ' ORDER BY ' . $order
                    . ' LIMIT ' . $page['limit'] . ' OFFSET ' . $page['offset'], $parameters, $parameterTypes);
                foreach ($rows as &$row) {
                    foreach (['id', 'gamets', 'gametm'] as $key) $row[$key] = (string) $row[$key];
                    $row['text_length'] = (int) $row['text_length'];
                    $row['text_truncated'] = !$export && $row['text_length'] > 4000;
                    $row['game_clock'] = (int) $row['gamets'] >= 0 ? WorldManager::clock((int) $row['gamets']) : null;
                    $row['recorded_at_utc'] = null;
                    // Preserve unreadable legacy raw values; never normalize a bad date or substitute the current time.
                    if (is_string($row['recorded_at']) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}(?::?[0-9]{2})?)\z/', $row['recorded_at']) === 1) {
                        try {
                            $recorded = new DateTimeImmutable($row['recorded_at']);
                            $errors = DateTimeImmutable::getLastErrors();
                            if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                                $row['recorded_at_utc'] = $recorded->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
                            }
                        } catch (DateMalformedStringException) {
                            // The day view can still show the stored value; complete exports refuse it.
                        }
                    }
                }
                unset($row);
                if ($export && count($rows) !== $total) throw new RuntimeException('The export did not read every selected event.');
                $rows = self::presentDay($connection, $scope, $rows, $export, $remaining);
                return ['playthrough_id' => $scope, 'selection' => 'happened_observations', 'event_types' => $types,
                    'label_source' => 'current_catalog', 'total_events' => $total, 'items' => $rows] + $page + $window;
            }
            if ($window['clock'] === 'game') {
                // The calendar day of WorldManager::calendarDay(); the start time's offset is a checked integer.
                $bucket = 'CAST((gamets + ' . WorldManager::startOffset() . ') / 10000000 AS BIGINT)';
            } else {
                $bucket = $platform instanceof PostgreSQLPlatform
                    ? "EXTRACT(DAY FROM recorded_at AT TIME ZONE 'UTC')" : "CAST(strftime('%d', recorded_at) AS INTEGER)";
            }
            $rows = $connection->fetchAllAssociative('SELECT ' . $bucket . ' AS day_bucket, COUNT(*) AS events FROM core_context_event'
                . $where
                . ' GROUP BY ' . $bucket . ' ORDER BY day_bucket',
                $parameters, $parameterTypes);
            $counts = [];
            foreach ($rows as $row) $counts[(int) $row['day_bucket']] = (int) $row['events'];
            foreach ($window['days'] as &$day) {
                $key = $window['clock'] === 'game' ? $day['game_day'] : $day['day'];
                $day['events'] = $day['available'] ? ($counts[$key] ?? 0) : null;
            }
            unset($day);
            return ['playthrough_id' => $scope, 'selection' => 'happened_observations', 'event_types' => $types,
                'total_events' => array_sum($counts)] + $window;
        });
    }

    /**
     * Lists days that have happened observations for the Adventure journal: the most recent first, or with $after the
     * next days after it, oldest first.
     *
     * The selection is the one the month counts use. $before (a game day, or a UTC date) pages back to earlier days;
     * $after steps forward. At most $limit days come back, each with its event count and its count of quest objectives shown.
     *
     * @return array{rows: list<array{bucket: string, events: int, quests: int}>, more: bool}
     */
    public static function days(string $scope, string $clock, int|string|null $before, int $limit, int $startOffset, int|string|null $after = null): array
    {
        $connection = (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
        if ($connection->isTransactionActive()) throw new LogicException('Calendar reads need their own transaction.');
        return $connection->transactional(static function (Connection $connection) use ($scope, $clock, $before, $after, $limit, $startOffset): array {
            $platform = $connection->getDatabasePlatform();
            if ($platform instanceof PostgreSQLPlatform) {
                $connection->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            } elseif (!$platform instanceof SQLitePlatform) {
                throw new RuntimeException('Calendar reads require PostgreSQL or SQLite.');
            }
            if ($connection->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = ?', [$scope]) === false) {
                throw EditError::notFound('The selected playthrough does not exist.');
            }
            $types = array_map(static fn (ContextEventType $type): string => $type->value,
                array_values(array_filter(ContextEventType::cases(), static fn (ContextEventType $type): bool => $type !== ContextEventType::MemoryRecall)));
            if ($clock === 'game') {
                // The calendar day of WorldManager::calendarDay(), as in the month counts; pre-epoch times are not days.
                $bucket = 'CAST((gamets + ' . $startOffset . ') / 10000000 AS BIGINT)';
                $where = ' AND gamets >= 0';
            } else {
                $bucket = $platform instanceof PostgreSQLPlatform
                    ? "TO_CHAR(recorded_at AT TIME ZONE 'UTC', 'YYYY-MM-DD')" : "strftime('%Y-%m-%d', recorded_at)";
                $where = '';
            }
            $parameters = ['scope' => $scope, 'types' => $types, 'spoken' => DialogueStatus::Spoken->value, 'quest' => ContextEventType::QuestObjectiveDisplayed->value];
            $sql = 'SELECT ' . $bucket . ' AS bucket, COUNT(*) AS events, SUM(CASE WHEN event_type = :quest THEN 1 ELSE 0 END) AS quests'
                . ' FROM core_context_event WHERE playthrough_id = :scope AND event_type IN (:types)'
                . ' AND (dialogue_status IS NULL OR dialogue_status = :spoken)' . $where
                . ' GROUP BY ' . $bucket;
            if ($before !== null) {
                $sql .= ' HAVING ' . $bucket . ' < :before';
                $parameters['before'] = $before;
            } elseif ($after !== null) {
                $sql .= ' HAVING ' . $bucket . ' > :after';
                $parameters['after'] = $after;
            }
            $order = $after !== null && $before === null ? 'ASC' : 'DESC';
            $rows = $connection->fetchAllAssociative($sql . ' ORDER BY bucket ' . $order . ' LIMIT ' . ($limit + 1), $parameters, ['types' => ArrayParameterType::STRING]);
            $more = count($rows) > $limit;
            $rows = array_map(static fn (array $row): array => ['bucket' => (string) $row['bucket'], 'events' => (int) $row['events'], 'quests' => (int) $row['quests']],
                array_slice($rows, 0, $limit));
            return ['rows' => $rows, 'more' => $more];
        });
    }

    /** Resolves only bounded, stable participant/location identities within the same read snapshot. */
    private static function presentDay(Connection $connection, string $scope, array $rows, bool $full = false, int $remaining = 0): array
    {
        $people = [];
        $locations = [];
        foreach ($rows as &$row) {
            $row['people_available'] = (int) $row['people_available'] === 1;
            $row['people_count'] = (int) $row['people_count'];
            $row['people_truncated'] = !$full && $row['people_count'] > 12;
            $row['people'] = [];
            foreach (json_decode($row['people_preview'], true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) as $person) {
                $id = $person['character_id'];
                if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,18}\z/', $id) !== 1
                    || (strlen($id) === 19 && strcmp($id, (string) PHP_INT_MAX) > 0)) $id = null;
                $player = $person['player'] === 1;
                $row['people'][] = ['character_id' => $id, 'player' => $player, 'role' => $person['role'],
                    'role_truncated' => !$full && $person['role_length'] > 64];
                // NPC catalog keys are signed 32-bit integers; retain larger references without an invalid lookup.
                if ($id !== null && !$player && (strlen($id) < 10 || (strlen($id) === 10 && strcmp($id, '2147483647') <= 0))) $people[$id] = true;
            }
            unset($row['people_preview']);
            $row['location_id'] = $row['location_id'] === null ? null : (string) $row['location_id'];
            if ($row['location_id'] !== null) $locations[$row['location_id']] = true;
        }
        unset($row);
        $names = [];
        $byteLength = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'OCTET_LENGTH' : 'LENGTH';
        $byteCast = $byteLength === 'LENGTH' ? 'BLOB' : 'TEXT';
        foreach (array_chunk(array_keys($people), 500) as $ids) {
            if ($full) {
                $remaining -= (int) $connection->fetchOne('SELECT COALESCE(SUM(' . $byteLength . '(CAST(canonical_name AS ' . $byteCast . '))), 0) FROM core_npc WHERE character_id IN (?)', [$ids], [ArrayParameterType::STRING]);
                if ($remaining < 0) throw EditError::conflict('The complete export exceeds 8 MiB of source and catalog labels. Choose a smaller export.');
            }
            $found = $connection->fetchAllAssociative('SELECT character_id, ' . ($full ? 'canonical_name' : 'SUBSTR(canonical_name, 1, 255)') . ' AS name, LENGTH(canonical_name) AS name_length'
                . ' FROM core_npc WHERE character_id IN (?)', [$ids], [ArrayParameterType::STRING]);
            foreach ($found as $person) $names[(string) $person['character_id']] = $person;
        }
        $places = [];
        foreach (array_chunk(array_keys($locations), 500) as $ids) {
            $locationWhere = ' FROM core_location WHERE location_id IN (:ids) AND (playthrough_id IS NULL OR playthrough_id = :scope)';
            if ($full) {
                $remaining -= (int) $connection->fetchOne('SELECT COALESCE(SUM(' . $byteLength . '(CAST(name AS ' . $byteCast . '))), 0)' . $locationWhere,
                    ['ids' => $ids, 'scope' => $scope], ['ids' => ArrayParameterType::STRING]);
                if ($remaining < 0) throw EditError::conflict('The complete export exceeds 8 MiB of source and catalog labels. Choose a smaller export.');
            }
            $found = $connection->fetchAllAssociative('SELECT location_id, ' . ($full ? 'name' : 'SUBSTR(name, 1, 255)') . ' AS name, LENGTH(name) AS name_length'
                . $locationWhere,
                ['ids' => $ids, 'scope' => $scope], ['ids' => ArrayParameterType::STRING]);
            foreach ($found as $place) $places[(string) $place['location_id']] = $place;
        }
        foreach ($rows as &$row) {
            foreach ($row['people'] as &$person) {
                $name = $names[$person['character_id']] ?? null;
                $person['name'] = $person['player'] ? 'Player' : ($name['name'] ?? null);
                $person['name_truncated'] = !$full && !$person['player'] && ($name['name_length'] ?? 0) > 255;
            }
            unset($person);
            $place = $places[$row['location_id']] ?? null;
            $row['location_name'] = $place['name'] ?? null;
            $row['location_name_truncated'] = !$full && ($place['name_length'] ?? 0) > 255;
        }
        unset($row);
        return $rows;
    }
}
