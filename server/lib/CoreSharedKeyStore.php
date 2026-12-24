<?php

/**
 * Uses the global API keys of DwemerDistro Core through its installed bridge, DistroSharedKeys.
 *
 * The bridge is loaded only from its fixed root-owned path and only when it
 * advertises chim_badge_binding (bindChimBadge, resolveChim and
 * chimKeyCatalog). Without it every global key is unavailable while local
 * badges keep working. Core opens its own metadata connections and reads its
 * own configuration; CHIM hands it nothing but the call arguments.
 */
declare(strict_types=1);

namespace Chim\Lib;

use PDO;
use Throwable;

final class CoreSharedKeyStore implements SharedKeyStore
{
    public const BRIDGE = '/usr/local/lib/dwemerdistro/shared_keys.php';
    public const CAPABILITY = 'chim_badge_binding';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private ?string $state = null;

    /**
     * Loads the bridge once, refusing a file that is missing, not root-owned or writable by others.
     */
    public function state(): string
    {
        if ($this->state !== null) {
            return $this->state;
        }
        if (!class_exists('DistroSharedKeys', false)) {
            $info = @lstat(self::BRIDGE);
            if ($info === false) {
                return $this->state = self::ABSENT;
            }
            if (($info['mode'] & 0170000) !== 0100000 || $info['uid'] !== 0 || ($info['mode'] & 0022) !== 0) {
                return $this->state = self::UNSUPPORTED;
            }
            try {
                require_once self::BRIDGE;
            } catch (Throwable) {
                return $this->state = self::UNSUPPORTED;
            }
        }
        $supported = class_exists('DistroSharedKeys', false) && defined('DistroSharedKeys::CAPABILITIES')
            && is_array(\DistroSharedKeys::CAPABILITIES) && in_array(self::CAPABILITY, \DistroSharedKeys::CAPABILITIES, true);

        return $this->state = $supported ? self::AVAILABLE : self::UNSUPPORTED;
    }

    /**
     * Lists the active global keys, keeping only well-formed metadata rows.
     */
    public function catalog(): array
    {
        $this->requireAvailable();
        try {
            $rows = \DistroSharedKeys::chimKeyCatalog();
        } catch (Throwable) {
            throw new SharedKeyUnavailableException();
        }
        if (!is_array($rows)) {
            throw new SharedKeyUnavailableException();
        }
        $keys = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['key_id'] ?? null) || preg_match(self::UUID, $row['key_id']) !== 1
                || !is_string($row['provider'] ?? null) || !is_string($row['label'] ?? null) || !is_string($row['origin'] ?? null)) {
                throw new SharedKeyUnavailableException();
            }
            $keys[] = ['key_id' => $row['key_id'], 'provider' => $row['provider'], 'label' => $row['label'], 'origin' => $row['origin']];
        }

        return $keys;
    }

    /**
     * Binds through Core; an exception after $write may have run is reported as unknown, never as a refusal.
     */
    public function bind(PDO $db, string $keyId, string $provider, string $kind, string $endpoint, callable $write): array
    {
        if ($this->state() !== self::AVAILABLE) {
            return ['outcome' => 'not_prepared', 'id' => null];
        }
        $called = false;
        $guarded = static function () use ($write, &$called): ?int {
            $called = true;

            return $write();
        };
        try {
            $result = \DistroSharedKeys::bindChimBadge($db, $keyId, $provider, $kind, $endpoint, $guarded);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('CoreSharedKeyStore', 'Binding the shared API key', $exception);
            return ['outcome' => $called ? 'unknown' : 'unavailable', 'id' => null];
        }
        $outcome = is_array($result) && is_string($result['outcome'] ?? null) ? $result['outcome'] : 'unknown';
        $id = is_array($result) && is_int($result['id'] ?? null) ? $result['id'] : null;

        return ['outcome' => $outcome, 'id' => $outcome === 'bound' ? $id : null];
    }

    /**
     * Resolves through Core's CHIM dispatch check; every refusal becomes the same fixed exception.
     */
    public function resolve(string $keyId, string $provider, string $kind, string $endpoint): string
    {
        $this->requireAvailable();
        try {
            $secret = \DistroSharedKeys::resolveChim($keyId, $provider, $kind, $endpoint);
        } catch (Throwable) {
            throw new SharedKeyUnavailableException();
        }
        if (!is_string($secret) || $secret === '') {
            throw new SharedKeyUnavailableException();
        }

        return $secret;
    }

    /**
     * Stops unless the bridge is installed and supports CHIM.
     */
    private function requireAvailable(): void
    {
        if ($this->state() !== self::AVAILABLE) {
            throw new SharedKeyUnavailableException();
        }
    }
}
