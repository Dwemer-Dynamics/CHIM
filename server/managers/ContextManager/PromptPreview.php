<?php

declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\MemoryManager\DialogueIntent;
use Chim\Managers\PromptManager\PromptContextSelection;
use Chim\Managers\PromptManager\PromptManager;
use InvalidArgumentException;

/**
 * Writes the dialogue prompt one NPC would get now, with unsaved Global settings, for the Context settings page.
 *
 * Nothing is written and no model is called. The NPC's stored data (profile, memories, lore, rumors,
 * history) is rendered by the same ContextManager and PromptManager as a reply. What only the game knows at the
 * moment of a line (the people, creatures and items around, the party, the doors, what the NPC sees, its inventory
 * and the offered actions) is taken from the NPC's last real dialogue prompt in the request log, as sent then.
 * Sizes are estimates: characters / 4, as ContextEvent::estimatedTokens() counts the history budget.
 */
final class PromptPreview
{
    public const MAX_BODY_BYTES = 65536;
    private const MAX_SETTINGS = 200;
    private const MAX_CANDIDATES = 12;
    // Only recent dialogue log rows are searched for the candidates, so a long log stays cheap to read.
    private const CANDIDATE_LOG_WINDOW = 5000;
    // Sections the game fills at the moment of a line; the preview copies them from the NPC's last real prompt.
    private const GAME_SECTIONS = [
        'inventory', 'available_actions_list', 'nearby_actors', 'nearby_creatures', 'nearby_items',
        'in_sight', 'adventuring_party', 'points_of_interest',
    ];

    /**
     * Reads and checks the request body: {"character_id": int|null, "settings": {key: {"present": bool, "value"?: any}}}.
     *
     * @return array{character_id: int|null, settings: array<string, array{present: bool, value?: mixed}>}
     * @throws InvalidArgumentException When the body is not that shape.
     */
    public static function readRequest(string $body): array
    {
        $data = json_decode($body, true, 32);
        if (!is_array($data) || array_diff(array_keys($data), ['character_id', 'settings']) !== []) {
            throw new InvalidArgumentException('The preview request is not valid.');
        }
        $characterId = $data['character_id'] ?? null;
        $settings = $data['settings'] ?? [];
        if (($characterId !== null && (!is_int($characterId) || $characterId < 1))
            || !is_array($settings) || count($settings) > self::MAX_SETTINGS || ($settings !== [] && array_is_list($settings))) {
            throw new InvalidArgumentException('The preview request is not valid.');
        }

        return ['character_id' => $characterId, 'settings' => $settings];
    }

    /**
     * Returns the preview for one NPC, or for the NPC that answered last when none is named.
     *
     * @param array<string, array{present: bool, value?: mixed}> $settings
     * @return array<string, mixed>
     * @throws InvalidArgumentException When a setting is not accepted.
     */
    public static function build(?int $characterId, array $settings): array
    {
        $candidates = self::candidates();
        $characterId ??= $candidates[0]['character_id'] ?? null;
        $npc = $characterId === null ? null : NpcDAO::find($characterId);
        $playthroughId = Playthrough::findActiveId();
        if ($npc === null || $playthroughId === null) {
            return ['state' => 'no_npc', 'candidates' => $candidates];
        }

        $name = $npc->getCanonicalName();
        $preview = ConfigManager::withPreviewGlobals($settings, static fn (): array => self::render($playthroughId, $characterId, $name));
        // What only a real line adds (offered actions, quest notes, reminders, private readings, plugin parts, the reply
        // format the model gets) is the gap between the NPC's last real prompt and this preview with the saved settings.
        $real = $preview['last_reply']['prompt_tokens'] ?? null;
        $saved = $settings === [] ? $preview['total_tokens'] : self::render($playthroughId, $characterId, $name)['total_tokens'];
        if (is_int($real) && $real > $saved) {
            $preview['sections'][] = [
                'tag' => 'line_extras',
                'text' => 'Added when a line is sent: the actions the game offers, quest notes, task reminders, private readings, '
                    . 'plugin parts and the reply format. Measured from ' . $name . '\'s last real prompt; not shown here.',
                'tokens' => $real - $saved, 'source' => 'last_reply', 'stable' => false, 'excluded' => false,
            ];
            $preview['total_tokens'] += $real - $saved;
        }

        return ['state' => 'ready', 'candidates' => $candidates, ...$preview];
    }

    /**
     * Lists the NPCs that answered a dialogue line most recently, newest first.
     *
     * @return list<array{character_id: int, name: string}>
     */
    private static function candidates(): array
    {
        $rows = Database::getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT d.listener_character_id AS character_id, MAX(l.id) AS log_id
             FROM core_llm_request_log l
             JOIN core_dialogue_request d ON d.request_id = l.correlation_id
             WHERE l.purpose = :purpose AND d.listener_character_id IS NOT NULL
               AND l.id > (SELECT COALESCE(MAX(id), 0) - :window FROM core_llm_request_log)
             GROUP BY d.listener_character_id
             ORDER BY MAX(l.id) DESC
             LIMIT ' . self::MAX_CANDIDATES,
            ['purpose' => 'dialogue', 'window' => self::CANDIDATE_LOG_WINDOW]
        );
        $candidates = [];
        foreach ($rows as $row) {
            $npc = NpcDAO::find((int) $row['character_id']);
            if ($npc !== null) {
                $candidates[] = ['character_id' => (int) $row['character_id'], 'name' => $npc->getCanonicalName()];
            }
        }

        return $candidates;
    }

    /**
     * Renders the prompt as an ordinary reply would, then sizes each part.
     *
     * @return array<string, mixed>
     */
    private static function render(string $playthroughId, int $npcId, string $name): array
    {
        $config = new ConfigManager();
        $last = self::lastPrompt($npcId);
        $latest = ContextEventDAO::findHappened($playthroughId, PHP_INT_MAX, PHP_INT_MAX, null, 1);
        $gamets = $latest === [] ? 0 : $latest[0]->getGamets();
        $gametm = $latest === [] ? 0 : $latest[0]->getGametm();
        $selection = PromptContextSelection::forCharacter($npcId);
        $historyMode = (string) $config->explain(ConfigManager::CONTEXT_HISTORY_MODE, $npcId)['value'];
        $context = ContextManager::createDefault()->buildContext(new DialogueContextRequest(
            playthroughId: $playthroughId,
            gamets: $gamets,
            gametm: $gametm,
            chainId: 'prompt-preview',
            maxEvents: (int) $config->explain(ConfigManager::CONTEXT_MAX_EVENTS, $npcId)['value'],
            maxTokens: (int) $config->explain(ConfigManager::CONTEXT_MAX_TOKENS, $npcId)['value'],
            npcCharacterId: $npcId,
            location: $last['location'],
            intent: new DialogueIntent(actionTrigger: false),
            includePending: false,
            includeMiddleTermMemory: !$selection->excludes('character.middle_term_memory'),
            includeAuthoredSkills: !$selection->excludes('character.skills'),
            // Showing letters marks them as talked through, so the preview leaves them out.
            includeLetterCorrespondence: false,
        ), $historyMode === 'compact' && $config->isOn(ConfigManager::MEMORY_COMPACT_SCENE_HISTORY, $npcId));
        $prompts = new PromptManager();
        $prompts->render(
            $context,
            $name,
            replyInstructions: PromptManager::replyInstructions(
                (string) $config->explain(ConfigManager::DIALOGUE_REPLY_LANGUAGE, $npcId)['value'],
                0,
                (array) $config->explain(ConfigManager::DIALOGUE_EMOTIONS, $npcId)['value']
            ),
            roleplayGuidance: (string) $config->explain(ConfigManager::DIALOGUE_NPC_ROLEPLAY_GUIDANCE, $npcId)['value'],
            historyMode: $historyMode,
            answering: ['speaker' => PlayerName::forDisplay(), 'text' => '(your line)'],
            exactHistoryTimestamps: $config->explain(ConfigManager::CONTEXT_EXACT_TIMESTAMPS, $npcId)['value'] === true,
            selection: $selection,
            compactPromptInfo: $config->isOn(ConfigManager::DIALOGUE_COMPACT_PROMPT_INFO),
            profileGuidance: PromptManager::profileGuidance($npcId),
        );
        $parts = $prompts->lastRenderParts();

        $sections = [];
        $live = false;
        foreach ($parts['sections'] as $tag => $text) {
            $tag = is_int($tag) ? 'context_guidance' : $tag;
            $live = $live || $tag === 'world';
            $source = 'settings';
            if ($text === '' && in_array($tag, self::GAME_SECTIONS, true) && !$selection->excludes($tag)) {
                $text = $last['sections'][$tag] ?? '';
                $source = 'last_reply';
            }
            if ($text === '' && !$selection->excludes($tag)) {
                continue;
            }
            $sections[] = [
                'tag' => $tag,
                'text' => $text,
                'tokens' => self::tokens($text),
                'source' => $source,
                'stable' => !$live,
                'excluded' => $selection->excludes($tag),
            ];
        }
        $history = implode("\n", array_map(
            static fn (array $message): string => $message['role'] . ': ' . $message['content'],
            $parts['history']
        ));
        $sections[] = ['tag' => 'history', 'text' => $history, 'tokens' => self::tokens($history), 'source' => 'settings', 'stable' => true, 'excluded' => false];
        $turn = $parts['turn'] . "\n\n" . $parts['format'];
        $sections[] = ['tag' => 'turn', 'text' => $turn, 'tokens' => self::tokens($turn), 'source' => 'settings', 'stable' => false, 'excluded' => false];

        $total = array_sum(array_column($sections, 'tokens'));
        $stable = array_sum(array_map(static fn (array $section): int => $section['stable'] ? $section['tokens'] : 0, $sections));

        return [
            'character_id' => $npcId,
            'name' => $name,
            'sections' => $sections,
            'total_tokens' => $total,
            'stable_tokens' => $stable,
            'history_mode' => $historyMode,
            'last_reply' => $last['found'] ? ['prompt_tokens' => $last['prompt_tokens'], 'at' => $last['at']] : null,
        ];
    }

    /**
     * Reads the NPC's last real dialogue prompt: the game-filled sections by tag, the location the game sent and the
     * provider's own prompt token count.
     *
     * @return array{found: bool, sections: array<string, string>, location: array<string, mixed>, prompt_tokens: int|null, at: string|null}
     */
    private static function lastPrompt(int $npcId): array
    {
        $row = Database::getEntityManager()->getConnection()->fetchAssociative(
            'SELECT l.request_body, l.prompt_tokens, l.created_at, d.request_payload
             FROM core_llm_request_log l
             JOIN core_dialogue_request d ON d.request_id = l.correlation_id
             WHERE l.purpose = :purpose AND d.listener_character_id = :npc AND l.request_body IS NOT NULL
             ORDER BY l.id DESC LIMIT 1',
            ['purpose' => 'dialogue', 'npc' => $npcId]
        );
        if ($row === false) {
            return ['found' => false, 'sections' => [], 'location' => [], 'prompt_tokens' => null, 'at' => null];
        }
        $body = json_decode((string) $row['request_body'], true);
        $payload = json_decode((string) $row['request_payload'], true);
        // Compact history writes these sections in system messages, standard history in user messages; each is read alone.
        $sections = [];
        foreach (is_array($body['messages'] ?? null) ? $body['messages'] : [] as $message) {
            if (!is_array($message) || !is_string($message['content'] ?? null)) {
                continue;
            }
            foreach (self::GAME_SECTIONS as $tag) {
                $text = isset($sections[$tag]) ? '' : self::sectionText($message['content'], $tag);
                if ($text !== '') {
                    $sections[$tag] = $text;
                }
            }
        }
        $location = $payload[SceneObservation::FIELD]['location'] ?? $payload['location'] ?? [];

        return [
            'found' => true,
            'sections' => $sections,
            'location' => is_array($location) ? $location : [],
            'prompt_tokens' => is_numeric($row['prompt_tokens']) ? (int) $row['prompt_tokens'] : null,
            'at' => (string) $row['created_at'],
        ];
    }

    /**
     * Finds one section in one written prompt message, as an XML tag or as a Markdown "## Label" block
     * (PromptManager::formatSection()) that runs to the next "## " heading or the message's end, or '' when absent.
     */
    private static function sectionText(string $message, string $tag): string
    {
        if (preg_match('~<' . $tag . '>\n.*?\n</' . $tag . '>~s', $message, $match) === 1) {
            return $match[0];
        }
        $heading = '## ' . ucfirst(str_replace(['_', '-'], ' ', $tag));
        if (preg_match('~^' . preg_quote($heading, '~') . '\n.*?(?=^## |\z)~ms', $message, $match) === 1) {
            return rtrim($match[0]);
        }

        return '';
    }

    /** Estimates a text's tokens as the history budget does: one per four bytes. */
    private static function tokens(string $text): int
    {
        return $text === '' ? 0 : (int) ceil(strlen($text) / 4);
    }
}
