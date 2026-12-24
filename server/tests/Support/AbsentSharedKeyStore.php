<?php

/**
 * Keeps PHPUnit off DwemerDistro Core. A test that needs global keys installs its own store.
 */
declare(strict_types=1);

namespace Chim\Tests\Support;

use Chim\Lib\SharedKeyStore;
use Chim\Lib\SharedKeyUnavailableException;
use PDO;

final class AbsentSharedKeyStore implements SharedKeyStore
{
    /** Models a server without the Global key store. */
    public function state(): string
    {
        return self::ABSENT;
    }

    /** Keeps catalog reads isolated from DwemerDistro Core. */
    public function catalog(): array
    {
        throw new SharedKeyUnavailableException();
    }

    /** Refuses binding without starting a database write. */
    public function bind(PDO $db, string $keyId, string $provider, string $kind, string $endpoint, callable $write): array
    {
        return ['outcome' => 'not_prepared', 'id' => null];
    }

    /** Provides no credentials to provider requests. */
    public function resolve(string $keyId, string $provider, string $kind, string $endpoint): string
    {
        throw new SharedKeyUnavailableException();
    }
}
