<?php

/**
 * Tests automatic Data/CHIM/ CSV and JSON sync and import across descriptions, gestures, biographies, Oghma and Dynamic Oghma.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\Entities\System\GesturePack;
use Chim\Core\Entities\System\GestureVariantAdmin;
use Chim\Core\Entities\System\ItemDescription;
use Chim\Core\Entities\System\ItemDescriptionCustom;
use Chim\Core\Entities\System\NpcBiographyTemplate;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\OghmaCustom;
use Chim\Managers\AutoImport\AutoImportException;
use Chim\Managers\AutoImport\AutoImportService;
use Chim\Managers\OghmaManager\DynamicOghmaAdmin;
use Chim\Managers\OghmaManager\OghmaImporter;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class AutoImportServiceTest extends TestCase
{
    private ?PostgresTestSchema $schema = null;

    /**
     * Builds an isolated PostgreSQL schema for each test, or skips when no test database is configured.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
    }

    /**
     * Drops the temporary schema after each test.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * Verifies hash deduplication, Oghma-before-Dynamic-Oghma ordering, and hash mismatch refusal.
     */
    public function testSyncOrdersFilesAndSkipsImportedHashes(): void
    {
        $service = new AutoImportService();
        $csv = "plugin,baseid,name,description\nExampleMod.esp,XX001234,Brimstone Blade,A soot-blackened steel blade.\n";
        $hash = hash('sha256', $csv);
        $oghmaHash = str_repeat('a', 64);
        $dynHash = str_repeat('b', 64);

        $sync = $service->sync(['files' => [
            ['filename' => 'mod_dynamicoghma.json', 'kind' => 'dynamic_oghma', 'sha256' => $dynHash, 'size' => 128],
            ['filename' => 'example_descriptions.csv', 'kind' => 'descriptions', 'sha256' => $hash, 'size' => strlen($csv)],
            ['filename' => 'mod_oghma.csv', 'kind' => 'oghma', 'sha256' => $oghmaHash, 'size' => 128],
        ]]);

        $this->assertSame(['mod_oghma.csv', 'mod_dynamicoghma.json', 'example_descriptions.csv'], $sync['need']);
        $this->assertSame([], $sync['skipped']);

        $uploaded = $service->upload('descriptions', 'example_descriptions.csv', $hash, $csv);
        $this->assertSame('imported', $uploaded['status']);
        $this->assertSame(1, $uploaded['summary']['inserted']);
        $this->assertSame('A soot-blackened steel blade.', ItemDescription::forPrompt('examplemod.esp', '00001234'));

        // Repeating sync with the same hash skips the file instead of requesting another upload.
        $resync = $service->sync(['files' => [
            ['filename' => 'example_descriptions.csv', 'kind' => 'descriptions', 'sha256' => $hash, 'size' => strlen($csv)],
        ]]);
        $this->assertSame([], $resync['need']);
        $this->assertSame(['example_descriptions.csv'], $resync['skipped']);

        // Mismatched hash is refused with 422.
        $this->expectException(AutoImportException::class);
        $service->upload('descriptions', 'example_descriptions.csv', str_repeat('0', 64), $csv);
    }

    /**
     * Verifies CHIM 3 FEXXX / XX FormIDs and native JSON descriptions import while preserving manual user edits.
     */
    public function testDescriptionsPreserveManualOverrides(): void
    {
        $service = new AutoImportService();
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        ItemDescriptionCustom::put('examplemod.esp', '00001234', 'Brimstone Blade', 'My hand-written look.', $now, 'manual');

        $csv = "plugin,baseid,name,description,tags\n"
            . "ExampleMod.esp,XX001234,Brimstone Blade,Auto imported text,weapon\n"
            . "LightMod.esl,FEXXX801,Silver Signet,A tarnished silver ring.,jewelry\n";
        $result = $service->upload('descriptions', 'pack_descriptions.csv', hash('sha256', $csv), $csv);

        $this->assertSame('imported', $result['status']);
        $this->assertSame(1, $result['summary']['inserted']);
        $this->assertSame(1, $result['summary']['protected']);
        $this->assertSame('My hand-written look.', ItemDescription::forPrompt('examplemod.esp', '00001234'));
        $this->assertSame('A tarnished silver ring.', ItemDescription::forPrompt('lightmod.esl', '00000801'));

        $json = json_encode([
            'format' => 'chim-item-descriptions-1',
            'rows' => [
                ['plugin' => 'ExampleMod.esp', 'baseid' => '00005678', 'name' => 'Example Axe', 'description' => 'A broad battleaxe.'],
            ],
        ], JSON_THROW_ON_ERROR);
        $jsonResult = $service->upload('descriptions', 'pack_descriptions.json', hash('sha256', $json), $json);
        $this->assertSame(1, $jsonResult['summary']['inserted']);
        $this->assertSame('A broad battleaxe.', ItemDescription::forPrompt('examplemod.esp', '00005678'));
    }

    /**
     * Verifies gesture CSV auto-import persists clips and keeps an existing user toggle on re-import.
     */
    public function testGesturesImportAndPreserveUserSwitch(): void
    {
        $service = new AutoImportService();
        $csv = "id,name,category,mod,animation,gender,enabled\n"
            . "WaveAuto,Wave Auto,wave_hand,Test Pack,Animations\\Test\\Wave.hkx,any,true\n";
        $result = $service->upload('gestures', 'test_gestures.csv', hash('sha256', $csv), $csv);
        $this->assertSame('imported', $result['status']);
        $this->assertSame(1, $result['summary']['imported']);

        // User disables the clip, then an updated CSV arrives; the user's off switch stays off.
        GestureVariantAdmin::setEnabled(['key' => 'custom:WaveAuto', 'enabled' => false]);
        $updatedCsv = "id,name,category,mod,animation,gender,enabled\n"
            . "WaveAuto,Wave Auto Updated,wave_hand,Test Pack,Animations\\Test\\Wave.hkx,any,true\n";
        $service->upload('gestures', 'test_gestures.csv', hash('sha256', $updatedCsv), $updatedCsv);

        $clips = GesturePack::clips();
        $this->assertCount(1, $clips);
        $this->assertSame('Wave Auto Updated', $clips[0]['name']);
        $this->assertFalse((bool) $clips[0]['enabled']);
    }

    /**
     * Verifies biography CSV auto-import inserts unbound templates and skips existing names cleanly.
     */
    public function testBiographiesImportSkipsDuplicates(): void
    {
        $service = new AutoImportService();
        $csv = "npc_name,core,occupation\n"
            . "Example Mercenary,A seasoned mercenary.,Mercenary\n";
        $first = $service->upload('biographies', 'mod_bios.csv', hash('sha256', $csv), $csv);
        $this->assertSame(['inserted' => 1, 'skipped' => 0], $first['summary']);

        $csv2 = "npc_name,core,occupation\n"
            . "Example Mercenary,A different line.,Mercenary\n"
            . "Example Agent,An Imperial agent.,Agent\n";
        $second = $service->upload('biographies', 'mod2_bios.csv', hash('sha256', $csv2), $csv2);
        $this->assertSame(['inserted' => 1, 'skipped' => 1], $second['summary']);

        $page = NpcBiographyTemplate::page(['limit' => 20, 'offset' => 0]);
        $this->assertSame(2, $page['total']);
    }

    /**
     * Verifies Oghma and Dynamic Oghma defer until a base catalog exists, then import cleanly.
     */
    public function testOghmaDefersWithoutCatalogThenImportsWithDynamicRules(): void
    {
        $service = new AutoImportService();
        $oghmaCsv = "topic,topic_desc_basic,knowledge_class_basic\n"
            . "example_island,An island north of Solitude.,common\n";
        $oghmaHash = hash('sha256', $oghmaCsv);

        $deferred = $service->upload('oghma', 'example_oghma.csv', $oghmaHash, $oghmaCsv);
        $this->assertSame('deferred', $deferred['status']);
        // Deferred files are not marked imported, so sync still asks for them.
        $sync = $service->sync(['files' => [
            ['filename' => 'example_oghma.csv', 'kind' => 'oghma', 'sha256' => $oghmaHash, 'size' => strlen($oghmaCsv)],
        ]]);
        $this->assertSame(['example_oghma.csv'], $sync['need']);

        // Seed the empty Oghma catalog state singleton row (as migrations do), import the bundled catalog, then upload.
        $this->schema->connection->executeStatement('INSERT INTO core_oghma_catalog_state (id) VALUES (1)');
        OghmaImporter::importCatalog(OghmaImporter::BUNDLED_PACKAGE, false, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        $this->assertNotNull(OghmaCatalogState::current()?->getCatalogVersion());

        $imported = $service->upload('oghma', 'example_oghma.csv', $oghmaHash, $oghmaCsv);
        $this->assertSame('imported', $imported['status']);
        $this->assertSame(1, $imported['summary']['inserted']);
        $this->assertNotNull(OghmaCustom::find('example_island'));

        $ruleJson = json_encode([
            'format' => DynamicOghmaAdmin::EXPORT_FORMAT,
            'format_version' => 1,
            'rules' => [[
                'id' => 'example.auto.slain',
                'note' => 'Dragon slain',
                'trigger' => [
                    'kind' => 'quest_stage',
                    'plugin' => 'ExampleMod.esp',
                    'form_id' => '000D62',
                    'editor_id' => 'ExampleMainQuest',
                    'stage' => 200,
                ],
                'appends' => [[
                    'topic' => 'example_island',
                    'basic_text' => '{{player}} slew the dragon on the northern island.',
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $ruleRes = $service->upload('dynamic_oghma', 'example_dynamicoghma.json', hash('sha256', $ruleJson), $ruleJson);
        $this->assertSame('imported', $ruleRes['status']);
        $this->assertSame(1, $ruleRes['summary']['added']);
    }
}
