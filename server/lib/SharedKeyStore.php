<?php

/**
 * The DwemerDistro global API key store as CHIM's API badges use it.
 *
 * Metadata (catalog) and dispatch (resolve) are separate: the catalog never
 * holds a secret or a masked preview, and resolve is called only for one
 * outbound provider call. Every failure is a SharedKeyUnavailableException
 * with a fixed message, so no path, database or provider detail escapes.
 */
declare(strict_types=1);

namespace Chim\Lib;

use PDO;

interface SharedKeyStore
{
    public const AVAILABLE = 'available';
    public const ABSENT = 'absent';
    public const UNSUPPORTED = 'unsupported';

    /**
     * Returns whether the store can be used: available, absent (Core not installed) or unsupported.
     */
    public function state(): string;

    /**
     * Lists the active global keys as key_id, provider, label and origin only.
     *
     * @return list<array{key_id: string, provider: string, label: string, origin: string}>
     * @throws SharedKeyUnavailableException
     */
    public function catalog(): array;

    /**
     * Runs $write, which sets one badge's reference, under the store's key lock and returns Core's outcome.
     *
     * The answer is ['outcome' => string, 'id' => ?int]. 'bound' means the reference is committed and
     * visible to Core; 'unknown' means the write may have completed and must be reloaded, never retried.
     * $db must be CHIM's own idle pdo_pgsql connection.
     *
     * @param callable(): ?int $write
     * @return array{outcome: string, id: ?int}
     */
    public function bind(PDO $db, string $keyId, string $provider, string $kind, string $endpoint, callable $write): array;

    /**
     * Returns the secret of $keyId for one call of $kind to $endpoint, only for exactly $provider.
     *
     * @throws SharedKeyUnavailableException
     */
    public function resolve(string $keyId, string $provider, string $kind, string $endpoint): string;
}
