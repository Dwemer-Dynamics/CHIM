<?php

/**
 * Tests turning runtime IDs into stable references through the active manifest and type resolvers.
 */
declare(strict_types=1);

namespace Chim\Tests\ReferenceResolver;

use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\ReferenceResolver\UnresolvedReason;
use Chim\Tests\ReferenceResolver\Support\FakeReferenceTypeResolver;
use Chim\Tests\ReferenceResolver\Support\ReferenceDatabase;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RuntimeReferenceResolverTest extends TestCase
{
    private Connection $connection;
    private RuntimeReferenceResolver $resolver;

    /**
     * Stores a load order with base game, normal mod, and light plugins, plus a few actors.
     */
    protected function setUp(): void
    {
        $this->connection = ReferenceDatabase::boot();
        $this->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'Update.esm', 'compile_index' => 1],
            ['name' => 'MyMod.esp', 'compile_index' => 7],
            ['name' => 'First.esl', 'small_file_compile_index' => 0],
            ['name' => 'Second.esl', 'small_file_compile_index' => 1],
        ]);
        ReferenceDatabase::addActor($this->connection, 42, 'skyrim.esm', '00000014', 'Player');
        ReferenceDatabase::addActor($this->connection, 43, 'mymod.esp', '00001234', 'Modded NPC');
        ReferenceDatabase::addActor($this->connection, 44, 'first.esl', '00000801', 'Light NPC');
        ReferenceDatabase::addActor($this->connection, 45, 'second.esl', '00000801', 'Other light NPC');
        $this->resolver = RuntimeReferenceResolver::createDefault();
    }

    /**
     * A base game actor resolves to its character ID and keeps every traceable value.
     */
    public function testResolvesBaseGameActor(): void
    {
        $resolution = $this->resolver->resolve('actor', '0x14', 'request-1');

        $this->assertTrue($resolution->isResolved());
        $this->assertSame([
            'reference_type' => 'actor',
            'rid' => '00000014',
            'status' => 'resolved',
            'reason' => null,
            'plugin' => 'skyrim.esm',
            'reported_plugin' => 'Skyrim.esm',
            'baseid' => '00000014',
            'stable_id' => 42,
            'is_light' => false,
            'details' => ['name' => 'Player', 'gender' => null, 'race' => null],
        ], $resolution->toArray());
    }

    /**
     * A normal plugin at another load index resolves through its own prefix.
     */
    public function testResolvesActorFromNormalPluginAtAnotherIndex(): void
    {
        $resolution = $this->resolver->resolve('actor', '07001234');

        $this->assertSame(43, $resolution->stableId);
        $this->assertSame('mymod.esp', $resolution->formId->plugin);
        $this->assertSame('00001234', $resolution->formId->baseId);
    }

    /**
     * Light plugins are told apart by their FE### prefix even when local FormIDs are equal.
     */
    public function testResolvesActorsFromLightPlugins(): void
    {
        $first = $this->resolver->resolve('actor', 'FE000801');
        $second = $this->resolver->resolve('actor', 'fe001801');

        $this->assertSame(44, $first->stableId);
        $this->assertTrue($first->formId->isLight);
        $this->assertSame('00000801', $first->formId->baseId);
        $this->assertSame(45, $second->stableId);
        $this->assertSame('FE001801', $second->rid);
    }

    /**
     * After the load order changes, the same actor is found under its new prefix and not the old one.
     */
    public function testFollowsLoadOrderChanges(): void
    {
        $this->synchronize([
            ['name' => 'Skyrim.esm', 'compile_index' => 0],
            ['name' => 'MyMod.esp', 'compile_index' => 3],
        ]);

        $this->assertSame(43, $this->resolver->resolve('actor', '03001234')->stableId);
        $this->assertReason(UnresolvedReason::UnknownPluginPrefix, $this->resolver->resolve('actor', '07001234'));
        $this->assertReason(UnresolvedReason::UnknownPluginPrefix, $this->resolver->resolve('actor', 'FE000801'));
    }

    /**
     * Invalid rids are reported and the received text is kept as it was sent.
     */
    public function testReportsInvalidRid(): void
    {
        $resolution = $this->resolver->resolve('actor', 'not-a-rid');

        $this->assertReason(UnresolvedReason::InvalidRid, $resolution);
        $this->assertSame('not-a-rid', $resolution->rid);
        $this->assertNull($resolution->stableId);
    }

    /**
     * A prefix no loaded plugin uses is never matched to a plugin.
     */
    public function testReportsUnknownPluginPrefix(): void
    {
        $this->assertReason(UnresolvedReason::UnknownPluginPrefix, $this->resolver->resolve('actor', '05000014'));
        $this->assertReason(UnresolvedReason::UnknownPluginPrefix, $this->resolver->resolve('actor', 'FE00A801'));
        $this->assertNull($this->resolver->decode('FF000D21'));
    }

    /**
     * A runtime (FF) actor resolves through its link stored under the empty plugin, keyed by the full rid.
     */
    public function testResolvesRuntimeActor(): void
    {
        ReferenceDatabase::addActor($this->connection, 46, '', 'FF000D21', 'Buck Rogers [Bandit]');

        $resolution = $this->resolver->resolve('actor', 'ff000d21', 'request-1');

        $this->assertTrue($resolution->isResolved());
        $this->assertSame(46, $resolution->stableId);
        $this->assertSame('FF000D21', $resolution->rid);
        $this->assertNull($resolution->formId);
        $this->assertSame('Buck Rogers [Bandit]', $resolution->details['name']);
        $this->assertReason(UnresolvedReason::UnknownReference, $this->resolver->resolve('actor', 'FF000D22'));
    }

    /**
     * A type without runtime forms keeps reporting FF rids as owned by no plugin.
     */
    public function testRuntimeRidOfTypeWithoutRuntimeFormsHasUnknownPrefix(): void
    {
        $resolver = new RuntimeReferenceResolver([new FakeReferenceTypeResolver('location', 'loc-1')]);

        $this->assertReason(UnresolvedReason::UnknownPluginPrefix, $resolver->resolve('location', 'FF000D21'));
    }

    /**
     * A known plugin without a stored actor reports the decoded plugin part but no stable ID.
     */
    public function testReportsMissingActor(): void
    {
        $resolution = $this->resolver->resolve('actor', '00000015');

        $this->assertReason(UnresolvedReason::UnknownReference, $resolution);
        $this->assertSame('skyrim.esm', $resolution->formId->plugin);
        $this->assertSame('00000015', $resolution->formId->baseId);
    }

    /**
     * One actor reference cannot be linked to two NPC profiles, so ambiguous actors cannot be stored.
     */
    public function testRefusesSecondProfileForTheSameActor(): void
    {
        $this->expectException(UniqueConstraintViolationException::class);

        ReferenceDatabase::addActor($this->connection, 99, 'skyrim.esm', '00000014', 'Duplicate');
    }

    /**
     * A type without a registered resolver is reported, not guessed.
     */
    public function testReportsUnsupportedReferenceType(): void
    {
        $resolution = $this->resolver->resolve('object', '00000014');

        $this->assertReason(UnresolvedReason::UnsupportedReferenceType, $resolution);
        $this->assertSame('00000014', $resolution->rid);
    }

    /**
     * Location and object references reach their own resolvers with the decoded plugin and FormID.
     */
    public function testDispatchesEachTypeToItsOwnResolver(): void
    {
        $locations = new FakeReferenceTypeResolver('location', 'whiterun');
        $objects = new FakeReferenceTypeResolver('object', 'iron-sword');
        $resolver = new RuntimeReferenceResolver([new ActorReferenceResolver(), $locations, $objects]);

        $location = $resolver->resolve('location', '07001234');
        $object = $resolver->resolve('object', 'FE001ABC');
        $actor = $resolver->resolve('actor', '00000014');

        $this->assertSame('whiterun', $location->stableId);
        $this->assertSame('iron-sword', $object->stableId);
        $this->assertSame(42, $actor->stableId);
        $this->assertCount(1, $locations->received);
        $this->assertSame('mymod.esp', $locations->received[0]->plugin);
        $this->assertCount(1, $objects->received);
        $this->assertSame('00000ABC', $objects->received[0]->baseId);
    }

    /**
     * Registering two resolvers for the same type is a setup error.
     */
    public function testRefusesDuplicateTypeRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RuntimeReferenceResolver([new ActorReferenceResolver(), new ActorReferenceResolver()]);
    }

    /**
     * Stores a manifest as the active load order.
     *
     * @param array<int, array<string, mixed>> $manifest
     */
    private function synchronize(array $manifest): void
    {
        (new LoadOrderSynchronizer())->synchronize($manifest, new DateTimeImmutable('2026-10-28 10:00:00'));
    }

    /**
     * Asserts that a resolution failed for the given reason.
     */
    private function assertReason(UnresolvedReason $reason, ReferenceResolution $resolution): void
    {
        $this->assertFalse($resolution->isResolved());
        $this->assertSame($reason, $resolution->reason);
    }
}
