<?php

/**
 * Reads and checks Oghma files, and hands them to the Oghma entities: the catalog package,
 * exports of authored additions, and edits taken from an older installation.
 *
 * A file is checked completely before anything is written: a package whose
 * checksums, row count or rows are wrong is refused as a whole. Importing is
 * always an explicit command or admin operation; gameplay never imports a package.
 *
 * Edits from an older installation are sorted, never guessed. Text that the
 * old installation appended to a supplied article, and tags it added, become
 * authored additions marked source "legacy". Anything else, such as a
 * rewritten article, removed tags or a topic the catalog does not have, goes
 * to a review file with the full old row, so a person decides what it should
 * become. Sorting reads only the given file and the pinned package.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Core\Entities\System\OghmaValues;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

final class OghmaImporter
{
    // The catalog package shipped with the server.
    public const BUNDLED_PACKAGE = __DIR__ . '/../../resources/oghma/skyrim-official-20260814-v2.0';
    // Supplement packages shipped with the server, by name: imported after the primary catalog, each recorded apart.
    public const BUNDLED_SUPPLEMENTS = [
        'npcs' => __DIR__ . '/../../resources/oghma/npcs/skyrim-vanilla-v1',
    ];

    // Formats of the files this class reads and writes.
    public const PACKAGE_FORMAT = 'chim-oghma-catalog';
    public const CUSTOM_FORMAT = 'chim-oghma-custom';
    public const REVIEW_FORMAT = 'chim-oghma-legacy-review';
    private const FORMAT_VERSION = 1;

    // The fields of a package row, in the order its row checksum covers them.
    private const PACKAGE_ROW_FIELDS = [
        'topic', 'aliases', 'retrieval_phrases', 'topic_desc', 'knowledge_class',
        'topic_desc_basic', 'knowledge_class_basic', 'tags', 'category',
    ];

    // Package field => stored column. The topic is stored in canonical form.
    private const PACKAGE_COLUMNS = [
        'aliases' => 'aliases',
        'retrieval_phrases' => 'retrieval_phrases',
        'topic_desc_basic' => 'basic_text',
        'knowledge_class_basic' => 'basic_tags',
        'topic_desc' => 'advanced_text',
        'knowledge_class' => 'advanced_tags',
        'tags' => 'keywords',
        'category' => 'category',
    ];

    // Old-installation text and tag fields, by level.
    private const LEGACY_LEVELS = [
        OghmaValues::LEVEL_BASIC => ['text' => 'topic_desc_basic', 'tags' => 'knowledge_class_basic'],
        OghmaValues::LEVEL_ADVANCED => ['text' => 'topic_desc', 'tags' => 'knowledge_class'],
    ];

    // Largest files read, and most rows in a legacy file.
    private const MAX_MANIFEST_BYTES = 1048576;
    private const MAX_ARTICLES_BYTES = 33554432;
    private const MAX_CUSTOM_BYTES = 16777216;
    public const MAX_LEGACY_BYTES = 67108864;
    private const MAX_LEGACY_ROWS = 20000;

    // Optional subject file: which topic is the article about an NPC base record.
    private const MAX_SUBJECTS_BYTES = 8388608;
    private const MAX_SUBJECTS = 50000;
    private const SUBJECT_FIELDS = ['plugin', 'formid', 'topic'];
    private const PLUGIN_PATTERN = '/^[^\x00-\x1f\/\\\\:*?"<>|]{1,250}\.(esm|esp|esl)$/D';
    private const FORMID_PATTERN = '/^[0-9A-Fa-f]{8}$/D';
    // Optional reader tags file: the knowledge tags an NPC with an article carries when it reads.
    private const MAX_READER_TAGS_BYTES = 8388608;
    private const MAX_READER_TOPICS = 50000;

    private const SHA256_PATTERN = '/^[a-f0-9]{64}$/D';
    private const VERSION_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,63}$/D';

    /**
     * Reads a catalog package and checks it completely: manifest, file size and checksum, row count, every row checksum, unique topics,
     * and the optional subjects.json (see loadSubjects()).
     *
     * @return array{catalog_version: string, articles_sha256: string, manifest_sha256: string, row_count: int,
     *     rows: list<array<string, string>>, subjects: list<array{plugin: string, formid: string, topic: string}>,
     *     reader_tags: array<string, string>}
     * @throws InvalidArgumentException When anything in the package is wrong; nothing is half read.
     */
    public static function loadPackage(string $directory): array
    {
        $manifestRaw = self::readFile($directory . '/manifest.json', self::MAX_MANIFEST_BYTES);
        $manifest = self::decodeObject($manifestRaw, 'manifest.json');
        if (($manifest['format'] ?? null) !== self::PACKAGE_FORMAT || ($manifest['format_version'] ?? null) !== self::FORMAT_VERSION) {
            throw new InvalidArgumentException('manifest.json is not a ' . self::PACKAGE_FORMAT . ' version ' . self::FORMAT_VERSION . ' manifest.');
        }
        $version = $manifest['catalog_version'] ?? null;
        if (!is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw new InvalidArgumentException('manifest.json has no valid catalog_version.');
        }
        if (($manifest['articles_file'] ?? null) !== 'articles.json'
            || !is_string($manifest['articles_sha256'] ?? null) || preg_match(self::SHA256_PATTERN, $manifest['articles_sha256']) !== 1
            || !is_int($manifest['articles_bytes'] ?? null) || !is_int($manifest['row_count'] ?? null)
            || ($manifest['row_fields'] ?? null) !== self::PACKAGE_ROW_FIELDS) {
            throw new InvalidArgumentException('manifest.json does not describe articles.json with its size, checksum, row count and row fields.');
        }

        $articlesRaw = self::readFile($directory . '/articles.json', self::MAX_ARTICLES_BYTES);
        $articlesSha256 = hash('sha256', $articlesRaw);
        if (strlen($articlesRaw) !== $manifest['articles_bytes'] || !hash_equals($manifest['articles_sha256'], $articlesSha256)) {
            throw new InvalidArgumentException('articles.json does not match the size and SHA-256 in manifest.json.');
        }
        try {
            $articles = json_decode($articlesRaw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('articles.json is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($articles) || !array_is_list($articles) || count($articles) !== $manifest['row_count']) {
            throw new InvalidArgumentException('articles.json does not hold the ' . $manifest['row_count'] . ' rows manifest.json gives.');
        }

        $rows = [];
        foreach ($articles as $index => $article) {
            $row = self::packageRow($article, $index);
            if (isset($rows[$row['topic']])) {
                throw new InvalidArgumentException("articles.json row {$index} repeats topic '{$row['topic']}'.");
            }
            $rows[$row['topic']] = $row;
        }
        ksort($rows, SORT_STRING);

        return [
            'catalog_version' => $version,
            'articles_sha256' => $articlesSha256,
            'manifest_sha256' => hash('sha256', $manifestRaw),
            'row_count' => count($rows),
            'rows' => array_values($rows),
            'subjects' => self::loadSubjects($directory, $manifest),
            'reader_tags' => self::loadReaderTags($directory, $manifest),
        ];
    }

    /**
     * Reads the package's optional reader_tags.json, described in the manifest by its size, checksum and topic count.
     *
     * The file is one object: NPC topic => list of tags that NPC carries when it reads (its hold, factions, groups,
     * homes, trade and the people it knows). Tags are positive and never "common" or "esoteric"; each topic has at
     * most OghmaValues::MAX_TAGS. A topic must be an article of the package or one the database has (checked at import).
     *
     * @param array<string, mixed> $manifest
     * @return array<string, string> Canonical topic => canonical comma-separated tags, sorted by topic.
     * @throws InvalidArgumentException When the file or any entry is wrong.
     */
    private static function loadReaderTags(string $directory, array $manifest): array
    {
        if (!array_key_exists('reader_tags_file', $manifest)) {
            return [];
        }
        if ($manifest['reader_tags_file'] !== 'reader_tags.json'
            || !is_string($manifest['reader_tags_sha256'] ?? null) || preg_match(self::SHA256_PATTERN, $manifest['reader_tags_sha256']) !== 1
            || !is_int($manifest['reader_tags_bytes'] ?? null) || !is_int($manifest['reader_topic_count'] ?? null)
            || $manifest['reader_topic_count'] < 0 || $manifest['reader_topic_count'] > self::MAX_READER_TOPICS) {
            throw new InvalidArgumentException('manifest.json does not describe reader_tags.json with its size, checksum and topic count.');
        }
        $raw = self::readFile($directory . '/reader_tags.json', self::MAX_READER_TAGS_BYTES);
        if (strlen($raw) !== $manifest['reader_tags_bytes'] || !hash_equals($manifest['reader_tags_sha256'], hash('sha256', $raw))) {
            throw new InvalidArgumentException('reader_tags.json does not match the size and SHA-256 in manifest.json.');
        }
        try {
            $entries = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('reader_tags.json is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($entries) || ($entries !== [] && array_is_list($entries)) || count($entries) !== $manifest['reader_topic_count']) {
            throw new InvalidArgumentException('reader_tags.json is not an object of the ' . $manifest['reader_topic_count'] . ' topics manifest.json gives.');
        }
        $readerTags = [];
        foreach ($entries as $rawTopic => $tags) {
            $topic = OghmaValues::canonicalTopic((string) $rawTopic);
            if ($topic === null || isset($readerTags[$topic]) || !is_array($tags) || !array_is_list($tags) || count($tags) > OghmaValues::MAX_TAGS) {
                throw new InvalidArgumentException("reader_tags.json has an invalid, repeated or oversized entry for '{$rawTopic}'.");
            }
            foreach ($tags as $tag) {
                if (!is_string($tag) || OghmaValues::parseTags($tag) !== [$tag] || $tag[0] === '!' || in_array($tag, [OghmaValues::TAG_COMMON, 'esoteric'], true)) {
                    throw new InvalidArgumentException("reader_tags.json gives '{$rawTopic}' a tag that is not a plain knowledge tag.");
                }
            }
            $readerTags[$topic] = implode(', ', array_values(array_unique($tags)));
        }
        ksort($readerTags, SORT_STRING);

        return $readerTags;
    }

    /**
     * Reads the package's optional subjects.json, described in the manifest by its size, checksum and count.
     *
     * Each entry binds a base NPC record (plugin, local FormID) to one topic: an article of this package, or one
     * the database already has (checked at import). A package without subjects_file has no subjects.
     *
     * @param array<string, mixed> $manifest
     * @return list<array{plugin: string, formid: string, topic: string}> Sorted by plugin, then FormID.
     * @throws InvalidArgumentException When the file or any entry is wrong.
     */
    private static function loadSubjects(string $directory, array $manifest): array
    {
        if (!array_key_exists('subjects_file', $manifest)) {
            return [];
        }
        if ($manifest['subjects_file'] !== 'subjects.json'
            || !is_string($manifest['subjects_sha256'] ?? null) || preg_match(self::SHA256_PATTERN, $manifest['subjects_sha256']) !== 1
            || !is_int($manifest['subjects_bytes'] ?? null) || !is_int($manifest['subject_count'] ?? null)
            || $manifest['subject_count'] < 0 || $manifest['subject_count'] > self::MAX_SUBJECTS) {
            throw new InvalidArgumentException('manifest.json does not describe subjects.json with its size, checksum and subject count.');
        }
        $raw = self::readFile($directory . '/subjects.json', self::MAX_SUBJECTS_BYTES);
        if (strlen($raw) !== $manifest['subjects_bytes'] || !hash_equals($manifest['subjects_sha256'], hash('sha256', $raw))) {
            throw new InvalidArgumentException('subjects.json does not match the size and SHA-256 in manifest.json.');
        }
        try {
            $entries = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('subjects.json is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($entries) || !array_is_list($entries) || count($entries) !== $manifest['subject_count']) {
            throw new InvalidArgumentException('subjects.json does not hold the ' . $manifest['subject_count'] . ' subjects manifest.json gives.');
        }

        $subjects = [];
        foreach ($entries as $index => $entry) {
            if (!is_array($entry) || array_is_list($entry) || array_keys($entry) !== self::SUBJECT_FIELDS) {
                throw new InvalidArgumentException("subjects.json entry {$index} is not an object of plugin, formid and topic.");
            }
            $plugin = is_string($entry['plugin']) ? strtolower(trim($entry['plugin'])) : '';
            $formid = is_string($entry['formid']) ? strtoupper($entry['formid']) : '';
            $topic = is_string($entry['topic']) ? OghmaValues::canonicalTopic($entry['topic']) : null;
            if (preg_match(self::PLUGIN_PATTERN, $plugin) !== 1 || preg_match(self::FORMID_PATTERN, $formid) !== 1 || $topic === null) {
                throw new InvalidArgumentException("subjects.json entry {$index} has an invalid plugin, formid or topic.");
            }
            $key = $plugin . '|' . $formid;
            if (isset($subjects[$key])) {
                throw new InvalidArgumentException("subjects.json entry {$index} repeats {$plugin} {$formid}; a base record has one article.");
            }
            $subjects[$key] = ['plugin' => $plugin, 'formid' => $formid, 'topic' => $topic];
        }
        ksort($subjects, SORT_STRING);

        return array_values($subjects);
    }

    /**
     * Imports a checked package into the database, or with dryRun only tells what the import would do.
     *
     * @return array<string, mixed>
     */
    public static function importCatalog(string $directory, bool $dryRun, DateTimeImmutable $now, ?string $supplement = null): array
    {
        $package = self::loadPackage($directory);
        if ($dryRun) {
            return ['dry_run' => true, ...OghmaCatalogState::planImport($package, $supplement)];
        }

        return ['dry_run' => false, ...OghmaCatalogState::importCatalog($package, $now, $supplement)];
    }

    /**
     * Reads the bundled primary catalog and every bundled supplement, and checks that they never share a topic or a
     * subject's base record, so importing one can never rewrite the other.
     *
     * @return array{primary: array<string, mixed>, supplements: array<string, array<string, mixed>>}
     * @throws InvalidArgumentException When a package is invalid or two packages overlap.
     */
    public static function loadBundled(): array
    {
        $primary = self::loadPackage(self::BUNDLED_PACKAGE);
        $topics = array_fill_keys(array_column($primary['rows'], 'topic'), 'primary');
        $subjects = [];
        foreach ($primary['subjects'] as $subject) {
            $subjects[$subject['plugin'] . '|' . $subject['formid']] = 'primary';
        }
        $supplements = [];
        foreach (self::BUNDLED_SUPPLEMENTS as $name => $directory) {
            $package = self::loadPackage($directory);
            if (!str_starts_with($package['catalog_version'], $name . '-')) {
                throw new InvalidArgumentException("Supplement '{$name}' must have a catalog_version starting with '{$name}-'.");
            }
            foreach ($package['rows'] as $row) {
                if (isset($topics[$row['topic']])) {
                    throw new InvalidArgumentException("Supplement '{$name}' repeats topic '{$row['topic']}' of {$topics[$row['topic']]}.");
                }
                $topics[$row['topic']] = $name;
            }
            foreach ($package['subjects'] as $subject) {
                $key = $subject['plugin'] . '|' . $subject['formid'];
                if (isset($subjects[$key])) {
                    throw new InvalidArgumentException("Supplement '{$name}' binds {$subject['plugin']} {$subject['formid']} again.");
                }
                $subjects[$key] = $name;
            }
            $supplements[$name] = $package;
        }

        return ['primary' => $primary, 'supplements' => $supplements];
    }

    /**
     * Returns every authored addition as an export document that importCustom() reads back unchanged.
     *
     * The catalog version and the rows are read together under the Oghma
     * lock, so an import or edit running at the same time is either wholly
     * in the export or not at all.
     *
     * @return array<string, mixed>
     */
    public static function exportCustom(DateTimeImmutable $now): array
    {
        $export = OghmaCustom::exportAll();

        return [
            'format' => self::CUSTOM_FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'exported_at' => $now->format(DATE_ATOM),
            'catalog_version' => $export['catalog_version'],
            'rows' => $export['rows'],
        ];
    }

    /**
     * Imports an export document of authored additions: all rows, or none when any is invalid or clashes.
     * With dryRun, validates the same rules and returns normalized rows without writing.
     *
     * @return array<string, mixed>
     */
    public static function importCustom(string $json, DateTimeImmutable $now, bool $dryRun = false): array
    {
        if (strlen($json) > self::MAX_CUSTOM_BYTES) {
            throw new InvalidArgumentException('The additions file is larger than ' . self::MAX_CUSTOM_BYTES . ' bytes.');
        }
        $document = self::decodeObject($json, 'The additions file');
        if (($document['format'] ?? null) !== self::CUSTOM_FORMAT || ($document['format_version'] ?? null) !== self::FORMAT_VERSION
            || !is_array($document['rows'] ?? null) || !array_is_list($document['rows'])) {
            throw new InvalidArgumentException('The additions file is not a ' . self::CUSTOM_FORMAT . ' version ' . self::FORMAT_VERSION . ' document with a rows list.');
        }

        return OghmaCustom::importRows($document['rows'], $now, $dryRun);
    }

    /**
     * Sorts edits from an older installation into additions to import and rows a person must review.
     *
     * The legacy file is a list of old rows (or an object with a rows list),
     * each with topic and any of topic_desc, topic_desc_basic,
     * knowledge_class and knowledge_class_basic as the old installation
     * stored them. Other fields are kept as provenance. Every row of a topic
     * the file holds more than once goes to review as duplicate_topic, since
     * which one is right cannot be told.
     *
     * @return array{summary: array<string, int>, import: array<string, mixed>, review: array<string, mixed>}
     */
    public static function reviewLegacy(string $json, string $packageDirectory, DateTimeImmutable $now): array
    {
        if (strlen($json) > self::MAX_LEGACY_BYTES) {
            throw new InvalidArgumentException('The legacy file is larger than ' . self::MAX_LEGACY_BYTES . ' bytes.');
        }
        try {
            $legacy = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('The legacy file is not valid JSON: ' . $exception->getMessage());
        }
        $legacyRows = is_array($legacy) && !array_is_list($legacy) ? ($legacy['rows'] ?? null) : $legacy;
        if (!is_array($legacyRows) || !array_is_list($legacyRows) || count($legacyRows) > self::MAX_LEGACY_ROWS) {
            throw new InvalidArgumentException('The legacy file must be a list of at most ' . self::MAX_LEGACY_ROWS . ' rows.');
        }

        $package = self::loadPackage($packageDirectory);
        $factory = array_column($package['rows'], null, 'topic');
        $topicCounts = array_count_values(array_filter(array_map(self::legacyTopic(...), $legacyRows), 'is_string'));
        $duplicates = array_filter($topicCounts, static fn (int $count): bool => $count > 1);
        $imports = [];
        $reviews = [];
        $unchanged = 0;
        foreach ($legacyRows as $index => $legacyRow) {
            $topic = self::legacyTopic($legacyRow);
            $outcome = $topic !== null && isset($duplicates[$topic])
                ? ['topic' => $topic, 'legacy' => $legacyRow, 'factory_row_sha256' => $factory[$topic]['row_sha256'] ?? null, 'reasons' => ['duplicate_topic']]
                : self::sortLegacyRow($legacyRow, $index, $factory, $package['catalog_version']);
            if ($outcome === null) {
                $unchanged++;
            } elseif (isset($outcome['reasons'])) {
                $reviews[] = $outcome;
            } else {
                $imports[] = $outcome;
            }
        }

        return [
            'summary' => [
                'legacy_rows' => count($legacyRows),
                'unchanged' => $unchanged,
                'additions' => count($imports),
                'review' => count($reviews),
                'duplicate_topics' => count($duplicates),
            ],
            'import' => [
                'format' => self::CUSTOM_FORMAT,
                'format_version' => self::FORMAT_VERSION,
                'exported_at' => $now->format(DATE_ATOM),
                'catalog_version' => $package['catalog_version'],
                'rows' => $imports,
            ],
            'review' => [
                'format' => self::REVIEW_FORMAT,
                'format_version' => self::FORMAT_VERSION,
                'created_at' => $now->format(DATE_ATOM),
                'catalog_version' => $package['catalog_version'],
                'rows' => $reviews,
            ],
        ];
    }

    /**
     * Checks one package row and returns it as stored: canonical topic, stored column names and its checksum.
     *
     * @return array<string, string>
     */
    private static function packageRow(mixed $article, int $index): array
    {
        if (!is_array($article) || array_is_list($article)) {
            throw new InvalidArgumentException("articles.json row {$index} is not an object.");
        }
        $ordered = [];
        foreach (self::PACKAGE_ROW_FIELDS as $field) {
            if (!is_string($article[$field] ?? null) || !mb_check_encoding($article[$field], 'UTF-8')) {
                throw new InvalidArgumentException("articles.json row {$index} has no text '{$field}'.");
            }
            $ordered[$field] = $article[$field];
        }
        $checksum = hash('sha256', json_encode($ordered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (!is_string($article['row_sha256'] ?? null) || !hash_equals($checksum, $article['row_sha256'])) {
            throw new InvalidArgumentException("articles.json row {$index} ('{$ordered['topic']}') does not match its row_sha256.");
        }

        $topic = OghmaValues::canonicalTopic($ordered['topic']);
        if ($topic === null || (trim($ordered['topic_desc']) === '' && trim($ordered['topic_desc_basic']) === '')) {
            throw new InvalidArgumentException("articles.json row {$index} has an invalid topic or no text.");
        }
        foreach (['knowledge_class', 'knowledge_class_basic'] as $field) {
            if (count(OghmaValues::parseTags($ordered[$field])) !== count(array_filter(array_map('trim', explode(',', $ordered[$field])), 'strlen'))) {
                throw new InvalidArgumentException("articles.json row {$index} ('{$topic}') has an unreadable tag in {$field}.");
            }
        }

        $row = ['topic' => $topic];
        foreach (self::PACKAGE_COLUMNS as $field => $column) {
            $row[$column] = $ordered[$field];
        }
        $row['row_sha256'] = $checksum;

        return $row;
    }

    /**
     * Sorts one old row: null when it equals the supplied article, an addition to import, or a review entry with reasons.
     *
     * @param array<string, array<string, string>> $factory Package rows by topic.
     * @return array<string, mixed>|null
     */
    private static function sortLegacyRow(mixed $legacyRow, int $index, array $factory, string $catalogVersion): ?array
    {
        if (!is_array($legacyRow) || array_is_list($legacyRow)) {
            return ['topic' => null, 'reasons' => ['not_an_object'], 'legacy' => $legacyRow, 'factory_row_sha256' => null];
        }
        $topic = self::legacyTopic($legacyRow);
        $article = $topic === null ? null : ($factory[$topic] ?? null);
        $review = ['topic' => $topic, 'legacy' => $legacyRow, 'factory_row_sha256' => $article['row_sha256'] ?? null];
        if ($topic === null) {
            return $review + ['reasons' => ['invalid_topic']];
        }
        if ($article === null) {
            return $review + ['reasons' => ['not_in_catalog']];
        }

        $reasons = [];
        $additions = [];
        foreach (self::LEGACY_LEVELS as $level => $fields) {
            $oldText = $legacyRow[$fields['text']] ?? null;
            if (is_string($oldText)) {
                $factoryText = trim($article[$level . '_text']);
                $oldText = trim($oldText);
                if ($oldText !== $factoryText) {
                    if ($factoryText === '' || !str_starts_with($oldText, $factoryText) || trim(substr($oldText, strlen($factoryText))) === '') {
                        $reasons[] = "text_rewritten_{$level}";
                    } else {
                        $additions[$level . '_text'] = trim(substr($oldText, strlen($factoryText)));
                    }
                }
            } elseif ($oldText !== null) {
                $reasons[] = "text_not_text_{$level}";
            }

            $oldTags = $legacyRow[$fields['tags']] ?? null;
            if (is_string($oldTags)) {
                $old = OghmaValues::parseTags($oldTags);
                $supplied = OghmaValues::parseTags($article[$level . '_tags']);
                if (array_diff($supplied, $old) !== []) {
                    $reasons[] = "tags_removed_{$level}";
                }
                $extra = array_values(array_diff($old, $supplied));
                if ($extra !== []) {
                    $additions[$level . '_tags'] = implode(', ', $extra);
                }
            } elseif ($oldTags !== null) {
                $reasons[] = "tags_not_text_{$level}";
            }
        }

        if ($reasons === [] && $additions === []) {
            return null;
        }
        $row = [
            'topic' => $topic,
            'kind' => OghmaCustom::KIND_ADDITION,
            'source' => OghmaCustom::SOURCE_LEGACY,
            'basic_text' => $additions['basic_text'] ?? null,
            'basic_tags' => $additions['basic_tags'] ?? null,
            'advanced_text' => $additions['advanced_text'] ?? null,
            'advanced_tags' => $additions['advanced_tags'] ?? null,
            'provenance' => [
                'origin' => 'legacy_review',
                'legacy_row_index' => $index,
                'legacy_fields' => array_diff_key($legacyRow, array_flip(['topic', 'topic_desc', 'topic_desc_basic', 'knowledge_class', 'knowledge_class_basic'])),
                'factory_row_sha256' => $article['row_sha256'],
                'catalog_version' => $catalogVersion,
            ],
            'created_at' => null,
            'updated_at' => null,
        ];
        if ($reasons === []) {
            $reasons = self::invalidAdditionReasons($row);
        }

        return $reasons === [] ? $row : $review + ['reasons' => $reasons];
    }

    /**
     * Returns the canonical topic of an old row, or null when it is not an object with a valid topic.
     */
    private static function legacyTopic(mixed $legacyRow): ?string
    {
        if (!is_array($legacyRow) || array_is_list($legacyRow) || !is_string($legacyRow['topic'] ?? null)) {
            return null;
        }

        return OghmaValues::canonicalTopic($legacyRow['topic']);
    }

    /**
     * Returns why a sorted addition could not be stored, such as text that is too long; empty when it can be.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function invalidAdditionReasons(array $row): array
    {
        $reasons = [];
        foreach (OghmaCustom::AUTHORED_FIELDS as $column => $level) {
            try {
                if (str_ends_with($column, '_tags')) {
                    OghmaValues::validateTags($row[$column], $column, $level);
                } else {
                    OghmaValues::validateText($row[$column], $column);
                }
            } catch (InvalidArgumentException $exception) {
                $reasons[] = 'invalid_addition: ' . $exception->getMessage();
            }
        }
        if (strlen(json_encode($row['provenance'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 16384) {
            $reasons[] = 'provenance_too_large';
        }

        return $reasons;
    }

    /**
     * Reads a whole file of at most the given size.
     */
    private static function readFile(string $path, int $maxBytes): string
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > $maxBytes) {
            throw new InvalidArgumentException("{$path} is missing, unreadable or larger than {$maxBytes} bytes.");
        }
        $content = file_get_contents($path);

        return $content === false ? throw new InvalidArgumentException("{$path} cannot be read.") : $content;
    }

    /**
     * Decodes a JSON object, explaining which file is wrong when it is not one.
     *
     * @return array<string, mixed>
     */
    private static function decodeObject(string $json, string $what): array
    {
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("{$what} is not valid JSON: " . $exception->getMessage());
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException("{$what} must be a JSON object.");
        }

        return $decoded;
    }
}
