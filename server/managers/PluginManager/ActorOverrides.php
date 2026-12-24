<?php

/**
 * The scoped NPC overrides on in the current load: mute, busy, listen_distance and comment_cooldown.
 *
 * An override is begun by a plugin (game()->beginOverride, sent to the
 * game as plugin.override) or by the game (CHIM_API.BeginOverride and
 * SetMouthBusy, reported on /api/v1/plugins/override). Both are kept here
 * for the load session they were begun in, so a load ends them all. The game
 * also reports a cell change, which ends every override of the session.
 *
 * Core reads them when it picks who speaks: a muted or busy NPC is never
 * picked for an unprompted line, and a muted NPC does not answer the player.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Core\DbManager\Database;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;
use Chim\Lib\Logger;

final class ActorOverrides
{
    public const KEYS = ['mute', 'busy', 'listen_distance', 'comment_cooldown'];
    public const SCOPE_PATTERN = '/\A[A-Za-z0-9_.:-]{1,64}\z/';

    /**
     * Returns the value in its stored form, or throws when the key or value is not allowed.
     *
     * @throws InvalidArgumentException When the key is unknown or the value is out of range.
     */
    public static function checkedValue(string $key, string $value): string
    {
        $value = trim($value);
        $valid = match ($key) {
            'mute', 'busy' => $value === 'true',
            'listen_distance' => ctype_digit($value) && (int) $value >= 64 && (int) $value <= 4096,
            'comment_cooldown' => ctype_digit($value) && (int) $value <= 3600,
            default => false,
        };
        if (!$valid) {
            throw new InvalidArgumentException(in_array($key, self::KEYS, true)
                ? "Override '{$key}' does not accept '{$value}'."
                : 'Override keys are ' . implode(', ', self::KEYS) . '.');
        }

        return $value;
    }

    /**
     * Records an override begun by a plugin or reported by the game, for one load session.
     */
    public static function begin(
        string $playthroughId,
        string $sessionId,
        string $scopeId,
        int $characterId,
        string $key,
        string $value,
        string $source,
        ?string $pluginId = null,
    ): void {
        Database::boot();
        PluginGameDAO::beginOverride(
            $playthroughId, $sessionId, $scopeId, $characterId, $key, self::checkedValue($key, $value), $source, $pluginId,
            new DateTimeImmutable('now', new DateTimeZone('UTC'))
        );
    }

    /**
     * Ends every override of a scope in a load session; returns how many ended.
     */
    public static function end(string $sessionId, string $scopeId): int
    {
        Database::boot();

        return PluginGameDAO::endOverride($sessionId, $scopeId);
    }

    /**
     * Ends every override of a load session, as a cell change does; returns how many ended.
     */
    public static function clear(string $sessionId): int
    {
        Database::boot();

        return PluginGameDAO::clearOverrides($sessionId);
    }

    /**
     * Returns the NPCs among $characterIds that must not be picked to speak now: muted, or busy unless $muteOnly.
     *
     * A failing read only logs and silences nobody, so speech is never lost to a database error here.
     *
     * @param list<int> $characterIds
     * @return list<int>
     */
    public static function silenced(array $characterIds, bool $muteOnly = false): array
    {
        if ($characterIds === []) {
            return [];
        }
        try {
            Database::boot();
            $rows = PluginGameDAO::activeOverrides(array_values(array_unique($characterIds)));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Reading NPC overrides failed: ' . $exception::class);
            return [];
        }
        $silenced = [];
        foreach ($rows as $row) {
            if ($row['override_key'] === 'mute' || (!$muteOnly && $row['override_key'] === 'busy')) {
                $silenced[$row['character_id']] = true;
            }
        }

        return array_keys($silenced);
    }

    /**
     * Returns the newest value of one override key for an NPC in the current load, or null when none is on.
     */
    public static function value(int $characterId, string $key): ?string
    {
        try {
            Database::boot();
            $rows = PluginGameDAO::activeOverrides([$characterId]);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'Plugins', 'Reading NPC overrides failed: ' . $exception::class);
            return null;
        }
        $value = null;
        foreach ($rows as $row) {
            if ($row['override_key'] === $key) {
                $value = $row['value'];
            }
        }

        return $value;
    }
}
