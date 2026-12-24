<?php

/**
 * Applies factory biographies at registration or by explicit import, through a reviewed identity map.
 *
 * Stock imports prefer the reviewed placement and base, even after a race change.
 * A unique canonical name may identify an eligible actor within the same race family.
 * CSV imports still require a reviewed placement and base. Neither path registers actors.
 *
 * Only NULL columns can be filled. The manual import requires opt-in. A
 * stored value, an empty one included, is always kept. Because the editor
 * stores a cleared field as NULL, an empty column may be a deliberate clear,
 * so without the opt-in a run only reports what it would fill. The import is
 * recorded once per NPC outside core_npc, so a later run, or a run after
 * loading an older save, never fills a field again. Fields: short
 * description (core), background (npc_static_bio, with the catalog's skills
 * text as expertise), personality, speech style, appearance, occupation,
 * goals, sentiments, Oghma knowledge tags and voice (voiceid, NULL in every shipped row, so it is reported as
 * no_catalog_value and no voice is assigned). Catalog goals are filled only
 * when every line is an explicit "* text" bullet, as active goals with ids
 * taken from their text
 * (NpcProfileValues::parseCatalogGoals()); other goals text is reported as
 * unusual_catalog_value and never filled. Stock sentiments (core_npc.sentiments) are seeds: when the
 * NPC is registered, SentimentSeeds starts its NPC -> NPC sentiments from them in the active save. NPC -> NPC
 * learning comes later, and they never start feelings toward the player.
 * Voice filters, race, gender, translations and an NPC's own notes are not
 * imported, and an NPC's Custom text (core_npc_custom) is never read or
 * written.
 *
 * A CSV in the original CHIM bio_templates format can take the place of the
 * catalog (runCsv()): its rows reach NPCs only through their npc_name in the
 * same identity map, by the same rules and into the same ledger, so it fills
 * only NPCs never imported before. Its voiceid and oghma_knowledge_tags are imported; its
 * tts_filter_preset, like its identity, sentiments and legacy relationships columns, is not.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\NpcBiographyImportDAO;
use Chim\Core\Entities\Base\AbstractNpcBiographyImport;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

class NpcBiographyImport extends AbstractNpcBiographyImport
{
    public const CATALOG_FILE = __DIR__ . '/../../../data/npc_biographies.json';
    public const IDENTITY_FILE = __DIR__ . '/../../../data/npc_biography_identities.json';
    public const CATALOG_VERSION = '3';
    public const CATALOG_ROWS = 1293;
    public const CATALOG_DIGEST = '663e4f4e39ea4a8bab81a151be2696d4ae39e9b9ce8460c93adf11290a9b1c5b';
    public const IDENTITY_DIGEST = '986cbfd2cef00768ee91f49e8f79c3cbec42dd1ea18e48b1df1141eb222fbff5';
    public const FIELDS = NpcBiographyImportDAO::FIELDS;
    // The fields of a catalog row and the columns a CSV may have: the donor's bio_templates CSV
    // (data/example_bios_format.csv at the pinned commit), with its relationships text replaced by sentiments.
    public const CSV_COLUMNS = [
        'npc_name', 'core', 'oghma_knowledge_tags', 'npc_static_bio', 'personality', 'appearance', 'sentiments', 'occupation',
        'skills', 'speechstyle', 'goals', 'voiceid', 'gender', 'race', 'refid', 'tts_filter_preset',
    ];
    // A donor CSV column that is accepted and ignored.
    public const CSV_LEGACY_COLUMNS = ['relationships'];
    public const MAX_CSV_BYTES = 4194304;
    public const MAX_CSV_ROWS = 2000;
    public const MAX_CSV_VALUE_LENGTH = 20000;

    private const FORMAT = 'chim-npc-biography-identities-2';
    // Lower-case plugin names the map may point at: the stock masters it was built from.
    private const STOCK_PLUGINS = ['skyrim.esm', 'update.esm', 'dawnguard.esm', 'hearthfires.esm', 'dragonborn.esm'];
    private const LOCAL_FORMID_PATTERN = '/\A00[0-9A-F]{6}\z/';

    /**
     * Reads and checks the identity map; returns its identities and the number of rows it leaves unmatched.
     *
     * Every catalog row must have reviewed placements or be listed as
     * unmatched with a reason. Identities must name a stock master, a local
     * FormID of eight upper-case hexadecimal digits for the actor and its base
     * record, and an actor no other identity names.
     *
     * @return array{identities: list<array{npc_name: string, plugin: string, refid: string, base_plugin: string, base_formid: string, race: string, exact_only: bool}>, unmatched: int, unmappedRows: list<array<string, mixed>>}
     * @throws InvalidArgumentException When the map is malformed.
     */
    public static function readIdentityMap(string $json): array
    {
        if (hash('sha256', str_replace("\r\n", "\n", $json)) !== self::IDENTITY_DIGEST) {
            throw new InvalidArgumentException('The identity map does not match this release.');
        }
        $map = json_decode($json, true);
        if (!is_array($map) || ($map['format'] ?? null) !== self::FORMAT) {
            throw new InvalidArgumentException('The identity map is not a ' . self::FORMAT . ' document.');
        }
        if (($map['catalog_version'] ?? null) !== self::CATALOG_VERSION
            || ($map['catalog_digest'] ?? null) !== self::CATALOG_DIGEST || ($map['catalog_rows'] ?? null) !== self::CATALOG_ROWS) {
            throw new InvalidArgumentException('The identity map was built for another biography catalog.');
        }
        if (!is_array($map['identities'] ?? null) || !array_is_list($map['identities'])
            || !is_array($map['unmatched'] ?? null) || !array_is_list($map['unmatched'])) {
            throw new InvalidArgumentException('The identity map needs the lists identities and unmatched.');
        }
        $names = [];
        $actors = [];
        $identities = [];
        foreach ($map['identities'] as $index => $entry) {
            $name = is_array($entry) ? ($entry['npc_name'] ?? null) : null;
            $exactOnly = $entry['exact_only'] ?? false;
            if (!is_string($name) || $name === '' || mb_strlen($name) > 128 || !is_bool($exactOnly)
                || (isset($names[$name]) && (!$names[$name] || !$exactOnly))) {
                throw new InvalidArgumentException("Identity {$index} needs a name. Multiple placements must all be exact-only.");
            }
            $names[$name] = $exactOnly;
            foreach (['plugin', 'base_plugin'] as $key) {
                if (!in_array($entry[$key] ?? null, self::STOCK_PLUGINS, true)) {
                    throw new InvalidArgumentException("Identity '{$name}' needs a stock master as {$key}.");
                }
            }
            foreach (['refid', 'base_formid'] as $key) {
                if (!is_string($entry[$key] ?? null) || preg_match(self::LOCAL_FORMID_PATTERN, $entry[$key]) !== 1) {
                    throw new InvalidArgumentException("Identity '{$name}' needs a local FormID as {$key}.");
                }
            }
            if (!is_string($entry['race'] ?? null) || trim($entry['race']) === '') {
                throw new InvalidArgumentException("Identity '{$name}' needs a reviewed race.");
            }
            $actor = "{$entry['plugin']}/{$entry['refid']}";
            if (isset($actors[$actor])) {
                throw new InvalidArgumentException("Actor {$actor} is mapped to both '{$actors[$actor]}' and '{$name}'.");
            }
            $actors[$actor] = $name;
            $identities[] = [
                'npc_name' => $name,
                'plugin' => $entry['plugin'],
                'refid' => $entry['refid'],
                'base_plugin' => $entry['base_plugin'],
                'base_formid' => $entry['base_formid'],
                'race' => $entry['race'],
                'exact_only' => $exactOnly,
            ];
        }
        foreach ($map['unmatched'] as $index => $entry) {
            $name = is_array($entry) ? ($entry['npc_name'] ?? null) : null;
            if (!is_string($name) || $name === '' || isset($names[$name]) || !is_string($entry['reason'] ?? null) || $entry['reason'] === '') {
                throw new InvalidArgumentException("Unmatched row {$index} needs an npc_name listed only once and a reason.");
            }
            if (array_key_exists('fallback_race', $entry)
                && (!is_string($entry['fallback_race']) || trim($entry['fallback_race']) === ''
                    || in_array($entry['reason'], ['multiple_named_records', 'not_unique_flag', 'traits_from_template'], true))) {
                throw new InvalidArgumentException("Unmatched row '{$name}' cannot use that fallback race.");
            }
            $names[$name] = true;
        }
        if (count($names) !== self::CATALOG_ROWS) {
            throw new InvalidArgumentException('The identity map lists ' . count($names) . ' rows, not ' . self::CATALOG_ROWS . '.');
        }

        return ['identities' => $identities, 'unmatched' => count($map['unmatched']), 'unmappedRows' => $map['unmatched']];
    }

    /** Verify the exact release data and all placement keys before writing either cache. */
    public static function package(): array
    {
        $json = file_get_contents(self::CATALOG_FILE);
        $identityJson = file_get_contents(self::IDENTITY_FILE);
        if ($json === false || $identityJson === false) {
            throw new RuntimeException('Bundled biography data is unavailable.');
        }
        $json = str_replace("\r\n", "\n", $json);
        if (hash('sha256', $json) !== self::CATALOG_DIGEST) {
            throw new RuntimeException('Bundled biographies do not match the release digest.');
        }
        $map = self::readIdentityMap($identityJson);
        $names = array_column([...$map['identities'], ...$map['unmappedRows']], 'npc_name', 'npc_name');
        $rows = [];
        foreach (json_decode($json, true, 16, JSON_THROW_ON_ERROR) as $row) {
            $name = $row['npc_name'] ?? null;
            if (!is_string($name) || !isset($names[$name]) || isset($rows[$name])
                || array_diff(self::CSV_COLUMNS, array_keys($row)) !== [] || count($row) !== count(self::CSV_COLUMNS)
                || array_filter($row, static fn ($value) => $value !== null && !is_string($value)) !== []
                || !str_starts_with($row['skills'] ?? '', '* ')
                || !str_starts_with($row['goals'] ?? '', '* ')
                || NpcProfileValues::parseCatalogGoals($row['goals'] ?? '') === null
                || !is_string($row['sentiments'])) {
                throw new RuntimeException("Invalid or duplicated bundled biography: {$name}");
            }
            try {
                NpcProfileValues::validateSentimentSeed($row['sentiments']);
            } catch (InvalidArgumentException $error) {
                throw new RuntimeException("Invalid sentiments in bundled biography {$name}: {$error->getMessage()}", 0, $error);
            }
            $rows[$name] = $row;
        }
        if (count($rows) !== self::CATALOG_ROWS) {
            throw new RuntimeException('The biography set is incomplete.');
        }

        return $map + ['rows' => $rows];
    }

    /** Plan or apply a stock import with the same identity rules as first registration. */
    public static function run(?array $only, bool $apply, bool $fillNull, DateTimeImmutable $now): array
    {
        $map = self::package();
        $selected = $only === null ? null : self::selectMapped([...$map['identities'], ...$map['unmappedRows']], $only);
        $rows = NpcBiographyImportDAO::run($map['identities'], $selected, $apply, $fillNull, self::CATALOG_DIGEST, $now,
            $map['rows'], false, $map['unmappedRows']);

        return self::result($rows, $map, $apply, $fillNull, [
            'catalog_rows' => self::CATALOG_ROWS,
            'catalog_digest' => self::CATALOG_DIGEST,
        ]);
    }

    /**
     * Reads and checks a biography CSV in the original CHIM format; returns its rows by npc_name and the columns it ignores.
     *
     * The first line names the columns, in any order: npc_name and any of
     * the other CSV_COLUMNS or the donor's relationships column, each once. The file is UTF-8 with an optional byte order mark,
     * comma separated, with RFC 4180 quoting ("" inside a quoted value, which
     * may span lines); every row needs exactly the header's fields and a
     * unique, non-empty npc_name. Anything else rejects the whole file. Empty
     * values and missing columns are no value, line breaks in values become
     * "\n", and a goals value that is one line of plain text is read as that
     * single goal. Columns the import never writes are dropped.
     *
     * The digest is the SHA-256 of the file as given.
     *
     * @return array{rows: array<string, array<string, string|null>>, ignored: list<string>, digest: string}
     * @throws InvalidArgumentException When the file is not such a CSV.
     */
    public static function readCsv(string $csv): array
    {
        if (strlen($csv) > self::MAX_CSV_BYTES) {
            throw new InvalidArgumentException('The CSV is larger than ' . self::MAX_CSV_BYTES . ' bytes.');
        }
        $digest = hash('sha256', $csv);
        if (str_starts_with($csv, "\u{FEFF}")) {
            $csv = substr($csv, 3);
        }
        if (!mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw new InvalidArgumentException('The CSV is not UTF-8 text.');
        }
        $records = self::parseCsv($csv);
        $header = array_shift($records) ?? [];
        foreach ($header as $index => $column) {
            if (!in_array($column, [...self::CSV_COLUMNS, ...self::CSV_LEGACY_COLUMNS], true) || array_search($column, $header, true) !== $index) {
                throw new InvalidArgumentException("CSV column '{$column}' is unknown or repeated.");
            }
        }
        if (!in_array('npc_name', $header, true)) {
            throw new InvalidArgumentException('The CSV header needs an npc_name column.');
        }
        $rows = [];
        foreach ($records as $index => $record) {
            // Counted as parseCsv() counts them, the header being record 1.
            $line = $index + 2;
            if (count($record) !== count($header)) {
                throw new InvalidArgumentException("CSV record {$line} has " . count($record) . ' fields, not ' . count($header) . '.');
            }
            $values = array_combine($header, $record);
            $name = $values['npc_name'];
            if ($name === '' || mb_strlen($name) > 128 || isset($rows[$name])) {
                throw new InvalidArgumentException("CSV record {$line} needs an npc_name listed only once.");
            }
            $row = [];
            foreach (NpcBiographyImportDAO::CATALOG_COLUMNS as $column) {
                $value = str_replace("\r\n", "\n", $values[$column] ?? '');
                if (mb_strlen($value) > self::MAX_CSV_VALUE_LENGTH) {
                    throw new InvalidArgumentException("CSV record {$line} has a {$column} longer than " . self::MAX_CSV_VALUE_LENGTH . ' characters.');
                }
                $row[$column] = $value === '' ? null : $value;
            }
            if ($row['goals'] !== null && !str_contains($row['goals'], "\n") && !str_starts_with($row['goals'], '* ')) {
                $row['goals'] = "* {$row['goals']}";
            }
            $rows[$name] = $row;
        }

        return [
            'rows' => $rows,
            'ignored' => array_values(array_diff($header, ['npc_name'], NpcBiographyImportDAO::CATALOG_COLUMNS)),
            'digest' => $digest,
        ];
    }

    /**
     * Plans or applies the import of a biography CSV read by readCsv(), by the same rules as run().
     *
     * The CSV takes the place of the catalog: each row reaches an NPC only
     * through its npc_name in the identity map, and rows the map does not
     * map are reported as unmapped and never written. The whole file is
     * checked before the database is touched. Imports are recorded in the
     * same ledger, with the CSV's digest, so an NPC imported before, from
     * the catalog or a CSV, is never changed; a row that fills no field is
     * nothing_to_fill and is not recorded. $only must name mapped rows of
     * the CSV.
     *
     * @param array{rows: array<string, array<string, string|null>>, ignored: list<string>, digest: string} $read
     * @param list<string>|null $only
     * @return array{summary: array<string, mixed>, rows: list<array<string, mixed>>}
     * @throws InvalidArgumentException When the map or $only is wrong.
     */
    public static function runCsv(array $read, string $identityJson, ?array $only, bool $apply, bool $fillNull, DateTimeImmutable $now): array
    {
        $map = self::readIdentityMap($identityJson);
        $mapped = array_column($map['identities'], 'npc_name', 'npc_name');
        $selected = [];
        $unmapped = [];
        foreach (array_keys($read['rows']) as $name) {
            if (isset($mapped[$name])) {
                $selected[$name] = true;
            } else {
                $unmapped[] = ['npc_name' => (string) $name, 'outcome' => 'unmapped'];
            }
        }
        if ($only !== null) {
            $wanted = self::selectMapped($map['identities'], $only);
            if (array_diff_key($wanted, $selected) !== []) {
                throw new InvalidArgumentException('Every --only name must be a row of the CSV.');
            }
            $selected = $wanted;
        }
        $digest = $read['digest'];

        $rows = $selected === []
            ? []
            : NpcBiographyImportDAO::run($map['identities'], $selected, $apply, $fillNull, $digest, $now, $read['rows'], true);

        return self::result([...$rows, ...($only === null ? $unmapped : [])], $map, $apply, $fillNull, [
            'source' => 'csv',
            'csv_rows' => count($read['rows']),
            'csv_unmapped' => count($unmapped),
            'csv_digest' => $digest,
            'csv_ignored_columns' => $read['ignored'],
        ]);
    }

    /**
     * Returns the selected names after checking them against the available rows.
     *
     * @param list<array{npc_name: string}> $identities
     * @param list<string> $only
     * @return array<string, true>
     */
    private static function selectMapped(array $identities, array $only): array
    {
        $mapped = array_column($identities, 'npc_name', 'npc_name');
        $selected = [];
        foreach ($only as $name) {
            if (!isset($mapped[$name])) {
                throw new InvalidArgumentException("'{$name}' is not an available biography row.");
            }
            $selected[$name] = true;
        }

        return $selected;
    }

    /**
     * Returns the rows of a run with its summary.
     *
     * @param list<array<string, mixed>> $rows
     * @param array{identities: list<array<string, mixed>>, unmatched: int} $map
     * @param array<string, mixed> $source
     * @return array{summary: array<string, mixed>, rows: list<array<string, mixed>>}
     */
    private static function result(array $rows, array $map, bool $apply, bool $fillNull, array $source): array
    {
        $outcomes = [];
        foreach ($rows as $row) {
            $key = $row['outcome'] === 'rejected' ? "rejected:{$row['reason']}" : $row['outcome'];
            $outcomes[$key] = ($outcomes[$key] ?? 0) + 1;
        }
        ksort($outcomes);

        return [
            'summary' => [
                'mode' => $apply ? 'apply' : 'dry_run',
                'fill_null' => $fillNull,
                ...$source,
                'mapped' => self::CATALOG_ROWS - $map['unmatched'],
                'placements' => count($map['identities']),
                'unmatched_in_map' => $map['unmatched'],
                'considered' => count($rows),
                'outcomes' => $outcomes,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Splits RFC 4180 CSV text into records of fields; a final line break ends the last record.
     *
     * The header and MAX_CSV_ROWS records, each of at most one field per
     * known column, are the most it reads.
     *
     * @return list<list<string>>
     * @throws InvalidArgumentException When a quote is misplaced or left open, or a limit is passed.
     */
    private static function parseCsv(string $csv): array
    {
        $records = [];
        $record = [];
        $length = strlen($csv);
        $offset = 0;
        while ($offset < $length) {
            if ($csv[$offset] === '"') {
                if (preg_match('/\G"((?:[^"]++|"")*+)"/', $csv, $match, 0, $offset) !== 1) {
                    throw new InvalidArgumentException('CSV record ' . (count($records) + 1) . ' has an unclosed quote.');
                }
                $field = str_replace('""', '"', $match[1]);
            } else {
                preg_match('/\G[^,"\r\n]*/', $csv, $match, 0, $offset);
                $field = $match[0];
            }
            $offset += strlen($match[0]);
            if (count($record) === count(self::CSV_COLUMNS)) {
                throw new InvalidArgumentException('CSV record ' . (count($records) + 1) . ' has more than ' . count(self::CSV_COLUMNS) . ' fields.');
            }
            $record[] = $field;
            if ($offset >= $length) {
                break;
            }
            if ($csv[$offset] === ',') {
                $offset++;
                if ($offset === $length) {
                    if (count($record) === count(self::CSV_COLUMNS)) {
                        throw new InvalidArgumentException('CSV record ' . (count($records) + 1) . ' has more than ' . count(self::CSV_COLUMNS) . ' fields.');
                    }
                    $record[] = '';
                }
            } elseif (preg_match('/\G\r?\n/', $csv, $match, 0, $offset) === 1) {
                $offset += strlen($match[0]);
                $records[] = $record;
                $record = [];
                if (count($records) > self::MAX_CSV_ROWS && $offset < $length) {
                    throw new InvalidArgumentException('The CSV has more than ' . self::MAX_CSV_ROWS . ' rows.');
                }
            } else {
                throw new InvalidArgumentException('CSV record ' . (count($records) + 1) . ' has a quote inside a value or after a quoted value.');
            }
        }
        if ($record !== []) {
            $records[] = $record;
        }

        return $records;
    }
}
