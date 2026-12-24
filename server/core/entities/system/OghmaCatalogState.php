<?php

/**
 * Provides application-facing operations for the Oghma catalog import: its status, and the import itself.
 *
 * The import writes the package articles and the import record in one
 * transaction under the Oghma lock. It refuses the whole package, writing
 * nothing, when one of its topics is already an authored custom-only topic:
 * the author decides what that topic should become, the import never does.
 * Authored additions are never written by the import, and topics the package
 * no longer has are kept.
 *
 * A package may also bind NPC base records to topics (subjects.json). Each
 * bound topic must be an article of the package or a topic the database
 * already has; otherwise the whole package is refused. Bindings are written
 * with the articles, and bindings a newer package does not list are kept.
 * The same holds for reader tags (reader_tags.json): the knowledge tags an
 * NPC with an article carries when it reads, by its topic.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaCatalogStateDAO;
use Chim\Core\DbManager\Dao\OghmaCustomDAO;
use Chim\Core\DbManager\Dao\OghmaSubjectDAO;
use Chim\Core\Entities\Base\AbstractOghmaCatalogState;
use DateTimeImmutable;
use DomainException;
use RuntimeException;

class OghmaCatalogState extends AbstractOghmaCatalogState
{
    use CopiesMappedEntity;

    // Error codes, at the start of the exception message, so a command line or log can tell them apart.
    public const NOT_IMPORTED = 'oghma_catalog_not_imported';
    public const COLLISION = 'oghma_custom_only_collision';
    public const SUBJECT_UNKNOWN_TOPIC = 'oghma_subject_unknown_topic';
    public const OWNED = 'oghma_package_topic_owned';

    // How many colliding topics an error message names.
    private const NAMED_COLLISIONS = 50;

    /**
     * Returns the import record, or null when the migrations have not created it.
     */
    public static function current(): ?self
    {
        $state = OghmaCatalogStateDAO::find();

        return $state === null ? null : self::copyOf($state);
    }

    /**
     * Fails unless a catalog has been imported, so an empty database is never taken for "knows nothing".
     *
     * @throws RuntimeException With the NOT_IMPORTED code when no catalog was imported yet.
     */
    public static function requireImported(): void
    {
        if (self::current()?->getCatalogVersion() === null) {
            throw new RuntimeException(
                self::NOT_IMPORTED . ': the Oghma catalog has not been imported; run php bin/oghma-catalog.php import --bundled.'
            );
        }
    }

    /**
     * Describes the imported catalog and the stored rows, for the command line.
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $state = self::current();
        $imported = $state?->getCatalogVersion() !== null;

        return [
            'status' => $imported ? 'imported' : self::NOT_IMPORTED,
            'catalog_version' => $state?->getCatalogVersion(),
            'articles_sha256' => $state?->getArticlesSha256(),
            'manifest_sha256' => $state?->getManifestSha256(),
            'package_row_count' => $state?->getRowCount(),
            'imported_at' => $state?->getImportedAt()?->format(DATE_ATOM),
            'stored_articles' => OghmaArticleDAO::count(),
            'custom_rows' => OghmaCustomDAO::countByKind(),
            'subject_bindings' => OghmaSubjectDAO::count(),
            'reader_tag_topics' => OghmaSubjectDAO::readerTagCount(),
            'supplements' => $state?->getSupplements() ?? [],
        ];
    }

    /**
     * Tells what importing the package would do, without writing anything.
     *
     * With a supplement name, the package is that supplement (see importCatalog()).
     *
     * @param array{catalog_version: string, articles_sha256: string, manifest_sha256: string, row_count: int,
     *     rows: list<array<string, string>>, subjects?: list<array{plugin: string, formid: string, topic: string}>,
     *     reader_tags?: array<string, string>} $package
     * @return array<string, mixed>
     */
    public static function planImport(array $package, ?string $supplement = null): array
    {
        $stored = OghmaArticleDAO::checksums();
        $counts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        $packageTopics = [];
        foreach ($package['rows'] as $row) {
            $packageTopics[$row['topic']] = true;
            if (!isset($stored[$row['topic']])) {
                $counts['inserted']++;
            } elseif ($stored[$row['topic']] === $row['row_sha256']) {
                $counts['unchanged']++;
            } else {
                $counts['updated']++;
            }
        }
        $collisions = OghmaCustomDAO::customOnlyTopicsIn(array_keys($packageTopics));
        $owned = self::ownedElsewhere(array_keys($packageTopics), $supplement);
        $subjects = $package['subjects'] ?? [];
        $readerTags = $package['reader_tags'] ?? [];
        $unknown = self::unknownSubjectTopics(self::boundTopics($subjects, $readerTags), $packageTopics);
        $storedSubjects = OghmaSubjectDAO::topicsByKey();
        $storedReaderTags = OghmaSubjectDAO::readerTagsByTopic();
        $readerCounts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($readerTags as $topic => $tags) {
            $current = $storedReaderTags[$topic] ?? null;
            $readerCounts[$current === null ? 'inserted' : ($current === $tags ? 'unchanged' : 'updated')]++;
        }
        $subjectCounts = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($subjects as $subject) {
            $current = $storedSubjects[OghmaSubjectDAO::key($subject['plugin'], $subject['formid'])] ?? null;
            $subjectCounts[$current === null ? 'inserted' : ($current === $subject['topic'] ? 'unchanged' : 'updated')]++;
        }
        $primaryMissing = $supplement !== null && self::current()?->getCatalogVersion() === null;
        $versionRefused = $supplement !== null && !str_starts_with($package['catalog_version'], $supplement . '-');

        return [
            'catalog_version' => $package['catalog_version'],
            'would_import' => $collisions === [] && $owned === [] && $unknown === [] && !$primaryMissing && !$versionRefused,
            ...$counts,
            'kept_absent' => count(self::keptAbsent($stored, $packageTopics, $supplement)),
            'collisions' => $collisions,
            'owned_elsewhere' => $owned,
            'subjects' => $subjectCounts,
            'reader_tags' => $readerCounts,
            'subject_unknown_topics' => $unknown,
        ];
    }

    /**
     * Imports a validated package: articles, subject bindings and import record together, or nothing at all.
     *
     * Without a supplement name the package is the primary catalog, recorded in the state row's own columns. With
     * one, it is a supplement package (such as the NPC articles), recorded under that name in supplements; its
     * catalog_version must start with "<name>-", which is how its stored articles are told apart. A supplement needs
     * the primary catalog imported first. Neither kind may rewrite a topic the other owns.
     *
     * @param array{catalog_version: string, articles_sha256: string, manifest_sha256: string, row_count: int,
     *     rows: list<array<string, string>>, subjects?: list<array{plugin: string, formid: string, topic: string}>,
     *     reader_tags?: array<string, string>} $package
     * @return array<string, mixed>
     * @throws DomainException With the COLLISION code when a package topic is an authored custom-only topic, the
     *     OWNED code when it belongs to the other kind of package, or the SUBJECT_UNKNOWN_TOPIC code when a subject
     *     names a topic neither the package nor the database has.
     */
    public static function importCatalog(array $package, DateTimeImmutable $now, ?string $supplement = null): array
    {
        if ($supplement !== null && !str_starts_with($package['catalog_version'], $supplement . '-')) {
            throw new DomainException(self::OWNED . ": supplement '{$supplement}' must have a catalog_version starting with '{$supplement}-'.");
        }

        return OghmaCatalogStateDAO::withLock(static function () use ($package, $now, $supplement): array {
            if ($supplement !== null) {
                self::requireImported();
            }
            $topics = array_map(static fn (array $row): string => $row['topic'], $package['rows']);
            $collisions = OghmaCustomDAO::customOnlyTopicsIn($topics);
            if ($collisions !== []) {
                throw new DomainException(
                    self::COLLISION . ': ' . count($collisions) . ' package topic(s) are authored custom-only topics: '
                    . implode(', ', array_slice($collisions, 0, self::NAMED_COLLISIONS))
                    . '. Export, review and resolve them before importing; nothing was imported.'
                );
            }
            $owned = self::ownedElsewhere($topics, $supplement);
            if ($owned !== []) {
                throw new DomainException(
                    self::OWNED . ': ' . count($owned) . ' package topic(s) belong to another catalog package: '
                    . implode(', ', array_slice($owned, 0, self::NAMED_COLLISIONS)) . '; nothing was imported.'
                );
            }

            $subjects = $package['subjects'] ?? [];
            $readerTags = $package['reader_tags'] ?? [];
            $unknown = self::unknownSubjectTopics(self::boundTopics($subjects, $readerTags), array_flip($topics));
            if ($unknown !== []) {
                throw new DomainException(
                    self::SUBJECT_UNKNOWN_TOPIC . ': ' . count($unknown) . ' subject topic(s) are neither package articles nor stored topics: '
                    . implode(', ', array_slice($unknown, 0, self::NAMED_COLLISIONS)) . '; nothing was imported.'
                );
            }

            $stored = OghmaArticleDAO::checksums();
            $counts = OghmaArticleDAO::saveRows($package['rows'], $stored, $package['catalog_version'], $now);
            $subjectCounts = OghmaSubjectDAO::saveRows($subjects, OghmaSubjectDAO::topicsByKey(), $package['catalog_version'], $now);
            $readerCounts = OghmaSubjectDAO::saveReaderTags($readerTags, OghmaSubjectDAO::readerTagsByTopic(), $package['catalog_version'], $now);
            $marker = [$package['catalog_version'], $package['articles_sha256'], $package['manifest_sha256'], $package['row_count'], $now];
            if ($supplement === null) {
                OghmaCatalogStateDAO::writeMarker(...$marker);
            } else {
                OghmaCatalogStateDAO::writeSupplementMarker($supplement, ...$marker);
            }

            return [
                'catalog_version' => $package['catalog_version'],
                ...$counts,
                'kept_absent' => count(self::keptAbsent($stored, array_flip($topics), $supplement)),
                'custom_rows' => OghmaCustomDAO::count(),
                'subjects' => $subjectCounts,
                'reader_tags' => $readerCounts,
            ];
        });
    }

    /**
     * Returns the topics a package's subjects and reader tags name, each once, in the shape unknownSubjectTopics() reads.
     *
     * @param list<array{plugin: string, formid: string, topic: string}> $subjects
     * @param array<string, string> $readerTags
     * @return list<array{topic: string}>
     */
    private static function boundTopics(array $subjects, array $readerTags): array
    {
        $topics = array_fill_keys(array_column($subjects, 'topic'), true) + array_fill_keys(array_map('strval', array_keys($readerTags)), true);

        return array_map(static fn (string $topic): array => ['topic' => $topic], array_map('strval', array_keys($topics)));
    }

    /**
     * Returns the given topics that are stored by the other kind of package, sorted.
     *
     * For a supplement, that is every stored topic whose catalog version does not start with "<name>-". For the
     * primary catalog, it is every stored topic whose catalog version starts with an imported supplement's prefix.
     *
     * @param list<string> $topics
     * @return list<string>
     */
    private static function ownedElsewhere(array $topics, ?string $supplement): array
    {
        $prefixes = array_map(static fn (string $name): string => $name . '-', array_keys(self::current()?->getSupplements() ?? []));
        $owned = [];
        foreach (OghmaArticleDAO::catalogVersionsOf($topics) as $topic => $version) {
            if ($supplement !== null ? !str_starts_with($version, $supplement . '-') : self::startsWithAny($version, $prefixes)) {
                $owned[] = $topic;
            }
        }
        sort($owned, SORT_STRING);

        return $owned;
    }

    /**
     * Returns the stored topics of this package kind that the package no longer has; they are kept.
     *
     * @param array<string, string> $stored Topic => checksum.
     * @param array<string, mixed> $packageTopics
     * @return list<string>
     */
    private static function keptAbsent(array $stored, array $packageTopics, ?string $supplement): array
    {
        $absent = array_keys(array_diff_key($stored, $packageTopics));
        if ($absent === []) {
            return [];
        }
        $prefixes = array_map(static fn (string $name): string => $name . '-', array_keys(self::current()?->getSupplements() ?? []));
        $kept = [];
        foreach (OghmaArticleDAO::catalogVersionsOf(array_map('strval', $absent)) as $topic => $version) {
            $mine = $supplement !== null ? str_starts_with($version, $supplement . '-') : !self::startsWithAny($version, $prefixes);
            if ($mine) {
                $kept[] = $topic;
            }
        }

        return $kept;
    }

    /**
     * Tells whether the text starts with one of the prefixes.
     *
     * @param list<string> $prefixes
     */
    private static function startsWithAny(string $text, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($text, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the subject topics that are neither among the package's topics nor stored articles or custom-only topics.
     *
     * @param list<array{plugin: string, formid: string, topic: string}> $subjects
     * @param array<string, mixed> $packageTopics Topic => anything.
     * @return list<string>
     */
    private static function unknownSubjectTopics(array $subjects, array $packageTopics): array
    {
        $outside = [];
        foreach ($subjects as $subject) {
            if (!isset($packageTopics[$subject['topic']])) {
                $outside[$subject['topic']] = true;
            }
        }

        return OghmaSubjectDAO::unknownTopics(array_map('strval', array_keys($outside)));
    }
}
