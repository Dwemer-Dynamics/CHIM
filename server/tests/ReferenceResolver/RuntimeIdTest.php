<?php

/**
 * Tests runtime ID normalization and the split into plugin prefix and local FormID.
 */
declare(strict_types=1);

namespace Chim\Tests\ReferenceResolver;

use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuntimeIdTest extends TestCase
{
    /**
     * Accepted spellings all become eight uppercase digits.
     */
    #[DataProvider('validRids')]
    public function testNormalizesValidRids(string $rid, string $expected): void
    {
        $this->assertSame($expected, RuntimeId::tryParse($rid)?->value);
    }

    /**
     * Lists accepted inputs with their canonical form.
     *
     * @return array<string, array{string, string}>
     */
    public static function validRids(): array
    {
        return [
            'canonical' => ['00000014', '00000014'],
            'hex prefix' => ['0x14', '00000014'],
            'uppercase hex prefix' => ['0X0001aBc', '00001ABC'],
            'mixed case' => ['fe001aBc', 'FE001ABC'],
            'surrounding spaces' => [' 05001234 ', '05001234'],
        ];
    }

    /**
     * Empty, non-hexadecimal, oversized, and non-string values are refused.
     */
    #[DataProvider('invalidRids')]
    public function testRejectsInvalidRids(mixed $rid): void
    {
        $this->assertNull(RuntimeId::tryParse($rid));
    }

    /**
     * Lists refused inputs.
     *
     * @return array<string, array{mixed}>
     */
    public static function invalidRids(): array
    {
        return [
            'empty' => [''],
            'only prefix' => ['0x'],
            'not hexadecimal' => ['0000001G'],
            'oversized' => ['100000014'],
            'negative' => ['-14'],
            'integer' => [20],
            'null' => [null],
        ];
    }

    /**
     * A normal plugin uses two prefix digits and keeps 24 bits of local FormID.
     */
    public function testSplitsNormalFormId(): void
    {
        $rid = RuntimeId::tryParse('05001234');

        $this->assertFalse($rid->isLight());
        $this->assertSame('05', $rid->pluginPrefix());
        $this->assertSame('00001234', $rid->localFormId());
    }

    /**
     * A light plugin uses FE plus a three-digit index and keeps 12 bits of local FormID.
     */
    public function testSplitsLightFormId(): void
    {
        $rid = RuntimeId::tryParse('FE001ABC');

        $this->assertTrue($rid->isLight());
        $this->assertSame('FE001', $rid->pluginPrefix());
        $this->assertSame('00000ABC', $rid->localFormId());
    }
}
