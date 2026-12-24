<?php

/**
 * core()->npcEditor(): changes an NPC's name, voice, profile, profile lock, favourite flag and AI switch.
 *
 * Name, voice, profile and lock are saved through the NPC editor's own save, so plugins listening to npc.saved hear
 * it. The favourite flag and the AI switch use the same calls as the NPC list. Every value goes back when the plugin
 * is uninstalled, unless the user or another plugin changed it since.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\NpcFavoriteDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\PluginManager\PluginChanges;
use InvalidArgumentException;

final class NpcEditor
{
    // What update() reports.
    public const CHANGED = 'changed';
    public const UNCHANGED = 'unchanged';
    public const NOT_FOUND = 'not_found';

    // The fields saved through the NPC editor, by the names update() takes, and the NPC column each one is.
    private const EDITOR_FIELDS = ['name' => 'canonical_name', 'voice' => 'voiceid', 'profile' => 'profile_id', 'profileLocked' => 'lock_profile'];
    private const FIELDS = ['name', 'voice', 'profile', 'profileLocked', 'favorite', 'active'];
    private const MAX_NAME_LENGTH = 100;
    private const MAX_VOICE_LENGTH = 200;
    private const MAX_REASON_LENGTH = 200;
    // core_plugin_change.kind of an NPC field change; the target is "<character id>.<field>".
    private const CHANGE_KIND = 'npc';

    /**
     * Keeps the plugin the changes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Writes the given fields of one NPC and says what happened.
     *
     * $fields may hold: name (1 to 100 characters), voice (a voice id of at most 200 characters, '' for none),
     * profile (a profile id, or null for none; NPC Defaults cannot be assigned), profileLocked, favorite and active
     * (true or false). Fields left out keep their value. status is changed, unchanged or not_found; fields lists the
     * fields that changed. A manual deactivation blocks plugin activation.
     *
     * @param array<string, mixed> $fields
     * @return array{status: string, fields: list<string>}
     * @throws InvalidArgumentException When a field is unknown or its value is not acceptable, or the reason is empty
     *         or too long.
     */
    public function update(int $characterId, array $fields, string $reason): array
    {
        $fields = self::checkedFields($fields);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Give a reason of 1 to ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        Database::boot();
        $current = $characterId < 1 ? null : self::currentValues($characterId);
        if ($current === null) {
            return ['status' => self::NOT_FOUND, 'fields' => []];
        }
        $changed = [];
        foreach ($fields as $field => $value) {
            if ($current[$field] === $value || !self::write($this->pluginId, $characterId, $field, $value)) {
                continue;
            }
            $changed[] = $field;
            PluginChanges::record($this->pluginId, self::CHANGE_KIND, $characterId . '.' . $field, $current[$field], $value);
        }
        if ($changed === []) {
            return ['status' => self::UNCHANGED, 'fields' => []];
        }
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "NPC {$characterId} changed (" . implode(', ', $changed) . "): {$reason}");

        return ['status' => self::CHANGED, 'fields' => $changed];
    }

    /**
     * Puts back the NPC fields a plugin changed, each that still holds the plugin's value, and forgets the changes.
     *
     * Restoring the AI switch respects a player's manual deactivation.
     *
     * @internal Run by PluginManager::uninstall().
     */
    public static function undoAll(string $pluginId): void
    {
        PluginChanges::undoAll($pluginId, self::CHANGE_KIND,
            static function (string $target): mixed {
                [$characterId, $field] = explode('.', $target, 2);
                $current = self::currentValues((int) $characterId) ?? throw new InvalidArgumentException('the NPC no longer exists');

                return $current[$field];
            },
            static function (string $target, mixed $value) use ($pluginId): void {
                [$characterId, $field] = explode('.', $target, 2);
                if (!self::write($pluginId, (int) $characterId, $field, $value)) {
                    throw new InvalidArgumentException('the player deactivated this NPC');
                }
            });
    }

    /**
     * Checks the field names and values and returns them as update() compares and writes them.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function checkedFields(array $fields): array
    {
        if ($fields === [] || array_diff(array_keys($fields), self::FIELDS) !== []) {
            throw new InvalidArgumentException('update() takes one or more of the fields ' . implode(', ', self::FIELDS) . '.');
        }
        foreach ($fields as $field => $value) {
            $fields[$field] = match ($field) {
                'name' => is_string($value) && self::isLine(trim($value), 1, self::MAX_NAME_LENGTH)
                    ? trim($value) : throw new InvalidArgumentException('name is one line of 1 to ' . self::MAX_NAME_LENGTH . ' characters.'),
                'voice' => is_string($value) && self::isLine(trim($value), 0, self::MAX_VOICE_LENGTH)
                    ? trim($value) : throw new InvalidArgumentException('voice is one line of at most ' . self::MAX_VOICE_LENGTH . ' characters.'),
                'profile' => $value === null || (is_int($value) && $value > 0)
                    ? $value : throw new InvalidArgumentException('profile is a profile id, or null for none.'),
                default => is_bool($value) ? $value : throw new InvalidArgumentException("{$field} is true or false."),
            };
        }

        return $fields;
    }

    /**
     * Tells whether a text is valid UTF-8 on one line, with a length in the given range.
     */
    private static function isLine(string $text, int $min, int $max): bool
    {
        return mb_check_encoding($text, 'UTF-8') && preg_match('/\p{Cc}/u', $text) !== 1 && mb_strlen($text) >= $min && mb_strlen($text) <= $max;
    }

    /**
     * Returns every field of one NPC as update() takes it, or null when no NPC has this character id.
     *
     * @return array<string, mixed>|null
     */
    private static function currentValues(int $characterId): ?array
    {
        $row = Database::getEntityManager()->getConnection()->fetchAssociative(
            'SELECT canonical_name, voiceid, profile_id, lock_profile, npc_favorite, metadata FROM core_npc WHERE character_id = ?',
            [$characterId]
        );
        if ($row === false) {
            return null;
        }
        $metadata = is_string($row['metadata']) ? json_decode($row['metadata'], true) : null;

        return [
            'name' => (string) $row['canonical_name'],
            'voice' => (string) ($row['voiceid'] ?? ''),
            'profile' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
            'profileLocked' => (int) $row['lock_profile'] !== 0,
            'favorite' => (int) $row['npc_favorite'] !== 0,
            'active' => is_array($metadata) && ($metadata['active'] ?? null) === true,
        ];
    }

    /**
     * Writes one field and returns false if the player's AI choice prevented the change.
     *
     * @throws InvalidArgumentException When the editor refuses the value, such as a profile that does not exist.
     */
    private static function write(string $pluginId, int $characterId, string $field, mixed $value): bool
    {
        try {
            if ($field === 'favorite') {
                NpcFavoriteDAO::set($characterId, $value, !$value);
            } elseif ($field === 'active') {
                return Npc::activate($characterId, 'plugin', $value)['active'] === $value;
            } else {
                if ($field === 'profile' && $value !== null) {
                    $role = Database::getEntityManager()->getConnection()->fetchOne('SELECT settings_role FROM core_profiles WHERE id = ?', [$value]);
                    if ($role === false || $role !== null) {
                        throw new InvalidArgumentException("Profile {$value} does not exist or is NPC Defaults, which cannot be assigned.");
                    }
                }
                $column = self::EDITOR_FIELDS[$field];
                $stored = match ($field) {
                    'voice' => $value === '' ? null : $value,
                    'profileLocked' => $value ? 1 : 0,
                    default => $value,
                };
                $editor = EntityEditor::createDefault();
                CoreEvents::writtenBy($pluginId, static fn (): array => $editor->update('npc', [(string) $characterId], [$column => $stored]));
            }
            return true;
        } catch (EditError $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }
    }
}
