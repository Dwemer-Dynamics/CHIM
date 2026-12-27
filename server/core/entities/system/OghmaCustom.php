<?php

/**
 * Provides application-facing operations for authored Oghma additions (core_oghma_custom).
 *
 * These operations are the only way additions should be written, because
 * they keep the rules a generic editor cannot see: the server decides kind
 * (from whether a supplied article has the topic, under the Oghma lock) and
 * source, an author cannot change kind, source or provenance afterwards,
 * text and tags are validated and bounded, and a custom-only topic always
 * keeps some text. Clearing a field only clears the authored value; the
 * supplied article is never touched. Changes apply to prompts built
 * afterwards, not to prompts already sent.
 *
 * The retired race, faction, always-include and version columns are gone
 * from the table. Writes and imports that still name them ignore them.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaCatalogStateDAO;
use Chim\Core\DbManager\Dao\OghmaCustomDAO;
use Chim\Core\Entities\Base\AbstractOghmaCustom;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use OutOfBoundsException;
use RuntimeException;

class OghmaCustom extends AbstractOghmaCustom
{
    use CopiesMappedEntity;

    // What a row is: additions to a supplied article, or a topic of its own.
    public const KIND_ADDITION = 'addition';
    public const KIND_CUSTOM_ONLY = 'custom_only';

    // Who wrote a row: an author, or a reviewed import from an older installation. Gameplay never writes here (core_oghma_update does).
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_LEGACY = 'legacy';
    // Stored from an uploaded additions file; the library pages show it, and legacy, as Custom and manual as Manual.
    public const SOURCE_IMPORT = 'import';
    public const SOURCES = [self::SOURCE_MANUAL, self::SOURCE_LEGACY, self::SOURCE_IMPORT];

    // The columns an author writes, with the level each belongs to.
    public const AUTHORED_FIELDS = [
        'basic_text' => OghmaValues::LEVEL_BASIC,
        'basic_tags' => OghmaValues::LEVEL_BASIC,
        'advanced_text' => OghmaValues::LEVEL_ADVANCED,
        'advanced_tags' => OghmaValues::LEVEL_ADVANCED,
    ];

    // Retired retrieval keys. Older writes and files may still name them; they are ignored.
    public const RETIRED_RETRIEVAL_FIELDS = [
        'known_by_races' => true,
        'known_by_factions' => true,
        'always_include' => true,
        'version_key' => true,
        'version_priority' => true,
    ];

    // The columns only the server sets. A client may send them back unchanged, never different.
    public const SERVER_FIELDS = ['kind', 'source', 'provenance', 'plugin_id', 'created_at', 'updated_at'];

    // Provenance key naming the plugin that owns a row of its manifest "content.lore".
    public const PLUGIN_PROVENANCE = 'plugin';

    // Error code of a write that clashes with what is stored, at the start of the exception message.
    public const CONFLICT = 'oghma_custom_conflict';

    // Most rows the table may hold, and largest provenance kept per row.
    public const MAX_ROWS = 5000;
    private const MAX_PROVENANCE_BYTES = 16384;

    private const EXPORT_TIME_FORMAT = 'Y-m-d\TH:i:s.uP';

    /**
     * Returns the additions of one topic, or null when there are none.
     */
    public static function find(string $topic): ?self
    {
        $custom = OghmaCustomDAO::find($topic);

        return $custom === null ? null : self::copyOf($custom);
    }

    /**
     * Stores new authored additions for a topic and returns them as stored.
     *
     * The values hold topic and any of the AUTHORED_FIELDS. kind becomes
     * "addition" when a supplied article has the topic and "custom_only"
     * otherwise; source becomes "manual", or "import" with plugin_id for a
     * plugin's row (core()->oghma()). It is refused until a catalog is
     * imported, because kind could not be decided yet.
     *
     * @param array<string, mixed> $values Column => value.
     * @throws InvalidArgumentException When a value is invalid or a server column is given.
     * @throws RuntimeException With the OghmaCatalogState::NOT_IMPORTED code when no catalog was imported yet.
     * @throws DomainException With the CONFLICT code when the topic already has additions or the table is full.
     */
    public static function create(array $values, DateTimeImmutable $now, ?string $pluginId = null): self
    {
        foreach (array_keys($values) as $column) {
            if (in_array($column, self::SERVER_FIELDS, true)) {
                throw new InvalidArgumentException("{$column} is set by the server and cannot be given.");
            }
        }
        $topic = OghmaValues::validateTopic($values['topic'] ?? null);
        unset($values['topic']);
        OghmaCatalogStateDAO::withLock(static function () use ($topic, $values, $now, $pluginId): void {
            OghmaCatalogState::requireImported();
            if (OghmaCustomDAO::find($topic) !== null) {
                throw new DomainException(self::CONFLICT . ": topic '{$topic}' already has additions; change them instead.");
            }
            if (OghmaCustomDAO::count() >= self::MAX_ROWS) {
                throw new DomainException(self::CONFLICT . ': at most ' . self::MAX_ROWS . ' topics can have additions.');
            }
            $kind = OghmaArticleDAO::exists($topic) ? self::KIND_ADDITION : self::KIND_CUSTOM_ONLY;
            $authored = self::validateAuthored($values, $kind === self::KIND_CUSTOM_ONLY);
            $row = ['topic' => $topic, 'kind' => $kind, 'source' => $pluginId === null ? self::SOURCE_MANUAL : self::SOURCE_IMPORT,
                'provenance' => [], 'plugin_id' => $pluginId] + $authored + array_fill_keys(array_keys(self::AUTHORED_FIELDS), null);
            self::requireTextForCustomOnly($row);
            OghmaCustomDAO::insert(self::withDefaultTags($row), $now, $now);
        });

        return self::find($topic) ?? throw new OutOfBoundsException("No additions for topic '{$topic}'.");
    }

    /**
     * Changes only the given authored columns of a topic; null or blank clears one. Returns the row as stored.
     *
     * topic and the server columns may be sent back unchanged, so a client
     * can send a whole record it has read, but they cannot be changed.
     *
     * @param array<string, mixed> $values Column => new value.
     * @throws InvalidArgumentException When a value is invalid, a server column changes, or a custom-only topic
     *     would lose all text. Retired retrieval keys are ignored.
     * @throws OutOfBoundsException When the topic has no additions, or none $pluginId wrote through core()->oghma().
     */
    public static function update(string $topic, array $values, DateTimeImmutable $now, ?string $pluginId = null): self
    {
        OghmaCatalogStateDAO::withLock(static function () use ($topic, $values, $now, $pluginId): void {
            $current = self::find($topic);
            if ($current === null || ($pluginId !== null && !$current->isRuntimeRowOf($pluginId))) {
                throw new OutOfBoundsException("No additions for topic '{$topic}'.");
            }
            $stored = $current->exportRow() + ['plugin_id' => $current->getPluginId()];
            // Times are always the server's own, so whatever a client sends back for them is ignored.
            unset($values['created_at'], $values['updated_at']);
            foreach (['topic', 'kind', 'source', 'provenance', 'plugin_id'] as $column) {
                if (array_key_exists($column, $values)) {
                    $same = $column === 'provenance' ? $values[$column] == $stored[$column] : $values[$column] === $stored[$column];
                    if (!$same) {
                        throw new InvalidArgumentException("{$column} is set by the server and cannot be changed.");
                    }
                    unset($values[$column]);
                }
            }
            $changes = self::validateAuthored($values, $stored['kind'] === self::KIND_CUSTOM_ONLY);
            $merged = array_replace($stored, $changes);
            self::requireTextForCustomOnly($merged);
            $normalized = self::withDefaultTags($merged);
            $changes = array_replace($changes, array_diff_assoc(
                array_intersect_key($normalized, self::AUTHORED_FIELDS),
                array_intersect_key($merged, self::AUTHORED_FIELDS)
            ));
            if ($changes !== []) {
                OghmaCustomDAO::updateAuthored($topic, $changes, $now);
            }
        });

        return self::find($topic) ?? throw new OutOfBoundsException("No additions for topic '{$topic}'.");
    }

    /**
     * Deletes all additions of a topic. For a custom-only topic this deletes the whole topic.
     *
     * @throws OutOfBoundsException When the topic has no additions, or none $pluginId wrote through core()->oghma().
     */
    public static function remove(string $topic, ?string $pluginId = null): void
    {
        OghmaCatalogStateDAO::withLock(static function () use ($topic, $pluginId): void {
            if ($pluginId !== null && !(self::find($topic)?->isRuntimeRowOf($pluginId) ?? false)) {
                throw new OutOfBoundsException("No additions for topic '{$topic}'.");
            }
            if (!OghmaCustomDAO::delete($topic)) {
                throw new OutOfBoundsException("No additions for topic '{$topic}'.");
            }
        });
    }

    /**
     * Returns the imported catalog version and every stored row for export, read together under the Oghma lock.
     *
     * Each row carries factory_row_sha256: the checksum the supplied article
     * of its topic has at export time, or null when no supplied article has
     * the topic. It is not the article an addition was first written against.
     *
     * @return array{catalog_version: ?string, rows: list<array<string, mixed>>}
     */
    public static function exportAll(): array
    {
        return OghmaCatalogStateDAO::withLock(static function (): array {
            $rows = [];
            $checksums = OghmaArticleDAO::checksums();
            foreach (OghmaCustomDAO::all() as $row) {
                // A plugin's lore travels with the plugin, never in an export.
                if (self::pluginOf($row) !== null || $row['plugin_id'] !== null) {
                    continue;
                }
                $row = self::withDefaultTags($row);
                $rows[] = [
                    'topic' => (string) $row['topic'],
                    'kind' => (string) $row['kind'],
                    'source' => (string) $row['source'],
                    'basic_text' => $row['basic_text'],
                    'basic_tags' => $row['basic_tags'],
                    'advanced_text' => $row['advanced_text'],
                    'advanced_tags' => $row['advanced_tags'],
                    'provenance' => $row['provenance'],
                    'created_at' => (new DateTimeImmutable((string) $row['created_at']))->format(self::EXPORT_TIME_FORMAT),
                    'updated_at' => (new DateTimeImmutable((string) $row['updated_at']))->format(self::EXPORT_TIME_FORMAT),
                    'factory_row_sha256' => $checksums[(string) $row['topic']] ?? null,
                ];
            }

            return ['catalog_version' => OghmaCatalogState::current()?->getCatalogVersion(), 'rows' => $rows];
        });
    }

    /**
     * Makes the rows owned by plugins match the lore of the enabled ones; returns what changed.
     *
     * An owned row is stored as source import with provenance {"plugin": <id>}, so library pages show it as
     * Custom. Rows of a plugin that is no longer in $lore, or of a topic it no longer lists, are deleted; a
     * listed topic is added or brought back to the plugin's text. A topic that already has additions of
     * another owner (typed, uploaded or another plugin's) is left alone and counted as skipped, as is an article
     * that breaks the usual rules. Nothing happens until a catalog is imported.
     *
     * @param array<string, list<array<string, mixed>>> $lore Enabled plugin id => its articles: topic and any AUTHORED_FIELDS.
     * @return array{added: int, updated: int, removed: int, skipped: list<string>}
     */
    public static function syncPluginLore(array $lore, DateTimeImmutable $now): array
    {
        return OghmaCatalogStateDAO::withLock(static function () use ($lore, $now): array {
            $result = ['added' => 0, 'updated' => 0, 'removed' => 0, 'skipped' => []];
            if (OghmaCatalogState::current()?->getCatalogVersion() === null) {
                return $result;
            }
            $wanted = [];
            foreach ($lore as $pluginId => $articles) {
                foreach ($articles as $article) {
                    try {
                        $topic = OghmaValues::validateTopic(is_array($article) ? ($article['topic'] ?? null) : null);
                    } catch (InvalidArgumentException) {
                        $result['skipped'][] = "{$pluginId}: an article without a valid topic";
                        continue;
                    }
                    $wanted[$topic] ??= ['plugin' => (string) $pluginId, 'values' => array_intersect_key($article, self::AUTHORED_FIELDS)];
                }
            }
            $stored = [];
            foreach (OghmaCustomDAO::all() as $row) {
                $owner = self::pluginOf($row);
                if ($owner !== null && ($wanted[$row['topic']]['plugin'] ?? null) !== $owner) {
                    OghmaCustomDAO::delete((string) $row['topic']);
                    $result['removed']++;
                    continue;
                }
                $stored[(string) $row['topic']] = $row;
            }
            foreach ($wanted as $topic => $entry) {
                $current = $stored[$topic] ?? null;
                if ($current !== null && self::pluginOf($current) !== $entry['plugin']) {
                    $result['skipped'][] = "{$entry['plugin']}: topic '{$topic}' already has additions";
                    continue;
                }
                try {
                    $kind = $current['kind'] ?? (OghmaArticleDAO::exists($topic) ? self::KIND_ADDITION : self::KIND_CUSTOM_ONLY);
                    $authored = self::validateAuthored($entry['values'], $kind === self::KIND_CUSTOM_ONLY)
                        + array_fill_keys(array_keys(self::AUTHORED_FIELDS), null);
                    $row = self::withDefaultTags(['topic' => $topic, 'kind' => $kind, 'source' => self::SOURCE_IMPORT,
                        'provenance' => [self::PLUGIN_PROVENANCE => $entry['plugin']], 'plugin_id' => $entry['plugin']] + $authored);
                    self::requireTextForCustomOnly($row);
                } catch (InvalidArgumentException $exception) {
                    $result['skipped'][] = "{$entry['plugin']}: topic '{$topic}': " . $exception->getMessage();
                    continue;
                }
                $values = array_intersect_key($row, self::AUTHORED_FIELDS);
                if ($current === null) {
                    if (OghmaCustomDAO::count() >= self::MAX_ROWS) {
                        $result['skipped'][] = "{$entry['plugin']}: topic '{$topic}': at most " . self::MAX_ROWS . ' topics can have additions';
                        continue;
                    }
                    OghmaCustomDAO::insert($row, $now, $now);
                    $result['added']++;
                } elseif ($values != array_intersect_key($current, self::AUTHORED_FIELDS)) {
                    OghmaCustomDAO::updateAuthored($topic, $values, $now);
                    $result['updated']++;
                }
            }

            return $result;
        });
    }

    /**
     * Inserts new authored rows from an automatic Data/CHIM file without touching existing custom topics.
     *
     * Returns deferred true when the base Oghma catalog has not been imported yet so the file can retry later.
     *
     * @param list<array<string, mixed>> $articles Entries holding topic and any AUTHORED_FIELDS.
     * @return array{deferred: bool, inserted: int, skipped: int, errors: list<string>}
     */
    public static function importAutoRows(array $articles, string $filename, DateTimeImmutable $now): array
    {
        if (OghmaCatalogState::current()?->getCatalogVersion() === null) {
            return ['deferred' => true, 'inserted' => 0, 'skipped' => 0, 'errors' => []];
        }

        return OghmaCatalogStateDAO::withLock(static function () use ($articles, $filename, $now): array {
            if (OghmaCatalogState::current()?->getCatalogVersion() === null) {
                return ['deferred' => true, 'inserted' => 0, 'skipped' => 0, 'errors' => []];
            }
            $stored = [];
            foreach (OghmaCustomDAO::all() as $row) {
                $stored[(string) $row['topic']] = true;
            }
            $result = ['deferred' => false, 'inserted' => 0, 'skipped' => 0, 'errors' => []];
            $count = count($stored);
            $seen = [];
            foreach ($articles as $index => $article) {
                if (!is_array($article)) {
                    $result['errors'][] = "row {$index}: expected object";
                    continue;
                }
                try {
                    $topic = OghmaValues::validateTopic($article['topic'] ?? null);
                } catch (InvalidArgumentException) {
                    $result['errors'][] = "row {$index}: invalid topic";
                    continue;
                }
                if (isset($seen[$topic]) || isset($stored[$topic])) {
                    $result['skipped']++;
                    continue;
                }
                $seen[$topic] = true;
                try {
                    $kind = OghmaArticleDAO::exists($topic) ? self::KIND_ADDITION : self::KIND_CUSTOM_ONLY;
                    $authored = self::validateAuthored(array_intersect_key($article, self::AUTHORED_FIELDS), $kind === self::KIND_CUSTOM_ONLY)
                        + array_fill_keys(array_keys(self::AUTHORED_FIELDS), null);
                    $row = self::withDefaultTags([
                        'topic' => $topic,
                        'kind' => $kind,
                        'source' => self::SOURCE_IMPORT,
                        'provenance' => ['auto_import' => $filename],
                        'plugin_id' => null,
                    ] + $authored);
                    self::requireTextForCustomOnly($row);
                } catch (InvalidArgumentException $exception) {
                    $result['errors'][] = "topic '{$topic}': " . $exception->getMessage();
                    continue;
                }
                if ($count >= self::MAX_ROWS) {
                    $result['errors'][] = "topic '{$topic}': at most " . self::MAX_ROWS . ' topics can have additions';
                    break;
                }
                OghmaCustomDAO::insert($row, $now, $now);
                $stored[$topic] = true;
                $count++;
                $result['inserted']++;
            }

            return $result;
        });
    }

    /**
     * Returns the plugin whose "content.lore" made a stored row, or null for any other row.
     *
     * Rows a plugin writes through core()->oghma() have its plugin_id but no such provenance, so syncing lore keeps them.
     *
     * @param array<string, mixed> $row A row of OghmaCustomDAO::all().
     */
    private static function pluginOf(array $row): ?string
    {
        $owner = is_array($row['provenance'] ?? null) ? ($row['provenance'][self::PLUGIN_PROVENANCE] ?? null) : null;

        return ($row['source'] ?? null) === self::SOURCE_IMPORT && is_string($owner) && $owner !== '' ? $owner : null;
    }

    /**
     * Returns the rows a plugin wrote through core()->oghma(), by topic, without those of its "content.lore".
     *
     * @return list<array<string, mixed>> Rows of OghmaCustomDAO::all().
     */
    public static function runtimeRowsOf(string $pluginId): array
    {
        return array_values(array_filter(
            OghmaCustomDAO::all(),
            static fn (array $row): bool => $row['plugin_id'] === $pluginId && self::pluginOf($row) === null
        ));
    }

    /**
     * Tells whether a plugin wrote this row through core()->oghma(): it owns it, and it did not come from its "content.lore".
     */
    private function isRuntimeRowOf(string $pluginId): bool
    {
        return $this->pluginId === $pluginId && self::pluginOf(['source' => $this->source, 'provenance' => $this->provenance]) === null;
    }

    /**
     * Stores exported or reviewed rows exactly as given, all of them or none.
     *
     * A row equal to the stored one is skipped. A topic stored with other
     * values, or whose kind does not match whether a supplied article has
     * the topic now, refuses the whole import: nothing is converted or
     * overwritten silently. Missing timestamps become now. It is refused
     * until a catalog is imported, because kinds could not be checked yet.
     *
     * @param list<array<string, mixed>> $rows
     * With dryRun, returns the validated rows and counts without inserting anything.
     * @return array{inserted: int, unchanged: int, rows?: list<array<string, mixed>>}
     * @throws InvalidArgumentException When a row is invalid.
     * @throws RuntimeException With the OghmaCatalogState::NOT_IMPORTED code when no catalog was imported yet.
     * @throws DomainException With the CONFLICT code, naming every clashing topic, when anything clashes.
     */
    public static function importRows(array $rows, DateTimeImmutable $now, bool $dryRun = false): array
    {
        $valid = [];
        foreach ($rows as $index => $row) {
            $checked = self::validateImportRow($row, $index, $now);
            if (isset($valid[$checked['topic']])) {
                throw new InvalidArgumentException("Row {$index} repeats topic '{$checked['topic']}'.");
            }
            $valid[$checked['topic']] = $checked;
        }

        return OghmaCatalogStateDAO::withLock(static function () use ($valid, $dryRun): array {
            OghmaCatalogState::requireImported();
            $stored = [];
            foreach (OghmaCustomDAO::all() as $row) {
                $stored[(string) $row['topic']] = self::withDefaultTags($row);
            }
            $conflicts = [];
            $new = [];
            foreach ($valid as $topic => $row) {
                $expectedKind = OghmaArticleDAO::exists($topic) ? self::KIND_ADDITION : self::KIND_CUSTOM_ONLY;
                if ($row['kind'] !== $expectedKind) {
                    $conflicts[] = "{$topic} (file says {$row['kind']}, catalog makes it {$expectedKind})";
                } elseif (isset($stored[$topic]) && !self::sameAuthoredRow($stored[$topic], $row)) {
                    $conflicts[] = "{$topic} (stored with other values)";
                } elseif (!isset($stored[$topic])) {
                    $new[] = $row;
                }
            }
            if ($conflicts !== []) {
                throw new DomainException(
                    self::CONFLICT . ': ' . count($conflicts) . ' topic(s) clash; nothing was imported: ' . implode('; ', array_slice($conflicts, 0, 50))
                );
            }
            if (count($stored) + count($new) > self::MAX_ROWS) {
                throw new DomainException(self::CONFLICT . ': at most ' . self::MAX_ROWS . ' topics can have additions; nothing was imported.');
            }
            if ($dryRun) {
                return ['inserted' => count($new), 'unchanged' => count($valid) - count($new), 'rows' => array_values($valid)];
            }
            foreach ($new as $row) {
                OghmaCustomDAO::insert($row, $row['created_at'], $row['updated_at']);
            }

            return ['inserted' => count($new), 'unchanged' => count($valid) - count($new)];
        });
    }

    /**
     * Returns this row in the export form: plain values, times as ISO 8601 text.
     *
     * @return array<string, mixed>
     */
    public function exportRow(): array
    {
        return [
            'topic' => $this->topic,
            'kind' => $this->kind,
            'source' => $this->source,
            'basic_text' => $this->basicText,
            'basic_tags' => $this->basicTags,
            'advanced_text' => $this->advancedText,
            'advanced_tags' => $this->advancedTags,
            'provenance' => $this->provenance,
            'created_at' => $this->createdAt->format(self::EXPORT_TIME_FORMAT),
            'updated_at' => $this->updatedAt->format(self::EXPORT_TIME_FORMAT),
        ];
    }

    /**
     * Validates the given authored columns and returns them in canonical form; anything else is refused.
     *
     * @param array<string, mixed> $values
     * @return array<string, string|bool|int|null>
     */
    private static function validateAuthored(array $values, bool $standalone): array
    {
        $valid = [];
        foreach ($values as $column => $value) {
            $column = (string) $column;
            if (array_key_exists($column, self::RETIRED_RETRIEVAL_FIELDS)) {
                continue;
            }
            $level = self::AUTHORED_FIELDS[$column] ?? throw new InvalidArgumentException("Unknown or read-only column '{$column}'.");
            $valid[$column] = str_ends_with($column, '_tags')
                ? OghmaValues::validateTags($value, $column, $level, $standalone)
                : OghmaValues::validateText($value, $column);
        }

        return $valid;
    }

    /** Gives text on standalone topics an explicit public tag when no tags are supplied. */
    private static function withDefaultTags(array $row): array
    {
        if ($row['kind'] === self::KIND_CUSTOM_ONLY) {
            foreach ([OghmaValues::LEVEL_BASIC, OghmaValues::LEVEL_ADVANCED] as $level) {
                if (trim((string) $row[$level . '_text']) !== '' && OghmaValues::parseTags($row[$level . '_tags']) === []) {
                    $row[$level . '_tags'] = OghmaValues::TAG_COMMON;
                }
            }
        }

        return $row;
    }

    /**
     * Refuses a custom-only topic without any text: it would be a topic nobody can ever know.
     *
     * @param array<string, mixed> $row
     */
    private static function requireTextForCustomOnly(array $row): void
    {
        if ($row['kind'] === self::KIND_CUSTOM_ONLY && $row['basic_text'] === null && $row['advanced_text'] === null) {
            throw new InvalidArgumentException(
                "Custom-only topic '{$row['topic']}' needs basic_text or advanced_text; delete it to remove it."
            );
        }
    }

    /**
     * Validates one imported row and returns it ready to store, times as dates.
     *
     * @return array<string, mixed>
     */
    private static function validateImportRow(mixed $row, int|string $index, DateTimeImmutable $now): array
    {
        if (!is_array($row) || array_is_list($row)) {
            throw new InvalidArgumentException("Row {$index} must be an object.");
        }
        $topic = OghmaValues::validateTopic($row['topic'] ?? null);
        $kind = $row['kind'] ?? null;
        if (!in_array($kind, [self::KIND_ADDITION, self::KIND_CUSTOM_ONLY], true)) {
            throw new InvalidArgumentException("Row {$index} ('{$topic}') has no valid kind.");
        }
        $source = $row['source'] ?? null;
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException("Row {$index} ('{$topic}') has no valid source.");
        }
        $provenance = $row['provenance'] ?? [];
        if (!is_array($provenance) || ($provenance !== [] && array_is_list($provenance))
            || strlen(json_encode((object) $provenance, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_PROVENANCE_BYTES) {
            throw new InvalidArgumentException("Row {$index} ('{$topic}') needs provenance as an object of at most " . self::MAX_PROVENANCE_BYTES . ' bytes.');
        }

        // Retired retrieval keys on an older export are ignored. The basic authored columns are what import.
        $authored = self::validateAuthored(array_intersect_key($row, self::AUTHORED_FIELDS), $kind === self::KIND_CUSTOM_ONLY)
            + array_fill_keys(array_keys(self::AUTHORED_FIELDS), null);
        // An uploaded row is stored as import whatever source the file names, so the page can tell uploads from typed entries.
        $checked = ['topic' => $topic, 'kind' => $kind, 'source' => self::SOURCE_IMPORT, 'provenance' => $provenance] + $authored;
        self::requireTextForCustomOnly($checked);
        foreach (['created_at', 'updated_at'] as $column) {
            $checked[$column] = $now;
            if (($row[$column] ?? null) !== null) {
                $time = is_string($row[$column]) ? DateTimeImmutable::createFromFormat(self::EXPORT_TIME_FORMAT, $row[$column]) : false;
                $errors = DateTimeImmutable::getLastErrors();
                $checked[$column] = $time !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                    ? $time : throw new InvalidArgumentException("Row {$index} ('{$topic}') has an invalid {$column}.");
            }
        }

        return self::withDefaultTags($checked);
    }

    /**
     * Tells whether a stored row and an imported one hold the same authored content and origin.
     *
     * @param array<string, mixed> $stored As read by the DAO.
     * @param array<string, mixed> $imported As validated for import.
     */
    private static function sameAuthoredRow(array $stored, array $imported): bool
    {
        // The source is not compared: re-importing an export of the same entries leaves them unchanged.
        foreach (['kind', ...array_keys(self::AUTHORED_FIELDS)] as $column) {
            if ($stored[$column] !== $imported[$column]) {
                return false;
            }
        }

        return $stored['provenance'] == $imported['provenance'];
    }
}
