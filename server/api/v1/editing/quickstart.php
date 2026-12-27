<?php

/**
 * Applies Home's first-run choices through the same connector, key and setting writers as Configuration.
 * Only explicit discovery and test requests contact a service. The browser cannot supply a destination.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\ApiBadge;
use Chim\Core\Entities\System\ApiKeyAdmin;
use Chim\Core\Entities\System\ApiKeyPolicy;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\Profile;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Lib\SharedKeyStore;
use Chim\Managers\ConfigManager\ConfigManager;
use Doctrine\DBAL\Connection;

final class Quickstart
{
    private const SERVICES = [
        'openrouter' => 'https://openrouter.ai/api/v1',
        'nanogpt' => 'https://api.nano-gpt.com/api/v1',
        'ploofy' => 'https://ploofy.ai/llm/v1',
        'local' => 'http://127.0.0.1:1234/v1',
    ];

    // The community's recommended CHIM models; OpenRouter's must have catalog rows. Local models come from LLM Studio.
    private const PRESETS = [
        'openrouter' => [
            'standard' => 'deepseek/deepseek-v4.1-flash', 'powerful' => 'minimax/minimax-m3',
            'small' => 'google/gemma-4-31b-it', 'large' => 'xiaomi/mimo-v2.6-pro',
            'vision' => 'google/gemma-4-31b-it', 'visionLabel' => 'Gemma 4 31B',
        ],
        'ploofy' => [
            'standard' => 'swift', 'powerful' => 'sage', 'director' => 'powerful',
            'small' => 'swift', 'large' => 'novelist',
        ],
        'nanogpt' => [
            'standard' => 'deepseek/deepseek-v4.1-flash', 'powerful' => 'minimax/minimax-m3',
            'small' => 'google/gemma-4-31b-it', 'large' => 'xiaomi/mimo-v2.6-pro',
            'vision' => 'google/gemma-4-31b-it', 'visionLabel' => 'Gemma 4 31B',
        ],
    ];

    // Prompt size presets, applied as Global values. A value equal to the default removes the Global row instead.
    // Recommended is today's code defaults. A key a preset leaves out is not changed by it.
    private const PROMPT_SIZES = ['recommended', 'reduced', 'simple'];
    private const DEFAULT_SECTIONS = ['nearby_actors.equipment_descriptions', 'nearby_actors.power_awareness', 'nearby_actors.factions'];
    // Small gameplay events each prompt size keeps on (DetailEventPolicy); Recommended keeps all of them on. The master
    // switch is never changed.
    private const EVENT_KEYS = [
        'context.detail_events.pull_lever', 'context.detail_events.rotate_pillar', 'context.detail_events.use_claw_door',
        'context.detail_events.pray_shrine', 'context.detail_events.standing_stone', 'context.detail_events.press_button',
        'context.detail_events.unlock_with_key', 'context.detail_events.location_discovered', 'context.detail_events.spell_learned',
        'context.detail_events.disease_contracted', 'context.detail_events.soul_trapped', 'context.detail_events.craft_items',
        'context.detail_events.skill_increase', 'context.detail_events.consume_item', 'context.detail_events.harvest',
        'context.detail_events.speech', 'context.detail_events.jail',
        'context.detail_events.furniture',
    ];
    private const REDUCED_EVENTS = [
        'context.detail_events.pull_lever' => true, 'context.detail_events.rotate_pillar' => true,
        'context.detail_events.use_claw_door' => true, 'context.detail_events.pray_shrine' => true,
        'context.detail_events.standing_stone' => true, 'context.detail_events.press_button' => false,
        'context.detail_events.unlock_with_key' => true, 'context.detail_events.location_discovered' => true,
        'context.detail_events.spell_learned' => true, 'context.detail_events.disease_contracted' => false,
        'context.detail_events.soul_trapped' => true, 'context.detail_events.craft_items' => true,
        'context.detail_events.skill_increase' => false, 'context.detail_events.consume_item' => false,
        'context.detail_events.harvest' => false, 'context.detail_events.speech' => true, 'context.detail_events.jail' => true,
        'context.detail_events.furniture' => false,
    ];
    private const SIMPLE_EVENTS = [
        'context.detail_events.pull_lever' => false, 'context.detail_events.rotate_pillar' => true,
        'context.detail_events.use_claw_door' => false, 'context.detail_events.pray_shrine' => true,
        'context.detail_events.standing_stone' => true, 'context.detail_events.press_button' => false,
        'context.detail_events.unlock_with_key' => false, 'context.detail_events.location_discovered' => true,
        'context.detail_events.spell_learned' => true, 'context.detail_events.disease_contracted' => false,
        'context.detail_events.soul_trapped' => false, 'context.detail_events.craft_items' => false,
        'context.detail_events.skill_increase' => false, 'context.detail_events.consume_item' => false,
        'context.detail_events.harvest' => false, 'context.detail_events.speech' => true, 'context.detail_events.jail' => false,
        'context.detail_events.furniture' => false,
    ];
    private const PROMPT_PRESETS = [
        'reduced' => [
            ConfigManager::OGHMA_ENABLED => true, ConfigManager::OGHMA_MAX_ARTICLES => 1,
            ConfigManager::CONTEXT_MAX_EVENTS => 50, ConfigManager::CONTEXT_MAX_TOKENS => 5000,
            ConfigManager::MEMORY_COMPACT_SCENE_HISTORY => true, ConfigManager::MEMORY_COMPACT_SCENE_HISTORY_LIMIT => 4,
            ConfigManager::MEMORY_GAP_MEMORIES_LIMIT => 2, ConfigManager::MEMORY_RECALL_LIMIT => 2,
            ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS => self::DEFAULT_SECTIONS,
            ...self::REDUCED_EVENTS,
        ],
        'simple' => [
            ConfigManager::OGHMA_ENABLED => false,
            ConfigManager::CONTEXT_MAX_EVENTS => 25, ConfigManager::CONTEXT_MAX_TOKENS => 2500,
            ConfigManager::MEMORY_COMPACT_SCENE_HISTORY => false,
            ConfigManager::MEMORY_GAP_MEMORIES_LIMIT => 0, ConfigManager::MEMORY_RECALL_LIMIT => 1,
            ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS => [...self::DEFAULT_SECTIONS, 'character.skills', 'character.appearance',
                'character.observed_appearance', 'character.in_sight', 'points_of_interest', 'nearby_creatures', 'ground_items',
                'nearby_items.item_descriptions', 'nearby_actors.equipment', 'nearby_actors.basic_summary', 'nearby_actors.appearance', 'quest_journal'],
            ...self::SIMPLE_EVENTS,
        ],
    ];
    // Reply length of new Standard and Powerful connectors per prompt size. Reused connectors keep theirs.
    private const MAX_TOKENS = ['recommended' => 500, 'reduced' => 400, 'simple' => 300];
    // Heavy background work paused for a local model. Replies, barks, comments, summaries, Recollections and autofill stay on.
    private const LOCAL_BUNDLE = [
        'conversations.generations' => 1,
        ConfigManager::BGL_LLM_ENABLED => false, ConfigManager::BGL_AUTO_ENROLL_ENABLED => false,
        ConfigManager::SENTIMENTS_ENABLED => false,
        ConfigManager::OGHMA_GAMEPLAY_RUMORS_SCANNER_ENABLED => false,
        ConfigManager::MIDDLE_TERM_MIN_MEMORIES => 20,
        ConfigManager::EVENT_COMMENTS_CHANCE => 25, ConfigManager::UNPROMPTED_MAX_PER_10_MINUTES => 2, ConfigManager::INTERJECTIONS_CHANCE => 5,
        ConfigManager::DIALOGUE_FIRST_TEXT_SECONDS => 45,
    ];
    // The groups a user keeps or replaces together. The local groups list what was paused.
    private const GROUPS = [
        'lore' => ['Lore', [ConfigManager::OGHMA_ENABLED, ConfigManager::OGHMA_MAX_ARTICLES]],
        'history' => ['Recent events', [ConfigManager::CONTEXT_MAX_EVENTS, ConfigManager::CONTEXT_MAX_TOKENS]],
        'compact' => ['Short-Term Memory (Compact)', [ConfigManager::MEMORY_COMPACT_SCENE_HISTORY, ConfigManager::MEMORY_COMPACT_SCENE_HISTORY_LIMIT]],
        'memories' => ['Memories in the prompt', [ConfigManager::MEMORY_GAP_MEMORIES_LIMIT, ConfigManager::MEMORY_RECALL_LIMIT]],
        'sections' => ['Scene details', [ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS]],
        'events' => ['Small gameplay events', self::EVENT_KEYS],
        'bgl' => ['Background Life', [ConfigManager::BGL_LLM_ENABLED, ConfigManager::BGL_AUTO_ENROLL_ENABLED]],
        'sentiments' => ['Sentiments', [ConfigManager::SENTIMENTS_ENABLED]],
        'rumors' => ['Rumors', [ConfigManager::OGHMA_GAMEPLAY_RUMORS_SCANNER_ENABLED]],
        'recollections' => ['Recollections wait for more memories', [ConfigManager::MIDDLE_TERM_MIN_MEMORIES]],
        'chatter' => ['Fewer unprompted NPC remarks', [ConfigManager::EVENT_COMMENTS_CHANCE, ConfigManager::UNPROMPTED_MAX_PER_10_MINUTES, ConfigManager::INTERJECTIONS_CHANCE]],
        'pace' => ['One reply at a time, longer wait for the first words', ['conversations.generations', ConfigManager::DIALOGUE_FIRST_TEXT_SECONDS]],
    ];
    // Context windows a local model may report, in thousands of tokens. Under 8K cannot hold the prompt.
    private const CONTEXT_SIZES = ['under8k' => 0, '8k' => 8, '16k' => 16, '32k' => 32, '64k' => 64];
    // LM Studio's richer model list. Only this fixed loopback address is read, never one the browser sends.
    private static string $localBase = 'http://127.0.0.1:1234';

    /** Validate the selected provider before resolving any credential or contacting a service. */
    public static function run(EntityEditor $editor, array $body): array
    {
        $db = Database::getEntityManager()->getConnection();
        $action = $body['action'] ?? '';
        if ($action === 'skip') {
            ConfigSetting::saveValue('internal.quickstart.pending', null, null, false);
            return ['ok' => true];
        }
        $provider = $body['provider'] ?? '';
        if (!is_string($provider) || !isset(self::SERVICES[$provider])) {
            throw EditError::invalid('Choose a provider.');
        }
        $router = $provider === 'openrouter';
        $local = $provider === 'local';
        $url = self::SERVICES[$provider] . '/chat/completions';
        $driver = $router ? 'openrouterjson' : 'openaijson';
        $secret = $body['secret'] ?? '';
        if (!is_string($secret) || ($secret !== '' && ($local || !preg_match('/\A[!-~]{1,4096}\z/', $secret)))) {
            throw EditError::invalid('Check the API key for spaces or line breaks.');
        }
        if ($action === 'speech') {
            $status = [];
            foreach (['tts' => 8086, 'stt' => 8022] as $service => $port) {
                $handle = curl_init("http://127.0.0.1:{$port}/health");
                curl_setopt_array($handle, [CURLOPT_TIMEOUT => 2, CURLOPT_RETURNTRANSFER => true]);
                $reply = json_decode((string) curl_exec($handle), true);
                $status[$service] = curl_getinfo($handle, CURLINFO_HTTP_CODE) === 200
                    && in_array($reply['status'] ?? null, ['ok', 'healthy'], true);
            }
            return $status;
        }
        if (array_key_exists('single_model', $body) && !is_bool($body['single_model'])) {
            throw EditError::invalid('Choose whether to use Single Model Mode.');
        }
        if ($action === 'plan') {
            $settings = new ConfigManager();
            return self::plan($settings, self::size($body), $local, $body['single_model'] ?? $settings->get(ConfigManager::SINGLE_MODEL_MODE));
        }
        $label = 'Quickstart ' . $provider;
        [$source, $badge] = $local ? ['local', null] : self::keySource($db, $driver, $url, $label, true);
        // Other providers borrow OpenRouter for the slots they cannot fill. Its key serves OpenRouter connectors only.
        $routerUrl = self::SERVICES['openrouter'] . '/chat/completions';
        [$routerSource, $routerBadge] = $router || !in_array($action, ['status', 'apply'], true)
            ? [null, null] : self::keySource($db, 'openrouterjson', $routerUrl, 'Quickstart openrouter', false);
        $routerSecret = $body['routerSecret'] ?? '';
        if (!is_string($routerSecret) || ($routerSecret !== '' && ($router || !preg_match('/\A[!-~]{1,4096}\z/', $routerSecret)))) {
            throw EditError::invalid('Check the OpenRouter key for spaces or line breaks.');
        }
        if ($action === 'status') {
            return ['source' => $source, 'router' => $routerSource];
        }
        if (($body['source'] ?? $source) !== $source || ($source !== 'missing' && $secret !== '')
            || ($body['routerSource'] ?? $routerSource) !== $routerSource || ($routerSource !== 'missing' && $routerSecret !== '')) {
            throw EditError::conflict('The available key changed. Reload Quickstart before continuing.');
        }
        if ($source === 'missing' && $secret === '') {
            throw EditError::invalid('Add a key in DwemerDistro or enter one here.');
        }
        // Resolve only for an explicit provider call. Global connectors keep an empty badge reference.
        $resolve = static fn () => ApiBadge::connectorKey($badge, 'llm', ['driver' => $driver, 'url' => $url]);
        // A supplied model retains the existing single-model setup for custom and local choices.
        $preset = $router || ($body['model'] ?? '') === '' ? (self::PRESETS[$provider] ?? []) : [];
        $model = $preset['standard'] ?? $body['model'] ?? '';
        // Requests go to the fixed service address. Saved local connectors keep the documented LM Studio URL.
        $endpoint = $local ? self::$localBase . '/v1' : self::SERVICES[$provider];
        if ($action === 'models') {
            $reply = self::request($endpoint . '/models', $local ? '' : ($secret !== '' ? $secret : (string) $resolve()));
            $models = [];
            foreach ($reply['data'] ?? [] as $row) {
                if (is_string($row['id'] ?? null) && preg_match('/\A[^\x00-\x20\x7f]{1,200}\z/', $row['id'])) {
                    $models[] = $row['id'];
                }
            }
            return ['models' => array_slice(array_unique($models), 0, 1500)] + ($local ? ['loaded' => self::loadedContexts()] : []);
        }
        if (!is_string($model) || !preg_match('/\A[^\x00-\x20\x7f]{1,200}\z/', $model)) {
            throw EditError::invalid('Enter a model ID without spaces.');
        }
        if (LLMWrapper::isDecisionOnly($model, parse_url($url))) {
            throw EditError::invalid('Choose a chat model. Decision models cannot generate dialogue.');
        }
        if ($action === 'test') {
            $sample = ['model' => $model, 'max_tokens' => 120, 'stream' => false,
                'messages' => [['role' => 'user', 'content' => 'Greet a traveler. Return only a JSON object with one short string field called "message".']]];
            $reply = self::request($endpoint . '/chat/completions', $local ? '' : ($secret !== '' ? $secret : (string) $resolve()), $sample);
            // Match the dialogue parser's tolerance for replies enclosed in a Markdown code block.
            $content = trim((string) ($reply['choices'][0]['message']['content'] ?? ''));
            if (preg_match('/\A```(?:json)?\s*(.*?)\s*```\z/is', $content, $matches)) {
                $content = $matches[1];
            }
            $answer = json_decode($content, true);
            if (!is_string($answer['message'] ?? null) || trim($answer['message']) === '') {
                throw EditError::invalid('The model answered without the requested JSON dialogue. Try another model.');
            }
            if (!$local) {
                return ['ok' => true];
            }
            // LM Studio documents json_schema, not json_object. Send the dialogue's real schema and accept only a
            // reply that follows it; any refusal or other answer reads as unsupported.
            $sample['max_tokens'] = 300;
            $schema = (new DialogueResponseParser())->getJsonSchema();
            $sample['response_format'] = ['type' => 'json_schema', 'json_schema' => $schema];
            try {
                $strict = json_decode((string) (self::request($endpoint . '/chat/completions', '', $sample)['choices'][0]['message']['content'] ?? ''), true);
            } catch (EditError) {
                $strict = null;
            }
            $passed = is_array($strict) && array_diff($schema['schema']['required'], array_keys($strict)) === []
                && is_string($strict['message'] ?? null) && trim($strict['message']) !== '';
            return ['ok' => true, 'strict_json' => $passed];
        }
        if ($action !== 'apply') {
            throw EditError::invalid('Unknown setup step.');
        }
        $size = self::size($body);
        if ($local) {
            // The context window caps the prompt size. Under 8K even Simple does not fit.
            $window = self::CONTEXT_SIZES[$body['context'] ?? ''] ?? null;
            if ($window === null) {
                throw EditError::invalid('Choose the context window your model is loaded with.');
            }
            if ($window < 8) {
                throw EditError::invalid('Reload the model with at least 8K context in LM Studio.');
            }
            if (($window === 8 && $size !== 'simple') || ($window === 16 && $size === 'recommended')) {
                throw EditError::invalid('This prompt size does not fit your model\'s context window. Choose a smaller one.');
            }
        }
        $keep = $body['keep'] ?? [];
        if (!is_array($keep) || !array_is_list($keep) || array_diff($keep, array_keys(self::GROUPS)) !== []) {
            throw EditError::invalid('Choose Keep or Use preset for each setting group.');
        }
        // Turbo races Standard and Powerful only, on the two services that can pin providers.
        $turbo = (int) (($router || $provider === 'nanogpt') && ($body['turbo'] ?? false) === true);
        $strict = (int) ($local && ($body['strict_json'] ?? false) === true);
        // The OpenRouter fallback is the user's choice, so a local model never reaches it unasked.
        $routerUse = !$router && ($body['routerUse'] ?? false) === true;
        if ($routerUse && $routerSource === 'missing' && $routerSecret === '') {
            throw EditError::invalid('Enter an OpenRouter key or clear "Use OpenRouter".');
        }
        // Serialize repeated submissions. A missing voice or invalid connector must roll back the entire setup.
        return $db->transactional(static function (Connection $db) use ($editor, $body, $provider, $label, $router, $local, $secret, $badge, $driver, $url, $model, $preset, $size, $keep, $turbo, $strict,
            $routerUse, $routerBadge, $routerSecret, $routerUrl): array {
            $modes = $db->fetchAllKeyValue("SELECT mode_key, id FROM core_chat_mode WHERE mode_key IN ('standard','powerful') ORDER BY id FOR UPDATE");
            if (!isset($modes['standard'])) {
                throw EditError::conflict('Standard chat mode is missing.');
            }
            // Cleared or linked badges may still belong to other connectors. Leave them untouched.
            $newBadge = static function (string $label, string $secret) use ($db): int {
                $taken = array_fill_keys($db->fetchFirstColumn(
                    'SELECT label FROM core_api_badge WHERE label = ? OR label LIKE ?',
                    [$label, $label . ' %']
                ), true);
                $name = $label;
                for ($suffix = 2; isset($taken[$name]); ++$suffix) {
                    $name = $label . ' ' . $suffix;
                }
                return (int) ApiKeyAdmin::create(['label' => $name, 'secret' => $secret])['badge']['id'];
            };
            if ($secret !== '') {
                $badge = $newBadge($label, $secret);
            }
            $settings = new ConfigManager();
            // Refuses before any other write when a setting changed since the page read it.
            $applied = self::applySettings($settings, $size, $local, $keep, $body['revision'] ?? null, $body['single_model'] ?? null);
            if ($applied['single_model']) {
                $turbo = 0;
            }
            $tokens = self::MAX_TOKENS[$size];
            if ($router) {
                self::configureStarterModels($db, $editor, $badge, $turbo, $tokens);
            }
            $standard = self::connector($db, $editor, $url, $driver, $model, $badge, $turbo, $tokens, $strict);
            $editor->update('chat-mode', [(string) $modes['standard']], ['connector_id' => $standard]);
            $powerful = isset($preset['powerful'])
                ? self::connector($db, $editor, $url, $driver, $preset['powerful'], $badge, $turbo, $tokens)
                : $standard;
            if (isset($modes['powerful'])) {
                $editor->update('chat-mode', [(string) $modes['powerful']], ['connector_id' => $powerful]);
            }
            $settings->set(ConfigManager::CONVERSATION_MODE, 'standard');
            $settings->set(ConfigManager::LLM_DIRECTOR, ($preset['director'] ?? 'standard') === 'powerful' ? $powerful : $standard);
            $settings->set(ConfigManager::LLM_DEFAULT, $standard);
            $routes = [];
            foreach ([ConfigManager::LLM_BACKGROUND_SMALL => 'small', ConfigManager::LLM_BACKGROUND_LARGE => 'large'] as $setting => $role) {
                $task = $preset[$role] ?? $model;
                // Background rows never race, so a Turbo Standard row is not shared with them.
                $routes[$role] = $task === $model && $turbo === 0 ? $standard : self::connector($db, $editor, $url, $driver, $task, $badge, 0);
                $settings->set($setting, $routes[$role]);
            }
            // OpenRouter and NanoGPT presets get the decision model on the chat key. Custom, Ploofy and local have none.
            $decisionsUrl = match (true) {
                $router => DecisionModelDriver::DEFAULT_ENDPOINT,
                $provider === 'nanogpt' && $preset !== [] => DecisionModelDriver::NANOGPT_ENDPOINT,
                default => null,
            };
            // Slots the provider leaves empty take OpenRouter's preset when the user chose it, and stay off otherwise.
            $gaps = array_keys(array_filter([
                'decisions' => $decisionsUrl === null,
                'vision' => !isset($preset['vision']),
                'backup' => ($preset['small'] ?? $model) === $model,
            ]));
            $borrow = $gaps !== [] && $routerUse;
            if ($borrow && $routerSecret !== '') {
                $routerBadge = $newBadge('Quickstart openrouter', $routerSecret);
            }
            $openrouter = self::PRESETS['openrouter'];
            // The small model backs up a failed NPC reply. A provider whose small model is Standard has no backup of its own.
            // OpenRouter's rows here never race, so Turbo stays off on them.
            if (!in_array('backup', $gaps, true)) {
                $settings->set(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID, $routes['small']);
            } elseif ($borrow) {
                $settings->set(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID,
                    self::connector($db, $editor, $routerUrl, 'openrouterjson', $openrouter['small'], $routerBadge, 0));
            } else {
                $settings->set(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID, null, null, false);
            }
            if ($decisionsUrl !== null) {
                $decisions = self::connector($db, $editor, $decisionsUrl, $driver, DecisionModelDriver::MODEL, $badge, 0);
                $settings->set(ConfigManager::LLM_DECISIONS, $decisions);
            } elseif ($borrow) {
                $settings->set(ConfigManager::LLM_DECISIONS,
                    self::connector($db, $editor, DecisionModelDriver::DEFAULT_ENDPOINT, 'openrouterjson', DecisionModelDriver::MODEL, $routerBadge, 0));
            } else {
                $settings->set(ConfigManager::LLM_DECISIONS, null, null, false);
            }
            [$visionPreset, $visionUrl, $visionBadge] = isset($preset['vision']) || !$borrow
                ? [$preset, $url, $badge] : [$openrouter, $routerUrl, $routerBadge];
            if (isset($visionPreset['vision'])) {
                $visionDriver = $visionUrl === $routerUrl ? 'openrouter' : 'openai';
                // Core binds custom OpenAI-compatible global keys to the local vision driver.
                if ($visionDriver === 'openai' && $badge === null && ApiBadge::validating(static fn () =>
                    ApiBadge::connectorKey(null, 'itt', ['driver' => 'local', 'url' => $url]) !== null
                )) {
                    $visionDriver = 'local';
                }
                $vision = $db->fetchOne("SELECT id FROM core_itt_connector WHERE driver = ? AND url = ?
                    AND metadata->>'model' = ? AND api_badge_id IS NOT DISTINCT FROM ? ORDER BY id LIMIT 1",
                    [$visionDriver, $visionUrl, $visionPreset['vision'], $visionBadge]);
                $settings->set(ConfigManager::VISION_CONNECTOR_ID, (int) ($vision ?: $editor->create('itt-connector', [
                    'label' => $visionPreset['visionLabel'], 'driver' => $visionDriver, 'url' => $visionUrl,
                    'metadata' => ['model' => $visionPreset['vision']], 'api_badge_id' => $visionBadge,
                ])['id']));
            } else {
                $settings->set(ConfigManager::VISION_CONNECTOR_ID, null, null, false);
            }
            // Every preset assigns Small, including local and single-model setups.
            $settings->set(ConfigManager::DECISIONS_ENABLED, true);
            if (($body['speech'] ?? false) === true) {
                $tts = $db->fetchOne("SELECT id FROM core_tts_connector WHERE driver = 'pockettts' AND url = 'http://127.0.0.1:8086'
                    AND metadata->>'model' = 'pocket-tts' AND metadata->>'api_format' = 'audio_cpp' ORDER BY id LIMIT 1");
                $stt = $db->fetchOne("SELECT id FROM core_stt_connector WHERE driver = 'openai' AND url = 'http://127.0.0.1:8022/v1/audio/transcriptions'
                    AND metadata->>'model' = 'parakeet-tdt-0.6b-v3' ORDER BY id LIMIT 1");
                if (!$tts || !$stt) {
                    throw EditError::conflict('Restore PocketTTS and Parakeet in Settings or keep your current speech settings.');
                }
                $settings->set(ConfigManager::NPC_TTS_CONNECTOR_ID, (int) $tts);
                $settings->set(ConfigManager::STT_CONNECTOR_ID, (int) $stt);
            }
            ConfigSetting::saveValue('internal.quickstart.pending', null, null, false);
            $models = $db->fetchAllKeyValue('SELECT id, model FROM core_llm_connector WHERE id IN (?, ?, ?, ?)',
                [$standard, $powerful, $routes['small'], $routes['large']]);
            return ['ok' => true, 'model' => $model, 'decisions' => true, 'dedicated_decisions' => $decisionsUrl !== null || $borrow, 'turbo' => $turbo === 1,
                'openrouter' => $borrow ? $gaps : [], 'off' => $borrow ? [] : array_values(array_diff($gaps, ['decisions'])),
                'models' => ['standard' => $models[$standard], 'powerful' => $models[$powerful],
                    'small' => $models[$routes['small']], 'large' => $models[$routes['large']]]] + $applied;
        });
    }

    /**
     * Find the key a provider's connectors would use: its one DwemerDistro key, one saved CHIM key, or none.
     * Setup only reads metadata, never the global secret. A strict lookup refuses several global keys for the provider.
     *
     * @return array{0: string, 1: ?int} The source (distro, saved or missing) and the saved badge.
     */
    private static function keySource(Connection $db, string $driver, string $url, string $label, bool $strict): array
    {
        // Match the same provider and origin as normal dispatch.
        if (ApiBadge::sharedKeys()->state() === SharedKeyStore::AVAILABLE && ApiBadge::validating(static function () use ($driver, $url, $strict): bool {
            $catalog = $strict ? ApiBadge::catalog() : [];
            if (ApiBadge::connectorKey(null, 'llm', ['driver' => $driver, 'url' => $url]) !== null) {
                return true;
            }
            foreach ($catalog as $entry) {
                if (ApiKeyPolicy::origin($entry['origin']) === ApiKeyPolicy::origin($url)
                    && ApiKeyPolicy::allows('llm', $driver, $entry['provider'])) {
                    throw EditError::conflict('Choose a single active key for this provider in DwemerDistro.');
                }
            }
            return false;
        })) {
            return ['distro', null];
        }
        // Shared keys were checked above. A stale link must never count as a usable local key.
        $badges = $db->fetchAllKeyValue(
            "SELECT DISTINCT b.id, b.label FROM core_api_badge b JOIN core_llm_connector c ON c.api_badge_id = b.id
             WHERE c.url = ? AND c.driver = ? AND b.shared_key_id IS NULL AND btrim(b.api_key) <> ''",
            [$url, $driver]
        );
        $owned = array_search($label, $badges, true);
        if ($owned === false) {
            $replacements = preg_grep('/^' . preg_quote($label, '/') . ' [0-9]+$/D', $badges);
            $owned = count($replacements) === 1 ? array_key_first($replacements) : false;
        }
        if ($owned !== false || count($badges) === 1) {
            return ['saved', (int) ($owned !== false ? $owned : array_key_first($badges))];
        }
        return ['missing', null];
    }

    /** Reads the chosen prompt size. Without one, Quickstart keeps the full prompt. */
    private static function size(array $body): string
    {
        $size = $body['size'] ?? 'recommended';
        if (!in_array($size, self::PROMPT_SIZES, true)) {
            throw EditError::invalid('Choose a prompt size.');
        }
        return $size;
    }

    /** Returns the Global value each managed key gets. Recommended is every preset key at its default. */
    private static function targets(array $defaults, string $size, bool $local, bool $single = false): array
    {
        $values = $size === 'recommended' ? array_intersect_key($defaults, self::PROMPT_PRESETS['reduced']) : self::PROMPT_PRESETS[$size];
        $bundle = $local ? self::LOCAL_BUNDLE : [];
        if ($single) {
            // Keep existing switches, including automatic enrolment. The model queue handles contention.
            unset($bundle[ConfigManager::BGL_LLM_ENABLED], $bundle[ConfigManager::BGL_AUTO_ENROLL_ENABLED],
                $bundle[ConfigManager::SENTIMENTS_ENABLED],
                $bundle[ConfigManager::OGHMA_GAMEPLAY_RUMORS_SCANNER_ENABLED]);
        }
        return $values + $bundle;
    }

    /** Reads every managed Global row, present or not, so each write can be checked against what was read. */
    private static function stored(): array
    {
        $keys = [...array_merge(...array_column(self::GROUPS, 1)), ConfigManager::QUICKSTART_PROMPT_SIZE, ConfigManager::SINGLE_MODEL_MODE];
        $rows = ConfigSetting::readValues($keys);
        $stored = [];
        foreach ($keys as $key) {
            $stored[$key] = array_key_exists($key, $rows) ? ['present' => true, 'value' => $rows[$key]] : ['present' => false];
        }
        ksort($stored);
        return $stored;
    }

    /** Tells whether a stored value is one some Quickstart preset writes, so it is not the user's own. */
    private static function presetValue(string $key, mixed $value): bool
    {
        foreach ([...array_values(self::PROMPT_PRESETS), self::LOCAL_BUNDLE] as $values) {
            if (array_key_exists($key, $values) && $values[$key] === $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * Describes what Save would change: the active prompt size, the groups holding the user's own Global values,
     * kept NPC exceptions on the hidden Global profile that hide a preset value, and how many named profiles and NPCs
     * override a preset key. Nothing is written.
     */
    private static function plan(ConfigManager $settings, string $size, bool $local, bool $single): array
    {
        $definitions = array_column($settings->definitions(), null, 'key');
        $defaults = array_column($definitions, 'default', 'key');
        $stored = self::stored();
        $targets = self::targets($defaults, $size, $local, $single);
        $effective = static fn (string $key): mixed => $stored[$key]['present'] ? $stored[$key]['value'] : $defaults[$key];
        $conflicts = [];
        foreach (self::GROUPS as $group => [$label, $keys]) {
            $changes = [];
            foreach (array_intersect($keys, array_keys($targets)) as $key) {
                $value = $effective($key);
                if ($stored[$key]['present'] && $value !== $defaults[$key] && $value !== $targets[$key] && !self::presetValue($key, $value)) {
                    $changes[] = ['key' => $key, 'yours' => $value, 'preset' => $targets[$key]];
                }
            }
            if ($changes !== []) {
                $conflicts[] = ['group' => $group, 'label' => $label, 'changes' => $changes];
            }
        }
        // A kept NPC exception on the hidden Global profile wins over Global for every NPC without its own value.
        $profile = Profile::findNpcDefaults();
        $pins = [];
        $scoped = ['profile' => [], 'npc' => []];
        foreach (array_keys($targets) as $key) {
            foreach ($scoped as $scope => $keys) {
                if (in_array($scope, $definitions[$key]['scopes'], true)) {
                    $scoped[$scope][] = $key;
                }
            }
            $status = $settings->overrideStatus($key, $profile?->getMetadata());
            if ($status['present'] && in_array('profile', $definitions[$key]['scopes'], true)) {
                $pins[] = ['key' => $key, 'value' => $status['value'], 'revision' => $status['revision']];
            }
        }
        $db = Database::getEntityManager()->getConnection();
        $count = static fn (string $table, string $where, array $keys): int => $keys === [] ? 0 : (int) $db->fetchOne(
            "SELECT count(*) FROM {$table} WHERE {$where} AND jsonb_typeof(metadata->'settings') = 'object'
             AND jsonb_exists_any(metadata->'settings', CAST(? AS text[]))", ['{' . implode(',', $keys) . '}']);
        $recorded = $stored[ConfigManager::QUICKSTART_PROMPT_SIZE]['value'] ?? 'recommended';
        $matches = in_array($recorded, self::PROMPT_SIZES, true);
        foreach ($matches ? self::targets($defaults, $recorded, false) : [] as $key => $value) {
            $matches = $matches && $effective($key) === $value;
        }
        return [
            'current' => $matches ? $recorded : 'custom', 'conflicts' => $conflicts, 'pins' => $pins, 'profile_id' => $profile?->getId(),
            'overrides' => ['profiles' => $count('core_profiles', 'settings_role IS NULL', $scoped['profile']),
                'npcs' => $count('core_npc', 'TRUE', $scoped['npc'])],
            'revision' => hash('sha256', json_encode($stored, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
        ];
    }

    /**
     * Writes the prompt size preset, and for a local model the paused background work, as Global values.
     * Each write names the value it replaces, so a concurrent edit is refused. A value equal to the default removes
     * the Global row. A group holding the user's own values is kept when the user chose Keep.
     */
    private static function applySettings(ConfigManager $settings, string $size, bool $local, array $keep, mixed $revision, ?bool $single): array
    {
        $single ??= $settings->get(ConfigManager::SINGLE_MODEL_MODE) === true;
        $plan = self::plan($settings, $size, $local, $single);
        if ($revision !== $plan['revision']) {
            throw EditError::conflict('Settings changed since Quickstart opened. Check the choices and save again.');
        }
        $defaults = array_column($settings->definitions(), 'default', 'key');
        $targets = self::targets($defaults, $size, $local, $single);
        $stored = self::stored();
        $row = $stored[ConfigManager::SINGLE_MODEL_MODE];
        if (($row['value'] ?? false) !== $single) {
            $settings->set(ConfigManager::SINGLE_MODEL_MODE, $single, $row);
        }
        $owned = array_column($plan['conflicts'], 'group');
        $kept = $paused = [];
        $custom = false;
        foreach (self::GROUPS as $group => [$label, $keys]) {
            $keys = array_values(array_intersect($keys, array_keys($targets)));
            if ($keys === []) {
                continue;
            }
            if (in_array($group, $keep, true) && in_array($group, $owned, true)) {
                $kept[] = $label;
                // A kept prompt group differs from the preset; a kept local group does not change the prompt size.
                $custom = $custom || array_intersect($keys, array_keys(self::LOCAL_BUNDLE)) === [];
                continue;
            }
            foreach ($keys as $key) {
                $value = $targets[$key];
                if ($value === $defaults[$key]) {
                    if ($stored[$key]['present']) {
                        $settings->set($key, null, $stored[$key], false);
                    }
                } elseif (!$stored[$key]['present'] || $stored[$key]['value'] !== $value) {
                    $settings->set($key, $value, $stored[$key]);
                }
            }
            if (array_intersect($keys, array_keys(self::LOCAL_BUNDLE)) !== []) {
                $paused[] = $label;
            }
        }
        $record = $custom ? 'custom' : $size;
        $row = $stored[ConfigManager::QUICKSTART_PROMPT_SIZE];
        if ($record === 'recommended') {
            if ($row['present']) {
                $settings->set(ConfigManager::QUICKSTART_PROMPT_SIZE, null, $row, false);
            }
        } elseif (($row['value'] ?? null) !== $record) {
            $settings->set(ConfigManager::QUICKSTART_PROMPT_SIZE, $record, $row);
        }
        return ['size' => $size, 'single_model' => $single, 'prompt_size' => $record, 'kept' => $kept, 'paused' => $paused];
    }

    /**
     * Reads the context window of each model loaded in LM Studio, keyed by model ID.
     * The v1 list names loaded copies of a model; an older LM Studio answers only the v0 list.
     */
    private static function loadedContexts(): array
    {
        foreach (['/api/v1/models', '/api/v0/models'] as $path) {
            try {
                $reply = self::request(self::$localBase . $path, '');
            } catch (EditError) {
                continue;
            }
            $loaded = [];
            foreach (array_slice($reply['models'] ?? $reply['data'] ?? [], 0, 200) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $reasoning = $row['capabilities']['reasoning'] ?? false;
                $info = ['max' => is_int($row['max_context_length'] ?? null) ? $row['max_context_length'] : null,
                    'reasoning' => $reasoning === true || (is_array($reasoning) && ($reasoning['default'] ?? 'on') !== 'off')];
                $instances = $row['loaded_instances'] ?? (($row['state'] ?? '') === 'loaded'
                    ? [['id' => $row['id'] ?? null, 'config' => ['context_length' => $row['loaded_context_length'] ?? null]]] : []);
                foreach (is_array($instances) ? $instances : [] as $instance) {
                    $context = $instance['config']['context_length'] ?? null;
                    foreach ([$row['key'] ?? null, $instance['id'] ?? null] as $id) {
                        if (is_int($context) && is_string($id) && preg_match('/\A[^\x00-\x20\x7f]{1,200}\z/', $id)) {
                            $loaded[$id] = ['context' => $context] + $info;
                        }
                    }
                }
            }
            return $loaded;
        }
        return [];
    }

    /** Adapt pristine first-install rows once. Older installs have a boolean marker or none at all. */
    private static function configureStarterModels(Connection $db, EntityEditor $editor, ?int $badge, int $turbo, int $tokens): void
    {
        $key = 'internal.quickstart.pending';
        if (!is_array(ConfigSetting::findLockedValues([$key])[$key] ?? null)) {
            return;
        }
        // Lock badges before connectors, without bumping revisions until the editor writes a change.
        $badges = $db->fetchAllKeyValue("SELECT id, shared_key_id IS NULL AND btrim(api_key) = ''
            FROM core_api_badge WHERE id IN (1, ?) ORDER BY id FOR UPDATE", [$badge]);
        if ($badge !== 1 && !($badges[1] ?? false)) {
            return; // A manually configured starter badge must stay attached.
        }
        $rows = $db->fetchAllAssociative('SELECT c.id, c.model FROM core_llm_connector c
            JOIN core_config_setting s ON s.config_key = ? AND s.config_value -> c.id::text = to_jsonb(c)
            WHERE c.api_badge_id = 1 ORDER BY c.id FOR UPDATE OF c', [$key]);
        $preset = self::PRESETS['openrouter'];
        foreach ($rows as $row) {
            $chat = in_array($row['model'], [$preset['standard'], $preset['powerful']], true);
            $editor->update('llm-connector', [(string) $row['id']], [
                'api_badge_id' => $badge,
                'turbo' => $chat ? $turbo : 0,
                'max_tokens' => $chat ? $tokens : 500,
            ]);
        }
    }

    /**
     * Keep custom connectors intact. Reuse a matching connection with the requested Turbo, else add one.
     * New OpenRouter rows copy the shipped sampling choices but never Turbo, which only the caller decides.
     */
    private static function connector(Connection $db, EntityEditor $editor, string $url, string $driver, string $model, ?int $badge,
        int $turbo, int $maxTokens = 500, int $jsonSchema = 0): int
    {
        $reuse = $db->fetchOne('SELECT id FROM core_llm_connector WHERE url = ? AND driver = ? AND model = ? AND turbo = ?
            AND api_badge_id IS NOT DISTINCT FROM ? ORDER BY id LIMIT 1', [$url, $driver, $model, $turbo, $badge]);
        if ($reuse !== false) {
            return (int) $reuse;
        }
        $values = ['label' => $model, 'driver' => $driver, 'url' => $url, 'model' => $model, 'api_badge_id' => $badge,
            'max_tokens' => $maxTokens, 'enforce_json' => 0, 'json_schema' => $jsonSchema, 'prefill_json' => 0, 'reasoning_model' => 0,
            'turbo' => $turbo, 'metadata' => ['disable_streaming' => false]];
        if ($driver === 'openrouterjson') {
            $row = $db->fetchAssociative('SELECT * FROM core_llm_connector WHERE url = ? AND driver = ? AND model = ? ORDER BY id LIMIT 1',
                [$url, $driver, $model]);
            if (!$row) {
                throw EditError::conflict('A default OpenRouter connector is missing. Check LLM Connectors.');
            }
            foreach (['provider', 'service', 'reasoning_model', 'enforce_json', 'json_schema', 'temperature'] as $field) {
                $values[$field] = $row[$field];
            }
            $values['metadata'] = json_decode($row['metadata'] ?? '{}', true);
        }
        return (int) $editor->create('llm-connector', $values)['id'];
    }

    /** Bound model discovery and the optional sample request. Never follow redirects or return raw errors. */
    private static function request(string $url, string $secret, ?array $payload = null): array
    {
        $handle = curl_init($url);
        $data = '';
        $headers = ['Content-Type: application/json'];
        if ($secret !== '') {
            $headers[] = 'Authorization: Bearer ' . $secret;
        }
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$data): int {
                if (strlen($data) + strlen($bytes) > 4194304) {
                    return 0;
                }
                $data .= $bytes;
                return strlen($bytes);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        if (!curl_exec($handle) || curl_getinfo($handle, CURLINFO_HTTP_CODE) !== 200 || !is_array($reply = json_decode($data, true))) {
            throw EditError::invalid('No usable response. Check the service, key and model ID.');
        }
        return $reply;
    }
}
