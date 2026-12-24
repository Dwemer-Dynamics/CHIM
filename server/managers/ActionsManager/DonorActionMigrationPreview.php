<?php

/**
 * Read-only preview of a donor custom-action CSV or core_action_custom export.
 *
 * The donor seed and core_action_custom columns are HerikaServer
 * 2bdde7173c133a70153a80a17d415c2767c689d1. CSV rows follow handleCustomActionImport,
 * and JSON records follow those columns. core_action_custom stores metadata as one JSON
 * object; an explicit operator value lives under metadata.custom_config, and the upsert
 * copies that object through rather than promoting editor defaults. This preview does not
 * write, open a database, or execute a donor action. Script proxy programs are checked for
 * shape and then discarded.
 *
 * Explicit is_activated on donor code WaitHere, GoToSleep, TakeGoldFromPlayer, RentRoom,
 * HireCarriage, or HireFerry can propose the matching core enabled flag. RentRoom can also
 * propose cost_gold, and HireCarriage and HireFerry can propose cost_gold and
 * allowed_npc_names, when that key is present in metadata.custom_config and the value matches
 * the owner field exactly, including a value equal to the declared default. The existing
 * action-metadata sparse compaction then removes a stored override that this set returns to
 * the default, so the effective value is that default and a later reversal can restore the
 * prior supplied override. Editor defaults, absent custom_config keys, parameter templates,
 * scopes, scripts, aliases, and any other payload are not proposed. The operator submits the
 * edits through the existing action-metadata batch route.
 * editBatch and reversalBatch still build the single WaitHere enabled edit. They take
 * that one enabled-only proposal from the vetted list, including when other core
 * proposals are present.
 * plan is the CLI planning method. It re-derives this preview from the donor bytes and the
 * action objects already read from the metadata GET. It does not accept a preview document.
 * The same bytes and the same reads, plus the batch response, build the rollback. The batch
 * route still performs the post. A coherent snapshot is not proof that the server returned
 * it: an operator who can edit that copy can edit the metadata store as well.
 * Problem lists stay bounded. A duplicate donor-code conflict, missing_executor,
 * missing_editable_mapping, and mapping_refused are kept when other diagnostics exceed that
 * bound, and problems_truncated reports the omission.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use InvalidArgumentException;
use JsonException;

final class DonorActionMigrationPreview
{
    public const PINNED_DONOR = '2bdde7173c133a70153a80a17d415c2767c689d1';

    public const MAX_BYTES = 262144;

    public const MAX_RECORDS = 128;

    private const CODE_NAME_MAX = 128;

    private const ACTION_NAME_MAX = 255;

    private const TEXT_MAX = 8000;

    private const JSON_FIELD_MAX = 65536;

    private const MAX_COLUMNS = 24;

    private const MAX_PROXY_DEPTH = 6;

    private const MAX_PROXY_ITEMS = 32;

    private const MAX_PROBLEMS = 16;

    private const DUPLICATE_CODE_REASON = 'This donor code is repeated in the preview.';

    private const DISPATCHES = ['plugin_command', 'rolecommand', 'script_proxy', 'server_action'];

    /** Donor function name to the core action id that already declares the editable fields. */
    private const DONOR_ACTIONS = [
        CompanionOrders::WAIT_DONOR_NAME => CompanionOrders::ACTION,
        CompanionOrders::SLEEP_DONOR_NAME => CompanionOrders::SLEEP_ACTION,
        TakeGoldFromPlayerAction::DONOR_NAME => TakeGoldFromPlayerAction::ACTION,
        RentRoomAction::DONOR_NAME => RentRoomAction::ACTION,
        HireCarriageAction::DONOR_NAME => HireCarriageAction::ACTION,
        HireFerryAction::DONOR_NAME => HireFerryAction::ACTION,
        CastKnownSpellAction::DONOR_NAME => CastKnownSpellAction::ACTION,
    ];

    /**
     * custom_config keys that are also exact owner fields for that donor function.
     *
     * @var array<string, list<string>>
     */
    private const CONFIG_FIELDS = [
        RentRoomAction::DONOR_NAME => [RentRoomAction::COST_FIELD],
        HireCarriageAction::DONOR_NAME => [HireCarriageAction::COST_FIELD, HireCarriageAction::ROSTER_FIELD],
        HireFerryAction::DONOR_NAME => [HireFerryAction::COST_FIELD, HireFerryAction::ROSTER_FIELD],
    ];

    /** Owner field order used in a proposed set and in a reversal. */
    private const FIELD_ORDER = ['enabled', RentRoomAction::COST_FIELD, HireCarriageAction::ROSTER_FIELD];

    private const PROXY_KEYS = ['switch_on', 'cases', 'commands', 'db_inserts', 'npc_metadata_updates'];

    private const CSV_COLUMNS = [
        'code_name',
        'action_name',
        'description',
        'return_message',
        'available_to_npc',
        'available_to_followers',
        'available_to_narrator',
        'is_activated',
        'parameters_json',
        'metadata',
        'game_function',
        'import_version',
        'script_proxy_program',
    ];

    private const RECORD_COLUMNS = [
        'id',
        'code_name',
        'action_name',
        'description',
        'return_message',
        'available_to_npc',
        'available_to_followers',
        'available_to_narrator',
        'is_activated',
        'parameters_json',
        'metadata',
        'game_function',
        'import_version',
        'script_proxy_program',
        'created_at',
        'updated_at',
    ];

    private const TRUE_TEXT = ['1', 'true', 't', 'yes', 'y', 'on'];

    private const FALSE_TEXT = ['0', 'false', 'f', 'no', 'n', 'off'];

    /** A present cell whose JSON type is not the column's type. Distinct from an absent cell. */
    private const INVALID = "\0";

    /**
     * Previews one CSV document in memory.
     *
     * $filename is the donor import name, used only to recognize a deprecated campfire file.
     *
     * @return array<string, mixed>
     */
    public static function previewCsv(string $csv, string $filename = ''): array
    {
        $refused = self::refuseText($csv, 'csv', $filename);
        if ($refused !== null) {
            return $refused;
        }
        $parsed = self::parseCsv($csv);
        if (isset($parsed['refused'])) {
            return self::refused('csv', strlen($csv), self::safeFilename($filename), $parsed['refused']);
        }

        return self::review($parsed['rows'], $parsed['problems'], 'csv', strlen($csv), $filename);
    }

    /**
     * Previews exported core_action_custom records: a JSON array, one record object, or {"records": [...]}.
     *
     * SQL text is refused and is not copied into the result.
     *
     * @return array<string, mixed>
     */
    public static function previewRecords(string $json, string $filename = ''): array
    {
        $refused = self::refuseText($json, 'core_action_custom', $filename);
        if ($refused !== null) {
            return $refused;
        }
        if (preg_match('/\A(?:INSERT|COPY|UPDATE|DELETE|SELECT|--)/i', ltrim($json)) === 1) {
            return self::refused('core_action_custom', strlen($json), self::safeFilename($filename), [
                self::problem('unsupported_export', 'SQL exports are not a preview input. Pass CSV or JSON records.'),
            ]);
        }
        $parsed = self::parseRecords($json);
        if (isset($parsed['refused'])) {
            return self::refused('core_action_custom', strlen($json), self::safeFilename($filename), $parsed['refused']);
        }

        return self::review($parsed['rows'], $parsed['problems'], 'core_action_custom', strlen($json), $filename);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function refuseText(string $text, string $format, string $filename): ?array
    {
        if (strlen($text) > self::MAX_BYTES) {
            return self::refused($format, self::MAX_BYTES, self::safeFilename($filename), [
                self::problem('too_large', 'A preview accepts at most ' . self::MAX_BYTES . ' bytes.'),
            ]);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            return self::refused($format, strlen($text), self::safeFilename($filename), [
                self::problem('invalid_encoding', 'The preview input must be UTF-8 text.'),
            ]);
        }

        return null;
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @return array<string, mixed>
     */
    private static function refused(string $format, int $bytes, string $filename, array $problems): array
    {
        return self::envelope($format, 'refused', $bytes, $filename, $problems, []);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array{code: string, reason: string, field?: string}> $fileProblems
     * @return array<string, mixed>
     */
    private static function review(
        array $rows,
        array $fileProblems,
        string $format,
        int $bytes,
        string $filename,
    ): array {
        if (count($rows) > self::MAX_RECORDS) {
            return self::refused($format, $bytes, self::safeFilename($filename), [
                self::problem('too_many_records', 'A preview accepts at most ' . self::MAX_RECORDS . ' records.'),
            ]);
        }
        $filename = self::safeFilename($filename);
        $deprecatedFile = $format === 'csv' && strcasecmp($filename, 'campfire_actions.csv') === 0;
        $filenameSource = $format === 'csv' ? strtolower(pathinfo($filename, PATHINFO_FILENAME)) : '';
        $byCode = [];
        $byAction = [];
        foreach ($rows as $index => $row) {
            $codeKey = strtolower((string) $row['code_key']);
            $actionKey = strtolower((string) $row['action_key']);
            if ($codeKey !== '') {
                $byCode[$codeKey][] = $index;
            }
            if ($actionKey !== '') {
                $byAction[$actionKey][] = $index;
            }
        }
        $records = [];
        foreach ($rows as $index => $row) {
            $problems = $row['problems'];
            $codeKey = strtolower((string) $row['code_key']);
            $actionKey = strtolower((string) $row['action_key']);
            if ($codeKey !== '' && count($byCode[$codeKey]) > 1) {
                $problems[] = self::problem('conflict', self::DUPLICATE_CODE_REASON, 'code_name');
            }
            if ($actionKey !== '' && count($byAction[$actionKey]) > 1) {
                $problems[] = self::problem('conflict', 'This donor action name is repeated in the preview.', 'action_name');
            }
            $deprecated = $deprecatedFile || self::deprecatedRow((string) $row['code_name'], $row['metadata'] ?? [], $filenameSource);
            if ($deprecated) {
                $problems[] = self::problem('deprecated_import', 'This donor row is a deprecated campfire import and is not migrated.');
            }
            $proposal = null;
            if (!$deprecated && $row['code_name'] !== null) {
                $native = self::nativeConflict($row['code_name']);
                if ($native !== null) {
                    $problems[] = $native;
                }
                $target = self::DONOR_ACTIONS[$row['code_name']] ?? null;
                if ($target !== null) {
                    if ($fileProblems !== []) {
                        $problems[] = self::problem('invalid_import_shape', 'The donor export has file-level diagnostics.');
                    }
                    $definition = ActionMetadata::definition(ActionMetadata::OWNER, $target);
                    $explicit = self::explicitConfig(
                        is_array($row['metadata'] ?? null) ? $row['metadata'] : null,
                        $definition,
                        $row['code_name']
                    );
                    foreach ($explicit['problems'] as $configProblem) {
                        $problems[] = $configProblem;
                    }
                    $proposal = self::metadataProposal($row, $problems, $definition, $explicit, $row['code_name'], $target);
                    if ($proposal === null) {
                        $problems[] = self::problem(
                            'mapping_refused',
                            self::mappingRefusal($row, $problems, $definition, $explicit, $target)
                                ?? 'A donor field is invalid, so this row is not written.'
                        );
                    }
                } else {
                    $problems[] = self::problem(
                        'missing_editable_mapping',
                        'No editable action declaration owns this donor code.'
                    );
                }
            }
            $bounded = self::boundProblems($problems);
            $records[] = [
                'index' => $index,
                'code_name' => $row['code_name'],
                'action_name' => $row['action_name'],
                'import_version' => $row['import_version'],
                'dispatch' => $row['dispatch'],
                'dispatch_source' => $row['dispatch_source'],
                'script_proxy' => $row['script_proxy'],
                'scopes' => $row['scopes'],
                'problems' => $bounded['problems'],
                'problems_truncated' => $bounded['truncated'],
                'proposal' => $proposal,
            ];
        }

        return self::envelope($format, 'preview', $bytes, self::safeFilename($filename), $fileProblems, self::dropRepeatedTargets($records));
    }

    /**
     * @return array{code: string, reason: string, field?: string}|null
     */
    private static function nativeConflict(string $codeName): ?array
    {
        foreach (ActionRegistry::declarations() as $declaration) {
            if (strtolower($declaration->name) === strtolower($codeName) && $declaration->name !== '') {
                return self::problem(
                    'conflict',
                    'Donor code ' . $codeName . ' is not an editable mapping onto native action ' . $declaration->name . '.',
                    'code_name'
                );
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    private static function deprecatedRow(string $codeName, array $metadata, string $filenameSource): bool
    {
        if (str_starts_with(strtolower($codeName), 'extcmdchimcampfire_')) {
            return true;
        }
        $source = is_string($metadata['source'] ?? null) ? strtolower(trim($metadata['source'])) : '';
        $integration = is_string($metadata['integration'] ?? null) ? strtolower(trim($metadata['integration'])) : '';
        $bridge = is_string($metadata['bridge_script'] ?? null) ? strtolower(trim($metadata['bridge_script'])) : '';

        if ($source === '') {
            $source = $bridge === '' ? $filenameSource : $bridge;
        }

        return $source === 'chim-campfire' || $integration === 'campfire' || $bridge === 'chimcampfire';
    }

    /**
     * @return array{rows: list<array<string, mixed>>, problems: list<array{code: string, reason: string, field?: string}>}|array{refused: list<array{code: string, reason: string, field?: string}>}
     */
    private static function parseCsv(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            return ['refused' => [self::problem('invalid_header', 'The donor CSV header cannot start with a UTF-8 BOM.')]];
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return ['refused' => [self::problem('invalid_header', 'The CSV could not be read.')]];
        }
        fwrite($stream, $csv);
        rewind($stream);
        $header = fgetcsv($stream, null, ',', '"', '\\');
        if ($header === false || $header === [null] || $header === []) {
            fclose($stream);

            return ['refused' => [self::problem('invalid_header', 'The CSV header is missing.')]];
        }
        if (count($header) > self::MAX_COLUMNS) {
            fclose($stream);

            return ['refused' => [self::problem('invalid_header', 'The CSV has too many columns.')]];
        }
        $map = [];
        $problems = [];
        foreach ($header as $name) {
            $column = strtolower(trim((string) $name));
            if ($column === '' || preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $column) !== 1) {
                fclose($stream);

                return ['refused' => [self::problem('invalid_header', 'A CSV header is not a usable column name.')]];
            }
            if (isset($map[$column])) {
                fclose($stream);

                return ['refused' => [self::problem('duplicate_header', 'A CSV column is repeated.', $column)]];
            }
            $map[$column] = count($map);
            if (!in_array($column, self::CSV_COLUMNS, true)) {
                $problems[] = self::problem('unknown_column', 'CSV column ' . $column . ' is not part of the donor import.', $column);
            }
        }
        foreach (['code_name', 'action_name'] as $required) {
            if (!isset($map[$required])) {
                fclose($stream);

                return ['refused' => [self::problem('invalid_header', 'The CSV header needs ' . $required . '.', $required)]];
            }
        }
        $rows = [];
        while (($data = fgetcsv($stream, null, ',', '"', '\\')) !== false) {
            if ($data === [null] || $data === [] || self::blankRow($data)) {
                continue;
            }
            $values = [];
            foreach ($map as $column => $index) {
                $values[$column] = isset($data[$index]) ? trim((string) $data[$index]) : null;
            }
            $rows[] = self::normalize($values);
            if (count($rows) > self::MAX_RECORDS) {
                break;
            }
        }
        fclose($stream);

        return ['rows' => $rows, 'problems' => $problems];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, problems: list<array{code: string, reason: string}>}|array{refused: list<array{code: string, reason: string}>}
     */
    private static function parseRecords(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['refused' => [self::problem('invalid_json', 'The export is not a JSON document.')]];
        }
        $records = $decoded;
        $fileProblems = [];
        if (self::isObject($decoded) && array_key_exists('records', $decoded)) {
            $records = $decoded['records'];
            foreach ($decoded as $column => $unused) {
                if ($column !== 'records') {
                    $fileProblems[] = is_string($column) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $column) === 1
                        ? self::problem('unknown_column', 'Exported column ' . $column . ' is not part of core_action_custom.', $column)
                        : self::problem('unknown_column', 'An exported column is not part of core_action_custom.');
                }
                unset($unused);
            }
        } elseif (self::isObject($decoded) && array_key_exists('code_name', $decoded)) {
            $records = [$decoded];
        }
        if (!is_array($records) || !array_is_list($records)) {
            return ['refused' => [self::problem('invalid_json', 'The export must be a list of core_action_custom records.')]];
        }
        $rows = [];
        foreach ($records as $record) {
            if (!self::isObject($record)) {
                return ['refused' => [self::problem('invalid_json', 'Each exported record must be an object.')]];
            }
            $unknown = [];
            foreach ($record as $column => $value) {
                if (!is_string($column) || !in_array($column, self::RECORD_COLUMNS, true)) {
                    $unknown[] = is_string($column) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $column) === 1
                        ? self::problem('unknown_column', 'Exported column ' . $column . ' is not part of core_action_custom.', $column)
                        : self::problem('unknown_column', 'An exported column is not part of core_action_custom.');
                }
                unset($value);
            }
            if (!array_key_exists('code_name', $record) || !array_key_exists('action_name', $record)) {
                return ['refused' => [self::problem('invalid_header', 'Each exported record needs code_name and action_name.')]];
            }
            $values = [];
            foreach (self::RECORD_COLUMNS as $column) {
                if (!array_key_exists($column, $record)) {
                    $values[$column] = null;
                    continue;
                }
                $values[$column] = self::recordCell($column, $record[$column]);
            }
            $row = self::normalize($values);
            $row['problems'] = array_merge($unknown, $row['problems']);
            $rows[] = $row;
            if (count($rows) > self::MAX_RECORDS) {
                break;
            }
        }

        return ['rows' => $rows, 'problems' => $fileProblems];
    }

    /**
     * Turns one export cell into the text or structure the row checker expects.
     */
    private static function recordCell(string $column, mixed $value): mixed
    {
        if (in_array($column, ['description', 'return_message', 'code_name', 'action_name'], true)) {
            return is_string($value) ? $value : self::INVALID;
        }
        if (in_array($column, ['available_to_npc', 'available_to_followers', 'available_to_narrator', 'is_activated', 'game_function'], true)) {
            if ($value === true) {
                return 'true';
            }
            if ($value === false) {
                return 'false';
            }

            return self::INVALID;
        }
        if ($column === 'import_version') {
            return is_int($value) ? (string) $value : self::INVALID;
        }
        if (in_array($column, ['parameters_json', 'metadata', 'script_proxy_program'], true)) {
            if (is_string($value)) {
                return strlen($value) > self::JSON_FIELD_MAX ? false : $value;
            }
            if ($value === null || is_array($value)) {
                return $value;
            }

            return self::INVALID;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $values Missing CSV cells are null. JSON false means a value of the wrong type.
     * @return array<string, mixed>
     */
    private static function normalize(array $values): array
    {
        $problems = [];
        $code = self::text($values['code_name'] ?? null, self::CODE_NAME_MAX, $problems, 'code_name');
        $action = self::text($values['action_name'] ?? null, self::ACTION_NAME_MAX, $problems, 'action_name');
        $codeName = is_string($code) && preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,127}\z/', $code) === 1 ? $code : null;
        if ($code === null && !self::hasProblem($problems, 'code_name')) {
            $problems[] = self::problem('invalid_identifier', 'code_name is required.', 'code_name');
        } elseif ($code !== null && $codeName === null) {
            $problems[] = self::problem('invalid_identifier', 'code_name is not a donor action id.', 'code_name');
        }
        $actionName = null;
        if ($action === null && !self::hasProblem($problems, 'action_name')) {
            $problems[] = self::problem('invalid_identifier', 'action_name is required.', 'action_name');
        } elseif (is_string($action) && preg_match('/\p{C}/u', $action) === 1) {
            $problems[] = self::problem('invalid_identifier', 'action_name contains a control character.', 'action_name');
        } elseif (is_string($action)) {
            $actionName = $action;
        }
        foreach (['description', 'return_message'] as $field) {
            if (isset($values[$field])) {
                self::boundedText($values[$field], $problems, $field);
            }
        }
        $activation = self::explicitActivation($values['is_activated'] ?? null, $problems);
        $scopes = [
            'npc' => self::boolean($values['available_to_npc'] ?? null, false, $problems, 'available_to_npc'),
            'followers' => self::boolean($values['available_to_followers'] ?? null, false, $problems, 'available_to_followers'),
            'narrator' => self::boolean($values['available_to_narrator'] ?? null, false, $problems, 'available_to_narrator'),
            'activated' => $activation['value'],
            'game_function' => self::boolean($values['game_function'] ?? null, true, $problems, 'game_function'),
        ];
        $import = self::importVersion($values['import_version'] ?? null, $problems);
        $parameters = self::jsonValue($values['parameters_json'] ?? null, $problems, 'parameters_json');
        if ($parameters !== false && $parameters !== null) {
            $problems = array_merge($problems, self::schemaProblems($parameters));
        }
        $metadata = self::jsonValue($values['metadata'] ?? null, $problems, 'metadata');
        $metadataObject = [];
        if ($metadata === false) {
            $metadataObject = null;
        } elseif ($metadata !== null && !self::isObject($metadata)) {
            $problems[] = self::problem('invalid_json', 'metadata must be a JSON object.', 'metadata');
            $metadataObject = null;
        } elseif (self::isObject($metadata)) {
            $metadataObject = $metadata;
        }
        $proxy = self::proxyState($values['script_proxy_program'] ?? null, $problems);
        $dispatch = self::dispatch($metadataObject, $proxy['present'], $problems);

        return [
            'code_name' => $codeName,
            'code_key' => $codeName ?? '',
            'action_name' => $actionName,
            'action_key' => $actionName ?? '',
            'import_version' => $import,
            'dispatch' => $dispatch['name'],
            'dispatch_source' => $dispatch['source'],
            'script_proxy' => $proxy['state'],
            'scopes' => $scopes,
            'metadata' => $metadataObject,
            'parameters' => $parameters,
            'activation' => $activation['explicit'] ? $activation['value'] : null,
            'activation_explicit' => $activation['explicit'],

            'problems' => $problems,
        ];
    }

    /**
     * Reads is_activated without treating a blank cell as a value the operator supplied.
     *
     * An absent or blank cell keeps the donor default, true, and is not explicit. A present
     * cell must be one of the accepted true or false dialects. Any other token is invalid.
     *
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @return array{value: bool|null, explicit: bool}
     */
    private static function explicitActivation(mixed $value, array &$problems): array
    {
        if ($value === null || $value === '') {
            return ['value' => true, 'explicit' => false];
        }
        $parsed = self::boolean($value, true, $problems, 'is_activated');

        return ['value' => $parsed, 'explicit' => is_bool($parsed)];
    }

    /**
     * Proposes the owner fields an explicit donor row may change, or null when it cannot be written.
     *
     * Description, return message, action name, scopes, cooldown, editor defaults, parameter
     * templates, dispatch, and the proxy program stay out of the edit. enabled comes only from
     * a supplied is_activated. cost_gold and allowed_npc_names come only from an explicit
     * metadata.custom_config value that matches the declared type, including the declared default.
     *
     * @param array<string, mixed> $row
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @param array<string, mixed>|null $definition
     * @param array{status: string, values: array<string, mixed>, reason: string|null, problems: list<array{code: string, reason: string, field?: string}>} $explicit
     * @return array<string, mixed>|null
     */
    private static function metadataProposal(
        array $row,
        array $problems,
        ?array $definition,
        array $explicit,
        string $donorCode,
        string $id,
    ): ?array {
        if (self::mappingRefusal($row, $problems, $definition, $explicit, $id) !== null || !is_array($definition)) {
            return null;
        }
        $values = $explicit['values'];
        if ($row['activation_explicit'] === true && is_bool($row['activation'])) {
            $values = ['enabled' => $row['activation']] + $values;
        }
        $ordered = self::orderedValues($values);
        if ($ordered === []) {
            return null;
        }

        return self::proposalFrom($donorCode, $id, $definition, $ordered);
    }

    /**
     * Returns why a mapped donor row cannot be written, or null when the edit is safe.
     *
     * The donor seed's empty required target placeholder remains a diagnostic. A missing
     * activation still allows a row whose custom_config has a typed owner value.
     * An invalid activation or an invalid custom_config value blocks the whole row.
     *
     * @param array<string, mixed> $row
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @param array<string, mixed>|null $definition
     * @param array{status: string, values: array<string, mixed>, reason: string|null, problems: list<array{code: string, reason: string, field?: string}>} $explicit
     */
    private static function mappingRefusal(
        array $row,
        array $problems,
        ?array $definition,
        array $explicit,
        string $id,
    ): ?string {
        if ($row['script_proxy'] !== 'absent') {
            return 'A script proxy program is not written.';
        }
        foreach ($problems as $problem) {
            if ($problem['code'] === 'conflict') {
                return 'A duplicate or conflicting donor row is not written.';
            }
        }
        $parameters = $row['parameters'];
        $donorPlaceholder = is_array($parameters)
            && ($parameters['type'] ?? null) === 'object'
            && ($parameters['required'] ?? null) === ['']
            && is_array($parameters['properties'] ?? null)
            && array_keys($parameters['properties']) === ['target']
            && ($parameters['properties']['target']['type'] ?? null) === 'string';
        foreach ($problems as $problem) {
            if ($problem['code'] === 'unknown_id' && !$donorPlaceholder) {
                return 'The donor parameter schema has an unknown identifier.';
            }
            if ($problem['code'] === 'invalid_json') {
                return 'A donor JSON field could not be read, so this row is not written.';
            }
            if ($problem['code'] === 'invalid_schema') {
                return 'The parameter schema is not an accepted object schema, so this row is not written.';
            }
        }
        if ($row['dispatch'] !== 'plugin_command' || $row['scopes']['game_function'] !== true) {
            return 'This donor dispatch is not written.';
        }
        if ($explicit['status'] === 'unsupported' || $explicit['status'] === 'invalid') {
            return $explicit['reason'] ?? 'A donor field is invalid, so this row is not written.';
        }
        $values = $explicit['values'];
        if ($row['activation_explicit'] === true && is_bool($row['activation'])) {
            $values = ['enabled' => $row['activation']] + $values;
        } elseif (self::hasProblem($problems, 'is_activated')) {
            return 'is_activated is not a valid donor boolean, so enabled is not written.';
        }
        if ($values === []) {
            return 'is_activated was not supplied, so enabled is not written.';
        }
        foreach ($problems as $problem) {
            if ($problem['code'] !== 'missing_executor'
                && !($donorPlaceholder && $problem['code'] === 'unknown_id' && ($problem['field'] ?? null) === 'parameters_json')) {
                return 'A donor field is invalid, so this row is not written.';
            }
        }
        if (!is_array($definition)) {
            return 'core ' . $id . ' does not declare a boolean enabled field.';
        }
        if (array_key_exists('enabled', $values)) {
            $field = $definition['fields']['enabled'] ?? null;
            if (!is_array($field) || ($field['type'] ?? null) !== 'boolean') {
                return 'core ' . $id . ' does not declare a boolean enabled field.';
            }
        }
        try {
            ActionMetadata::checkEdit($definition, self::orderedValues($values), []);
        } catch (InvalidArgumentException) {
            return 'A donor field is invalid, so this row is not written.';
        }

        return null;
    }

    /**
     * Reads explicit custom_config entries that match an owner field.
     *
     * An absent custom_config is not a default and contributes no values. An explicit value
     * equal to the declared default stays in values, so the metadata endpoint can clear a
     * different stored override. Any other key, or a value the declaration rejects, makes
     * the row unsupported or invalid and contributes no values.
     *
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $definition
     * @return array{status: string, values: array<string, mixed>, reason: string|null, problems: list<array{code: string, reason: string, field?: string}>}
     */
    private static function explicitConfig(?array $metadata, ?array $definition, string $donorCode): array
    {
        $empty = ['status' => 'absent', 'values' => [], 'reason' => null, 'problems' => []];
        if ($metadata === null || !array_key_exists('custom_config', $metadata)) {
            return $empty;
        }
        $config = $metadata['custom_config'];
        if (!self::isObject($config)) {
            return [
                'status' => 'invalid',
                'values' => [],
                'reason' => 'metadata.custom_config is not an object, so this row is not written.',
                'problems' => [self::problem('invalid_config', 'metadata.custom_config is not an object.', 'custom_config')],
            ];
        }
        $allowed = self::CONFIG_FIELDS[$donorCode] ?? [];
        $unsupported = null;
        $invalid = null;
        $values = [];
        foreach ($config as $key => $value) {
            $named = is_string($key) && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/', $key) === 1;
            if (!is_string($key) || !in_array($key, $allowed, true) || !self::exactConfigField($definition, $key)) {
                $unsupported ??= $named
                    ? 'metadata.custom_config.' . $key . ' is not imported.'
                    : 'A custom_config entry is not imported.';
                continue;
            }
            if (!self::declaredValue($definition, $key, $value)) {
                $invalid ??= 'metadata.custom_config.' . $key . ' is not a valid declared value, so this row is not written.';
                continue;
            }
            $values[$key] = $value;
        }
        if ($unsupported !== null) {
            return [
                'status' => 'unsupported',
                'values' => [],
                'reason' => $unsupported,
                'problems' => [self::problem('unsupported_config', $unsupported, 'custom_config')],
            ];
        }
        if ($invalid !== null) {
            return [
                'status' => 'invalid',
                'values' => [],
                'reason' => $invalid,
                'problems' => [self::problem('invalid_config', $invalid, 'custom_config')],
            ];
        }

        return ['status' => 'ok', 'values' => $values, 'reason' => null, 'problems' => []];
    }

    /**
     * Tells whether this owner field is the integer fare or the driver roster text.
     *
     * @param array<string, mixed>|null $definition
     */
    private static function exactConfigField(?array $definition, string $key): bool
    {
        $field = is_array($definition) ? ($definition['fields'][$key] ?? null) : null;
        if (!is_array($field)) {
            return false;
        }
        if ($key === RentRoomAction::COST_FIELD) {
            return ($field['type'] ?? null) === 'integer';
        }

        return $key === HireCarriageAction::ROSTER_FIELD
            && ($field['type'] ?? null) === 'string'
            && ($field['format'] ?? null) === 'driver_roster';
    }

    /**
     * Tells whether one explicit custom_config value is accepted by the owner declaration.
     *
     * @param array<string, mixed> $definition
     */
    private static function declaredValue(array $definition, string $key, mixed $value): bool
    {
        try {
            ActionMetadata::checkEdit($definition, [$key => $value], []);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Copies recognized values into owner field order.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function orderedValues(array $values): array
    {
        $ordered = [];
        foreach (self::FIELD_ORDER as $name) {
            if (array_key_exists($name, $values)) {
                $ordered[$name] = $values[$name];
            }
        }

        return $ordered;
    }

    /**
     * Builds the preview proposal for one donor function and its ordered set.
     *
     * A proposal that only changes enabled keeps the single source_field shape. A proposal
     * that changes a custom_config field names each source. The reversal hint resets a field
     * that was not stored, and names the one boolean that can be stored because it differs
     * from the default.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $set
     * @return array<string, mixed>
     */
    private static function proposalFrom(string $donorCode, string $id, array $definition, array $set): array
    {
        $fields = array_keys($set);
        $proposal = [
            'owner' => ActionMetadata::OWNER,
            'id' => $id,
            'donor_code' => $donorCode,
        ];
        if ($fields === ['enabled']) {
            $proposal['source_field'] = 'is_activated';
        } else {
            $sources = [];
            foreach ($fields as $name) {
                $sources[$name] = $name === 'enabled' ? 'is_activated' : 'custom_config.' . $name;
            }
            $proposal['sources'] = $sources;
        }
        $proposal['fields'] = $fields;
        $proposal['edit'] = [
            'owner' => ActionMetadata::OWNER,
            'id' => $id,
            'set' => $set,
            'reset' => [],
        ];
        $proposal['reversal'] = self::reversalHint($definition, $fields);

        return $proposal;
    }

    /**
     * Describes how each changed field returns to the value saved before the apply.
     *
     * @param array<string, mixed> $definition
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private static function reversalHint(array $definition, array $fields): array
    {
        if ($fields === ['enabled']) {
            $defaultOn = ($definition['fields']['enabled']['default'] ?? null) === true;
            $hint = [
                'field' => 'enabled',
                'saved_supplied_null' => ['reset' => ['enabled']],
            ];
            if ($defaultOn) {
                $hint['saved_supplied_false'] = ['set' => ['enabled' => false], 'reset' => []];
            } else {
                $hint['saved_supplied_true'] = ['set' => ['enabled' => true], 'reset' => []];
            }

            return $hint;
        }
        $perField = [];
        foreach ($fields as $name) {
            $entry = ['saved_supplied_null' => ['reset' => [$name]]];
            $field = $definition['fields'][$name] ?? null;
            if (is_array($field) && ($field['type'] ?? null) === 'boolean') {
                $stored = ($field['default'] ?? null) === true ? false : true;
                $entry[$stored ? 'saved_supplied_true' : 'saved_supplied_false'] = [
                    'set' => [$name => $stored],
                    'reset' => [],
                ];
            }
            $perField[$name] = $entry;
        }

        return ['fields' => $perField];
    }

    /**
     * Drops proposals that name the same core action more than once.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private static function dropRepeatedTargets(array $records): array
    {
        $counts = [];
        foreach ($records as $record) {
            $id = is_array($record['proposal'] ?? null) ? ($record['proposal']['id'] ?? null) : null;
            if (is_string($id)) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }
        foreach ($records as $index => $record) {
            $id = is_array($record['proposal'] ?? null) ? ($record['proposal']['id'] ?? null) : null;
            if (!is_string($id) || ($counts[$id] ?? 0) < 2) {
                continue;
            }
            $problems = is_array($record['problems'] ?? null) ? $record['problems'] : [];
            $problems[] = self::problem('conflict', 'This editable action is repeated in the preview.', 'code_name');
            $problems[] = self::problem('mapping_refused', 'A duplicate or conflicting donor row is not written.');
            $bounded = self::boundProblems($problems);
            $records[$index]['problems'] = $bounded['problems'];
            $records[$index]['problems_truncated'] = ($record['problems_truncated'] ?? false) === true || $bounded['truncated'];
            $records[$index]['proposal'] = null;
        }

        return $records;
    }

    /**
     * Builds the batch body for every proposal, checked by the action-metadata editor.
     *
     * expected_revision is the revision from GET /api/v1/edit/action-metadata/core/wait_here.
     * Zero is the revision when no override row is stored. This method does not read or write
     * the database. The operator posts the body to POST /api/v1/edit/action-metadata/batch.
     * That route validates it again and ActionMetadataDAO applies the batch or none of it.
     *
     * @param array<string, mixed> $preview
     */
    public static function editBatch(array $preview, int $expectedRevision): string
    {
        if ($expectedRevision < 0) {
            throw new InvalidArgumentException('expected_revision must be a non-negative integer.');
        }
        $edit = self::requireWaitProposal($preview);
        $edit['expected_revision'] = $expectedRevision;

        return self::batchJson([$edit]);
    }

    /**
     * Builds the batch that restores enabled to the value saved before the apply.
     *
     * $suppliedBefore is fields.enabled.supplied from the GET taken first: null at the
     * default, or false when that override is stored. true is not a stored enabled value
     * because it equals the default. expected_revision is the revision in an apply response
     * whose changed flag is true. Post this body to the same batch route. A stale revision
     * writes nothing.
     *
     * @param array<string, mixed> $preview
     */
    public static function reversalBatch(array $preview, int $expectedRevision, ?bool $suppliedBefore): string
    {
        self::requireWaitProposal($preview);
        if ($expectedRevision < 0) {
            throw new InvalidArgumentException('expected_revision must be a non-negative integer.');
        }
        if ($suppliedBefore === null) {
            $set = [];
            $reset = ['enabled'];
        } else {
            $set = ['enabled' => $suppliedBefore];
            $reset = [];
        }

        return self::batchJson([[
            'owner' => ActionMetadata::OWNER,
            'id' => CompanionOrders::ACTION,
            'expected_revision' => $expectedRevision,
            'set' => $set,
            'reset' => $reset,
        ]]);
    }

    /**
     * Plans the operator batch from the donor bytes and the metadata reads taken before apply.
     *
     * $format is csv or records. $snapshots is one GET /api/v1/edit/action-metadata/core/{id}
     * action object per proposed action and no others. Pass that action unchanged. Its revision
     * is the batch expected_revision. Its problems must be an empty list, and every declared
     * field must carry the supplied value from that same read. A stored problem or a supplied
     * value the store would not have kept produces no batch. This method re-reads $donor and
     * does not accept a preview document. It does not read or write the database.
     *
     * The result's review lists each proposed field's current effective value beside the
     * proposed value. An explicit default such as cost_gold 10 is shown against a stored
     * override such as 23, and after_supplied is null because sparse compaction drops the override.
     * batch is the JSON body for POST /api/v1/edit/action-metadata/batch.
     *
     * Call this again with the same $donor, $format, $snapshots, and $filename, and pass the
     * batch route's 200 body as $applied. That body is {"actions": [<action>], "changed": <bool>}.
     * The actions must be the projections of these snapshots after the derived edits, including
     * the revision this server would store: unchanged when the overrides do not change, 1 when
     * the first row is inserted, and the previous revision plus one when a stored row changes.
     * Before the apply body is returned, the rollback for those predicted actions is built with
     * the same builder as the later rollback and refused unless the action-metadata editor
     * accepts it. Escaped non-ASCII can push that body past the editor limit while each roster
     * is still within its character cap. The later rollback batch uses the revisions from the
     * real batch response. Post it to the same batch route.
     * A matching snapshot only shows that the copy is coherent. It does not prove a server read.
     *
     * @param list<array<string, mixed>> $snapshots
     * @param array<string, mixed>|null $applied
     * @return array<string, mixed>
     */
    public static function plan(
        string $donor,
        string $format,
        array $snapshots,
        ?array $applied = null,
        string $filename = '',
    ): array {
        $preview = self::previewFromDonor($donor, $format, $filename);
        $proposals = self::acceptedProposals($preview);
        $states = self::snapshotMap($snapshots, $proposals);
        $transitions = [];
        $changes = [];
        foreach ($proposals as $proposal) {
            $id = $proposal['id'];
            $definition = ActionMetadata::definition(ActionMetadata::OWNER, $id);
            if ($definition === null || !is_array($proposal['edit']['set'] ?? null)) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            $transitions[$id] = self::metadataTransition(
                $definition,
                $states[$id]['revision'],
                $states[$id]['stored'],
                $proposal['edit']['set']
            );
            $changes[] = [
                'owner' => ActionMetadata::OWNER,
                'id' => $id,
                'expected_revision' => $states[$id]['revision'],
                'set' => $proposal['edit']['set'],
                'reset' => [],
            ];
        }
        $result = [
            'kind' => 'donor_action_migration_plan',
            'phase' => $applied === null ? 'apply' : 'rollback',
            'pinned_donor' => self::PINNED_DONOR,
            'outcome' => 'ready',
            'side_effects' => false,
            'apply' => false,
            'review' => self::reviewRows($proposals, $states, $transitions),
        ];
        if ($applied === null) {
            self::rollbackBody($proposals, $states, self::predictedResponse($proposals, $transitions));
            $result['batch'] = self::batchJson($changes);

            return $result;
        }
        $result['changed'] = self::confirmedChange($applied, $proposals, $transitions);
        $result['batch'] = self::rollbackBody($proposals, $states, $applied);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function previewFromDonor(string $donor, string $format, string $filename): array
    {
        if ($format !== 'csv' && $format !== 'records') {
            throw new InvalidArgumentException('The donor export cannot be planned.');
        }
        $preview = $format === 'csv' ? self::previewCsv($donor, $filename) : self::previewRecords($donor, $filename);
        if (($preview['outcome'] ?? null) !== 'preview') {
            throw new InvalidArgumentException('The donor export cannot be planned.');
        }

        return $preview;
    }

    /**
     * Predicts the revision ActionMetadataDAO stores for one derived edit.
     *
     * The branches match ActionMetadataDAO::plan and writeOne. Equal overrides, and an empty
     * result when no row is stored, keep the revision. The first stored row is revision 1.
     * A different result on a stored row increments. Incrementing the last PHP integer is refused
     * before a body is returned, because that batch would write nothing.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $set
     * @return array{kind: string, revision: int, stored: array<string, mixed>}
     */
    private static function metadataTransition(array $definition, int $revision, array $stored, array $set): array
    {
        $next = ActionMetadata::nextOverrides($definition, $stored, $set, []);
        $current = $stored;
        ksort($next);
        ksort($current);
        $missing = $revision === 0;
        $same = $next === $current || ($next === [] && $missing);
        if (!$same && !$missing && $revision === PHP_INT_MAX) {
            throw new InvalidArgumentException('This revision cannot be incremented.');
        }

        return [
            'kind' => $same ? 'same' : ($missing ? 'insert' : 'increment'),
            'revision' => $same ? $revision : ($missing ? 1 : $revision + 1),
            'stored' => $same ? $stored : $next,
        ];
    }

    /**
     * @param list<array<string, mixed>> $proposals
     * @param array<string, array{revision: int, supplied: array<string, mixed>, stored: array<string, mixed>}> $states
     * @param array<string, array{kind: string, revision: int, stored: array<string, mixed>}> $transitions
     * @return list<array<string, mixed>>
     */
    private static function reviewRows(array $proposals, array $states, array $transitions): array
    {
        $rows = [];
        foreach ($proposals as $proposal) {
            $id = $proposal['id'];
            $definition = ActionMetadata::definition(ActionMetadata::OWNER, $id);
            if ($definition === null) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            $fields = [];
            foreach ($proposal['fields'] as $name) {
                if (!is_string($name) || !isset($definition['fields'][$name])) {
                    throw new InvalidArgumentException('This preview cannot be applied.');
                }
                $supplied = $states[$id]['supplied'][$name] ?? null;
                $after = $transitions[$id]['stored'];
                $fields[] = [
                    'name' => $name,
                    'current_supplied' => $supplied,
                    'current' => $supplied === null ? $definition['fields'][$name]['default'] : $supplied,
                    'proposed' => $proposal['edit']['set'][$name],
                    'after_supplied' => array_key_exists($name, $after) ? $after[$name] : null,
                ];
            }
            $rows[] = [
                'owner' => ActionMetadata::OWNER,
                'id' => $id,
                'donor_code' => $proposal['donor_code'],
                'expected_revision' => $states[$id]['revision'],
                'revision_after' => $transitions[$id]['revision'],
                'transition' => $transitions[$id]['kind'],
                'fields' => $fields,
            ];
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $snapshots
     * @param list<array<string, mixed>> $proposals
     * @return array<string, array{revision: int, supplied: array<string, mixed>, stored: array<string, mixed>}>
     */
    private static function snapshotMap(array $snapshots, array $proposals): array
    {
        if (!array_is_list($snapshots)) {
            throw new InvalidArgumentException('The metadata snapshot does not match the preview.');
        }
        $byId = [];
        foreach ($snapshots as $snapshot) {
            if (!is_array($snapshot) || !is_string($snapshot['id'] ?? null)) {
                throw new InvalidArgumentException('The metadata snapshot is not a valid action read.');
            }
            if (isset($byId[$snapshot['id']])) {
                throw new InvalidArgumentException('The metadata snapshot repeats an action.');
            }
            $byId[$snapshot['id']] = $snapshot;
        }
        $found = array_keys($byId);
        $wanted = array_column($proposals, 'id');
        sort($found);
        $expected = $wanted;
        sort($expected);
        if ($found !== $expected) {
            throw new InvalidArgumentException('The metadata snapshot does not match the preview.');
        }
        $read = [];
        foreach ($proposals as $proposal) {
            $definition = ActionMetadata::definition(ActionMetadata::OWNER, $proposal['id']);
            if ($definition === null) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            $read[$proposal['id']] = self::readSnapshot($byId[$proposal['id']], $definition);
        }

        return $read;
    }

    /**
     * Reads one pre-apply action and refuses a shape, a stored problem, or a value that cannot be restored.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $definition
     * @return array{revision: int, supplied: array<string, mixed>, stored: array<string, mixed>}
     */
    private static function readSnapshot(array $snapshot, array $definition): array
    {
        if (($snapshot['owner'] ?? ActionMetadata::OWNER) !== ActionMetadata::OWNER
            || ($snapshot['id'] ?? null) !== $definition['id']) {
            throw new InvalidArgumentException('The metadata snapshot does not match the preview.');
        }
        $revision = $snapshot['revision'] ?? null;
        if (!is_int($revision) || $revision < 0) {
            throw new InvalidArgumentException(
                is_int($revision) && $revision < 0
                    ? 'expected_revision must be a non-negative integer.'
                    : 'The metadata snapshot is not a valid action read.'
            );
        }
        $problems = $snapshot['problems'] ?? null;
        if (!is_array($problems) || !array_is_list($problems)) {
            throw new InvalidArgumentException('The metadata snapshot is not a valid action read.');
        }
        foreach ($problems as $problem) {
            if (!is_array($problem)
                || !is_string($problem['code'] ?? null)
                || $problem['code'] === ''
                || !is_string($problem['reason'] ?? null)
                || $problem['reason'] === '') {
                throw new InvalidArgumentException('The metadata snapshot is not a valid action read.');
            }
        }
        if ($problems !== []) {
            throw new InvalidArgumentException('Stored metadata problems block this apply.');
        }
        $fields = $snapshot['fields'] ?? null;
        if (!self::isObject($fields)) {
            throw new InvalidArgumentException('The metadata snapshot is not a valid action read.');
        }
        $names = array_keys($fields);
        $declared = array_keys($definition['fields']);
        $expectedNames = $declared;
        sort($names);
        sort($expectedNames);
        if ($names !== $expectedNames) {
            throw new InvalidArgumentException('The metadata snapshot does not match the preview.');
        }
        $supplied = [];
        $stored = [];
        foreach ($declared as $name) {
            $field = $fields[$name];
            if (!is_array($field) || !array_key_exists('supplied', $field)) {
                throw new InvalidArgumentException('The metadata snapshot is not a valid action read.');
            }
            $value = $field['supplied'];
            if (array_key_exists('effective', $field)) {
                $effective = $value === null ? $definition['fields'][$name]['default'] : $value;
                if ($field['effective'] !== $effective) {
                    throw new InvalidArgumentException('The metadata snapshot does not match the preview.');
                }
            }
            if ($value !== null) {
                self::requireStoredSupplied($definition, $name, $value);
                $stored[$name] = $value;
            }
            $supplied[$name] = $value;
        }
        if ($revision === 0 && $stored !== []) {
            throw new InvalidArgumentException('The metadata snapshot does not match the preview.');
        }
        $projected = ActionMetadata::project($definition, $revision, $stored);
        foreach ($declared as $name) {
            if (($projected['fields'][$name]['supplied'] ?? null) !== $supplied[$name]) {
                throw new InvalidArgumentException('The metadata snapshot does not match the preview.');
            }
        }

        return ['revision' => $revision, 'supplied' => $supplied, 'stored' => $stored];
    }

    /**
     * Checks the batch 200 body against the projection of the pre-apply reads and the derived edits.
     *
     * @param array<string, mixed> $applied
     * @param list<array<string, mixed>> $proposals
     * @param array<string, array{kind: string, revision: int, stored: array<string, mixed>}> $transitions
     */
    private static function confirmedChange(array $applied, array $proposals, array $transitions): bool
    {
        $keys = array_keys($applied);
        sort($keys);
        $actions = $applied['actions'] ?? null;
        if ($keys !== ['actions', 'changed']
            || !is_bool($applied['changed'])
            || !is_array($actions)
            || !array_is_list($actions)
            || count($actions) !== count($proposals)) {
            throw new InvalidArgumentException('The apply response does not match the planned metadata.');
        }
        $changed = false;
        foreach ($proposals as $index => $proposal) {
            $definition = ActionMetadata::definition(ActionMetadata::OWNER, $proposal['id']);
            $transition = $transitions[$proposal['id']] ?? null;
            if ($definition === null || $transition === null) {
                throw new InvalidArgumentException('The apply response does not match the planned metadata.');
            }
            $expected = ActionMetadata::project($definition, $transition['revision'], $transition['stored']);
            if ($actions[$index] !== $expected) {
                throw new InvalidArgumentException('The apply response does not match the planned metadata.');
            }
            $changed = $changed || $transition['kind'] !== 'same';
        }
        if ($applied['changed'] !== $changed) {
            throw new InvalidArgumentException('The apply response does not match the planned metadata.');
        }

        return $changed;
    }

    /**
     * The batch response this server would return after the derived edits.
     *
     * Only the apply phase uses it, and only to preflight the rollback. A later rollback still
     * requires the posted response to match these projections.
     *
     * @param list<array<string, mixed>> $proposals
     * @param array<string, array{kind: string, revision: int, stored: array<string, mixed>}> $transitions
     * @return array{actions: list<array<string, mixed>>, changed: bool}
     */
    private static function predictedResponse(array $proposals, array $transitions): array
    {
        $actions = [];
        $changed = false;
        foreach ($proposals as $proposal) {
            $id = $proposal['id'] ?? null;
            if (!is_string($id)) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            $definition = ActionMetadata::definition(ActionMetadata::OWNER, $id);
            $transition = $transitions[$id] ?? null;
            if ($definition === null || $transition === null) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            $actions[] = ActionMetadata::project($definition, $transition['revision'], $transition['stored']);
            $changed = $changed || $transition['kind'] !== 'same';
        }

        return ['actions' => $actions, 'changed' => $changed];
    }

    /**
     * Builds the rollback from the pre-apply supplied values and the revisions in the apply response.
     *
     * @param list<array<string, mixed>> $proposals
     * @param array<string, array{revision: int, supplied: array<string, mixed>, stored: array<string, mixed>}> $states
     * @param array<string, mixed> $applied
     */
    private static function rollbackBody(array $proposals, array $states, array $applied): string
    {
        $changes = [];
        foreach ($proposals as $index => $proposal) {
            $definition = ActionMetadata::definition(ActionMetadata::OWNER, $proposal['id']);
            $action = $applied['actions'][$index] ?? null;
            if ($definition === null || !is_array($action) || !is_int($action['revision'] ?? null)) {
                throw new InvalidArgumentException('The apply response does not match the planned metadata.');
            }
            $set = [];
            $reset = [];
            foreach (self::FIELD_ORDER as $name) {
                if (!in_array($name, $proposal['fields'], true)) {
                    continue;
                }
                $value = $states[$proposal['id']]['supplied'][$name] ?? null;
                if ($value === null) {
                    $reset[] = $name;
                    continue;
                }
                self::requireStoredSupplied($definition, $name, $value);
                $set[$name] = $value;
            }
            $changes[] = [
                'owner' => ActionMetadata::OWNER,
                'id' => $proposal['id'],
                'expected_revision' => $action['revision'],
                'set' => $set,
                'reset' => $reset,
            ];
        }

        return self::batchJson($changes);
    }

    /**
     * Selects the one exact core WaitHere enabled edit from the vetted proposal list.
     *
     * acceptedProposals checks the preview first. The helper still returns that one edit.
     * An absent WaitHere edit, a WaitHere edit that is not enabled-only, or a second exact
     * WaitHere edit is refused.
     *
     * @param array<string, mixed> $preview
     * @return array{owner: string, id: string, set: array<string, mixed>, reset: list<string>}
     */
    private static function requireWaitProposal(array $preview): array
    {
        try {
            $proposals = self::acceptedProposals($preview);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('This preview has no supported Wait Here metadata edit.');
        }
        $edit = null;
        foreach ($proposals as $proposal) {
            $candidate = self::exactWaitEdit($proposal);
            if ($candidate === null) {
                if (($proposal['donor_code'] ?? null) === CompanionOrders::WAIT_DONOR_NAME
                    || ($proposal['id'] ?? null) === CompanionOrders::ACTION) {
                    throw new InvalidArgumentException('This preview has no supported Wait Here metadata edit.');
                }
                continue;
            }
            if ($edit !== null) {
                throw new InvalidArgumentException('This preview has no supported Wait Here metadata edit.');
            }
            $edit = $candidate;
        }
        if ($edit === null) {
            throw new InvalidArgumentException('This preview has no supported Wait Here metadata edit.');
        }

        return $edit;
    }

    /**
     * Returns the standalone WaitHere enabled edit when this proposal is that exact edit.
     *
     * @param array<string, mixed> $proposal
     * @return array{owner: string, id: string, set: array<string, mixed>, reset: list<string>}|null
     */
    private static function exactWaitEdit(array $proposal): ?array
    {
        $edit = $proposal['edit'] ?? null;
        if (!is_array($edit)
            || ($proposal['donor_code'] ?? null) !== CompanionOrders::WAIT_DONOR_NAME
            || ($proposal['source_field'] ?? null) !== 'is_activated'
            || ($edit['owner'] ?? null) !== ActionMetadata::OWNER
            || ($edit['id'] ?? null) !== CompanionOrders::ACTION
            || !is_array($edit['set'] ?? null)
            || array_keys($edit['set']) !== ['enabled']
            || !is_bool($edit['set']['enabled'])
            || ($edit['reset'] ?? null) !== []) {
            return null;
        }

        return [
            'owner' => ActionMetadata::OWNER,
            'id' => CompanionOrders::ACTION,
            'set' => $edit['set'],
            'reset' => [],
        ];
    }

    /**
     * Returns the proposals in record order after rejecting a preview this class did not shape.
     *
     * @param array<string, mixed> $preview
     * @return list<array<string, mixed>>
     */
    private static function acceptedProposals(array $preview): array
    {
        if (($preview['kind'] ?? null) !== 'donor_action_migration_preview'
            || ($preview['pinned_donor'] ?? null) !== self::PINNED_DONOR
            || ($preview['outcome'] ?? null) !== 'preview'
            || ($preview['apply'] ?? null) !== false
            || ($preview['side_effects'] ?? null) !== false
            || !is_array($preview['records'] ?? null)
            || !array_is_list($preview['records'])
            || !is_array($preview['proposals'] ?? null)
            || !array_is_list($preview['proposals'])) {
            throw new InvalidArgumentException('This preview cannot be applied.');
        }
        $proposals = [];
        $seen = [];
        foreach ($preview['records'] as $record) {
            if (!is_array($record)) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            $proposal = $record['proposal'] ?? null;
            if ($proposal === null) {
                continue;
            }
            if (!is_array($proposal)) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            self::assertCanonical($proposal);
            if (($record['code_name'] ?? null) !== $proposal['donor_code']) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            $enabled = is_array($proposal['edit']['set'] ?? null) ? ($proposal['edit']['set']['enabled'] ?? null) : null;
            if (is_bool($enabled) && ($record['scopes']['activated'] ?? null) !== $enabled) {
                throw new InvalidArgumentException('This preview cannot be applied.');
            }
            foreach ($record['problems'] ?? [] as $problem) {
                $code = is_array($problem) ? ($problem['code'] ?? '') : '';
                if ($code !== 'missing_executor' && $code !== 'unknown_id') {
                    throw new InvalidArgumentException('This preview cannot be applied.');
                }
            }
            $id = $proposal['id'];
            if (isset($seen[$id]) || isset($seen['donor:' . $proposal['donor_code']])) {
                throw new InvalidArgumentException('This preview repeats an editable action.');
            }
            $seen[$id] = true;
            $seen['donor:' . $proposal['donor_code']] = true;
            $proposals[] = $proposal;
        }
        if ($proposals !== $preview['proposals']) {
            throw new InvalidArgumentException('This preview cannot be applied.');
        }
        if ($proposals === []) {
            throw new InvalidArgumentException('This preview has no supported metadata edit.');
        }

        return $proposals;
    }

    /**
     * Rejects a proposal whose edit, sources, or reversal hint differ from the mapped fields.
     *
     * @param array<string, mixed> $proposal
     */
    private static function assertCanonical(array $proposal): void
    {
        $donor = $proposal['donor_code'] ?? null;
        $edit = $proposal['edit'] ?? null;
        $set = is_array($edit) ? ($edit['set'] ?? null) : null;
        if (!is_string($donor) || !isset(self::DONOR_ACTIONS[$donor]) || !is_array($set)) {
            throw new InvalidArgumentException('This preview cannot be applied.');
        }
        $id = self::DONOR_ACTIONS[$donor];
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, $id);
        if ($definition === null || ($edit['owner'] ?? null) !== ActionMetadata::OWNER || ($edit['id'] ?? null) !== $id) {
            throw new InvalidArgumentException('This preview cannot be applied.');
        }
        try {
            ActionMetadata::checkEdit($definition, $set, is_array($edit['reset'] ?? null) ? $edit['reset'] : ['invalid']);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('This preview cannot be applied.');
        }
        $ordered = [];
        foreach (self::FIELD_ORDER as $name) {
            if (!array_key_exists($name, $set)) {
                continue;
            }
            $ordered[$name] = $set[$name];
        }
        if ($ordered !== $set) {
            throw new InvalidArgumentException('This preview cannot be applied.');
        }
        if ($proposal !== self::proposalFrom($donor, $id, $definition, $ordered)) {
            throw new InvalidArgumentException('This preview cannot be applied.');
        }
    }

    /**
     * Rejects a prior value the metadata store would not have kept for this field.
     *
     * @param array<string, mixed> $definition
     */
    private static function requireStoredSupplied(array $definition, string $name, mixed $value): void
    {
        $field = $definition['fields'][$name] ?? null;
        if (!is_array($field) || $value === ($field['default'] ?? null)) {
            throw new InvalidArgumentException('A supplied value is not a stored override for this field.');
        }
        try {
            ActionMetadata::checkEdit($definition, [$name => $value], []);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('A supplied value is not a stored override for this field.');
        }
    }

    /**
     * Encodes one batch and refuses it unless the action-metadata editor accepts it.
     *
     * set is encoded as a JSON object. An empty PHP array would become a list, which the
     * editor refuses.
     *
     * @param list<array{owner: mixed, id: mixed, expected_revision: int, set: mixed, reset: mixed}> $changes
     */
    private static function batchJson(array $changes): string
    {
        $encoded = [];
        foreach ($changes as $change) {
            if (!is_array($change['set']) || !is_array($change['reset'])) {
                throw new InvalidArgumentException('This preview has no metadata edit to apply.');
            }
            $encoded[] = [
                'owner' => $change['owner'],
                'id' => $change['id'],
                'expected_revision' => $change['expected_revision'],
                'set' => (object) $change['set'],
                'reset' => array_values($change['reset']),
            ];
        }
        $body = json_encode(['changes' => $encoded], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        ActionMetadataEditor::readBody($body, ['kind' => 'batch']);

        return $body;
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    private static function text(mixed $value, int $max, array &$problems, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value === self::INVALID || !is_string($value)) {
            $problems[] = self::problem('invalid_identifier', $field . ' must be text.', $field);

            return null;
        }
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (strlen($text) > $max || mb_strlen($text, 'UTF-8') > $max) {
            $problems[] = self::problem('oversize_field', $field . ' is longer than ' . $max . ' characters.', $field);

            return null;
        }

        return $text;
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    private static function boundedText(mixed $value, array &$problems, string $field): ?string
    {
        if ($value === null || $value === self::INVALID || !is_string($value)) {
            $problems[] = self::problem('invalid_json', $field . ' must be text.', $field);

            return null;
        }
        if (strlen($value) > self::TEXT_MAX || mb_strlen($value, 'UTF-8') > self::TEXT_MAX) {
            $problems[] = self::problem('oversize_field', $field . ' is longer than the preview bound.', $field);

            return null;
        }

        return $value;
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    private static function boolean(mixed $value, bool $default, array &$problems, string $field): ?bool
    {
        if ($value === self::INVALID) {
            $problems[] = self::problem('invalid_boolean', $field . ' is not a donor boolean.', $field);

            return null;
        }
        if ($value === null || $value === '') {
            return $default;
        }
        $text = strtolower(trim((string) $value));
        if (in_array($text, self::TRUE_TEXT, true)) {
            return true;
        }
        if (in_array($text, self::FALSE_TEXT, true)) {
            return false;
        }
        $problems[] = self::problem('invalid_boolean', $field . ' is not a donor boolean.', $field);

        return null;
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    private static function importVersion(mixed $value, array &$problems): ?int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if ($value === self::INVALID || !is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/', $value) !== 1) {
            $problems[] = self::problem('invalid_import_version', 'import_version must be a non-negative integer.', 'import_version');

            return null;
        }
        $number = (int) $value;
        if ((string) $number !== $value) {
            $problems[] = self::problem('invalid_import_version', 'import_version is outside the preview integer range.', 'import_version');

            return null;
        }

        return $number;
    }

    /**
     * Decodes a JSON field. false means it could not be read. null means it was absent or blank.
     *
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    private static function jsonValue(mixed $value, array &$problems, string $field): mixed
    {
        if ($value === null || (is_string($value) && $value !== self::INVALID && trim($value) === '')) {
            return null;
        }
        if ($value === self::INVALID) {
            $problems[] = self::problem('invalid_json', $field . ' is not valid JSON.', $field);

            return false;
        }
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value)) {
            $problems[] = self::problem('invalid_json', $field . ' is not valid JSON.', $field);

            return false;
        }
        if (strlen($value) > self::JSON_FIELD_MAX) {
            $problems[] = self::problem('oversize_field', $field . ' is larger than the preview bound.', $field);

            return false;
        }
        try {
            $decoded = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
            if (($decoded === null || $decoded === false) && $field !== 'script_proxy_program') {
                throw new JsonException('This field requires JSON with an object shape.');
            }

            return $decoded;
        } catch (JsonException) {
            $problems[] = self::problem('invalid_json', $field . ' is not valid JSON.', $field);

            return false;
        }
    }

    /**
     * @return list<array{code: string, reason: string, field?: string}>
     */
    private static function schemaProblems(mixed $parameters): array
    {
        if ($parameters === null) {
            return [self::problem('invalid_schema', 'parameters_json is missing.', 'parameters_json')];
        }
        if (!self::isObject($parameters)) {
            return [self::problem('invalid_schema', 'parameters_json must be a JSON object.', 'parameters_json')];
        }
        $problems = [];
        if (($parameters['type'] ?? null) !== 'object') {
            $problems[] = self::problem('invalid_schema', 'parameters_json type must be object.', 'parameters_json');
        }
        $properties = $parameters['properties'] ?? null;
        if (!self::isObject($properties)) {
            $problems[] = self::problem('invalid_schema', 'parameters_json properties must be an object.', 'parameters_json');
            $properties = [];
        }
        foreach ($properties as $name => $property) {
            if (!is_string($name) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $name) !== 1) {
                $problems[] = self::problem('unknown_id', 'A parameter id is not usable.', 'parameters_json');
                continue;
            }
            if (!self::isObject($property)) {
                $problems[] = self::problem('invalid_schema', 'A parameter declaration must be an object.', 'parameters_json');
            }
        }
        $required = $parameters['required'] ?? null;
        if (!is_array($required) || ($required !== [] && !array_is_list($required))) {
            $problems[] = self::problem('invalid_schema', 'parameters_json required must be an array.', 'parameters_json');

            return $problems;
        }
        $seen = [];
        foreach ($required as $name) {
            if (!is_string($name) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $name) !== 1) {
                $problems[] = self::problem('unknown_id', 'A required parameter id is missing or not usable.', 'parameters_json');
                continue;
            }
            if (isset($seen[$name])) {
                $problems[] = self::problem('conflict', 'A required parameter id is repeated.', 'parameters_json');
                continue;
            }
            $seen[$name] = true;
            if (!array_key_exists($name, $properties)) {
                $problems[] = self::problem('unknown_id', 'Required parameter ' . $name . ' is not declared.', 'parameters_json');
            }
        }

        return $problems;
    }

    /**
     * Checks a script proxy program without copying it.
     *
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @return array{state: string, present: bool}
     */
    private static function proxyState(mixed $value, array &$problems): array
    {
        if ($value === null || (is_string($value) && $value !== self::INVALID && trim($value) === '')) {
            return ['state' => 'absent', 'present' => false];
        }
        $decoded = self::jsonValue($value, $problems, 'script_proxy_program');
        if ($decoded === false) {
            $decodedFalse = is_string($value) && trim($value) === 'false';
            if ($decodedFalse) {
                $problems[] = self::problem('invalid_script_proxy', 'A proxy program must be a JSON object.', 'script_proxy_program');
            }

            return ['state' => 'invalid', 'present' => $decodedFalse];
        }
        if ($decoded === null) {
            $problems[] = self::problem('invalid_script_proxy', 'A non-blank proxy cell must decode to a program.', 'script_proxy_program');

            return ['state' => 'invalid', 'present' => false];
        }
        $error = self::inspectProxy($decoded, 0);
        if ($error !== null) {
            $problems[] = self::problem('invalid_script_proxy', $error, 'script_proxy_program');

            // The donor infers dispatch from any decoded non-null value.
            return ['state' => 'invalid', 'present' => true];
        }

        return ['state' => 'present', 'present' => true];
    }

    /**
     * Returns a fixed reason when the program shape cannot run, or null when the shape is recognized.
     */
    private static function inspectProxy(mixed $program, int $depth): ?string
    {
        if ($depth > self::MAX_PROXY_DEPTH || !self::isObject($program) || $program === []) {
            return 'The script proxy program is empty, too deep, or not a JSON object.';
        }
        foreach ($program as $key => $unused) {
            if (!is_string($key) || !in_array($key, self::PROXY_KEYS, true)) {
                return 'The script proxy program has an unsupported entry.';
            }
            unset($unused);
        }
        $executable = false;
        if (array_key_exists('switch_on', $program) || array_key_exists('cases', $program)) {
            $switch = $program['switch_on'] ?? null;
            $cases = $program['cases'] ?? null;
            if (!is_string($switch) || trim($switch) === '' || strlen($switch) > 128 || !self::isObject($cases)) {
                return 'The script proxy program has an unsupported entry.';
            }
            if (count($cases) > self::MAX_PROXY_ITEMS) {
                return 'The script proxy program is too large.';
            }
            foreach ($cases as $case => $child) {
                if (!is_string($case) || strlen($case) > 128) {
                    return 'The script proxy program has an unsupported entry.';
                }
                $error = self::inspectProxy($child, $depth + 1);
                if ($error !== null) {
                    return $error;
                }
            }
            $executable = $cases !== [];
        }
        if (array_key_exists('commands', $program)) {
            $commands = $program['commands'];
            if (!is_array($commands) || !array_is_list($commands) || count($commands) > self::MAX_PROXY_ITEMS) {
                return 'The script proxy program has an unsupported entry.';
            }
            foreach ($commands as $command) {
                if (!self::isObject($command) || !isset($command['cmd_id']) || !is_int($command['cmd_id'])) {
                    return 'The script proxy program has an unsupported entry.';
                }
                foreach ($command as $commandKey => $commandValue) {
                    if (!in_array($commandKey, ['cmd_id', 'args', 'delay_seconds'], true)) {
                        return 'The script proxy program has an unsupported entry.';
                    }
                    if ($commandKey === 'args' && !self::isObject($commandValue)) {
                        return 'The script proxy program has an unsupported entry.';
                    }
                    if ($commandKey === 'delay_seconds' && !is_int($commandValue) && !is_string($commandValue)) {
                        return 'The script proxy program has an unsupported entry.';
                    }
                }
            }
            $executable = $executable || $commands !== [];
        }
        if (array_key_exists('db_inserts', $program)) {
            $inserts = $program['db_inserts'];
            if (!is_array($inserts) || !array_is_list($inserts) || count($inserts) > self::MAX_PROXY_ITEMS) {
                return 'The script proxy program has an unsupported entry.';
            }
            foreach ($inserts as $insert) {
                if (!self::isObject($insert) || !is_string($insert['table'] ?? null) || ($insert['table'] ?? '') === ''
                    || !self::isObject($insert['data'] ?? null)) {
                    return 'The script proxy program has an unsupported entry.';
                }
            }
            $executable = $executable || $inserts !== [];
        }
        if (array_key_exists('npc_metadata_updates', $program)) {
            if (!self::isObject($program['npc_metadata_updates'])) {
                return 'The script proxy program has an unsupported entry.';
            }
            $executable = $executable || $program['npc_metadata_updates'] !== [];
        }

        return $executable || $depth > 0 ? null : 'The script proxy program is empty, too deep, or not a JSON object.';
    }

    /**
     * @param array<string, mixed>|null $metadata
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @return array{name: string|null, source: string|null}
     */
    private static function dispatch(?array $metadata, bool $proxyPresent, array &$problems): array
    {
        $raw = $metadata['dispatch'] ?? null;
        if ($metadata !== null && $raw !== null && !is_string($raw)) {
            $problems[] = self::problem('unknown_dispatch', 'metadata.dispatch is not a known donor dispatch.', 'dispatch');
            $problems[] = self::problem('missing_executor', 'This server does not execute this donor action.', 'dispatch');

            return ['name' => null, 'source' => null];
        }
        $name = strtolower(trim((string) $raw));
        $source = 'metadata';
        if ($name === '') {
            $name = $proxyPresent ? 'script_proxy' : 'plugin_command';
            $source = 'inferred';
        }
        if (!in_array($name, self::DISPATCHES, true)) {
            $problems[] = self::problem('unknown_dispatch', 'metadata.dispatch is not a known donor dispatch.', 'dispatch');
            $problems[] = self::problem('missing_executor', 'This server does not execute this donor action.', 'dispatch');

            return ['name' => null, 'source' => null];
        }
        if ($name === 'script_proxy' && !$proxyPresent) {
            $problems[] = self::problem('missing_executor', 'Dispatch script_proxy has no usable program, and this server does not execute ScriptProxy.', 'dispatch');
        } elseif ($name === 'script_proxy') {
            $problems[] = self::problem('missing_executor', 'This server does not execute ScriptProxy programs.', 'dispatch');
        } else {
            $problems[] = self::problem('missing_executor', 'This server does not execute donor dispatch ' . $name . '.', 'dispatch');
        }
        if ($proxyPresent && $name !== 'script_proxy') {
            $problems[] = self::problem('conflict', 'A script proxy program is present for a different dispatch.', 'script_proxy_program');
        }

        return ['name' => $name, 'source' => $source];
    }

    /**
     * @param list<mixed> $data
     */
    private static function blankRow(array $data): bool
    {
        foreach ($data as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     */
    private static function hasProblem(array $problems, string $field): bool
    {
        foreach ($problems as $problem) {
            if (($problem['field'] ?? '') === $field) {
                return true;
            }
        }

        return false;
    }

    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * Keeps the list bounded. Duplicate donor-code conflicts, missing_executor,
     * missing_editable_mapping, and mapping_refused stay when lower-priority diagnostics exceed the bound.
     *
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @return array{problems: list<array{code: string, reason: string, field?: string}>, truncated: bool}
     */
    private static function boundProblems(array $problems): array
    {
        $retained = 0;
        foreach ($problems as $problem) {
            if (self::retainedDiagnostic($problem)) {
                $retained++;
            }
        }
        $retainedBudget = min($retained, self::MAX_PROBLEMS);
        $restBudget = self::MAX_PROBLEMS - $retainedBudget;
        $kept = [];
        foreach ($problems as $problem) {
            if (self::retainedDiagnostic($problem)) {
                if ($retainedBudget > 0) {
                    $kept[] = $problem;
                    $retainedBudget--;
                }
                continue;
            }
            if ($restBudget > 0) {
                $kept[] = $problem;
                $restBudget--;
            }
        }

        return ['problems' => $kept, 'truncated' => count($kept) < count($problems)];
    }

    /**
     * @param array{code: string, reason: string, field?: string} $problem
     */
    private static function retainedDiagnostic(array $problem): bool
    {
        $code = $problem['code'];
        if ($code === 'missing_executor' || $code === 'missing_editable_mapping' || $code === 'mapping_refused') {
            return true;
        }

        return $code === 'conflict'
            && ($problem['field'] ?? '') === 'code_name'
            && $problem['reason'] === self::DUPLICATE_CODE_REASON;
    }

    /**
     * @return array{code: string, reason: string, field?: string}
     */
    private static function problem(string $code, string $reason, ?string $field = null): array
    {
        $problem = ['code' => $code, 'reason' => $reason];
        if ($field !== null) {
            $problem['field'] = $field;
        }

        return $problem;
    }

    private static function safeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));

        return preg_match('/\A[A-Za-z0-9._-]{1,128}\z/', $base) === 1 ? $base : '';
    }

    /**
     * @param list<array{code: string, reason: string, field?: string}> $problems
     * @param list<array<string, mixed>> $records
     * @return array<string, mixed>
     */
    private static function envelope(
        string $format,
        string $outcome,
        int $bytes,
        string $filename,
        array $problems,
        array $records,
    ): array {
        $declarations = [];
        foreach (ActionMetadata::definitions() as $definition) {
            $declarations[] = ['owner' => $definition['owner'], 'id' => $definition['id']];
        }

        $bounded = self::boundProblems($problems);
        $proposals = [];
        foreach ($records as $record) {
            if (is_array($record['proposal'] ?? null)) {
                $proposals[] = $record['proposal'];
            }
        }

        return [
            'kind' => 'donor_action_migration_preview',
            'pinned_donor' => self::PINNED_DONOR,
            'format' => $format,
            'outcome' => $outcome,
            'side_effects' => false,
            'apply' => false,
            'bytes' => $bytes,
            'filename' => $filename,
            'bounds' => [
                'max_bytes' => self::MAX_BYTES,
                'max_records' => self::MAX_RECORDS,
                'max_problems' => self::MAX_PROBLEMS,
            ],
            'declarations' => $declarations,
            'problems' => $bounded['problems'],
            'problems_truncated' => $bounded['truncated'],
            'records' => $records,
            'proposals' => $proposals,
        ];
    }
}
