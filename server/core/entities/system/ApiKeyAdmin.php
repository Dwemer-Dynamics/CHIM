<?php

/**
 * Manages API badges for the /api/v1/edit/api-keys routes: local values, global key links and their checks.
 *
 * A badge keeps its ID through every change, so connectors and the profile
 * and global selections that use them never move. Every write compares the
 * badge revision the client read and raises it. Linking to a global key is an
 * explicit, previewed switch: all connectors using the badge must allow the
 * key's provider at its exact origin, and the link is written only through
 * DwemerDistro Core's bindChimBadge on CHIM's own connection. Switching
 * back to local is explicit too and uses the retained (or a new) local value.
 * Nothing here returns, logs or masks a secret: badges report only whether a
 * local value is present.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ApiBadgeDAO;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Lib\SharedKeyStore;
use Chim\Lib\SharedKeyUnavailableException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class ApiKeyAdmin
{
    /** The X-Chim-Request value every write must carry (SameOriginRequest). */
    public const MARKER = 'api-keys';
    public const MAX_BODY_BYTES = 16384;
    public const LABEL_MAX = 128;
    public const SECRET_MAX = 4096;
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // Connector kinds Core checks by the provider's stored kind; one key can serve at most one of them.
    private const STORED_KINDS = ['llm', 'tts'];
    // Core bind refusals that mean the key cannot serve these connectors; nothing was written.
    private const INCOMPATIBLE = ['unsupported', 'kind_mismatch', 'provider_mismatch', 'origin_mismatch'];

    /**
     * Lists every badge with its source, usage and link status, the global keys and the provider policy.
     *
     * @return array<string, mixed>
     */
    public static function overview(): array
    {
        [$state, $catalog] = self::globalCatalog();
        $badges = ApiBadgeDAO::summaries();
        $connectors = ApiBadgeDAO::connectorsUsing();
        $keys = [];
        foreach ($catalog ?? [] as $key) {
            $linked = array_values(array_map(static fn (array $badge): int => $badge['id'],
                array_filter($badges, static fn (array $badge): bool => $badge['shared_key_id'] === $key['key_id'])));
            $keys[] = $key + ['badges' => $linked];
        }

        return [
            'badges' => array_map(static fn (array $badge): array => self::badgeView($badge, $connectors, $state, $catalog), $badges),
            'global' => ['state' => $state, 'keys' => $keys],
            'policy' => ApiKeyPolicy::table(),
            'manager' => null,
            'limits' => ['label_max' => self::LABEL_MAX, 'secret_max' => self::SECRET_MAX, 'body_max' => self::MAX_BODY_BYTES],
        ];
    }

    /**
     * Reads one badge with its source, usage and link status.
     *
     * @return array{badge: array<string, mixed>}
     */
    public static function read(string $id): array
    {
        $badge = self::summary(self::badgeId($id));
        [$state, $catalog] = $badge['shared_key_id'] === null ? [null, null] : self::globalCatalog();

        return ['badge' => self::badgeView($badge, ApiBadgeDAO::connectorsUsing($badge['id']), $state, $catalog)];
    }

    /**
     * Creates a local badge from {"label", "secret"}; the secret may be null for a badge that will be linked.
     *
     * @param array<string, mixed> $body
     * @return array{badge: array<string, mixed>}
     */
    public static function create(array $body): array
    {
        self::onlyKeys($body, ['label', 'secret'], ['label']);
        $label = self::label($body['label']);
        $secret = ($body['secret'] ?? null) === null ? '' : self::secret($body['secret']);
        try {
            $id = ApiBadgeDAO::createLocal($label, $secret);
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('label_taken: another API key already has this name.');
        }

        return self::read((string) $id);
    }

    /**
     * Renames a badge or replaces its local value from {"expected_revision", "label"?, "secret"?}.
     *
     * A linked badge may be renamed and may get a new local value; that value
     * stays unused until an explicit switch to local.
     *
     * @param array<string, mixed> $body
     * @return array{badge: array<string, mixed>, changed: bool}
     */
    public static function update(string $id, array $body): array
    {
        self::onlyKeys($body, ['expected_revision', 'label', 'secret'], ['expected_revision']);
        if (!array_key_exists('label', $body) && !array_key_exists('secret', $body)) {
            throw EditError::invalid('Give a new label, a new secret or both.');
        }
        $badgeId = self::badgeId($id);
        $expected = self::revision($body['expected_revision']);
        $label = array_key_exists('label', $body) ? self::label($body['label']) : null;
        $secret = array_key_exists('secret', $body) ? self::secret($body['secret']) : null;
        $current = self::summary($badgeId);
        self::checkRevision($current, $expected);
        try {
            $changed = ApiBadgeDAO::updateLocal($badgeId, $expected, $label, $secret);
        } catch (UniqueConstraintViolationException) {
            throw EditError::conflict('label_taken: another API key already has this name.');
        }
        if (!$changed) {
            self::checkRevision(self::summary($badgeId), $expected);
            throw EditError::conflict('stale_revision: the API key changed. Reload it before saving.');
        }

        return self::read((string) $badgeId) + ['changed' => true];
    }

    /**
     * Shows what a source switch would do, without writing: the target, every affected connector and the outcome.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function preview(string $id, array $body): array
    {
        self::onlyKeys($body, ['source', 'key_id', 'use'], ['source']);

        return self::plan(self::summary(self::badgeId($id)), $body, false);
    }

    /**
     * Switches a badge's source at the expected revision, after the same checks as the preview.
     *
     * Global: {"source": "global", "key_id", "use"?, "expected_revision"}; the
     * link is written by Core under its key lock. Local: {"source": "local",
     * "secret"?, "expected_revision"}; the retained local value is used unless a
     * new one is given.
     *
     * @param array<string, mixed> $body
     * @return array{badge: array<string, mixed>, changed: bool}
     */
    public static function switchSource(string $id, array $body): array
    {
        self::onlyKeys($body, ['source', 'key_id', 'use', 'secret', 'expected_revision'], ['source', 'expected_revision']);
        $badgeId = self::badgeId($id);
        $expected = self::revision($body['expected_revision']);
        $current = self::summary($badgeId);
        self::checkRevision($current, $expected);
        if (($body['source'] ?? null) === 'local') {
            return self::switchToLocal($current, $expected, $body);
        }
        if (array_key_exists('secret', $body)) {
            throw EditError::invalid('A secret is given only when switching to local.');
        }
        $plan = self::plan($current, $body, true);
        if ($plan['changed'] === false) {
            return self::read((string) $badgeId) + ['changed' => false];
        }
        if (!$plan['ready']) {
            throw EditError::conflict('linked_key_incompatible: ' . implode(', ', $plan['blocked']) . '. Preview the switch to see each connector.');
        }
        $bind = $plan['bind_target'];
        $db = ApiBadgeDAO::nativeConnection();
        $result = ApiBadge::sharedKeys()->bind($db, $plan['to']['key_id'], $bind['provider'], $bind['kind'], $bind['endpoint'],
            ApiBadgeDAO::bindWrite($db, $badgeId, $expected, $plan['to']['key_id'], $bind['provider']));

        return match (true) {
            $result['outcome'] === 'bound' && $result['id'] === $badgeId => self::read((string) $badgeId) + ['changed' => true],
            $result['outcome'] === 'conflict' => throw EditError::conflict('stale_revision: the API key changed. Reload it before saving.'),
            in_array($result['outcome'], ['missing', 'revoked'], true)
                => throw EditError::conflict('key_unavailable: the global key is ' . $result['outcome'] . '. Nothing was saved.'),
            in_array($result['outcome'], self::INCOMPATIBLE, true)
                => throw EditError::conflict('linked_key_incompatible: ' . $result['outcome'] . '. Nothing was saved.'),
            $result['outcome'] === 'not_prepared'
                => throw EditError::unavailable('global_not_prepared: this CHIM database is not enrolled with DwemerDistro. Nothing was saved.'),
            $result['outcome'] === 'unavailable'
                => throw EditError::unavailable('global_unavailable: the global key store cannot be used now. Nothing was saved.'),
            // Core refuses before running the write when the connection is already in a transaction.
            $result['outcome'] === 'transaction_open'
                => throw EditError::unavailable('global_unavailable: Core refused the link on an open transaction. Nothing was saved.'),
            default => throw new ApiKeyOutcomeUnknown(),
        };
    }

    /**
     * Locks the badges a connector write affects, in its transaction and before the row is written.
     *
     * Their revisions are raised, so a concurrent guarded switch either fails
     * its revision check or committed first and is checked by
     * checkConnectorWrite(). Taking these row locks before the connector's
     * foreign key check keeps two connector writes from deadlocking.
     *
     * @param list<mixed> $badgeIds
     * @return array<int, array<string, mixed>>
     */
    public static function lockConnectorBadges(Connection $connection, array $badgeIds): array
    {
        $sources = ApiBadgeDAO::lockForConnectorChange($connection, array_values(array_filter($badgeIds, 'is_int')));
        foreach ($sources as $source) {
            if ($source['revision'] >= ApiBadgeDAO::MAX_REVISION) {
                throw EditError::conflict('revision_exhausted: an API key used by this connector cannot change again.');
            }
        }

        return $sources;
    }

    /**
     * Checks a connector write inside its transaction, after the row is flushed and before it commits.
     *
     * A connector that now uses a linked badge must allow that key's provider
     * at its exact origin. $sources are the badges lockConnectorBadges() locked;
     * $catalog is the global key metadata read before the transaction (null when
     * no linked badge was expected).
     *
     * @param array<int, array<string, mixed>> $sources
     * @param list<array{key_id: string, provider: string, label: string, origin: string}>|null $catalog
     */
    public static function checkConnectorWrite(Connection $connection, string $type, int $connectorId, array $sources, ?array $catalog): void
    {
        $model = $type === 'llm' ? 'model' : 'NULL AS model';
        $row = $connection->fetchAssociative("SELECT driver, url, {$model}, api_badge_id FROM core_{$type}_connector WHERE id = ?", [$connectorId]);
        $newBadgeId = $row === false || $row['api_badge_id'] === null ? null : (int) $row['api_badge_id'];
        if ($newBadgeId !== null && !isset($sources[$newBadgeId])) {
            $sources += self::lockConnectorBadges($connection, [$newBadgeId]);
        }
        $source = $newBadgeId === null ? null : ($sources[$newBadgeId] ?? null);
        if ($source === null || $source['shared_key_id'] === null) {
            return;
        }
        if ($catalog === null) {
            throw EditError::conflict('stale_revision: the API key was linked to a global key meanwhile. Reload before saving.');
        }
        $reason = self::incompatibility(ApiKeyPolicy::connectorUse($type, $row), self::catalogKey($catalog, $source['shared_key_id'], $source['shared_provider']));
        if ($reason !== null) {
            throw EditError::conflict("linked_key_incompatible: {$reason}. The connector's API key is linked to a global key this driver and URL cannot use.");
        }
    }

    /**
     * Returns the global key metadata a connector write needs before its transaction, or null when no badge is linked.
     *
     * @param list<?int> $badgeIds
     * @return list<array{key_id: string, provider: string, label: string, origin: string}>|null
     */
    public static function catalogForConnectorWrite(array $badgeIds): ?array
    {
        foreach (array_filter($badgeIds, 'is_int') as $badgeId) {
            if ((ApiBadgeDAO::source($badgeId)['shared_key_id'] ?? null) !== null) {
                try {
                    return ApiBadge::catalog();
                } catch (SharedKeyUnavailableException) {
                    throw EditError::unavailable('global_unavailable: the connector uses a linked global key whose metadata cannot be read now. Nothing was saved.');
                }
            }
        }

        return null;
    }

    /**
     * Refuses deleting a badge that connectors use; the RESTRICT foreign keys enforce the same under races.
     */
    public static function checkDelete(Connection $connection, int $badgeId): void
    {
        $lock = $connection->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform ? ' FOR UPDATE' : '';
        if ($connection->fetchOne('SELECT id FROM core_api_badge WHERE id = ?' . $lock, [$badgeId]) === false) {
            throw EditError::notFound('API key no longer exists.');
        }
        $users = [];
        foreach (['llm', 'tts', 'stt', 'itt'] as $type) {
            foreach ($connection->fetchFirstColumn("SELECT id FROM core_{$type}_connector WHERE api_badge_id = ? ORDER BY id LIMIT 5", [$badgeId]) as $id) {
                $users[] = strtoupper($type) . " connector #{$id}";
            }
        }
        if ($users !== []) {
            throw EditError::conflict('in_use: the API key is used by ' . implode(', ', $users) . '. Choose another key for them first.');
        }
    }

    /**
     * Switches a linked badge back to its local value, refusing a blank one.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $body
     * @return array{badge: array<string, mixed>, changed: bool}
     */
    private static function switchToLocal(array $current, int $expected, array $body): array
    {
        if (array_key_exists('key_id', $body) || array_key_exists('use', $body)) {
            throw EditError::invalid('A switch to local takes only source, expected_revision and an optional secret.');
        }
        $secret = ($body['secret'] ?? null) === null ? null : self::secret($body['secret']);
        if ($current['shared_key_id'] === null) {
            if ($secret !== null) {
                throw EditError::invalid('The API key is already local; replace its value with PATCH.');
            }
            return self::read((string) $current['id']) + ['changed' => false];
        }
        if ($secret === null && !$current['local_configured']) {
            throw EditError::conflict('local_value_missing: this API key has no local value. Give a secret with the switch.');
        }
        if (!ApiBadgeDAO::unlink($current['id'], $expected, $secret)) {
            self::checkRevision(self::summary($current['id']), $expected);
            throw EditError::conflict('stale_revision: the API key changed. Reload it before saving.');
        }

        return self::read((string) $current['id']) + ['changed' => true];
    }

    /**
     * Builds a source switch plan from saved connectors and the global key metadata; never writes.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function plan(array $current, array $body, bool $forWrite): array
    {
        $from = ['source' => $current['shared_key_id'] === null ? 'local' : 'global', 'key_id' => $current['shared_key_id']];
        $plan = ['badge_id' => $current['id'], 'revision' => $current['revision'], 'from' => $from];
        if (($body['source'] ?? null) === 'local') {
            if (array_key_exists('key_id', $body) || array_key_exists('use', $body)) {
                throw EditError::invalid('A switch to local takes no key_id or use.');
            }
            $ready = $current['shared_key_id'] === null || $current['local_configured'];
            // A local value has no provider or origin policy, so every connector can use it; Core is not asked.
            $connectors = [];
            foreach (ApiBadgeDAO::connectorsUsing($current['id']) as $connector) {
                $use = ApiKeyPolicy::connectorUse($connector['type'], $connector);
                $connectors[] = ['type' => $connector['type'], 'id' => $connector['id'], 'label' => $connector['label'],
                    'driver' => $use['driver'], 'origin' => $use['origin'], 'providers' => $use['providers'],
                    'compatible' => true, 'reason' => null];
            }

            return $plan + ['to' => ['source' => 'local', 'local_configured' => $current['local_configured']],
                'changed' => $current['shared_key_id'] !== null, 'connectors' => $connectors, 'bind' => null,
                'ready' => $ready, 'blocked' => $ready ? [] : ['local_value_missing']];
        }
        if (($body['source'] ?? null) !== 'global') {
            throw EditError::invalid('source must be "local" or "global".');
        }
        if (!is_string($body['key_id'] ?? null) || preg_match(self::UUID, $body['key_id']) !== 1) {
            throw EditError::invalid('key_id must be a global key UUID in lower case.');
        }
        $keyId = $body['key_id'];
        try {
            $key = null;
            foreach (ApiBadge::catalog() as $listed) {
                $key = $listed['key_id'] === $keyId ? $listed : $key;
            }
        } catch (SharedKeyUnavailableException) {
            throw EditError::unavailable('global_unavailable: the global key store cannot be used now. Nothing was saved.');
        }
        if ($key === null) {
            throw EditError::notFound('key_not_listed: no active global key has this ID.');
        }
        $plan['to'] = ['source' => 'global', 'key_id' => $key['key_id'], 'provider' => $key['provider'], 'label' => $key['label'], 'origin' => $key['origin']];
        $plan['changed'] = $current['shared_key_id'] !== $key['key_id'];

        $connectors = [];
        $uses = [];
        $blocked = [];
        foreach (ApiBadgeDAO::connectorsUsing($current['id']) as $connector) {
            $use = ApiKeyPolicy::connectorUse($connector['type'], $connector);
            $reason = self::incompatibility($use, $key);
            $connectors[] = ['type' => $connector['type'], 'id' => $connector['id'], 'label' => $connector['label'],
                'driver' => $use['driver'], 'origin' => $use['origin'], 'providers' => $use['providers'],
                'compatible' => $reason === null, 'reason' => $reason];
            if ($reason !== null) {
                $blocked[] = $reason;
            }
            $uses[] = $use;
        }
        if ($uses === []) {
            $uses[] = self::explicitUse($body['use'] ?? null, $key);
        } elseif (array_key_exists('use', $body)) {
            throw EditError::invalid('use is given only for an API key that no connector uses.');
        }
        if (count(array_unique(array_intersect(array_column($uses, 'kind'), self::STORED_KINDS))) > 1) {
            $blocked[] = 'kinds_conflict';
        }
        $target = self::bindTarget($uses, $key);
        $plan += ['connectors' => $connectors,
            'bind' => ['kind' => $target['kind'], 'driver' => $target['driver'], 'provider' => $key['provider'], 'origin' => $target['origin']],
            'ready' => $blocked === [] && $target['reason'] === null,
            'blocked' => array_values(array_unique($target['reason'] === null ? $blocked : [...$blocked, $target['reason']]))];
        if ($forWrite) {
            $plan['bind_target'] = ['kind' => $target['kind'], 'provider' => $key['provider'], 'endpoint' => $target['endpoint']];
        }

        return $plan;
    }

    /**
     * Checks the explicit {"kind", "driver"} of an API key no connector uses yet, against the policy.
     *
     * The key is bound at its own origin; when a connector later uses the badge, its write is checked.
     *
     * @param array{key_id: string, provider: string, label: string, origin: string} $key
     * @return array{kind: string, driver: string, endpoint: string, origin: ?string, providers: list<string>}
     */
    private static function explicitUse(mixed $use, array $key): array
    {
        $names = is_array($use) ? array_keys($use) : [];
        sort($names);
        if (!is_array($use) || array_is_list($use) || $names !== ['driver', 'kind']
            || !in_array($use['kind'], ApiKeyPolicy::KINDS, true) || !is_string($use['driver'])) {
            throw EditError::invalid('An API key no connector uses needs use: {"kind": llm|tts|stt|itt, "driver": a connector driver}.');
        }

        return ['kind' => $use['kind'], 'driver' => $use['driver'], 'endpoint' => $key['origin'],
            'origin' => ApiKeyPolicy::origin($key['origin']), 'providers' => ApiKeyPolicy::providers($use['kind'], $use['driver'])];
    }

    /**
     * Picks the connector use Core binds for: one Core checks by stored kind when present, otherwise the first.
     *
     * @param list<array{kind: string, driver: string, endpoint: string, origin: ?string, providers: list<string>}> $uses
     * @param array{key_id: string, provider: string, label: string, origin: string} $key
     * @return array{kind: string, driver: string, endpoint: string, origin: ?string, reason: ?string}
     */
    private static function bindTarget(array $uses, array $key): array
    {
        $chosen = $uses[0];
        foreach ($uses as $use) {
            if (in_array($use['kind'], self::STORED_KINDS, true)) {
                $chosen = $use;
                break;
            }
        }

        return ['kind' => $chosen['kind'], 'driver' => $chosen['driver'], 'endpoint' => $chosen['endpoint'],
            'origin' => $chosen['origin'], 'reason' => self::incompatibility($chosen, $key)];
    }

    /**
     * Returns why a connector use cannot take this global key, or null when policy and origin allow it.
     *
     * @param array{kind: string, driver: string, endpoint: string, origin: ?string, providers: list<string>} $use
     * @param array{key_id: string, provider: string, label: string, origin: string}|null $key
     */
    private static function incompatibility(array $use, ?array $key): ?string
    {
        return match (true) {
            $key === null => 'key_not_listed',
            $use['providers'] === [] => 'driver_unsupported',
            !in_array($key['provider'], $use['providers'], true) => 'provider_not_allowed',
            $use['origin'] === null => 'endpoint_invalid',
            $use['origin'] !== ApiKeyPolicy::origin($key['origin']) => 'origin_mismatch',
            default => null,
        };
    }

    /**
     * Describes one badge for clients: identity, revision, source, local presence, link status and usage.
     *
     * @param array{id: int, label: string, local_configured: bool, shared_key_id: ?string, shared_provider: ?string, revision: int} $badge
     * @param list<array<string, mixed>> $connectors
     * @param list<array{key_id: string, provider: string, label: string, origin: string}>|null $catalog
     * @return array<string, mixed>
     */
    private static function badgeView(array $badge, array $connectors, ?string $state, ?array $catalog): array
    {
        $global = null;
        if ($badge['shared_key_id'] !== null) {
            $key = $catalog === null ? null : self::catalogKey($catalog, $badge['shared_key_id'], $badge['shared_provider']);
            $status = $catalog === null ? 'unavailable' : ($key === null ? 'not_listed' : 'active');
            $global = ['key_id' => $badge['shared_key_id'], 'provider' => $badge['shared_provider'], 'status' => $status,
                'store' => $state, 'label' => $key['label'] ?? null, 'origin' => $key['origin'] ?? null];
        }
        $used = [];
        foreach ($connectors as $connector) {
            if ($connector['api_badge_id'] !== $badge['id']) {
                continue;
            }
            $use = ApiKeyPolicy::connectorUse($connector['type'], $connector);
            $used[] = ['type' => $connector['type'], 'id' => $connector['id'], 'label' => $connector['label'], 'driver' => $use['driver'],
                'origin' => $use['origin'], 'providers' => $use['providers'],
                'references' => ApiBadgeDAO::connectorReferences($connector['type'], $connector['id'])];
        }

        return ['id' => $badge['id'], 'label' => $badge['label'], 'revision' => $badge['revision'],
            'source' => $badge['shared_key_id'] === null ? 'local' : 'global', 'local_configured' => $badge['local_configured'],
            'global' => $global, 'connectors' => $used];
    }

    /**
     * Reads the global key store state and catalog; the catalog is null when the store cannot be used.
     *
     * @return array{0: string, 1: list<array{key_id: string, provider: string, label: string, origin: string}>|null}
     */
    private static function globalCatalog(): array
    {
        $store = ApiBadge::sharedKeys();
        $state = $store->state();
        if ($state !== SharedKeyStore::AVAILABLE) {
            return [$state, null];
        }
        try {
            return [$state, ApiBadge::catalog()];
        } catch (SharedKeyUnavailableException) {
            return ['unavailable', null];
        }
    }

    /**
     * Finds an active global key by ID and provider in the catalog.
     *
     * @param list<array{key_id: string, provider: string, label: string, origin: string}> $catalog
     * @return array{key_id: string, provider: string, label: string, origin: string}|null
     */
    private static function catalogKey(array $catalog, string $keyId, ?string $provider): ?array
    {
        foreach ($catalog as $key) {
            if ($key['key_id'] === $keyId && $key['provider'] === $provider) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Reads a badge summary or answers 404.
     *
     * @return array{id: int, label: string, local_configured: bool, shared_key_id: ?string, shared_provider: ?string, revision: int}
     */
    private static function summary(int $id): array
    {
        return ApiBadgeDAO::summaries($id)[0] ?? throw EditError::notFound('API key not found.');
    }

    /**
     * Answers 409 when the revision the client read is no longer the stored one, or can no longer grow.
     *
     * @param array{revision: int} $current
     */
    private static function checkRevision(array $current, int $expected): void
    {
        if ($current['revision'] !== $expected) {
            throw EditError::conflict('stale_revision: the API key changed. Reload it before saving.');
        }
        if ($current['revision'] >= ApiBadgeDAO::MAX_REVISION) {
            throw EditError::conflict('revision_exhausted: this API key cannot change again.');
        }
    }

    /**
     * Parses a canonical positive badge ID from the path.
     */
    private static function badgeId(string $id): int
    {
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $id) !== 1 || (int) $id > 2147483647) {
            throw EditError::invalid('An API key is addressed by its positive integer ID.');
        }

        return (int) $id;
    }

    /**
     * Checks an integer revision; floats and numeric strings are refused.
     */
    private static function revision(mixed $value): int
    {
        if (!is_int($value) || $value < 0) {
            throw EditError::invalid('expected_revision must be the non-negative integer revision the API key was read at.');
        }

        return $value;
    }

    /**
     * Checks a label: 1 to LABEL_MAX characters of UTF-8 text without control characters, not blank.
     */
    private static function label(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || trim($value) === ''
            || mb_strlen($value) > self::LABEL_MAX || preg_match('/\p{Cc}/u', $value) === 1) {
            throw EditError::invalid('label must be text of at most ' . self::LABEL_MAX . ' characters without control characters.');
        }

        return $value;
    }

    /**
     * Checks a secret: 1 to SECRET_MAX printable ASCII characters without spaces; it is never echoed.
     */
    private static function secret(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[\x21-\x7E]{1,' . self::SECRET_MAX . '}\z/', $value) !== 1) {
            throw EditError::invalid('secret must be 1 to ' . self::SECRET_MAX . ' printable ASCII characters without spaces.');
        }

        return $value;
    }

    /**
     * Refuses unknown or missing body keys.
     *
     * @param array<string, mixed> $body
     * @param list<string> $allowed
     * @param list<string> $required
     */
    private static function onlyKeys(array $body, array $allowed, array $required): void
    {
        $unknown = array_diff(array_map('strval', array_keys($body)), $allowed);
        $missing = array_diff($required, array_keys($body));
        if ($unknown !== [] || $missing !== []) {
            throw EditError::invalid('The body takes ' . implode(', ', $allowed) . ' (required: ' . implode(', ', $required) . ').');
        }
    }
}
