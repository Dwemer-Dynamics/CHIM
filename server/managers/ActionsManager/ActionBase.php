<?php

/**
 * The shipped defaults of the built-in actions, kept in core_action as the source of truth the runtime reads.
 *
 * Each built-in has one row: enabled, label, summary, description, return message, category, confirmation,
 * cooldown, default offer rules and its typed settings (price caps, fees, rosters). sync() writes the rows from
 * the code definitions when they change, compared by a hash per row: on the migration that creates the table,
 * when migrations run and when the worker supervisor starts, never on a request. defaults() reads the rows once
 * per process; before the database is booted, or when the table cannot be read, the code values apply.
 * Executors and resolvers stay in code; only their defaults live here.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionBaseDAO;
use Chim\Lib\Logger;
use Doctrine\DBAL\Connection;
use LogicException;
use Throwable;

final class ActionBase
{
    /** The columns every row holds; the other declared fields of a built-in are its typed settings. */
    private const COLUMNS = ['enabled', 'label', 'summary', 'description', 'return_message', 'category', 'confirmation'];

    /**
     * The stored defaults keyed by action id, read once per process. Null until read.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private static ?array $defaults = null;

    /**
     * Returns the shipped defaults of one built-in from core_action, or null when it has no row or the table
     * cannot be read. Fields are flat: the columns, then each typed setting by its field name, and policy and
     * cooldown_seconds.
     *
     * @return array<string, mixed>|null
     */
    public static function defaults(string $id): ?array
    {
        if (self::$defaults === null) {
            try {
                self::$defaults = ActionBaseDAO::readAll();
            } catch (LogicException) {
                // Not booted yet: nothing is remembered, so a read after boot still sees the rows.
                return null;
            } catch (Throwable $exception) {
                Logger::log(Logger::ERROR, 'ActionBase', 'Shipped action defaults could not be read (' . $exception::class . ').');
                self::$defaults = [];
            }
        }
        $row = self::$defaults[$id] ?? null;

        return $row === null ? null : $row['settings'] + $row;
    }

    /**
     * Forgets the read. Tests call this; a request does not.
     */
    public static function forget(): void
    {
        self::$defaults = null;
    }

    /**
     * Writes the code definitions of every built-in to core_action when they differ from the stored rows.
     * Returns how many rows changed. $connection is the migration's; otherwise the shared one is used.
     */
    public static function sync(?Connection $connection = null): int
    {
        $rows = [];
        foreach (self::shippedIds() as $id) {
            $definition = ActionMetadata::shippedDefinition($id);
            if ($definition === null) {
                continue;
            }
            $row = ['settings' => [], 'confirmation' => null, 'policy' => []];
            foreach ($definition['fields'] as $name => $field) {
                if (in_array($name, self::COLUMNS, true)) {
                    $row[$name] = $field['default'];
                } else {
                    $row['settings'][$name] = $field['default'];
                }
            }
            $row['cooldown_seconds'] = ActionEligibility::shippedCooldown($id);
            ksort($row);
            ksort($row['settings']);
            $row['defaults_hash'] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $rows[$id] = $row;
        }
        $changed = ActionBaseDAO::sync($connection ?? ActionBaseDAO::connection(), $rows);
        self::$defaults = null;

        return $changed;
    }

    /**
     * Runs sync() at a boot and logs its outcome; a failure leaves the stored rows and the code values in place.
     */
    public static function syncAtBoot(string $caller): void
    {
        try {
            $changed = self::sync();
            if ($changed > 0) {
                Logger::log(Logger::INFO, 'ActionBase', "action_defaults_synced caller={$caller} rows={$changed}");
            }
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ActionBase', "action_defaults_sync_failed caller={$caller} (" . $exception::class . ')');
        }
    }

    /**
     * Returns the built-ins in catalog order: the self-managed ones first, then every other.
     *
     * @return list<string>
     */
    public static function shippedIds(): array
    {
        return array_values(array_unique([...ActionMetadata::SELF_MANAGED, ...ActionEligibility::actionIds()]));
    }

    /**
     * Tells whether an action is a built-in: it ships with the server, so it can be reset but never deleted.
     */
    public static function isVanilla(string $id): bool
    {
        return in_array($id, self::shippedIds(), true);
    }
}
