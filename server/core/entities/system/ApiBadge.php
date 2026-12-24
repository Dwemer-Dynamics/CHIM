<?php

/**
 * Represents an API badge used by application code.
 *
 * A badge is local (its own api_key) or linked to a DwemerDistro global key
 * (shared_key_id). A linked badge never uses its retained local value: its
 * key comes only from Core, for one outbound call of a connector whose driver
 * policy allows the provider it was bound for, at that call's exact endpoint.
 * Every failure of a linked badge refuses the call; nothing falls back.
 * A saved connector with no badge may use the one active global key whose
 * provider that driver allows and whose origin is exactly the endpoint origin.
 * None or several matches select nothing, and a driver with no global providers
 * never asks Core.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\Entities\Base\AbstractApiBadge;
use Chim\Core\DbManager\Dao\ApiBadgeDAO;
use Chim\Lib\CoreSharedKeyStore;
use Chim\Lib\SharedKeyStore;
use Chim\Lib\SharedKeyUnavailableException;

class ApiBadge extends AbstractApiBadge
{
    /** What configuration checks receive for a linked badge instead of a secret; never sent to a provider. */
    public const VALIDATION_PLACEHOLDER = 'chim-linked-key-check';

    private static ?SharedKeyStore $sharedKeys = null;
    private static int $validating = 0;
    /** @var list<array{key_id: string, provider: string, label: string, origin: string}>|null */
    private static ?array $catalog = null;

    /**
     * Returns the local API key of a local badge; null when the badge is missing or linked to a global key.
     */
    public static function getApiKeyById(int $id): ?string
    {
        $badge = ApiBadgeDAO::find($id);

        return $badge === null || $badge->getSharedKeyId() !== null ? null : $badge->getApiKey();
    }

    /**
     * Returns the local API key of the local badge with the given label; null when missing or linked.
     */
    public static function getApiKeyByLabel(string $label): ?string
    {
        $badge = ApiBadgeDAO::findByLabel($label);

        return $badge === null || $badge->getSharedKeyId() !== null ? null : $badge->getApiKey();
    }

    /**
     * Returns the key one outbound call of a connector sends, or null when the badge does not exist.
     *
     * A local badge gives its stored value (callers trim and check it as
     * before). A linked badge is resolved by Core for exactly the provider it
     * was bound for, which the connector's $kind and $driver must allow, at
     * $endpoint, the URL the driver calls. Inside validating() a linked badge is
     * only checked against the global key metadata and the placeholder is
     * returned, so configuration checks never read a secret.
     *
     * @throws SharedKeyUnavailableException When a linked badge cannot serve this call.
     */
    public static function dispatchKey(int $badgeId, string $kind, string $driver, string $endpoint): ?string
    {
        $source = ApiBadgeDAO::source($badgeId);
        if ($source === null) {
            return null;
        }
        if ($source['shared_key_id'] === null) {
            return $source['api_key'];
        }
        $provider = $source['shared_provider'];
        $origin = ApiKeyPolicy::origin($endpoint);
        if (!ApiKeyPolicy::allows($kind, $driver, $provider) || $origin === null) {
            throw new SharedKeyUnavailableException();
        }
        if (self::$validating > 0) {
            if (self::listedKey($source['shared_key_id'], (string) $provider, $origin) === null) {
                throw new SharedKeyUnavailableException();
            }

            return self::VALIDATION_PLACEHOLDER;
        }

        return self::sharedKeys()->resolve($source['shared_key_id'], (string) $provider, $kind, $endpoint);
    }

    /**
     * Returns the key one outbound call sends for a saved connector.
     *
     * $row is the saved driver, url and, for an LLM connector, model.
     * ApiKeyPolicy::connectorUse() turns that into the driver and the exact URL
     * the call uses. A badge id gives the local value, the pinned global key,
     * null when that badge is missing, or a refusal when the pinned key cannot
     * be used. A local badge whose value is empty, like the OpenRouter badge a
     * new install seeds, uses the global key a connector with no badge would
     * use, and stays empty without one.
     * With no badge, the catalog must contain exactly one active key for an
     * allowed provider at that URL's origin. Any other count, an unusable
     * endpoint, or a driver with no global providers returns null and does not
     * resolve a secret. A store that is not available is not read. Inside
     * validating() the single match returns the placeholder; Core is asked for
     * the secret only at dispatch, for that same endpoint.
     *
     * @param array<string, mixed> $row
     * @throws SharedKeyUnavailableException When a pinned global key, or the one selected default, cannot serve this call.
     */
    public static function connectorKey(?int $badgeId, string $kind, array $row): ?string
    {
        $use = ApiKeyPolicy::connectorUse($kind, $row);
        if ($badgeId !== null) {
            $key = self::dispatchKey($badgeId, $kind, $use['driver'], $use['endpoint']);
            // Only a local badge can give an empty value; a linked one resolves or refuses.
            if ($key === null || trim($key) !== '') {
                return $key;
            }

            return self::defaultConnectorKey($use) ?? $key;
        }

        return self::defaultConnectorKey($use);
    }

    /**
     * Returns the key of the only active global key a connector use may take, or null when there is not exactly one.
     *
     * Inside validating() it returns the placeholder instead of the secret.
     *
     * @param array{kind: string, driver: string, endpoint: string, origin: ?string, providers: list<string>} $use
     * @throws SharedKeyUnavailableException When the selected global key cannot serve this call.
     */
    private static function defaultConnectorKey(array $use): ?string
    {
        $selected = self::defaultGlobalKey($use);
        if ($selected === null) {
            return null;
        }
        if (self::$validating > 0) {
            return self::VALIDATION_PLACEHOLDER;
        }

        return self::sharedKeys()->resolve($selected['key_id'], $selected['provider'], $use['kind'], $use['endpoint']);
    }

    /**
     * Returns the only active global key this connector use may take, or null when there is not exactly one.
     *
     * Drivers with no providers, and endpoints with no origin, never touch the store.
     * A store that is absent or unsupported is not listed. A catalog that cannot
     * be read selects nothing, so a local connector keeps working without a key.
     *
     * @param array{kind: string, driver: string, endpoint: string, origin: ?string, providers: list<string>} $use
     * @return array{key_id: string, provider: string, label: string, origin: string}|null
     */
    private static function defaultGlobalKey(array $use): ?array
    {
        if ($use['providers'] === []) {
            return null;
        }
        $wanted = $use['origin'] === null ? null : self::bareOrigin($use['origin']);
        if ($wanted === null) {
            return null;
        }
        if (self::sharedKeys()->state() !== SharedKeyStore::AVAILABLE) {
            return null;
        }
        try {
            $matches = [];
            foreach (self::catalog() as $key) {
                $listed = self::bareOrigin($key['origin']);
                if ($listed === $wanted && ApiKeyPolicy::allows($use['kind'], $use['driver'], $key['provider'])) {
                    $matches[] = $key;
                }
            }
        } catch (SharedKeyUnavailableException) {
            return null;
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Runs a configuration check during which linked badges and a single global default are checked from metadata and never resolved.
     *
     * @template T
     * @param callable(): T $check
     * @return T
     */
    public static function validating(callable $check): mixed
    {
        if (self::$validating++ === 0) {
            self::$catalog = null;
        }
        try {
            return $check();
        } finally {
            if (--self::$validating === 0) {
                self::$catalog = null;
            }
        }
    }

    /**
     * Returns the active global key with this ID, provider and origin from the catalog, or null.
     *
     * @return array{key_id: string, provider: string, label: string, origin: string}|null
     * @throws SharedKeyUnavailableException When the catalog cannot be read.
     */
    public static function listedKey(string $keyId, string $provider, ?string $origin): ?array
    {
        $wanted = $origin === null ? null : self::bareOrigin($origin);
        if ($origin !== null && $wanted === null) {
            return null;
        }
        foreach (self::catalog() as $key) {
            if ($key['key_id'] === $keyId && $key['provider'] === $provider
                && ($listed = self::bareOrigin((string) $key['origin'])) !== null
                && ($wanted === null || $listed === $wanted)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Normalizes a bare origin, so Core's scheme://host:443 matches https://host; null when it carries more than an origin.
     */
    private static function bareOrigin(string $origin): ?string
    {
        $parts = parse_url(trim($origin));
        if (!is_array($parts) || isset($parts['query']) || isset($parts['fragment']) || !in_array($parts['path'] ?? '', ['', '/'], true)
            || (isset($parts['port']) && $parts['port'] < 1)) {
            return null;
        }

        return ApiKeyPolicy::origin($origin);
    }

    /**
     * Returns the active global keys' metadata; one check reads it once, any other caller reads it fresh.
     *
     * @return list<array{key_id: string, provider: string, label: string, origin: string}>
     * @throws SharedKeyUnavailableException
     */
    public static function catalog(): array
    {
        if (self::$validating === 0) {
            return self::sharedKeys()->catalog();
        }

        return self::$catalog ??= self::sharedKeys()->catalog();
    }

    /**
     * Returns the global key store: Core's installed bridge unless a test replaced it.
     */
    public static function sharedKeys(): SharedKeyStore
    {
        return self::$sharedKeys ??= new CoreSharedKeyStore();
    }

    /**
     * Replaces the global key store, or restores Core's with null; also forgets the read catalog. Used by tests.
     */
    public static function useSharedKeys(?SharedKeyStore $store): void
    {
        self::$sharedKeys = $store;
        self::$catalog = null;
    }

    /**
     * Returns the number of configured API badges.
     */
    public static function countApiKeys(): int
    {
        return ApiBadgeDAO::count();
    }
}
