<?php

/**
 * Reads and writes the Oghma subject bindings (core_oghma_subject): which topic is the article about an NPC base record,
 * and the reader tags of those topics (core_oghma_reader_tags): the knowledge tags such an NPC carries when it reads.
 *
 * Plain SQL through DBAL, like the article DAO, so an import never flushes other pending entity changes.
 * Package imports write bindings inside the Oghma lock, in the same transaction as the articles.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class OghmaSubjectDAO
{
    private const TIME_FORMAT = 'Y-m-d H:i:s.uP';
    public const ORIGIN_PACKAGE = 'package';

    private static ?self $instance = null;

    /**
     * Creates a DAO connected to the shared EntityManager.
     */
    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Configures the shared DAO instance.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Returns the topic of every stored binding, keyed "plugin|formid".
     *
     * @return array<string, string>
     */
    public static function topicsByKey(): array
    {
        $topics = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative('SELECT plugin, formid, topic FROM core_oghma_subject') as $row) {
            $topics[self::key((string) $row['plugin'], (string) $row['formid'])] = (string) $row['topic'];
        }

        return $topics;
    }

    /**
     * Writes package bindings: new keys are inserted, keys bound to another topic are moved, equal ones left alone.
     *
     * Bindings the package does not list are kept, as topics a newer package lacks are. Called inside the
     * Oghma lock, with the stored topics read in the same transaction.
     *
     * @param list<array{plugin: string, formid: string, topic: string}> $subjects
     * @param array<string, string> $storedTopics "plugin|formid" => topic already stored.
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public static function saveRows(array $subjects, array $storedTopics, string $catalogVersion, DateTimeImmutable $now): array
    {
        $connection = self::getInstance()->connection();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($subjects as $subject) {
            $stored = $storedTopics[self::key($subject['plugin'], $subject['formid'])] ?? null;
            if ($stored === $subject['topic']) {
                $counts['unchanged']++;
                continue;
            }
            $parameters = [
                'plugin' => $subject['plugin'],
                'formid' => $subject['formid'],
                'topic' => $subject['topic'],
                'origin' => self::ORIGIN_PACKAGE,
                'version' => $catalogVersion,
                'now' => $now->format(self::TIME_FORMAT),
            ];
            $connection->executeStatement(
                $stored === null
                    ? 'INSERT INTO core_oghma_subject (plugin, formid, topic, origin, catalog_version, created_at, updated_at) '
                        . 'VALUES (:plugin, :formid, :topic, :origin, :version, :now, :now)'
                    : 'UPDATE core_oghma_subject SET topic = :topic, origin = :origin, catalog_version = :version, updated_at = :now '
                        . 'WHERE plugin = :plugin AND formid = :formid',
                $parameters
            );
            $counts[$stored === null ? 'inserted' : 'updated']++;
        }

        return $counts;
    }

    /**
     * Returns those of the given topics that are neither a supplied article nor a custom-only topic.
     *
     * @param list<string> $topics
     * @return list<string>
     */
    public static function unknownTopics(array $topics): array
    {
        $topics = array_values(array_unique($topics));
        if ($topics === []) {
            return [];
        }
        $known = [];
        // In chunks: the list is bound twice, and PostgreSQL takes at most 65,535 parameters in one statement.
        foreach (array_chunk($topics, 5000) as $chunk) {
            array_push($known, ...self::getInstance()->connection()->fetchFirstColumn(
                'SELECT topic FROM core_oghma_article WHERE topic IN (:topics) '
                . "UNION SELECT topic FROM core_oghma_custom WHERE kind = 'custom_only' AND topic IN (:topics)",
                ['topics' => $chunk],
                ['topics' => ArrayParameterType::STRING]
            ));
        }
        $unknown = array_values(array_diff($topics, array_map('strval', $known)));
        sort($unknown, SORT_STRING);

        return $unknown;
    }

    /**
     * Returns every binding whose plugin is in the game's current load order, with the plugin as the game reported it.
     *
     * Dynamic Oghma watches these base records for a death (OghmaUpdateRules::withSubjectDeaths()). Joining
     * core_game_files keeps only plugins the game has loaded and gives the name in the game's own spelling.
     *
     * @return list<array{plugin: string, formid: string, topic: string}> Sorted by plugin, then FormID.
     */
    public static function loadedBindings(): array
    {
        return array_map(static fn (array $row): array => [
            'plugin' => (string) $row['reported_name'],
            'formid' => (string) $row['formid'],
            'topic' => (string) $row['topic'],
        ], self::getInstance()->connection()->fetchAllAssociative(
            'SELECT p.reported_name, s.formid, s.topic FROM core_oghma_subject s '
            . 'JOIN core_game_files p ON p.canonical_name = s.plugin ORDER BY s.plugin, s.formid'
        ));
    }

    /**
     * Returns the stored reader tags by topic, as their comma-separated lists.
     *
     * @return array<string, string>
     */
    public static function readerTagsByTopic(): array
    {
        $tags = [];
        foreach (self::getInstance()->connection()->fetchAllAssociative('SELECT topic, tags FROM core_oghma_reader_tags') as $row) {
            $tags[(string) $row['topic']] = (string) $row['tags'];
        }

        return $tags;
    }

    /**
     * Writes package reader tags: new topics are inserted, changed lists rewritten, equal ones left alone.
     *
     * Topics the package does not list are kept. Called inside the Oghma lock, with the stored lists read in the
     * same transaction.
     *
     * @param array<string, string> $readerTags Topic => canonical comma-separated tags.
     * @param array<string, string> $stored Topic => tags already stored.
     * @return array{inserted: int, updated: int, unchanged: int}
     */
    public static function saveReaderTags(array $readerTags, array $stored, string $catalogVersion, DateTimeImmutable $now): array
    {
        $connection = self::getInstance()->connection();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($readerTags as $topic => $tags) {
            $current = $stored[$topic] ?? null;
            if ($current === $tags) {
                $counts['unchanged']++;
                continue;
            }
            $parameters = ['topic' => $topic, 'tags' => $tags, 'version' => $catalogVersion, 'now' => $now->format(self::TIME_FORMAT)];
            $connection->executeStatement(
                $current === null
                    ? 'INSERT INTO core_oghma_reader_tags (topic, tags, catalog_version, created_at, updated_at) VALUES (:topic, :tags, :version, :now, :now)'
                    : 'UPDATE core_oghma_reader_tags SET tags = :tags, catalog_version = :version, updated_at = :now WHERE topic = :topic',
                $parameters
            );
            $counts[$current === null ? 'inserted' : 'updated']++;
        }

        return $counts;
    }

    /**
     * Returns what the NPC's own subject bindings say about it: the topics of its own articles and its reader tags.
     *
     * One statement over the NPC's actors, their base records' bindings and those topics' reader tags.
     *
     * @return array{topics: list<string>, tags: list<string>} Both sorted; empty for an NPC with no binding.
     */
    public static function aboutCharacter(int $characterId): array
    {
        $rows = self::getInstance()->connection()->fetchAllAssociative(
            'SELECT DISTINCT s.topic, r.tags FROM core_npc_actor a '
            . 'JOIN core_oghma_subject s ON s.plugin = a.base_plugin AND s.formid = a.base_formid '
            . 'LEFT JOIN core_oghma_reader_tags r ON r.topic = s.topic '
            . 'WHERE a.character_id = :characterId ORDER BY s.topic',
            ['characterId' => $characterId]
        );
        $tags = [];
        foreach ($rows as $row) {
            foreach (explode(',', (string) ($row['tags'] ?? '')) as $tag) {
                if (trim($tag) !== '') {
                    $tags[trim($tag)] = true;
                }
            }
        }
        $tags = array_keys($tags);
        sort($tags, SORT_STRING);

        return ['topics' => array_values(array_unique(array_map(static fn (array $row): string => (string) $row['topic'], $rows))), 'tags' => $tags];
    }

    /**
     * Returns the number of stored bindings.
     */
    public static function count(): int
    {
        return (int) self::getInstance()->connection()->fetchOne('SELECT COUNT(*) FROM core_oghma_subject');
    }

    /**
     * Returns the number of topics with stored reader tags.
     */
    public static function readerTagCount(): int
    {
        return (int) self::getInstance()->connection()->fetchOne('SELECT COUNT(*) FROM core_oghma_reader_tags');
    }

    /**
     * Returns the key a binding is stored under in topicsByKey().
     */
    public static function key(string $plugin, string $formid): string
    {
        return $plugin . '|' . $formid;
    }

    /**
     * Returns the database connection behind the shared EntityManager.
     */
    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Returns the configured DAO.
     */
    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before reading or writing Oghma subjects.'
        );
    }
}
