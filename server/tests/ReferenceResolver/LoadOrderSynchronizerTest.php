<?php

/**
 * Tests storing the DLL's load order (game files) as the active one.
 */
declare(strict_types=1);

namespace Chim\Tests\ReferenceResolver;

use Chim\Core\Entities\System\GameFile;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\ReferenceResolver\Support\ReferenceDatabase;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoadOrderSynchronizerTest extends TestCase
{
    private LoadOrderSynchronizer $synchronizer;

    /**
     * Starts each test with empty plugin tables.
     */
    protected function setUp(): void
    {
        ReferenceDatabase::boot();
        $this->synchronizer = new LoadOrderSynchronizer();
    }

    /**
     * Names are normalized, prefixes are derived from the indices, and the reported name is kept.
     */
    public function testStoresNormalAndLightPlugins(): void
    {
        $stored = $this->synchronizer->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'MyMod.esp', 'compile_index' => 5],
            ['name' => 'Light.esl', 'small_file_compile_index' => 1],
            ['name' => 'Flagged.esp', 'is_light' => true, 'small_file_compile_index' => 0x2A, 'formid_prefix' => 'fe02a'],
        ], new DateTimeImmutable('2026-10-28 10:00:00'));

        $this->assertSame(4, $stored);
        $myMod = GameFile::findByCanonicalName('mymod.esp');
        $this->assertSame('MyMod.esp', $myMod->getReportedName());
        $this->assertSame('05', $myMod->getFormidPrefix());
        $this->assertSame(5, $myMod->getPartialIndex());
        $light = GameFile::findByCanonicalName('light.esl');
        $this->assertTrue($light->isLight());
        $this->assertSame('FE001', $light->getFormidPrefix());
        $this->assertSame(0xFE001, $light->getPartialIndex());
        $this->assertSame('FE02A', GameFile::findByCanonicalName('flagged.esp')->getFormidPrefix());
        $this->assertCount(1, GameFile::findByReportedName('SKYRIM.ESM'));
    }

    /**
     * Sending the same manifest twice leaves the same rows and values.
     */
    public function testSynchronizingTheSameManifestIsIdempotent(): void
    {
        $manifest = [
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'Light.esl', 'small_file_compile_index' => 0],
        ];

        $this->synchronizer->synchronize($manifest, new DateTimeImmutable('2026-10-28 10:00:00'));
        $first = $this->describeAll();
        $this->synchronizer->synchronize($manifest, new DateTimeImmutable('2026-10-28 10:00:00'));

        $this->assertSame($first, $this->describeAll());
    }

    /**
     * A new load order moves prefixes, and plugins left out keep their row but lose their prefix.
     */
    public function testLoadOrderChangeMovesPrefixesAndDeactivatesMissingPlugins(): void
    {
        $this->synchronizer->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'Old.esp', 'compile_index' => 1],
            ['name' => 'Moved.esp', 'compile_index' => 2],
        ], new DateTimeImmutable('2026-10-28 10:00:00'));

        $this->synchronizer->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'Moved.esp', 'compile_index' => 1],
        ], new DateTimeImmutable('2026-10-28 11:00:00'));

        $this->assertSame('01', GameFile::findByCanonicalName('moved.esp')->getFormidPrefix());
        $old = GameFile::findByCanonicalName('old.esp');
        $this->assertNotNull($old);
        $this->assertSame('', $old->getFormidPrefix());
        $this->assertSame('2026-10-28 11:00:00', $old->getUpdatedAt()->format('Y-m-d H:i:s'));
        $this->assertSame(['moved.esp'], array_map(
            static fn (GameFile $plugin): string => $plugin->getCanonicalName(),
            GameFile::findByFormidPrefix('01')
        ));
    }

    /**
     * Invalid manifests are refused before anything is stored.
     */
    #[DataProvider('invalidManifests')]
    public function testRejectsInvalidManifests(mixed $manifest): void
    {
        try {
            $this->synchronizer->synchronize($manifest, new DateTimeImmutable('2026-10-28 10:00:00'));
            $this->fail('The manifest should have been refused.');
        } catch (InvalidArgumentException) {
            $this->assertNull(GameFile::findByCanonicalName('skyrim.esm'));
        }
    }

    /**
     * Lists manifests that must be refused; each starts with a valid entry to prove nothing is half-stored.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidManifests(): array
    {
        $skyrim = ['name' => 'Skyrim.esm', 'compile_index' => 0];

        return [
            'not a list' => [['game_files' => $skyrim]],
            'empty' => [[]],
            'entry not an object' => [[$skyrim, 'Update.esm']],
            'missing name' => [[$skyrim, ['compile_index' => 1]]],
            'control character in name' => [[$skyrim, ['name' => "Bad\nName.esp", 'compile_index' => 1]]],
            'missing normal index' => [[$skyrim, ['name' => 'Update.esm']]],
            'normal index too high' => [[$skyrim, ['name' => 'Update.esm', 'compile_index' => 0xFE]]],
            'string index' => [[$skyrim, ['name' => 'Update.esm', 'compile_index' => '1']]],
            'missing light index' => [[$skyrim, ['name' => 'Light.esl']]],
            'light index too high' => [[$skyrim, ['name' => 'Light.esl', 'small_file_compile_index' => 0x1000]]],
            'non-boolean is_light' => [[$skyrim, ['name' => 'Update.esm', 'compile_index' => 1, 'is_light' => 1]]],
            'mismatched prefix' => [[$skyrim, ['name' => 'Update.esm', 'compile_index' => 1, 'formid_prefix' => '02']]],
            'repeated name' => [[$skyrim, ['name' => 'SKYRIM.ESM', 'compile_index' => 1]]],
            'repeated prefix' => [[$skyrim, ['name' => 'Update.esm', 'compile_index' => 0]]],
        ];
    }

    /**
     * Returns every stored plugin's values for comparison.
     *
     * @return array<string, array<int, mixed>>
     */
    private function describeAll(): array
    {
        $rows = [];
        foreach (['skyrim.esm', 'light.esl'] as $name) {
            $plugin = GameFile::findByCanonicalName($name);
            $rows[$name] = [
                $plugin->getReportedName(),
                $plugin->isLight(),
                $plugin->getCompileIndex(),
                $plugin->getSmallFileCompileIndex(),
                $plugin->getPartialIndex(),
                $plugin->getFormidPrefix(),
                $plugin->getUpdatedAt()->format('Y-m-d H:i:s'),
            ];
        }

        return $rows;
    }
}
