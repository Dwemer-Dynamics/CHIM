<?php

/**
 * NPC biographies a plugin ships in its manifest's "content.bios" file.
 *
 * The file is {"npcs": [{"plugin", "formid", "core", "npc_static_bio", "personality", "occupation", "appearance",
 * "speechstyle"}, ...]}: one entry per base NPC record, named by its plugin and local FormID, with any of the
 * profile fields. Nothing is ever written into an NPC profile. While the plugin is enabled, the compiled
 * registry carries the entries and the prompt reads them as a fallback for the profile fields the NPC leaves
 * empty (Npc::getProfileTexts()). The profile editor, imports and exports never see them, so a user's own text
 * always wins and disabling the plugin takes the text away again.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Core\Entities\System\NpcActor;

final class PluginBioPack
{
    // Pack field (the NPC profile column) => key of the same text in Npc::getProfileTexts().
    public const FIELDS = [
        'core' => 'short_description',
        'npc_static_bio' => 'bio',
        'personality' => 'personality',
        'occupation' => 'occupation',
        'appearance' => 'appearance',
        'speechstyle' => 'speech_style',
    ];
    public const MAX_NPCS = 2000;
    public const MAX_FIELD_LENGTH = 8000;

    /**
     * Reads and checks a bios file, returning its entries by NPC key with the prompt keys filled.
     *
     * Every broken entry is described in $problems, so the manifest is refused instead of an entry silently
     * dropping out. Two entries for the same NPC are a problem as well.
     *
     * @param list<string> $problems
     * @return array<string, array<string, string>> NPC key (see key()) => prompt key => text.
     */
    public static function read(string $file, string $where, array &$problems): array
    {
        $data = json_decode((string) @file_get_contents($file), true, 16);
        $npcs = is_array($data) ? ($data['npcs'] ?? null) : null;
        if (!is_array($npcs) || !array_is_list($npcs) || count($npcs) > self::MAX_NPCS) {
            $problems[] = "{$where} must hold {\"npcs\": [...]} with at most " . self::MAX_NPCS . ' entries.';
            return [];
        }
        $bios = [];
        foreach ($npcs as $index => $npc) {
            $entry = "{$where} entry {$index}";
            if (!is_array($npc) || array_is_list($npc)) {
                $problems[] = "{$entry} must be an object.";
                continue;
            }
            $unknown = array_diff(array_keys($npc), ['plugin', 'formid', ...array_keys(self::FIELDS)]);
            if ($unknown !== []) {
                $problems[] = "{$entry} has unknown fields: " . implode(', ', $unknown) . '.';
                continue;
            }
            $key = self::key($npc['plugin'] ?? null, $npc['formid'] ?? null);
            if ($key === null) {
                $problems[] = "{$entry} needs \"plugin\" (an .esm, .esp or .esl file name) and \"formid\" (the local FormID, such as 0001A694).";
                continue;
            }
            if (isset($bios[$key])) {
                $problems[] = "{$entry} repeats an NPC listed before it.";
                continue;
            }
            $fields = [];
            foreach (self::FIELDS as $field => $promptKey) {
                $text = $npc[$field] ?? null;
                if ($text === null) {
                    continue;
                }
                if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > self::MAX_FIELD_LENGTH) {
                    $problems[] = "{$entry} \"{$field}\" must be text of at most " . self::MAX_FIELD_LENGTH . ' characters.';
                    continue 2;
                }
                if (trim($text) !== '') {
                    $fields[$promptKey] = trim($text);
                }
            }
            if ($fields === []) {
                $problems[] = "{$entry} has no profile text.";
                continue;
            }
            $bios[$key] = $fields;
        }

        return $bios;
    }

    /**
     * Returns the lookup key of a base NPC record, "<plugin in lowercase>|<eight-digit FormID>", or null when invalid.
     *
     * The FormID may have fewer than eight digits or a 0x prefix, but must be local to the plugin (start with 00
     * once padded), as the game reports base records.
     */
    public static function key(mixed $plugin, mixed $formId): ?string
    {
        if (!is_string($plugin) || !is_string($formId)) {
            return null;
        }
        $plugin = mb_strtolower(trim($plugin));
        $formId = strtoupper(trim($formId));
        if (str_starts_with($formId, '0X')) {
            $formId = substr($formId, 2);
        }
        if (preg_match('/\A[^\x00-\x1F\/\\\\:|]{1,250}\.(?:esm|esp|esl)\z/u', $plugin) !== 1 || preg_match('/\A[0-9A-F]{1,8}\z/', $formId) !== 1) {
            return null;
        }
        $formId = str_pad($formId, 8, '0', STR_PAD_LEFT);
        if (!str_starts_with($formId, '00') || $formId === '00000000') {
            return null;
        }

        return $plugin . '|' . $formId;
    }

    /**
     * Fills the empty texts of a prompt profile from the enabled plugins' biographies of the NPC's base record.
     *
     * $actors are the NPC's actor links. An actor created while the game runs has no base of its own, so its template record is matched instead,
     * as biography templates do. The first link with a biography decides. Only the keys $texts holds are
     * filled, and a text the profile already has is kept.
     *
     * @param array<string, string|null> $texts Npc::getProfileTexts() values.
     * @param list<NpcActor> $actors
     * @return array<string, string|null>
     */
    public static function fill(array $texts, array $actors, PluginHost $host): array
    {
        foreach ($actors as $actor) {
            $runtime = $actor->getPlugin() === NpcActor::RUNTIME_PLUGIN;
            $key = self::key(
                $runtime ? $actor->getTemplatePlugin() : $actor->getBasePlugin(),
                $runtime ? $actor->getTemplateFormid() : $actor->getBaseFormid()
            );
            $bio = $key === null ? [] : $host->npcBio($key);
            if ($bio === []) {
                continue;
            }
            foreach ($bio as $promptKey => $text) {
                if (array_key_exists($promptKey, $texts) && trim((string) $texts[$promptKey]) === '') {
                    $texts[$promptKey] = $text;
                }
            }
            break;
        }

        return $texts;
    }
}
