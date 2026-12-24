<?php

/**
 * Records what the test plugins did, so tests can check when and how they ran.
 */
declare(strict_types=1);

namespace Chim\Tests\Plugins\Support;

final class FixtureLog
{
    /** @var list<string> Ids of the test plugins whose register() ran. */
    public static array $registered = [];

    /** @var list<string> Events the test plugins received. */
    public static array $events = [];

    /**
     * Forgets everything recorded by an earlier test.
     */
    public static function reset(): void
    {
        self::$registered = [];
        self::$events = [];
    }
}
