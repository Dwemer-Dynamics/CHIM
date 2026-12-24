<?php

/**
 * core()->profiles(): changes an NPC's profile texts, through the NPC editor's own save, and puts them back on uninstall.
 *
 * Each change is saved like an edit in the NPC editor: the profile from before is kept as a version in that NPC's
 * history, where the user can see and restore it. A locked profile is never changed.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\NpcProfileRevisionDAO;
use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\CoreEvents;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class ProfileWriter
{
    // What update() reports.
    public const CHANGED = 'changed';
    public const UNCHANGED = 'unchanged';
    public const LOCKED = 'locked';
    public const NOT_FOUND = 'not_found';

    // The fields a plugin may write, by the names npcs()->get() uses, and the NPC column each one is.
    public const FIELDS = [
        'bio' => 'npc_static_bio',
        'personality' => 'personality',
        'occupation' => 'occupation',
        'appearance' => 'appearance',
        'speechStyle' => 'speechstyle',
    ];
    private const MAX_TEXT_LENGTH = 4000;
    private const MAX_REASON_LENGTH = 200;
    // core_plugin_change.kind of a profile change.
    private const CHANGE_KIND = 'profile';

    /**
     * Keeps the plugin the changes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Writes the given profile texts of one NPC and says what happened.
     *
     * $fields maps names of FIELDS to their new text; '' empties a field. Fields left out keep their text. status is:
     * - changed: saved; the profile from before is a version in the NPC's history;
     * - unchanged: every text already had that value, so nothing was saved;
     * - locked: the user locked this NPC's profile, so nothing was saved;
     * - not_found: no NPC has this character id.
     *
     * Uninstalling the plugin puts back the profile from before its first change, unless someone changed the profile
     * since. The reason goes to the plugin's log.
     *
     * @param array<string, string> $fields
     * @return array{status: string, fields: list<string>}
     * @throws InvalidArgumentException When a field is unknown, a text is too long, or the reason is empty or too long.
     */
    public function update(int $characterId, array $fields, string $reason): array
    {
        if ($fields === [] || array_diff(array_keys($fields), array_keys(self::FIELDS)) !== []) {
            throw new InvalidArgumentException('update() takes one or more of the fields ' . implode(', ', array_keys(self::FIELDS)) . '.');
        }
        $values = [];
        foreach ($fields as $name => $text) {
            if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_TEXT_LENGTH) {
                throw new InvalidArgumentException("{$name} is a text of at most " . self::MAX_TEXT_LENGTH . ' characters.');
            }
            $values[self::FIELDS[$name]] = trim($text);
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Give a reason of 1 to ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        if ($characterId < 1) {
            return ['status' => self::NOT_FOUND, 'fields' => []];
        }
        Database::boot();
        $editor = EntityEditor::createDefault();
        $connection = Database::getEntityManager()->getConnection();
        try {
            // The lock and the save share the NPC row's write lock, as Hypnosis does, so a lock set meanwhile is kept.
            $status = $connection->transactional(function () use ($connection, $editor, $characterId, $values): string {
                $locked = $connection->fetchOne('SELECT lock_profile FROM core_npc WHERE character_id = ? FOR UPDATE', [$characterId]);
                if ($locked === false) {
                    return self::NOT_FOUND;
                }
                if ((int) $locked !== 0) {
                    return self::LOCKED;
                }
                $before = NpcProfileRevisionDAO::witness($connection, $characterId);
                CoreEvents::writtenBy($this->pluginId, static fn (): array => $editor->update('npc', [(string) $characterId], $values));
                $after = $editor->listNpcProfileRevisions($characterId);
                if ($after['revision'] === $before) {
                    return self::UNCHANGED;
                }
                // The first change keeps the version to restore; every change moves the check that nobody changed it since.
                PluginDataDAO::recordChange($this->pluginId, self::CHANGE_KIND, (string) $characterId,
                    ['revision_id' => $after['revision']],
                    ['last_revision' => $after['revision'], 'last_hash' => $after['profile_hash']],
                    new DateTimeImmutable('now', new DateTimeZone('UTC')));

                return self::CHANGED;
            });
        } catch (EditError $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }
        if ($status === self::CHANGED || $status === self::LOCKED) {
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Profile of {$characterId} " . ($status === self::LOCKED ? 'locked, not changed' : 'changed')
                . ' (' . implode(', ', array_keys($fields)) . "): {$reason}");
        }

        return ['status' => $status, 'fields' => $status === self::CHANGED ? array_keys($fields) : []];
    }

    /**
     * Puts back the profiles a plugin changed, each where nobody changed it since, and forgets the changes.
     *
     * A profile changed since, locked, or whose version the history no longer keeps stays as it is; the log says so.
     *
     * @internal Run by PluginManager::uninstall().
     */
    public static function undoAll(string $pluginId): void
    {
        Database::boot();
        foreach (PluginDataDAO::changes($pluginId, self::CHANGE_KIND) as $change) {
            $characterId = (int) $change['target'];
            $value = $change['value'];
            try {
                EntityEditor::createDefault()->restoreNpcProfile(
                    $characterId, (int) ($value['revision_id'] ?? 0), (int) ($value['last_revision'] ?? 0), (string) ($value['last_hash'] ?? '')
                );
                Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' removed: profile of {$characterId} put back.");
            } catch (Throwable $error) {
                Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' removed: profile of {$characterId} kept as it is ("
                    . $error->getMessage() . ').');
            }
            PluginDataDAO::forgetChange($pluginId, self::CHANGE_KIND, $change['target']);
        }
    }
}
