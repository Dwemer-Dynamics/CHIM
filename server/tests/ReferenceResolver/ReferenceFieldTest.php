<?php

/**
 * Tests reading references from typed objects and from the older plain rid fields.
 */
declare(strict_types=1);

namespace Chim\Tests\ReferenceResolver;

use Chim\Managers\ReferenceResolver\ReferenceField;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReferenceFieldTest extends TestCase
{
    /**
     * Clients that only send the legacy field keep working.
     */
    public function testReadsLegacyField(): void
    {
        $this->assertSame('00000014', ReferenceField::readRid(['speaker_rid' => ' 00000014 '], 'speaker', 'speaker_rid', 'actor'));
    }

    /**
     * The typed object is read, and a client-supplied character_id is ignored.
     */
    public function testReadsTypedField(): void
    {
        $dialogue = ['speaker' => ['reference_type' => 'actor', 'rid' => '00000014', 'character_id' => 7]];

        $this->assertSame('00000014', ReferenceField::readRid($dialogue, 'speaker', 'speaker_rid', 'actor'));
    }

    /**
     * Both fields may be sent during migration when they agree; neither present means no reference.
     */
    public function testAcceptsMatchingFieldsAndAbsence(): void
    {
        $both = ['speaker_rid' => '00000014', 'speaker' => ['reference_type' => 'actor', 'rid' => '00000014']];

        $this->assertSame('00000014', ReferenceField::readRid($both, 'speaker', 'speaker_rid', 'actor'));
        $this->assertNull(ReferenceField::readRid([], 'listener', 'listener_rid', 'actor'));
    }

    /**
     * Malformed, mistyped, or conflicting fields are refused.
     *
     * @param array<string, mixed> $container
     */
    #[DataProvider('invalidFields')]
    public function testRejectsInvalidFields(array $container): void
    {
        $this->expectException(InvalidArgumentException::class);

        ReferenceField::readRid($container, 'speaker', 'speaker_rid', 'actor');
    }

    /**
     * Lists refused field combinations.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidFields(): array
    {
        return [
            'empty legacy rid' => [['speaker_rid' => ' ']],
            'non-string legacy rid' => [['speaker_rid' => 20]],
            'typed field not an object' => [['speaker' => '00000014']],
            'wrong reference type' => [['speaker' => ['reference_type' => 'object', 'rid' => '00000014']]],
            'typed rid missing' => [['speaker' => ['reference_type' => 'actor']]],
            'fields disagree' => [['speaker_rid' => '00000014', 'speaker' => ['reference_type' => 'actor', 'rid' => '00000007']]],
        ];
    }
}
