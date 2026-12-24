<?php

/**
 * core()->npcProfiles(): lists, creates, changes and deletes NPC profiles, the sets of connectors NPCs pick.
 *
 * Every call goes through the edit API's profile entity, with the same checks as the Profiles page. NPC Defaults is
 * never listed or changed here; its settings change through config()->setFor(). A profile's settings change through
 * config()->setFor() too, so metadata is not written here. Changed columns go back when the plugin is uninstalled,
 * unless someone changed them since; profiles the plugin created or deleted stay as they are.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\PluginChanges;
use InvalidArgumentException;

final class NpcProfiles
{
    private const ENTITY = 'profile';
    // Columns a plugin may not write: the key, and the settings this class leaves to config()->setFor().
    private const REFUSED = ['id', 'metadata'];
    private const MAX_REASON_LENGTH = 200;
    // core_plugin_change.kind of a profile column change; the target is "<profile id>.<column>".
    private const CHANGE_KIND = 'npc_profile';

    /**
     * Keeps the plugin the changes are made for.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly string $pluginId)
    {
    }

    /**
     * Returns the NPC profiles as the Profiles page lists them, without NPC Defaults.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return self::editor()->list(self::ENTITY, ['limit' => 500])['items'];
    }

    /**
     * Returns one NPC profile, or null when there is none with this id.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $profileId): ?array
    {
        try {
            return self::editor()->read(self::ENTITY, [(string) $profileId]);
        } catch (EditError) {
            return null;
        }
    }

    /**
     * Creates an NPC profile from columns such as label, tts_connector_id, itt_connector_id, llm_formatter_id,
     * llm_fallback_id and diary_connector_id, and returns it.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a column or value is refused, or the reason is empty or too long.
     */
    public function create(array $values, string $reason): array
    {
        $profile = $this->editorCall(fn (EntityEditor $editor): array => $editor->create(self::ENTITY, self::checkedValues($values)), $reason);
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Profile {$profile['id']} created: " . trim($reason));

        return $profile;
    }

    /**
     * Changes columns of one NPC profile and returns it; each changed column goes back on uninstall.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the profile, a column or a value is refused, or the reason is empty or too long.
     */
    public function update(int $profileId, array $values, string $reason): array
    {
        $values = self::checkedValues($values);
        $before = $this->get($profileId) ?? throw new InvalidArgumentException("No NPC profile has id {$profileId}.");
        $profile = $this->editorCall(fn (EntityEditor $editor): array => $editor->update(self::ENTITY, [(string) $profileId], $values), $reason);
        foreach (array_keys($values) as $column) {
            if (($before[$column] ?? null) !== ($profile[$column] ?? null)) {
                PluginChanges::record($this->pluginId, self::CHANGE_KIND, $profileId . '.' . $column, $before[$column] ?? null, $profile[$column] ?? null);
            }
        }
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Profile {$profileId} changed (" . implode(', ', array_keys($values)) . '): ' . trim($reason));

        return $profile;
    }

    /**
     * Deletes one NPC profile; NPCs that used it fall back as when the user deletes it.
     *
     * @throws InvalidArgumentException When the profile cannot be deleted, or the reason is empty or too long.
     */
    public function delete(int $profileId, string $reason): void
    {
        $this->editorCall(static fn (EntityEditor $editor): null => $editor->delete(self::ENTITY, [(string) $profileId]), $reason);
        Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, "Profile {$profileId} deleted: " . trim($reason));
    }

    /**
     * Puts back the profile columns a plugin changed, each that still holds the plugin's value, and forgets the changes.
     *
     * @internal Run by PluginManager::uninstall().
     */
    public static function undoAll(string $pluginId): void
    {
        PluginChanges::undoAll($pluginId, self::CHANGE_KIND,
            static function (string $target): mixed {
                [$profileId, $column] = explode('.', $target, 2);

                return self::editor()->read(self::ENTITY, [$profileId])[$column] ?? null;
            },
            static function (string $target, mixed $value): void {
                [$profileId, $column] = explode('.', $target, 2);
                self::editor()->update(self::ENTITY, [$profileId], [$column => $value]);
            });
    }

    /**
     * Refuses the columns this class leaves alone and returns the values unchanged.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function checkedValues(array $values): array
    {
        if ($values === [] || array_is_list($values)) {
            throw new InvalidArgumentException('Give the profile columns as an object of column => value.');
        }
        $refused = array_intersect(array_keys($values), self::REFUSED);
        if ($refused !== []) {
            throw new InvalidArgumentException('Profiles cannot take ' . implode(', ', $refused) . ' here; change settings with config()->setFor().');
        }

        return $values;
    }

    /**
     * Checks the reason, runs one editor call and turns an editor refusal into an InvalidArgumentException.
     *
     * @template T
     * @param callable(EntityEditor): T $call
     * @return T
     */
    private function editorCall(callable $call, string $reason): mixed
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new InvalidArgumentException('Give a reason of 1 to ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        try {
            return $call(self::editor());
        } catch (EditError $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }
    }

    /**
     * Returns the edit API's editor, connecting to the database first.
     */
    private static function editor(): EntityEditor
    {
        Database::boot();

        return EntityEditor::createDefault();
    }
}
