<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Managers\PluginManager\VersionConstraint;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionConstraintTest extends TestCase
{
    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function ranges(): array
    {
        return [
            'caret same major' => ['^1.0', '1.9.3', true],
            'caret next major' => ['^1.0', '2.0.0', false],
            'caret prerelease of next major' => ['^1.0', '2.0.0-beta', false],
            'caret below' => ['^1.2', '1.1.9', false],
            'caret zero minor' => ['^0.3', '0.3.9', true],
            'caret zero minor next' => ['^0.3', '0.4.0', false],
            'caret zero patch' => ['^0.0.3', '0.0.4', false],
            'tilde patch' => ['~1.2.3', '1.2.9', true],
            'tilde patch next minor' => ['~1.2.3', '1.3.0', false],
            'tilde minor' => ['~1.2', '1.9.0', true],
            'and' => ['>=1.2 <2', '1.5.0', true],
            'and comma' => ['>=1.2, <2', '2.0.0', false],
            'or' => ['^1.0 || ^3.0', '3.1.0', true],
            'or neither' => ['^1.0 || ^3.0', '2.1.0', false],
            'exact short' => ['1.2', '1.2.0', true],
            'exact other' => ['=1.2.0', '1.2.1', false],
            'star' => ['*', '0.0.1', true],
            'php style' => ['>=8.3', '8.3.6', true],
        ];
    }

    #[DataProvider('ranges')]
    public function testRanges(string $range, string $version, bool $allowed): void
    {
        self::assertSame($allowed, VersionConstraint::parse($range)->allows($version));
    }

    public function testUnreadableRangesAreRefused(): void
    {
        foreach (['', 'latest', '^', '>= ', '1.x', '^1.0 ||'] as $range) {
            try {
                VersionConstraint::parse($range);
                self::fail("'{$range}' should have been refused.");
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testValidVersionsNeedThreeParts(): void
    {
        self::assertTrue(VersionConstraint::isValidVersion('1.0.0'));
        self::assertTrue(VersionConstraint::isValidVersion('2.1.0-beta.1'));
        self::assertFalse(VersionConstraint::isValidVersion('1.0'));
        self::assertFalse(VersionConstraint::isValidVersion('v1.0.0'));
    }
}
