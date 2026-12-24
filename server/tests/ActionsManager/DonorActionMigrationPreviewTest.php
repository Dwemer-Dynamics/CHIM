<?php

/**
 * Tests the read-only donor action preview: real OpenInventory input, diagnostics, and the absence of guessed mappings.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionMetadataEditor;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\DonorActionMigrationPreview;
use Chim\Managers\ActionsManager\HireCarriageAction;
use Chim\Managers\ActionsManager\HireFerryAction;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DonorActionMigrationPreviewTest extends TestCase
{
    private const SENTINEL = 'SENTINEL_PROXY_PROGRAM_9f3a';

    /**
     * The pinned OpenInventory row is not offer_sale, and its schema text is not copied out.
     */
    public function testOpenInventoryCsvStaysUnmapped(): void
    {
        $csv = (string) file_get_contents(__DIR__ . '/Fixtures/donor-open-inventory.csv');
        $preview = DonorActionMigrationPreview::previewCsv($csv, 'donor-open-inventory.csv');
        $this->assertSame('preview', $preview['outcome']);
        $this->assertFalse($preview['side_effects']);
        $this->assertFalse($preview['apply']);
        $this->assertSame([], $preview['proposals']);
        $this->assertContains(['owner' => 'core', 'id' => 'offer_sale'], $preview['declarations']);

        $record = $preview['records'][0];
        $this->assertSame('OpenInventory', $record['code_name']);
        $this->assertSame('Trade_Items', $record['action_name']);
        $this->assertSame('plugin_command', $record['dispatch']);
        $this->assertSame('metadata', $record['dispatch_source']);
        $this->assertSame('absent', $record['script_proxy']);
        $this->assertSame(0, $record['import_version']);
        $this->assertTrue($record['scopes']['npc']);
        $this->assertTrue($record['scopes']['followers']);
        $this->assertFalse($record['scopes']['narrator']);
        $this->assertTrue($record['scopes']['activated']);
        $this->assertNull($record['proposal']);
        $this->assertContains('missing_executor', $this->codes($record));
        $this->assertContains('missing_editable_mapping', $this->codes($record));
        $this->assertStringNotContainsString('offer_sale', (string) json_encode($record));
        $this->assertStringNotContainsString('Keep it blank', (string) json_encode($preview));
        $this->assertStringNotContainsString('#PLAYER_NAME#', (string) json_encode($preview));
        $this->assertStringNotContainsString('Initiates trading', (string) json_encode($preview));
    }

    /**
     * The same pinned row as an exported core_action_custom record has the same refusal to map.
     */
    public function testOpenInventoryExportStaysUnmapped(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/Fixtures/donor-open-inventory.json');
        $preview = DonorActionMigrationPreview::previewRecords($json);
        $record = $preview['records'][0];
        $this->assertSame('preview', $preview['outcome']);
        $this->assertSame('OpenInventory', $record['code_name']);
        $this->assertNull($record['proposal']);
        $this->assertContains('missing_editable_mapping', $this->codes($record));
        $this->assertStringNotContainsString('offer_sale', (string) json_encode($record));
        $this->assertStringNotContainsString('Keep it blank', (string) json_encode($preview));
    }

    /**
     * Headers, sizes, schema JSON, unknown parameter ids and booleans are reported without a proposal.
     */
    public function testHeadersSizesSchemaAndUnknownIds(): void
    {
        $duplicate = DonorActionMigrationPreview::previewCsv("code_name,code_name,action_name\nA,A,B\n");
        $this->assertSame('refused', $duplicate['outcome']);
        $this->assertSame('duplicate_header', $duplicate['problems'][0]['code']);

        $missing = DonorActionMigrationPreview::previewCsv("code_name\nOpenInventory\n");
        $this->assertSame('invalid_header', $missing['problems'][0]['code']);

        $unknown = DonorActionMigrationPreview::previewCsv("code_name,action_name,note\nOpenInventory,Trade_Items,nope\n");
        $this->assertSame('preview', $unknown['outcome']);
        $this->assertSame('unknown_column', $unknown['problems'][0]['code']);
        $this->assertSame('note', $unknown['problems'][0]['field']);

        $oversize = $this->csv([[
            'code_name' => str_repeat('A', 129),
            'action_name' => 'Trade_Items',
        ]]);
        $oversizePreview = DonorActionMigrationPreview::previewCsv($oversize);
        $this->assertContains('oversize_field', $this->codes($oversizePreview['records'][0]));
        $this->assertNull($oversizePreview['records'][0]['code_name']);
        $this->assertStringNotContainsString(str_repeat('A', 129), (string) json_encode($oversizePreview));

        $schema = $this->csv([[
            'code_name' => 'OpenInventory',
            'action_name' => 'Trade_Items',
            'parameters_json' => '{"type":"object","properties":{},"required":["missing",""]}',
            'metadata' => '{"dispatch":"plugin_command"}',
            'is_activated' => 'maybe',
            'import_version' => '1.5',
        ]]);
        $schemaPreview = DonorActionMigrationPreview::previewCsv($schema);
        $codes = $this->codes($schemaPreview['records'][0]);
        $this->assertContains('unknown_id', $codes);
        $this->assertContains('invalid_boolean', $codes);
        $this->assertContains('invalid_import_version', $codes);
        $this->assertNull($schemaPreview['records'][0]['proposal']);

        $broken = $this->csv([[
            'code_name' => 'OpenInventory',
            'action_name' => 'Trade_Items',
            'parameters_json' => '{',
        ]]);
        $brokenPreview = DonorActionMigrationPreview::previewCsv($broken);
        $this->assertContains('invalid_json', $this->codes($brokenPreview['records'][0]));
    }

    /**
     * A script proxy program is shape-checked and omitted. Donor Inspect is not native inspect.
     */
    public function testScriptProxyIsNotQuotedAndNativeNamesDoNotMap(): void
    {
        $program = json_encode([
            'commands' => [[
                'cmd_id' => 34,
                'args' => ['note' => self::SENTINEL],
            ]],
        ], JSON_THROW_ON_ERROR);
        $preview = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'Inspect',
                'action_name' => 'Inspect',
                'metadata' => '{"dispatch":"script_proxy"}',
                'script_proxy_program' => $program,
            ],
            [
                'code_name' => 'FollowPlayer',
                'action_name' => 'Follow',
                'metadata' => '{"dispatch":"plugin_command"}',
                'script_proxy_program' => '{"commands":[{"args":{"note":"' . self::SENTINEL . '"}}]}',
            ],
        ]));
        $encoded = (string) json_encode($preview);
        $this->assertStringNotContainsString(self::SENTINEL, $encoded);
        $this->assertStringNotContainsString('cmd_id', $encoded);
        $inspect = $preview['records'][0];
        $this->assertSame('present', $inspect['script_proxy']);
        $this->assertSame('script_proxy', $inspect['dispatch']);
        $this->assertContains('missing_executor', $this->codes($inspect));
        $this->assertContains('conflict', $this->codes($inspect));
        $this->assertContains('missing_editable_mapping', $this->codes($inspect));
        $this->assertNull($inspect['proposal']);
        $follow = $preview['records'][1];
        $this->assertSame('invalid', $follow['script_proxy']);
        $this->assertContains('invalid_script_proxy', $this->codes($follow));
        $this->assertContains('missing_editable_mapping', $this->codes($follow));
        $this->assertNull($follow['proposal']);
        $this->assertStringNotContainsString('follow_player', (string) json_encode($follow));
    }

    /**
     * Repeated ids and a campfire file produce conflicts and no metadata change.
     */
    public function testConflictsAndDeprecatedImportsDoNotApply(): void
    {
        $preview = DonorActionMigrationPreview::previewCsv($this->csv([
            ['code_name' => 'OpenInventory', 'action_name' => 'Trade_Items'],
            ['code_name' => 'openinventory', 'action_name' => 'Other'],
            ['code_name' => 'GiveItemTo', 'action_name' => 'Trade_Items'],
        ]), 'campfire_actions.csv');
        $this->assertSame([], $preview['proposals']);
        foreach ($preview['records'] as $record) {
            $this->assertContains('deprecated_import', $this->codes($record));
            $this->assertNull($record['proposal']);
        }
        $this->assertContains('conflict', $this->codes($preview['records'][0]));
        $this->assertContains('conflict', $this->codes($preview['records'][2]));

        $derivedSource = DonorActionMigrationPreview::previewCsv(
            "code_name,action_name\nCampAction,Camp action\n",
            'CHIM-Campfire.csv'
        );
        $this->assertContains('deprecated_import', $this->codes($derivedSource['records'][0]));

        $sql = "INSERT INTO public.core_action_custom VALUES ('OpenInventory', '" . self::SENTINEL . "')";
        $refused = DonorActionMigrationPreview::previewRecords($sql);
        $this->assertSame('refused', $refused['outcome']);
        $this->assertSame('unsupported_export', $refused['problems'][0]['code']);
        $this->assertStringNotContainsString(self::SENTINEL, (string) json_encode($refused));

        $huge = str_repeat(self::SENTINEL, intdiv(DonorActionMigrationPreview::MAX_BYTES, strlen(self::SENTINEL)) + 2);
        $tooLarge = DonorActionMigrationPreview::previewCsv($huge);
        $this->assertSame('too_large', $tooLarge['problems'][0]['code']);
        $this->assertStringNotContainsString(self::SENTINEL, (string) json_encode($tooLarge));
    }

    public function testDonorCsvDefaultsAndProxyInference(): void
    {
        $blank = DonorActionMigrationPreview::previewCsv("code_name,action_name\nCustomAction,Custom\n");
        $this->assertNotContains('invalid_schema', array_column($blank['records'][0]['problems'], 'code'));
        $bom = DonorActionMigrationPreview::previewCsv("\xEF\xBB\xBFcode_name,action_name\nCustomAction,Custom\n");
        $this->assertContains('invalid_header', array_column($bom['problems'], 'code'));

        $invalid = DonorActionMigrationPreview::previewCsv(
            "code_name,action_name,parameters_json,metadata\nNullFields,NullFields,null,null\n"
        );
        $jsonProblems = array_filter($invalid['records'][0]['problems'], fn ($problem) => $problem['code'] === 'invalid_json');
        $this->assertSame(['parameters_json', 'metadata'], array_column($jsonProblems, 'field'));

        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['code_name', 'action_name', 'parameters_json', 'script_proxy_program'], ',', '"', '\\');
        $schema = json_encode(['type' => 'object', 'properties' => ['target' => ['type' => 'string', 'description' => 'A "quoted" value.']], 'required' => []]);
        fputcsv($stream, ['Quoted', 'Quoted', $schema, '{"commands":[{"cmd_id":"34"}]}'], ',', '"', '\\');
        fputcsv($stream, ['NullProxy', 'NullProxy', '', 'null'], ',', '"', '\\');
        rewind($stream);
        $preview = DonorActionMigrationPreview::previewCsv(stream_get_contents($stream));
        fclose($stream);

        $this->assertNotContains('invalid_json', array_column($preview['records'][0]['problems'], 'code'));
        $this->assertSame('script_proxy', $preview['records'][0]['dispatch']);
        $this->assertContains('invalid_script_proxy', array_column($preview['records'][1]['problems'], 'code'));
    }

    public function testRecordWrapperAndInvalidTypedCellsReportDiagnostics(): void
    {
        $preview = DonorActionMigrationPreview::previewRecords(
            '{"records":[{"code_name":"Custom","action_name":"Custom","metadata":true,"script_proxy_program":true}],"0":"unknown"}'
        );
        $this->assertContains('unknown_column', array_column($preview['problems'], 'code'));
        $row = $preview['records'][0];
        $issues = array_filter($row['problems'], fn ($problem) => $problem['code'] === 'invalid_json');
        $this->assertSame(['metadata', 'script_proxy_program'], array_column($issues, 'field'));
        $this->assertSame('invalid', $row['script_proxy']);
    }

    /**
     * More than 16 lower-priority problems do not hide a duplicate donor id or the executor and mapping diagnostics.
     */
    public function testDuplicateDonorIdSurvivesExcessLowerPriorityProblems(): void
    {
        $extra = [];
        for ($index = 1; $index <= 17; $index++) {
            $extra['extra_' . $index] = 'noise';
        }
        $records = [
            array_merge([
                'code_name' => 'CustomAction',
                'action_name' => 'First',
                'metadata' => ['dispatch' => 'plugin_command'],
            ], $extra),
            array_merge([
                'code_name' => 'customaction',
                'action_name' => 'Second',
                'metadata' => ['dispatch' => 'plugin_command'],
            ], $extra),
        ];
        $preview = DonorActionMigrationPreview::previewRecords(json_encode($records, JSON_THROW_ON_ERROR));

        $this->assertSame('preview', $preview['outcome']);
        $this->assertFalse($preview['apply']);
        $this->assertFalse($preview['side_effects']);
        $this->assertSame([], $preview['proposals']);
        $this->assertFalse($preview['problems_truncated']);
        $this->assertSame(16, $preview['bounds']['max_problems']);
        foreach ($preview['records'] as $row) {
            $this->assertCount(16, $row['problems']);
            $this->assertTrue($row['problems_truncated']);
            $this->assertNull($row['proposal']);
            $this->assertContains('missing_executor', $this->codes($row));
            $this->assertContains('missing_editable_mapping', $this->codes($row));
            $identity = array_values(array_filter(
                $row['problems'],
                static fn (array $problem): bool => $problem['code'] === 'conflict' && ($problem['field'] ?? '') === 'code_name'
            ));
            $this->assertCount(1, $identity);
            $this->assertSame('This donor code is repeated in the preview.', $identity[0]['reason']);
            $unknown = array_filter(
                $row['problems'],
                static fn (array $problem): bool => $problem['code'] === 'unknown_column'
            );
            $this->assertCount(13, $unknown);
        }
    }

    public function testANameCollisionDoesNotCreateAProposal(): void
    {
        $preview = DonorActionMigrationPreview::previewRecords(
            '[{"code_name":"offer_sale","action_name":"OfferSale","description":"A custom plugin action."}]'
        );
        $this->assertSame([], $preview['proposals']);
        $this->assertNull($preview['records'][0]['proposal']);
        $this->assertContains('conflict', array_column($preview['records'][0]['problems'], 'code'));
    }

    /**
     * The pinned WaitHere seed sets enabled and leaves the schema, command, and prose unwritten.
     */
    public function testPinnedWaitHereMapsOnlyTheExplicitActivationFlag(): void
    {
        $csv = (string) file_get_contents(__DIR__ . '/Fixtures/donor-wait-here.csv');
        $json = (string) file_get_contents(__DIR__ . '/Fixtures/donor-wait-here.json');
        $fromCsv = DonorActionMigrationPreview::previewCsv($csv, 'donor-wait-here.csv');
        $fromJson = DonorActionMigrationPreview::previewRecords($json, 'donor-wait-here.json');

        foreach ([$fromCsv, $fromJson] as $preview) {
            $this->assertSame('preview', $preview['outcome']);
            $this->assertFalse($preview['side_effects']);
            $this->assertFalse($preview['apply']);
            $this->assertSame(DonorActionMigrationPreview::PINNED_DONOR, $preview['pinned_donor']);
            $record = $preview['records'][0];
            $this->assertSame('WaitHere', $record['code_name']);
            $this->assertSame('plugin_command', $record['dispatch']);
            $this->assertSame('metadata', $record['dispatch_source']);
            $this->assertSame('absent', $record['script_proxy']);
            $this->assertTrue($record['scopes']['activated']);
            $this->assertContains('missing_executor', $this->codes($record));
            $this->assertContains('unknown_id', $this->codes($record));
            $this->assertNotContains('missing_editable_mapping', $this->codes($record));
            $this->assertNotContains('mapping_refused', $this->codes($record));
            $this->assertSame($record['proposal'], $preview['proposals'][0]);
            $this->assertSame([
                'owner' => 'core',
                'id' => 'wait_here',
                'donor_code' => 'WaitHere',
                'source_field' => 'is_activated',
                'fields' => ['enabled'],
                'edit' => [
                    'owner' => 'core',
                    'id' => 'wait_here',
                    'set' => ['enabled' => true],
                    'reset' => [],
                ],
                'reversal' => [
                    'field' => 'enabled',
                    'saved_supplied_null' => ['reset' => ['enabled']],
                    'saved_supplied_false' => ['set' => ['enabled' => false], 'reset' => []],
                ],
            ], $record['proposal']);
            $proposal = (string) json_encode($record['proposal']);
            $this->assertStringNotContainsString('HERIKA', $proposal);
            $this->assertStringNotContainsString('cooldown', $proposal);
            $this->assertStringNotContainsString('plugin_command', $proposal);
            $this->assertStringNotContainsString('offer_sale', $proposal);
            $this->assertStringNotContainsString('target', $proposal);

            $batch = DonorActionMigrationPreview::editBatch($preview, 0);
            $this->assertSame(
                '{"changes":[{"owner":"core","id":"wait_here","expected_revision":0,"set":{"enabled":true},"reset":[]}]}',
                $batch
            );
            $parsed = ActionMetadataEditor::readBody($batch, ['kind' => 'batch']);
            $this->assertSame(0, $parsed[0]['expected_revision']);
            $this->assertSame(['enabled' => true], $parsed[0]['set']);
            $this->assertSame([], $parsed[0]['reset']);

            $clear = DonorActionMigrationPreview::reversalBatch($preview, 3, null);
            $this->assertSame(
                '{"changes":[{"owner":"core","id":"wait_here","expected_revision":3,"set":{},"reset":["enabled"]}]}',
                $clear
            );
            $restore = DonorActionMigrationPreview::reversalBatch($preview, 3, false);
            $this->assertSame(
                '{"changes":[{"owner":"core","id":"wait_here","expected_revision":3,"set":{"enabled":false},"reset":[]}]}',
                $restore
            );
            $this->assertSame(['enabled'], ActionMetadataEditor::readBody($clear, ['kind' => 'batch'])[0]['reset']);
            $this->assertSame(['enabled' => false], ActionMetadataEditor::readBody($restore, ['kind' => 'batch'])[0]['set']);
        }
        $this->assertStringNotContainsString('HERIKA', (string) json_encode($fromCsv));
        $this->assertStringNotContainsString('cooldown_seconds', (string) json_encode($fromCsv));
    }

    /**
     * An explicit false activation is the enabled override. Similar ids and unsafe rows are not.
     */
    public function testExplicitFalseMapsAndUnsafeRowsDoNot(): void
    {
        $disabled = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
                'description' => 'Stay here for a while.',
            ],
        ]));
        $this->assertSame(['enabled' => false], $disabled['proposals'][0]['edit']['set']);
        $this->assertSame(['enabled'], $disabled['proposals'][0]['fields']);
        $this->assertStringNotContainsString('Stay here', (string) json_encode($disabled['proposals'][0]));
        $this->assertContains('missing_executor', $this->codes($disabled['records'][0]));

        $off = DonorActionMigrationPreview::previewRecords(
            '{"code_name":"WaitHere","action_name":"Wait_Here","is_activated":false,"metadata":{"dispatch":"plugin_command"}}'
        );
        $this->assertSame(['enabled' => false], $off['records'][0]['proposal']['edit']['set']);

        $yes = DonorActionMigrationPreview::previewCsv("code_name,action_name,is_activated\nWaitHere,Wait_Here,yes\n");
        $this->assertSame(['enabled' => true], $yes['proposals'][0]['edit']['set']);

        $omitted = DonorActionMigrationPreview::previewCsv("code_name,action_name\nWaitHere,Wait_Here\n");
        $this->assertNull($omitted['records'][0]['proposal']);
        $this->assertSame([], $omitted['proposals']);
        $this->assertContains('mapping_refused', $this->codes($omitted['records'][0]));
        $this->assertSame(
            'is_activated was not supplied, so enabled is not written.',
            $this->refusal($omitted['records'][0])
        );

        $blank = DonorActionMigrationPreview::previewCsv("code_name,action_name,is_activated\nWaitHere,Wait_Here,\n");
        $this->assertNull($blank['records'][0]['proposal']);

        $maybe = DonorActionMigrationPreview::previewCsv("code_name,action_name,is_activated\nWaitHere,Wait_Here,maybe\n");
        $this->assertNull($maybe['records'][0]['proposal']);
        $this->assertContains('invalid_boolean', $this->codes($maybe['records'][0]));
        $this->assertSame(
            'is_activated is not a valid donor boolean, so enabled is not written.',
            $this->refusal($maybe['records'][0])
        );

        $names = [
            'waithere',
            'WAITHERE',
            'Wait_Here',
            'wait_here',
            'FollowPlayer',
            'OpenInventory',
            'OpenInventory2',
        ];
        foreach ($names as $name) {
            $preview = DonorActionMigrationPreview::previewCsv($this->csv([
                ['code_name' => $name, 'action_name' => 'Wait_Here', 'is_activated' => 'FALSE'],
            ]));
            $this->assertNull($preview['records'][0]['proposal'], $name);
            $this->assertSame([], $preview['proposals'], $name);
            $this->assertNotContains('mapping_refused', $this->codes($preview['records'][0]), $name);
            $encoded = (string) json_encode($preview['records'][0]['proposal']);
            $this->assertStringNotContainsString('follow_player', $encoded);
            $this->assertStringNotContainsString('offer_sale', $encoded);
        }

        $proxy = json_encode(['commands' => [['cmd_id' => 34, 'args' => ['note' => self::SENTINEL]]]], JSON_THROW_ON_ERROR);
        $proxied = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
                'script_proxy_program' => $proxy,
            ],
        ]));
        $this->assertNull($proxied['records'][0]['proposal']);
        $this->assertSame('A script proxy program is not written.', $this->refusal($proxied['records'][0]));
        $this->assertStringNotContainsString(self::SENTINEL, (string) json_encode($proxied));

        $role = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
                'metadata' => '{"dispatch":"rolecommand"}',
            ],
        ]));
        $this->assertNull($role['records'][0]['proposal']);
        $this->assertSame('This donor dispatch is not written.', $this->refusal($role['records'][0]));

        $scriptDispatch = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
                'metadata' => '{"dispatch":"script_proxy"}',
            ],
        ]));
        $this->assertNull($scriptDispatch['records'][0]['proposal']);
        $this->assertSame('This donor dispatch is not written.', $this->refusal($scriptDispatch['records'][0]));

        $unknownDispatch = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
                'metadata' => '{"dispatch":"inventory"}',
            ],
        ]));
        $this->assertNull($unknownDispatch['records'][0]['proposal']);
        $this->assertContains('unknown_dispatch', $this->codes($unknownDispatch['records'][0]));

        $schema = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
                'parameters_json' => '{"type":"string"}',
            ],
        ]));
        $this->assertNull($schema['records'][0]['proposal']);
        $this->assertContains('invalid_schema', $this->codes($schema['records'][0]));
        $this->assertSame(
            'The parameter schema is not an accepted object schema, so this row is not written.',
            $this->refusal($schema['records'][0])
        );

        foreach ([
            ['action_name' => ''],
            ['parameters_json' => '{}'],
            ['parameters_json' => '[]'],
            ['available_to_npc' => 'invalid'],
            ['game_function' => 'FALSE'],
            ['metadata' => json_encode(['dispatch' => 'rolecommand', 'pad' => str_repeat('x', 70_000)])],
            ['parameters_json' => '{"type":"object","properties":{"target":{"type":"string"}},"required":["different"]}'],
        ] as $invalidFields) {
            $row = $invalidFields + [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
            ];
            $invalid = DonorActionMigrationPreview::previewCsv($this->csv([$row]));
            $this->assertSame([], $invalid['proposals']);
            $this->assertContains('mapping_refused', $this->codes($invalid['records'][0]));
        }

        $unknownColumn = DonorActionMigrationPreview::previewCsv(
            "code_name,action_name,is_activated,is_enabled\nWaitHere,Wait_Here,TRUE,FALSE\n"
        );
        $unknownEnvelopeKey = DonorActionMigrationPreview::previewRecords(
            '{"records":[{"code_name":"WaitHere","action_name":"Wait_Here","is_activated":true}],"extra":true}'
        );
        foreach ([$unknownColumn, $unknownEnvelopeKey] as $invalidExport) {
            $this->assertSame([], $invalidExport['proposals']);
            $this->assertContains('invalid_import_shape', $this->codes($invalidExport['records'][0]));
            $this->assertContains('mapping_refused', $this->codes($invalidExport['records'][0]));
        }

        $brokenJson = DonorActionMigrationPreview::previewCsv($this->csv([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => 'FALSE',
                'metadata' => '{',
            ],
        ]));
        $this->assertNull($brokenJson['records'][0]['proposal']);
        $this->assertContains('invalid_json', $this->codes($brokenJson['records'][0]));

        $duplicate = DonorActionMigrationPreview::previewCsv($this->csv([
            ['code_name' => 'WaitHere', 'action_name' => 'Wait_Here', 'is_activated' => 'FALSE'],
            ['code_name' => 'waithere', 'action_name' => 'Other', 'is_activated' => 'TRUE'],
        ]));
        $this->assertSame([], $duplicate['proposals']);
        foreach ($duplicate['records'] as $record) {
            $this->assertNull($record['proposal']);
        }
        $this->assertContains('conflict', $this->codes($duplicate['records'][0]));
        $this->assertSame(
            'A duplicate or conflicting donor row is not written.',
            $this->refusal($duplicate['records'][0])
        );
        $this->assertContains('missing_editable_mapping', $this->codes($duplicate['records'][1]));

        $campfire = DonorActionMigrationPreview::previewCsv($this->csv([
            ['code_name' => 'WaitHere', 'action_name' => 'Wait_Here', 'is_activated' => 'FALSE'],
        ]), 'campfire_actions.csv');
        $this->assertNull($campfire['records'][0]['proposal']);
        $this->assertContains('deprecated_import', $this->codes($campfire['records'][0]));
        $this->assertNotContains('mapping_refused', $this->codes($campfire['records'][0]));

        $repeatedName = DonorActionMigrationPreview::previewCsv($this->csv([
            ['code_name' => 'WaitHere', 'action_name' => 'Wait_Here', 'is_activated' => 'FALSE'],
            ['code_name' => 'OtherAction', 'action_name' => 'Wait_Here', 'is_activated' => 'TRUE'],
        ]));
        $this->assertNull($repeatedName['records'][0]['proposal']);
        $this->assertContains('conflict', $this->codes($repeatedName['records'][0]));
        $this->assertNull($repeatedName['records'][1]['proposal']);
    }

    /**
     * A preview with no proposal cannot build a batch, and a negative revision is refused.
     */
    public function testBatchBuildersRefuseUnmappedPreviewsAndBadRevisions(): void
    {
        $preview = DonorActionMigrationPreview::previewCsv(
            (string) file_get_contents(__DIR__ . '/Fixtures/donor-open-inventory.csv'),
            'donor-open-inventory.csv'
        );
        try {
            DonorActionMigrationPreview::editBatch($preview, 0);
            $this->fail('Built an edit from an unmapped preview.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('This preview has no supported Wait Here metadata edit.', $exception->getMessage());
        }
        try {
            DonorActionMigrationPreview::reversalBatch($preview, 1, null);
            $this->fail('Built a reversal from an unmapped preview.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('This preview has no supported Wait Here metadata edit.', $exception->getMessage());
        }

        $mapped = DonorActionMigrationPreview::previewCsv("code_name,action_name,is_activated\nWaitHere,Wait_Here,off\n");
        try {
            DonorActionMigrationPreview::editBatch($mapped, -1);
            $this->fail('Accepted a negative revision.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('expected_revision must be a non-negative integer.', $exception->getMessage());
        }
        $this->assertSame(['enabled' => false], $mapped['proposals'][0]['edit']['set']);
    }

    /**
     * Pinned seed rows map explicit activation and leave editor defaults, templates, and aliases unwritten.
     *
     * HerikaServer 2bdde7173c133a70153a80a17d415c2767c689d1 data/core_action_seed.sql has no
     * metadata.custom_config on these six functions.
     */
    public function testPinnedSeedRowsMapExplicitActivationOnly(): void
    {
        $sentinel = 'VANILLA_DESTINATION_SENTINEL';
        $rows = [
            $this->seedRow('GoToSleep', 'Go_To_Sleep', 'true', ['required' => ['']], [
                'requirements' => ['activity' => ['current_action_not_in' => ['dead', 'sleeping']]],
            ]),
            $this->seedRow('HireCarriage', 'Hire_Carriage', 'true', ['required' => ['target']], [
                'editor_fields' => [['key' => 'cost_gold', 'default' => 20], ['key' => 'allowed_npc_names', 'default' => "Bjorlam\nAlfarinn\n" . $sentinel]],
                'parameter_template' => ['amount' => '{{config.cost_gold}}', 'target' => '{{parameter_target}}'],
                'requirements' => ['npc_name_in_action_config_list' => ['config_key' => 'allowed_npc_names']],
            ]),
            $this->seedRow('HireFerry', 'Hire_Ferry', 'true', ['required' => ['target']], [
                'editor_fields' => [['key' => 'cost_gold', 'default' => 50], ['key' => 'allowed_npc_names', 'default' => "Gort\nHarlaug\nJolf"]],
                'parameter_template' => ['amount' => '{{config.cost_gold}}'],
            ]),
            $this->seedRow('RentRoom', 'Rent_Room', 'true', ['required' => []], [
                'editor_fields' => [['key' => 'cost_gold', 'type' => 'integer', 'default' => 10, 'minimum' => 1]],
                'parameter_template' => ['amount' => '{{config.cost_gold}}'],
                'requirements' => ['npc_factions_any' => ['0005091B']],
            ]),
            $this->seedRow('TakeGoldFromPlayer', 'Take_Gold_From_Player', 'false', ['required' => ['target']], [
                'followup' => ['enabled' => false],
            ]),
            $this->seedRow('WaitHere', 'Wait_Here', 'true', ['required' => ['']], ['cooldown_seconds' => 300]),
        ];
        $preview = DonorActionMigrationPreview::previewCsv($this->csv($rows), 'core_action_seed.csv');
        $json = DonorActionMigrationPreview::previewRecords($this->recordsJson($rows));
        $expected = [
            ['GoToSleep', 'go_to_sleep', true, 'saved_supplied_false'],
            ['HireCarriage', 'hire_carriage', true, 'saved_supplied_false'],
            ['HireFerry', 'hire_ferry', true, 'saved_supplied_false'],
            ['RentRoom', 'rent_room', true, 'saved_supplied_false'],
            ['TakeGoldFromPlayer', 'take_gold_from_player', false, 'saved_supplied_true'],
            ['WaitHere', 'wait_here', true, 'saved_supplied_false'],
        ];
        foreach ([$preview, $json] as $candidate) {
            $this->assertSame('preview', $candidate['outcome']);
            $this->assertFalse($candidate['apply']);
            $this->assertCount(6, $candidate['proposals']);
            $encoded = (string) json_encode($candidate);
            foreach ([$sentinel, 'parameter_template', '0005091B', '#HERIKA_NAME#'] as $absent) {
                $this->assertStringNotContainsString($absent, $encoded);
            }
        }
        foreach ($expected as $index => [$donor, $id, $enabled, $stored]) {
            $proposal = $preview['records'][$index]['proposal'];
            $this->assertSame($donor, $proposal['donor_code']);
            $this->assertSame($id, $proposal['id']);
            $this->assertSame('is_activated', $proposal['source_field']);
            $this->assertSame(['enabled'], $proposal['fields']);
            $this->assertSame(['enabled' => $enabled], $proposal['edit']['set']);
            $this->assertSame([], $proposal['edit']['reset']);
            $this->assertArrayNotHasKey('sources', $proposal);
            $this->assertSame(['reset' => ['enabled']], $proposal['reversal']['saved_supplied_null']);
            $this->assertArrayHasKey($stored, $proposal['reversal']);
            $text = (string) json_encode($proposal);
            foreach (['Hire_Carriage', 'Take_Gold_From_Player', 'cost_gold', 'allowed_npc_names'] as $leak) {
                $this->assertStringNotContainsString($leak, $text);
            }
            $codes = $this->codes($preview['records'][$index]);
            $this->assertNotContains('missing_editable_mapping', $codes);
            $this->assertNotContains('mapping_refused', $codes);
            $this->assertContains('missing_executor', $codes);
        }
        $this->assertContains('unknown_id', $this->codes($preview['records'][0]));
        $this->assertNotContains('unknown_id', $this->codes($preview['records'][1]));
        $this->assertSame($preview['proposals'], $json['proposals']);

        $snapshots = [];
        foreach ($expected as [, $id]) {
            $snapshots[] = $this->actionRead($id, 0, []);
        }
        $planned = DonorActionMigrationPreview::plan($this->csv($rows), 'csv', $snapshots, null, 'core_action_seed.csv');
        $parsed = $this->batch($planned['batch']);
        $this->assertSame('apply', $planned['phase']);
        $this->assertFalse($planned['apply']);
        $this->assertCount(6, $parsed);
        foreach ($expected as $index => [, $id, $enabled]) {
            $this->assertSame($id, $parsed[$index]['id']);
            $this->assertSame(0, $parsed[$index]['expected_revision']);
            $this->assertSame(['enabled' => $enabled], $parsed[$index]['set']);
            $this->assertSame([], $parsed[$index]['reset']);
            $this->assertSame('same', $planned['review'][$index]['transition']);
            $this->assertSame(0, $planned['review'][$index]['revision_after']);
            $this->assertSame($enabled, $planned['review'][$index]['fields'][0]['current']);
            $this->assertSame($enabled, $planned['review'][$index]['fields'][0]['proposed']);
        }

        $waitCsv = (string) file_get_contents(__DIR__ . '/Fixtures/donor-wait-here.csv');
        $waitOnly = DonorActionMigrationPreview::previewCsv($waitCsv, 'donor-wait-here.csv');
        $waitRead = $this->actionRead('wait_here', 0, []);
        $this->assertSame(
            DonorActionMigrationPreview::editBatch($waitOnly, 0),
            DonorActionMigrationPreview::plan($waitCsv, 'csv', [$waitRead], null, 'donor-wait-here.csv')['batch']
        );
        $clearApplied = ['changed' => false, 'actions' => [$this->actionRead('wait_here', 2, [])]];
        $cleared = DonorActionMigrationPreview::plan($waitCsv, 'csv', [$this->actionRead('wait_here', 2, [])], $clearApplied, 'donor-wait-here.csv');
        $this->assertFalse($cleared['changed']);
        $this->assertSame('rollback', $cleared['phase']);
        $this->assertSame(DonorActionMigrationPreview::reversalBatch($waitOnly, 2, null), $cleared['batch']);
        $disabledApplied = ['changed' => true, 'actions' => [$this->actionRead('wait_here', 4, [])]];
        $this->assertSame(
            DonorActionMigrationPreview::reversalBatch($waitOnly, 4, false),
            DonorActionMigrationPreview::plan($waitCsv, 'csv', [$this->actionRead('wait_here', 3, ['enabled' => false])], $disabledApplied, 'donor-wait-here.csv')['batch']
        );
        $this->assertSame(
            '{"changes":[{"owner":"core","id":"wait_here","expected_revision":3,"set":{"enabled":true},"reset":[]}]}',
            DonorActionMigrationPreview::reversalBatch($waitOnly, 3, true)
        );
        $this->assertSame(
            DonorActionMigrationPreview::editBatch($waitOnly, 0),
            DonorActionMigrationPreview::editBatch($preview, 0)
        );
        $this->assertSame(
            DonorActionMigrationPreview::reversalBatch($waitOnly, 3, false),
            DonorActionMigrationPreview::reversalBatch($preview, 3, false)
        );
    }

    /**
     * Explicit custom_config values are proposed when they match the owner field, including the declared default.
     *
     * Editor defaults and absent keys stay out. A set equal to the default is still canonical:
     * sparse compaction removes the stored override, and reversal can put the prior supplied value back.
     */
    public function testExplicitCustomConfigMapsTypedOwnerFields(): void
    {
        $roster = "Sigaar\nThaer";
        $ferryRoster = HireFerryAction::DEFAULT_ROSTER;
        $records = [
            $this->donorRecord('RentRoom', 'Rent_Room', ['cost_gold' => 10], true, [], [
                'editor_fields' => [['key' => 'cost_gold', 'default' => 10]],
                'parameter_template' => ['amount' => '{{config.cost_gold}}'],
            ]),
            $this->donorRecord('HireCarriage', 'Hire_Carriage', ['cost_gold' => 35, 'allowed_npc_names' => $roster], false, ['target']),
            $this->donorRecord('HireFerry', 'Hire_Ferry', ['allowed_npc_names' => $ferryRoster, 'cost_gold' => 40], null, ['target']),
        ];
        $recordsJson = json_encode($records, JSON_THROW_ON_ERROR);
        $preview = DonorActionMigrationPreview::previewRecords($recordsJson);

        $rent = $preview['records'][0]['proposal'];
        $this->assertSame(['enabled', 'cost_gold'], $rent['fields']);
        $this->assertSame(['enabled' => true, 'cost_gold' => 10], $rent['edit']['set']);
        $this->assertSame(['enabled' => 'is_activated', 'cost_gold' => 'custom_config.cost_gold'], $rent['sources']);

        $carriage = $preview['records'][1]['proposal'];
        $this->assertSame(
            ['enabled' => 'is_activated', 'cost_gold' => 'custom_config.cost_gold', 'allowed_npc_names' => 'custom_config.allowed_npc_names'],
            $carriage['sources']
        );
        $this->assertSame(['enabled', 'cost_gold', 'allowed_npc_names'], $carriage['fields']);
        $this->assertSame(['enabled' => false, 'cost_gold' => 35, 'allowed_npc_names' => $roster], $carriage['edit']['set']);
        $this->assertArrayNotHasKey('source_field', $carriage);

        $ferry = $preview['records'][2]['proposal'];
        $this->assertSame(['cost_gold', 'allowed_npc_names'], $ferry['fields']);
        $this->assertSame(['cost_gold' => 40, 'allowed_npc_names' => $ferryRoster], $ferry['edit']['set']);
        $this->assertSame('custom_config.cost_gold', $ferry['sources']['cost_gold']);
        $this->assertSame('custom_config.allowed_npc_names', $ferry['sources']['allowed_npc_names']);
        $this->assertNotContains('mapping_refused', $this->codes($preview['records'][2]));

        $defaultCsv = $this->csv([[
            'code_name' => 'RentRoom',
            'action_name' => 'Rent_Room',
            'metadata' => json_encode(['dispatch' => 'plugin_command', 'custom_config' => ['cost_gold' => 10]], JSON_THROW_ON_ERROR),
        ]]);
        $defaultsOnly = DonorActionMigrationPreview::previewCsv($defaultCsv);
        $defaultProposal = $defaultsOnly['records'][0]['proposal'];
        $this->assertSame(['cost_gold'], $defaultProposal['fields']);
        $this->assertSame(['cost_gold' => 10], $defaultProposal['edit']['set']);
        $this->assertNotContains('mapping_refused', $this->codes($defaultsOnly['records'][0]));
        $rentBefore = $this->actionRead('rent_room', 3, ['cost_gold' => 23]);
        $defaultPlan = DonorActionMigrationPreview::plan($defaultCsv, 'csv', [$rentBefore]);
        $defaultBatch = $this->batch($defaultPlan['batch']);
        $this->assertSame(['cost_gold' => 10], $defaultBatch[0]['set']);
        $this->assertSame(3, $defaultBatch[0]['expected_revision']);
        $cost = $defaultPlan['review'][0]['fields'][0];
        $this->assertSame('cost_gold', $cost['name']);
        $this->assertSame(23, $cost['current']);
        $this->assertSame(10, $cost['proposed']);
        $this->assertSame(23, $cost['current_supplied']);
        $this->assertNull($cost['after_supplied']);
        $this->assertSame('increment', $defaultPlan['review'][0]['transition']);
        $this->assertSame(4, $defaultPlan['review'][0]['revision_after']);
        $rentDefinition = ActionMetadata::definition(ActionMetadata::OWNER, 'rent_room');
        $this->assertIsArray($rentDefinition);
        $this->assertSame([], ActionMetadata::nextOverrides($rentDefinition, ['cost_gold' => 23], ['cost_gold' => 10], []));
        $defaultApplied = ['changed' => true, 'actions' => [$this->actionRead('rent_room', 4, [])]];
        $defaultUndo = $this->batch(DonorActionMigrationPreview::plan($defaultCsv, 'csv', [$rentBefore], $defaultApplied)['batch']);
        $this->assertSame(4, $defaultUndo[0]['expected_revision']);
        $this->assertSame(['cost_gold' => 23], $defaultUndo[0]['set']);
        $this->assertSame([], $defaultUndo[0]['reset']);

        $reads = [
            $this->actionRead('rent_room', 2, ['enabled' => false, 'cost_gold' => 23]),
            $this->actionRead('hire_carriage', 8, ['cost_gold' => 22]),
            $this->actionRead('hire_ferry', 4, []),
        ];
        $appliedPlan = DonorActionMigrationPreview::plan($recordsJson, 'records', $reads);
        $parsed = $this->batch($appliedPlan['batch']);
        $this->assertSame(['rent_room', 'hire_carriage', 'hire_ferry'], array_column($parsed, 'id'));
        $this->assertSame(2, $parsed[0]['expected_revision']);
        $this->assertSame(['enabled' => true, 'cost_gold' => 10], $parsed[0]['set']);
        $this->assertSame(8, $parsed[1]['expected_revision']);
        $this->assertSame(4, $parsed[2]['expected_revision']);
        $this->assertSame(['cost_gold' => 40, 'allowed_npc_names' => $ferryRoster], $parsed[2]['set']);
        $this->assertSame('increment', $appliedPlan['review'][0]['transition']);
        $this->assertSame(3, $appliedPlan['review'][0]['revision_after']);
        $this->assertSame(23, $appliedPlan['review'][0]['fields'][1]['current']);
        $this->assertSame(10, $appliedPlan['review'][0]['fields'][1]['proposed']);

        $applied = [
            'changed' => true,
            'actions' => [
                $this->actionRead('rent_room', 3, []),
                $this->actionRead('hire_carriage', 9, ['enabled' => false, 'cost_gold' => 35, 'allowed_npc_names' => $roster]),
                $this->actionRead('hire_ferry', 5, ['cost_gold' => 40]),
            ],
        ];
        $undoPlan = DonorActionMigrationPreview::plan($recordsJson, 'records', $reads, $applied);
        $restored = $this->batch($undoPlan['batch']);
        $this->assertTrue($undoPlan['changed']);
        $this->assertSame(3, $restored[0]['expected_revision']);
        $this->assertSame(['enabled' => false, 'cost_gold' => 23], $restored[0]['set']);
        $this->assertSame([], $restored[0]['reset']);
        $this->assertSame(9, $restored[1]['expected_revision']);
        $this->assertSame(['cost_gold' => 22], $restored[1]['set']);
        $this->assertSame(['enabled', 'allowed_npc_names'], $restored[1]['reset']);
        $this->assertSame(5, $restored[2]['expected_revision']);
        $this->assertSame([], $restored[2]['set']);
        $this->assertSame(['cost_gold', 'allowed_npc_names'], $restored[2]['reset']);
        $this->assertStringNotContainsString('label', $undoPlan['batch']);
        $this->assertStringNotContainsString('summary', $undoPlan['batch']);
        $this->assertStringNotContainsString($roster, $undoPlan['batch']);
    }

    /**
     * Unsupported keys, ambiguous typed values, aliases, and conflicting ids are not written.
     */
    public function testUnsupportedAmbiguousAndConflictingRowsAreRefused(): void
    {
        $invalid = 'metadata.custom_config.cost_gold is not a valid declared value, so this row is not written.';
        $cases = [
            [['confirmation_required' => true, 'cost_gold' => 12], 'unsupported_config', 'metadata.custom_config.confirmation_required is not imported.'],
            [['hire_carriage_cost' => 12], 'unsupported_config', 'metadata.custom_config.hire_carriage_cost is not imported.'],
            [['max_amount' => 10], 'unsupported_config', 'metadata.custom_config.max_amount is not imported.'],
            [['cost_gold' => '35'], 'invalid_config', $invalid],
            [['cost_gold' => 35.5], 'invalid_config', $invalid],
            [['cost_gold' => 0], 'invalid_config', $invalid],
            [['cost_gold' => 100001], 'invalid_config', $invalid],
            [['allowed_npc_names' => ['Sigaar', 'Thaer'], 'cost_gold' => 35], 'invalid_config', 'metadata.custom_config.allowed_npc_names is not a valid declared value, so this row is not written.'],
            [['allowed_npc_names' => 'Sigaar, Thaer'], 'invalid_config', 'metadata.custom_config.allowed_npc_names is not a valid declared value, so this row is not written.'],
        ];
        foreach ($cases as [$config, $code, $reason]) {
            $preview = DonorActionMigrationPreview::previewRecords(json_encode(
                $this->donorRecord('HireCarriage', 'Hire_Carriage', $config, true, ['target']),
                JSON_THROW_ON_ERROR
            ));
            $this->assertNull($preview['records'][0]['proposal']);
            $this->assertContains($code, $this->codes($preview['records'][0]));
            $this->assertSame($reason, $this->reason($preview['records'][0], $code));
        }

        $list = DonorActionMigrationPreview::previewRecords(
            '{"code_name":"RentRoom","action_name":"Rent_Room","is_activated":true,"metadata":{"dispatch":"plugin_command","custom_config":["cost_gold"]},"parameters_json":{"type":"object","properties":{},"required":[]}}'
        );
        $this->assertSame('metadata.custom_config is not an object, so this row is not written.', $this->refusal($list['records'][0]));

        $takeGold = DonorActionMigrationPreview::previewRecords(
            '{"code_name":"TakeGoldFromPlayer","action_name":"Take_Gold","is_activated":false,"metadata":{"dispatch":"plugin_command","custom_config":{"max_amount":5}}}'
        );
        $this->assertNull($takeGold['records'][0]['proposal']);
        $this->assertContains('unsupported_config', $this->codes($takeGold['records'][0]));
        $this->assertStringNotContainsString('take_gold_from_player', (string) json_encode($takeGold['records'][0]['proposal']));

        foreach (['gotosleep', 'Go_To_Sleep', 'go_to_sleep', 'Rent_Room', 'hire_carriage', 'Hire_Ferry'] as $alias) {
            $preview = DonorActionMigrationPreview::previewCsv($this->csv([
                ['code_name' => $alias, 'action_name' => 'Alias', 'is_activated' => 'true'],
            ]));
            $this->assertNull($preview['records'][0]['proposal'], $alias);
            $this->assertNotContains('mapping_refused', $this->codes($preview['records'][0]), $alias);
        }

        $duplicate = DonorActionMigrationPreview::previewCsv($this->csv([
            ['code_name' => 'RentRoom', 'action_name' => 'Rent_Room', 'is_activated' => 'true', 'metadata' => '{"dispatch":"plugin_command","custom_config":{"cost_gold":15}}'],
            ['code_name' => 'rentroom', 'action_name' => 'Other', 'is_activated' => 'false'],
            ['code_name' => 'HireFerry', 'action_name' => 'Rent_Room', 'is_activated' => 'false'],
        ]));
        $this->assertNull($duplicate['records'][0]['proposal']);
        $this->assertNull($duplicate['records'][2]['proposal']);
        $this->assertContains('conflict', $this->codes($duplicate['records'][0]));
        $this->assertContains('conflict', $this->codes($duplicate['records'][2]));
        $this->assertSame([], $duplicate['proposals']);
    }

    /**
     * Operator planning re-derives the donor bytes, refuses a bad metadata read, and guards rollback with the apply response.
     */
    public function testOperatorPlanUsesDonorBytesAndRefusesBadMetadata(): void
    {
        $rent = $this->csv([[
            'code_name' => 'RentRoom',
            'action_name' => 'Rent_Room',
            'is_activated' => 'true',
            'metadata' => '{"dispatch":"plugin_command","custom_config":{"cost_gold":15}}',
        ]]);
        $emptyRead = $this->actionRead('rent_room', 0, []);
        $planned = DonorActionMigrationPreview::plan($rent, 'csv', [$emptyRead]);
        $this->assertSame('insert', $planned['review'][0]['transition']);
        $this->assertSame(1, $planned['review'][0]['revision_after']);
        $this->assertSame(15, $planned['review'][0]['fields'][1]['proposed']);
        $applied = ['changed' => true, 'actions' => [$this->actionRead('rent_room', 1, ['cost_gold' => 15])]];
        $restored = $this->batch(DonorActionMigrationPreview::plan($rent, 'csv', [$emptyRead], $applied)['batch']);
        $this->assertSame(1, $restored[0]['expected_revision']);
        $this->assertSame(['enabled', 'cost_gold'], $restored[0]['reset']);

        $program = ['commands' => [['cmd_id' => 34, 'args' => ['note' => self::SENTINEL]]]];
        $mixed = json_encode([
            [
                'code_name' => 'WaitHere',
                'action_name' => 'Wait_Here',
                'is_activated' => false,
                'metadata' => ['dispatch' => 'plugin_command'],
                'script_proxy_program' => $program,
            ],
            $this->donorRecord('RentRoom', 'Rent_Room', ['cost_gold' => 15], true, []),
        ], JSON_THROW_ON_ERROR);
        $proxied = DonorActionMigrationPreview::plan($mixed, 'records', [$emptyRead]);
        $this->assertSame(['rent_room'], array_column($proxied['review'], 'id'));
        $this->assertStringNotContainsString(self::SENTINEL, (string) json_encode($proxied));
        $this->assertStringNotContainsString('wait_here', $proxied['batch']);

        $sameAtLimit = DonorActionMigrationPreview::plan(
            "code_name,action_name,is_activated\nWaitHere,Wait_Here,true\n",
            'csv',
            [$this->actionRead('wait_here', PHP_INT_MAX, [])]
        );
        $this->assertSame('same', $sameAtLimit['review'][0]['transition']);
        $this->assertSame(PHP_INT_MAX, $sameAtLimit['review'][0]['revision_after']);

        $brokenProblems = $emptyRead;
        $brokenProblems['problems'] = 'nope';
        $storedProblem = $this->actionRead('rent_room', 2, ['cost_gold' => 0]);
        $notStored = $this->actionRead('rent_room', 2, ['cost_gold' => 23]);
        $notStored['fields']['cost_gold']['supplied'] = 10;
        $notStored['fields']['cost_gold']['effective'] = 10;
        $negative = $emptyRead;
        $negative['revision'] = -1;
        $off = "code_name,action_name,is_activated\nWaitHere,Wait_Here,off\n";
        $inserted = ['changed' => true, 'actions' => [$this->actionRead('wait_here', 1, ['enabled' => false])]];
        $fresh = ['changed' => true, 'actions' => [$this->actionRead('wait_here', 2, ['enabled' => false])]];
        $refused = [
            ['{', 'records', [], null, 'The donor export cannot be planned.'],
            ["code_name,action_name\nOpenInventory,Trade_Items\n", 'csv', [], null, 'This preview has no supported metadata edit.'],
            [$rent, 'csv', [$brokenProblems], null, 'The metadata snapshot is not a valid action read.'],
            [$rent, 'csv', [$storedProblem], null, 'Stored metadata problems block this apply.'],
            [$rent, 'csv', [$notStored], null, 'A supplied value is not a stored override for this field.'],
            [$rent, 'csv', [$negative], null, 'expected_revision must be a non-negative integer.'],
            [$rent, 'csv', [$emptyRead, $emptyRead], null, 'The metadata snapshot repeats an action.'],
            [$rent, 'csv', [], null, 'The metadata snapshot does not match the preview.'],
            [$rent, 'csv', [$this->actionRead('rent_room', PHP_INT_MAX, ['cost_gold' => 23])], null, 'This revision cannot be incremented.'],
            [$off, 'csv', [$this->actionRead('wait_here', 0, [])], ['changed' => false, 'actions' => $inserted['actions']], 'The apply response does not match the planned metadata.'],
            [$off, 'csv', [$this->actionRead('wait_here', 0, [])], $fresh, 'The apply response does not match the planned metadata.'],
        ];
        foreach ($refused as [$donor, $format, $snapshots, $response, $message]) {
            try {
                DonorActionMigrationPreview::plan($donor, $format, $snapshots, $response);
                $this->fail($message);
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
        $this->assertSame('insert', DonorActionMigrationPreview::plan($off, 'csv', [$this->actionRead('wait_here', 0, [])])['review'][0]['transition']);
        $this->assertSame(1, $this->batch(DonorActionMigrationPreview::plan($off, 'csv', [$this->actionRead('wait_here', 0, [])], $inserted)['batch'])[0]['expected_revision']);

        $roster = $this->astralRoster(0x20000);
        $other = $this->astralRoster(0x20100);
        $this->assertSame(HireCarriageAction::MAX_ROSTER_CHARS, mb_strlen($roster, 'UTF-8'));
        $this->assertSame(HireCarriageAction::MAX_ROSTER_CHARS, mb_strlen($other, 'UTF-8'));
        $this->assertNotNull(HireCarriageAction::roster($roster));
        $this->assertNotNull(HireCarriageAction::roster($other));
        $oneDonor = json_encode([$this->rosterDonor('HireCarriage', 'Hire_Carriage', 'Brel')], JSON_THROW_ON_ERROR);
        $twoDonor = json_encode([
            $this->rosterDonor('HireCarriage', 'Hire_Carriage', 'Brel'),
            $this->rosterDonor('HireFerry', 'Hire_Ferry', 'Harlaug'),
        ], JSON_THROW_ON_ERROR);
        $oneRead = $this->actionRead('hire_carriage', 4, ['allowed_npc_names' => $roster]);
        $onePlan = DonorActionMigrationPreview::plan($oneDonor, 'records', [$oneRead]);
        $this->assertSame('apply', $onePlan['phase']);
        $this->assertSame('increment', $onePlan['review'][0]['transition']);
        $oneApplied = ['changed' => true, 'actions' => [$this->actionRead('hire_carriage', 5, ['allowed_npc_names' => 'Brel'])]];
        $oneRollback = DonorActionMigrationPreview::plan($oneDonor, 'records', [$oneRead], $oneApplied);
        $restoredRoster = $this->batch($oneRollback['batch']);
        $this->assertTrue($oneRollback['changed']);
        $this->assertSame(5, $restoredRoster[0]['expected_revision']);
        $this->assertSame(['allowed_npc_names' => $roster], $restoredRoster[0]['set']);
        $reads = [$oneRead, $this->actionRead('hire_ferry', 8, ['allowed_npc_names' => $other])];
        $denied = [
            'changed' => false,
            'actions' => [
                $this->actionRead('hire_carriage', 5, ['allowed_npc_names' => 'Brel']),
                $this->actionRead('hire_ferry', 9, ['allowed_npc_names' => 'Harlaug']),
            ],
        ];
        try {
            DonorActionMigrationPreview::plan($twoDonor, 'records', $reads, $denied);
            $this->fail('The apply response does not match the planned metadata.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The apply response does not match the planned metadata.', $exception->getMessage());
        }
        try {
            DonorActionMigrationPreview::plan($twoDonor, 'records', $reads);
            $this->fail('The request body must be a JSON object of at most ' . ActionMetadataEditor::MAX_BODY_BYTES . ' bytes.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame(
                'The request body must be a JSON object of at most ' . ActionMetadataEditor::MAX_BODY_BYTES . ' bytes.',
                $exception->getMessage()
            );
        }
    }

    /**
     * The shell command prints the fixture preview and does not gain an apply command.
     */
    public function testCliPrintsTheFixtureAndRefusesApply(): void
    {
        $fixture = __DIR__ . '/Fixtures/donor-open-inventory.csv';
        $bin = dirname(__DIR__, 2) . '/bin/action-migration-preview.php';
        $previewRun = $this->runCli(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin) . ' csv ' . escapeshellarg($fixture));
        $this->assertSame(0, $previewRun['code']);
        $preview = json_decode($previewRun['stdout'], true);
        $this->assertSame('preview', $preview['outcome']);
        $this->assertSame('donor-open-inventory.csv', $preview['filename']);
        $this->assertNull($preview['records'][0]['proposal']);
        $this->assertStringNotContainsString('Keep it blank', $previewRun['stdout']);

        $applyRun = $this->runCli(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin) . ' apply ' . escapeshellarg($fixture));
        $this->assertSame(2, $applyRun['code']);
        $this->assertStringContainsString('Usage:', $applyRun['stderr']);
    }

    /**
     * @return array{code: int, stdout: string, stderr: string}
     */
    private function runCli(string $command): array
    {
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'code' => proc_close($process),
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
        ];
    }

    /**
     * One valid 1024-character roster of astral letters, split into unique names.
     */
    private function astralRoster(int $salt): string
    {
        $base = mb_chr($salt, 'UTF-8');
        $this->assertNotFalse($base);
        $lines = [];
        for ($index = 0; $index < 12; $index++) {
            $mark = mb_chr($salt + 1 + $index, 'UTF-8');
            $this->assertNotFalse($mark);
            $lines[] = str_repeat($base, 79) . $mark;
        }
        $tail = mb_chr($salt + 0x30, 'UTF-8');
        $this->assertNotFalse($tail);
        $lines[] = str_repeat($base, 51) . $tail;

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function rosterDonor(string $code, string $action, string $roster): array
    {
        return $this->donorRecord($code, $action, ['allowed_npc_names' => $roster], null, ['target']);
    }

    /**
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    private function actionRead(string $id, int $revision, array $stored): array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, $id);
        $this->assertIsArray($definition);

        return ActionMetadata::project($definition, $revision, $stored);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $metadata
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private function donorRecord(string $code, string $action, array $config, ?bool $activated, array $required, array $metadata = []): array
    {
        $row = [
            'code_name' => $code,
            'action_name' => $action,
            'metadata' => ['dispatch' => 'plugin_command', 'custom_config' => $config] + $metadata,
            'parameters_json' => [
                'type' => 'object',
                'properties' => ['target' => ['type' => 'string']],
                'required' => $required,
            ],
        ];
        if ($activated !== null) {
            $row['is_activated'] = $activated;
        }

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function batch(string $body): array
    {
        return ActionMetadataEditor::readBody($body, ['kind' => 'batch']);
    }

    /**
     * @param list<array{code_name: string, action_name: string, description?: string, parameters_json?: string, metadata?: string, is_activated?: string, script_proxy_program?: string}> $rows
     */
    private function csv(array $rows): string
    {
        $columns = ['code_name', 'action_name', 'description', 'parameters_json', 'metadata', 'is_activated', 'import_version', 'script_proxy_program', 'available_to_npc', 'game_function'];
        $lines = [implode(',', $columns)];
        foreach ($rows as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? ($column === 'parameters_json'
                    ? '{"type":"object","properties":{},"required":[]}'
                    : ($column === 'metadata' ? '{"dispatch":"plugin_command"}' : ''));
                $cells[] = $this->cell($value);
            }
            $lines[] = implode(',', $cells);
        }

        return implode("\n", $lines) . "\n";
    }

    private function cell(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (preg_match('/[",\n]/', $value) === 1) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $record
     * @return list<string>
     */
    private function codes(array $record): array
    {
        return array_column($record['problems'], 'code');
    }

    /**
     * @param array<string, mixed> $record
     */
    private function refusal(array $record): string
    {
        foreach ($record['problems'] as $problem) {
            if ($problem['code'] === 'mapping_refused') {
                return $problem['reason'];
            }
        }
        $this->fail('The record has no mapping_refused diagnostic.');
    }

    /**
     * @param array<string, mixed> $record
     */
    private function reason(array $record, string $code): string
    {
        foreach ($record['problems'] as $problem) {
            if ($problem['code'] === $code) {
                return $problem['reason'];
            }
        }
        $this->fail('The record has no ' . $code . ' diagnostic.');
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array{required: list<string>} $parameters
     * @return array<string, string>
     */
    private function seedRow(string $code, string $action, string $activated, array $parameters, array $metadata): array
    {
        $metadata += ['source' => 'functions.php', 'status' => 'active', 'builtin' => true, 'dispatch' => 'plugin_command'];
        $schema = [
            'type' => 'object',
            'properties' => ['target' => ['type' => 'string', 'description' => 'Keep it blank']],
            'required' => $parameters['required'],
        ];

        return [
            'code_name' => $code,
            'action_name' => $action,
            'description' => '#HERIKA_NAME# seed prose for ' . $code,
            'is_activated' => $activated,
            'parameters_json' => json_encode($schema, JSON_THROW_ON_ERROR),
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
        ];
    }

    /**
     * @param list<array<string, string>> $rows
     */
    private function recordsJson(array $rows): string
    {
        $records = [];
        foreach ($rows as $row) {
            $records[] = [
                'code_name' => $row['code_name'],
                'action_name' => $row['action_name'],
                'description' => $row['description'],
                'is_activated' => $row['is_activated'] === 'true',
                'parameters_json' => json_decode($row['parameters_json'], true, 16, JSON_THROW_ON_ERROR),
                'metadata' => json_decode($row['metadata'], true, 16, JSON_THROW_ON_ERROR),
                'game_function' => true,
            ];
        }

        return json_encode($records, JSON_THROW_ON_ERROR);
    }
}
