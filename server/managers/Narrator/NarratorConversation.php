<?php

/** Stores narrator choices separately from immutable save checkpoints. */

declare(strict_types=1);

namespace Chim\Managers\Narrator;

use Chim\Core\DbManager\Dao\NarratorAuthoredDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Profile;
use Chim\Managers\ConfigManager\ConfigManager;
use InvalidArgumentException;

/** Preferences belong to the playthrough. Dialogue always follows the loaded checkpoint. */
final class NarratorConversation
{
    /** Who makes the chorus's welcome, random, bored and quest comments and reads its books: the lead voice, or the member a decision model picks. */
    public const AUTOMATIC_MODES = ['lead', 'decide'];

    /** Older playthroughs start with no invited narrators or queued edits, and the lead voice makes every automatic comment. */
    public static function read(string $playthrough): array
    {
        $json = Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT narrator_preferences FROM core_playthrough WHERE playthrough_id = ?', [$playthrough]
        );
        return json_decode($json ?: '{}', true, 8, JSON_THROW_ON_ERROR)
            + ['revision' => 0, 'included' => [], 'chance' => 15, 'limit' => 2, 'automatic' => 'lead', 'behavior' => []];
    }

    /** Show where a switch is waiting without exposing the save's checkpoint token. */
    public static function forMenu(array $prefs, ?array $target): array
    {
        $prefs['pending_elsewhere'] = isset($prefs['pending_parent'])
            && $prefs['pending_parent'] !== ($target['parent_token'] ?? null);
        unset($prefs['pending_parent']);
        return $prefs;
    }

    /** Called under the authoring row lock. Reject edits against another save or an out-of-date roster. */
    public static function save(array $input): array
    {
        $id = $input['playthrough_id'];
        $list = NarratorAuthoring::read($id)['body'];
        $prefs = self::read($id);
        if (($input['revision'] ?? null) !== $prefs['revision'] || ($input['target_id'] ?? null) !== $list['target_id']) {
            return ['status' => 409, 'body' => ['error' => 'The save or narrator settings changed. Refresh before editing.']];
        }
        $available = array_column(array_filter($list['items'], static fn ($row) => empty($row['retired'])), 'id');
        $included = $input['included'] ?? null;
        if (!is_array($included) || !array_is_list($included) || count($included) > NarratorAuthoring::MAX_NARRATORS
            || array_filter($included, static fn ($speaker) => !is_string($speaker)) !== []
            || !is_int($input['chance'] ?? null) || $input['chance'] < 0 || $input['chance'] > 100
            || !in_array($input['limit'] ?? null, [1, 2, 3], true)
            || (array_key_exists('automatic', $input) && !in_array($input['automatic'], self::AUTOMATIC_MODES, true))) {
            throw new InvalidArgumentException('Check the participants, chance, reply limit and automatic comments.');
        }
        // A narrator retired since the page read the list just leaves the conversation; it never blocks the save.
        $retired = array_column(array_filter($list['items'], static fn ($row) => !empty($row['retired'])), 'id');
        $included = array_values(array_diff($included, $retired));
        foreach ($included as $speaker) {
            if (!in_array($speaker, $available, true)) {
                throw new InvalidArgumentException('Choose an available narrator.');
            }
        }
        $store = new NarratorAuthoredDAO(Database::getEntityManager()->getConnection(), $id);
        $target = $store->authoringTarget();
        // Consent belongs to this narrator in this playthrough. Never copy it to a new narrator.
        if (array_key_exists('dynamic_profile', $input)) {
            $choice = $input['dynamic_profile'];
            $speaker = $choice['id'] ?? null;
            $fields = $choice['fields'] ?? null;
            if (!in_array($speaker, $available, true) || !is_bool($choice['enabled'] ?? null)
                || !is_array($fields) || !array_is_list($fields) || count($fields) > 3
                || array_filter($fields, static fn ($key) => !is_string($key) || !isset(NarratorDynamicProfile::LIMITS[$key]))
                || count($fields) !== count(array_unique($fields))) {
                throw new InvalidArgumentException('Choose a narrator and valid dynamic profile fields.');
            }
            $prefs['dynamic_profiles'][$speaker] = ['enabled' => $choice['enabled'], 'fields' => $fields];
        }
        if (isset($input['active'])) {
            if (!in_array($input['active'], $available, true)) {
                throw new InvalidArgumentException('Choose an available narrator.');
            }
            $prefs['pending'] = $input['active'];
            // The UI target rotates when a save is reloaded. Match the immutable checkpoint across loads.
            $prefs['pending_parent'] = $target['parent_token'] ?? null;
            $prefs['pending_revision'] = $prefs['revision'] + 1;
            unset($prefs['target']);
        }
        if (isset($input['behavior'])) {
            if (!is_array($input['behavior']) || array_intersect_key($input['behavior'], NarratorCheckpoints::CONTEXT_SETTINGS)) {
                throw new InvalidArgumentException('Check the shared settings.');
            }
            // Keep earlier unsynced fields when a second save changes only one option.
            $prefs['behavior'] = NarratorAuthoring::extraSettings($input['behavior']) + $prefs['behavior'];
            $prefs['behavior_revision'] = $prefs['revision'] + 1;
        }
        $prefs['included'] = array_values(array_unique(array_diff($included, [$prefs['pending'] ?? $list['selected_id']])));
        $prefs['chance'] = $input['chance'];
        $prefs['limit'] = $input['limit'];
        // A page from before the choice sends none and keeps what was saved.
        $prefs['automatic'] = $input['automatic'] ?? $prefs['automatic'];
        ++$prefs['revision'];
        Database::getEntityManager()->getConnection()->update('core_playthrough',
            ['narrator_preferences' => json_encode($prefs, JSON_THROW_ON_ERROR)], ['playthrough_id' => $id]);
        return ['status' => 200, 'body' => ['preferences' => self::forMenu($prefs, $target)]];
    }

    /** Follow only this checkpoint's ancestors, newest first, with one context budget across speakers. */
    public static function history(string $playthrough, string $parent, array $names, ?int $profileId = null): array
    {
        $config = new ConfigManager();
        $metadata = $profileId === null ? null : Profile::findById($profileId)?->getMetadata();
        $events = (int) $config->getForProfile(ConfigManager::CONTEXT_MAX_EVENTS, $metadata);
        $budget = 4 * (int) $config->getForProfile(ConfigManager::CONTEXT_MAX_TOKENS, $metadata);
        $compact = $config->getForProfile(ConfigManager::CONTEXT_HISTORY_MODE, $metadata) === 'compact';
        // Allow intervening edits and selection changes without traversing an entire long-running save.
        $rows = Database::getEntityManager()->getConnection()->fetchAllAssociative(<<<'SQL'
            WITH RECURSIVE branch AS (
                SELECT playthrough_id, parent_token, manifest->'narrators' AS roster, 0 AS depth
                FROM core_narrator_checkpoint WHERE playthrough_id = ? AND token = ?
                UNION ALL
                SELECT c.playthrough_id, c.parent_token, c.manifest->'narrators', b.depth + 1
                FROM branch b JOIN core_narrator_checkpoint c
                    ON c.playthrough_id = b.playthrough_id AND c.token = b.parent_token
                WHERE b.depth < ?
            )
            SELECT t.narrator_id, t.role, t.body
            FROM branch b
            LEFT JOIN branch prev ON prev.depth = b.depth + 1
            CROSS JOIN LATERAL jsonb_each(b.roster) AS n(id, data)
            JOIN core_narrator_transcript t ON t.playthrough_id = b.playthrough_id
                AND t.narrator_id = n.id::uuid AND t.entry_id = (n.data->>'head')::uuid
            WHERE n.id IN (SELECT jsonb_array_elements_text(?::jsonb))
                AND (prev.depth IS NOT NULL OR b.parent_token IS NULL)
                AND n.data->>'head' IS DISTINCT FROM prev.roster->n.id->>'head'
            ORDER BY b.depth LIMIT ?
            SQL, [$playthrough, $parent, 4 * $events + 16, json_encode(array_keys($names)), $events]);
        $history = [];
        foreach ($rows as $row) {
            $name = $names[$row['narrator_id']];
            $label = $row['role'] === 'player' ? 'Player to ' . $name : $name;
            $line = $compact ? $label . ': ' . $row['body']
                : ['role' => $row['role'], 'speaker' => $label, 'body' => $row['body']];
            $budget -= strlen(json_encode($line, JSON_UNESCAPED_UNICODE)) + 1;
            if ($budget < 0 && $history !== []) {
                break;
            }
            $history[] = $line;
        }
        $ordered = array_reverse($history);
        return $compact && $ordered ? [implode("\n", $ordered)] : $ordered;
    }
}
