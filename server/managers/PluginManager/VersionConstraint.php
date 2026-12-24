<?php

/**
 * Checks SemVer versions and version ranges written the way Composer writes them.
 *
 * Supported: "*", "1.2.3", "=1.2.3", ">=1.2", ">1.2", "<=2", "<2.0", "^1.2",
 * "~1.2.3", several conditions joined by spaces or commas (all must hold),
 * and alternatives joined by "||" (one must hold). Missing parts count as 0,
 * so "1.2" means "1.2.0". Pre-release suffixes such as "-beta" are compared
 * the way PHP's version_compare() compares them.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use InvalidArgumentException;

final class VersionConstraint
{
    private const VERSION_PATTERN = '/^(\d+)(?:\.(\d+))?(?:\.(\d+))?(-[0-9A-Za-z.-]+)?$/';

    /**
     * @param list<list<array{0: string, 1: string}>> $alternatives Each alternative is a list of [operator, version].
     */
    private function __construct(private readonly array $alternatives)
    {
    }

    /**
     * Reads a range such as "^1.0 || >=2.1 <3".
     *
     * @throws InvalidArgumentException When the range cannot be read.
     */
    public static function parse(string $constraint): self
    {
        $constraint = trim($constraint);
        if ($constraint === '' || strlen($constraint) > 200) {
            throw new InvalidArgumentException("'{$constraint}' is not a version range.");
        }

        $alternatives = [];
        foreach (explode('||', $constraint) as $alternative) {
            $conditions = [];
            $parts = preg_split('/[\s,]+/', trim($alternative), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($parts === []) {
                throw new InvalidArgumentException("'{$constraint}' has an empty alternative.");
            }
            foreach ($parts as $part) {
                array_push($conditions, ...self::conditionsOf($part, $constraint));
            }
            $alternatives[] = $conditions;
        }

        return new self($alternatives);
    }

    /**
     * Tells whether a version is a valid SemVer version such as "1.4.0" or "2.0.0-beta.1".
     */
    public static function isValidVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $version) === 1;
    }

    /**
     * Tells whether the version satisfies the range.
     */
    public function allows(string $version): bool
    {
        $version = self::normalize($version);
        foreach ($this->alternatives as $conditions) {
            $allHold = true;
            foreach ($conditions as [$operator, $limit]) {
                if (!version_compare($version, $limit, $operator)) {
                    $allHold = false;
                    break;
                }
            }
            if ($allHold) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turns one written condition into plain comparisons, expanding "^" and "~" into a lower and an upper limit.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function conditionsOf(string $part, string $constraint): array
    {
        if ($part === '*') {
            return [['>=', '0.0.0']];
        }
        if (preg_match('/^(\^|~|>=|<=|>|<|=)?(.+)$/', $part, $match) !== 1
            || preg_match(self::VERSION_PATTERN, $match[2], $version) !== 1) {
            throw new InvalidArgumentException("'{$constraint}' is not a version range.");
        }

        $operator = $match[1];
        $lower = self::normalize($match[2]);
        $major = (int) $version[1];
        $minor = (int) ($version[2] ?? 0);
        $patch = (int) ($version[3] ?? 0);
        $hasMinor = ($version[2] ?? '') !== '';
        $hasPatch = ($version[3] ?? '') !== '';

        if ($operator === '^') {
            // The first non-zero part may not change: ^1.2 < 2.0.0, ^0.3 < 0.4.0, ^0.0.3 < 0.0.4.
            $upper = match (true) {
                $major > 0 || !$hasMinor => ($major + 1) . '.0.0',
                $minor > 0 || !$hasPatch => "0." . ($minor + 1) . '.0',
                default => "0.0." . ($patch + 1),
            };
            return [['>=', $lower], ['<', $upper . '-dev']];
        }
        if ($operator === '~') {
            // ~1.2.3 allows patch changes only; ~1.2 and ~1 allow minor changes.
            $upper = $hasPatch ? "{$major}." . ($minor + 1) . '.0' : ($major + 1) . '.0.0';
            return [['>=', $lower], ['<', $upper . '-dev']];
        }

        return [[$operator === '' ? '==' : ($operator === '=' ? '==' : $operator), $lower]];
    }

    /**
     * Pads a version to three parts, so "1.2" compares as "1.2.0".
     */
    private static function normalize(string $version): string
    {
        if (preg_match(self::VERSION_PATTERN, trim($version), $match) !== 1) {
            return trim($version);
        }

        $minor = ($match[2] ?? '') === '' ? '0' : $match[2];
        $patch = ($match[3] ?? '') === '' ? '0' : $match[3];

        return "{$match[1]}.{$minor}.{$patch}" . ($match[4] ?? '');
    }
}
