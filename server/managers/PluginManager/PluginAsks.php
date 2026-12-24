<?php

/**
 * Questions a plugin ships without PHP in its manifest's "content.asks" file, and their answers.
 *
 * The file is {"asks": [{"name", "kind", "prompt", "options", "fallback", "connector", "max_words"}, ...]}. "prompt"
 * names a Markdown file under assets/ whose {{name}} placeholders are filled from the args the game sends. A "talk"
 * ask sends the filled prompt to a chat connector (the plugin's llm_connector setting named by "connector", or the
 * Global dialogue connector) and answers its text; a "decide" ask asks CHIM's decision model (TypedChoice) to pick
 * yes or no, or one of the listed choices, and always answers, with the fallback when no model gives a usable answer.
 * The game asks through POST /api/v1/plugins/ask (CHIM_API.Ask). The registry carries the checked
 * asks with their prompt text, so a request never opens the files.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use Chim\Drivers\Stt\OpenMicRateLimit;
use Chim\Lib\Logger;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\PluginManager\Api\LlmService;
use Chim\Managers\PluginManager\Api\Payload\ApiResponse;
use Chim\Managers\PromptManager\PromptWording;
use JsonException;
use Throwable;

final class PluginAsks
{
    public const MAX_ASKS = 32;
    public const MAX_BYTES = 65536;
    /** The longest prompt file; a decide prompt must also fit the decision instruction (2,000 characters) once filled. */
    public const MAX_PROMPT_BYTES = 8192;
    public const MAX_CHOICES = ChoiceQuestion::MAX_OPTIONS;
    public const MAX_CHOICE_LENGTH = 60;
    public const DEFAULT_MAX_WORDS = 60;
    public const MAX_WORDS = 200;
    /** The longest talk answer, in characters, so the game's 4 KiB answer event always holds it. */
    public const MAX_TEXT_CHARACTERS = 1200;
    /** The args the game sends: a JSON object of at most this many bytes and values. */
    public const MAX_ARGS_BYTES = 2048;
    public const MAX_ARGS = 16;
    /** How many asks one plugin may run per minute; more answer 429 rate_limited. */
    public const MAX_PER_MINUTE = 12;

    private const KEYS = ['name', 'kind', 'prompt', 'options', 'fallback', 'connector', 'max_words'];
    private const NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,31}\z/';
    private const PROMPT_PATTERN = '#\Aassets/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_.-]+\.md\z#';
    private const DECIDE_INSTRUCTION_MAX = 2000;

    /**
     * Reads and checks one plugin's asks file; problems are added to $problems with $where in front.
     *
     * Each checked ask holds name, kind, prompt (the Markdown text), and for talk connector (a setting name or null)
     * and max_words, for decide options (list of choice texts; yes_no is ["yes", "no"]) and fallback. A file with any
     * problem is refused whole.
     *
     * @param array<string, array<string, mixed>> $settings The plugin's declared settings, to check "connector".
     * @param list<string> $problems
     * @return array<string, array<string, mixed>> Ask name => checked ask.
     */
    public static function read(string $file, string $where, string $directory, array $settings, array &$problems): array
    {
        $text = is_file($file) ? (string) file_get_contents($file, false, null, 0, self::MAX_BYTES + 1) : '';
        try {
            $data = json_decode($text, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        $list = is_array($data) ? ($data['asks'] ?? null) : null;
        if (strlen($text) > self::MAX_BYTES || !is_array($list) || !array_is_list($list) || count($list) > self::MAX_ASKS) {
            $problems[] = "{$where} must hold {\"asks\": [...]} with at most " . self::MAX_ASKS . ' asks.';

            return [];
        }
        $before = count($problems);
        $asks = [];
        foreach ($list as $index => $entry) {
            $at = "{$where} ask " . ($index + 1);
            if (!is_array($entry) || array_is_list($entry)) {
                $problems[] = "{$at} must be an object.";
                continue;
            }
            foreach (array_diff(array_keys($entry), self::KEYS) as $unknown) {
                $problems[] = "{$at}: unknown key \"{$unknown}\". The keys are: " . implode(', ', self::KEYS) . '.';
            }
            $name = $entry['name'] ?? null;
            if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                $problems[] = "{$at}: name must be 1 to 32 lowercase letters, digits or underscores, starting with a letter.";
                continue;
            }
            if (isset($asks[$name])) {
                $problems[] = "{$at}: name {$name} is listed twice.";
                continue;
            }
            $kind = $entry['kind'] ?? null;
            if ($kind !== 'talk' && $kind !== 'decide') {
                $problems[] = "{$at}: kind must be talk or decide.";
                continue;
            }
            $path = $entry['prompt'] ?? null;
            $promptFile = is_string($path) ? $directory . DIRECTORY_SEPARATOR . $path : '';
            if (!is_string($path) || preg_match(self::PROMPT_PATTERN, $path) !== 1 || str_contains($path, '..')
                || !is_file($promptFile) || filesize($promptFile) > self::MAX_PROMPT_BYTES) {
                $problems[] = "{$at}: prompt must name a .md file under assets/ of at most " . self::MAX_PROMPT_BYTES . ' bytes.';
                continue;
            }
            $prompt = trim((string) file_get_contents($promptFile));
            if ($prompt === '' || !mb_check_encoding($prompt, 'UTF-8')) {
                $problems[] = "{$at}: the prompt file must hold UTF-8 text.";
                continue;
            }
            $ask = ['name' => $name, 'kind' => $kind, 'prompt' => $prompt];
            if ($kind === 'talk') {
                $connector = $entry['connector'] ?? null;
                $maxWords = $entry['max_words'] ?? self::DEFAULT_MAX_WORDS;
                if ($connector !== null && (!is_string($connector) || ($settings[$connector]['type'] ?? null) !== 'llm_connector')) {
                    $problems[] = "{$at}: connector must name an llm_connector setting of the plugin.";
                }
                if (!is_int($maxWords) || $maxWords < 1 || $maxWords > self::MAX_WORDS) {
                    $problems[] = "{$at}: max_words must be a whole number from 1 to " . self::MAX_WORDS . '.';
                }
                if (array_key_exists('options', $entry) || array_key_exists('fallback', $entry)) {
                    $problems[] = "{$at}: options and fallback belong to a decide ask.";
                }
                $asks[$name] = $ask + ['connector' => $connector, 'max_words' => $maxWords];
                continue;
            }
            $options = $entry['options'] ?? 'yes_no';
            $choices = $options === 'yes_no' ? ['yes', 'no'] : $options;
            $valid = is_array($choices) && array_is_list($choices) && count($choices) >= 2 && count($choices) <= self::MAX_CHOICES
                && count(array_unique($choices, SORT_REGULAR)) === count($choices);
            foreach ($valid ? $choices : [] as $choice) {
                $valid = $valid && is_string($choice) && $choice !== ChoiceQuestion::NONE && mb_strlen($choice) >= 1
                    && mb_strlen($choice) <= self::MAX_CHOICE_LENGTH && preg_match('/\p{C}/u', $choice) !== 1 && trim($choice) === $choice;
            }
            if (!$valid) {
                $problems[] = "{$at}: options must be yes_no or a list of 2 to " . self::MAX_CHOICES . ' different one-line choices of at most '
                    . self::MAX_CHOICE_LENGTH . ' characters (not "none").';
                continue;
            }
            $fallback = $entry['fallback'] ?? ($options === 'yes_no' ? 'no' : $choices[0]);
            if (!in_array($fallback, $choices, true)) {
                $problems[] = "{$at}: fallback must be one of the options.";
            }
            if (array_key_exists('connector', $entry) || array_key_exists('max_words', $entry)) {
                $problems[] = "{$at}: connector and max_words belong to a talk ask; decide uses CHIM's decision model.";
            }
            $asks[$name] = $ask + ['options' => $choices, 'fallback' => $fallback];
        }

        return count($problems) === $before ? $asks : [];
    }

    /**
     * Runs one ask of an enabled plugin with the args the game sent, and returns the answer route callers get.
     *
     * 200 {"ask", "kind": "talk", "text"} or {"ask", "kind": "decide", "choice", "source", "reason", "probability"};
     * otherwise {"error": code}: 404 unknown_ask, 400 bad_args or missing_arg (a {{name}} without a value), 429
     * rate_limited, 503 model_failed (talk only; a decide ask answers its fallback instead).
     *
     * @param array<string, mixed> $plugin The plugin's compiled registry entry.
     * @param array<string, mixed> $args
     */
    public static function answer(string $pluginId, array $plugin, string $name, array $args, ?OpenMicRateLimit $limit = null): ApiResponse
    {
        $ask = $plugin['asks'][$name] ?? null;
        if (!is_array($ask)) {
            return new ApiResponse(404, ['error' => 'unknown_ask']);
        }
        $replacements = [];
        foreach ($args as $key => $value) {
            if (!is_string($key) || !(is_string($value) || is_int($value) || is_float($value) || is_bool($value))) {
                return new ApiResponse(400, ['error' => 'bad_args']);
            }
            $replacements['{{' . $key . '}}'] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        $prompt = PromptWording::resolve("plugin.{$pluginId}.ask.{$name}", (string) $ask['prompt'], $replacements);
        if (preg_match('/\{\{[a-z][a-z0-9_]*\}\}/i', $prompt) === 1) {
            return new ApiResponse(400, ['error' => 'missing_arg']);
        }
        $limit ??= new OpenMicRateLimit(__DIR__ . '/../../cache/plugin-ask-' . $pluginId . '.json');
        if (!$limit->admit(self::MAX_PER_MINUTE)) {
            Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' is over its ask rate; ask {$name} was refused.");

            return new ApiResponse(429, ['error' => 'rate_limited']);
        }

        return $ask['kind'] === 'talk' ? self::talk($pluginId, $plugin, $ask, $prompt) : self::decide($pluginId, $ask, $prompt, $args);
    }

    /**
     * Sends a talk ask's filled prompt to its chat connector and answers the text, cut to max_words.
     *
     * @param array<string, mixed> $plugin
     * @param array<string, mixed> $ask
     */
    private static function talk(string $pluginId, array $plugin, array $ask, string $prompt): ApiResponse
    {
        $maxWords = (int) $ask['max_words'];
        $llm = new LlmService($pluginId, static fn (string $setting): int => max(0, (int) ($plugin['settings'][$setting] ?? 0)));
        try {
            $text = $llm->chat([
                ['role' => 'system', 'content' => "Answer in at most {$maxWords} words of plain text, with no preamble."],
                ['role' => 'user', 'content' => $prompt],
            ], $ask['connector'], ['max_tokens' => min(4000, $maxWords * 4 + 32)]);
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'Plugins', "Plugin '{$pluginId}' ask {$ask['name']} failed: " . $exception->getMessage());

            return new ApiResponse(503, ['error' => 'model_failed']);
        }
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $text = mb_substr(implode(' ', array_slice($words, 0, $maxWords)), 0, self::MAX_TEXT_CHARACTERS);
        Logger::log(Logger::INFO, 'Plugins', "Plugin '{$pluginId}' ask {$ask['name']} answered " . mb_strlen($text) . ' characters.');

        return new ApiResponse(200, ['ask' => $ask['name'], 'kind' => 'talk', 'text' => $text]);
    }

    /**
     * Asks CHIM's decision model to pick one of a decide ask's options; the fallback answers when it cannot.
     *
     * @param array<string, mixed> $ask
     * @param array<string, mixed> $args
     */
    private static function decide(string $pluginId, array $ask, string $prompt, array $args): ApiResponse
    {
        if (mb_strlen($prompt) > self::DECIDE_INSTRUCTION_MAX) {
            return new ApiResponse(400, ['error' => 'prompt_too_long']);
        }
        $question = new ChoiceQuestion(
            purpose: 'plugin.' . str_replace('-', '_', $pluginId) . '.' . $ask['name'],
            instruction: $prompt,
            context: $args,
            options: array_map(static fn (string $choice): array => ['id' => $choice, 'description' => $choice], $ask['options']),
            fallback: (string) $ask['fallback'],
        );
        $result = TypedChoice::forConnector()->choose($question);

        return new ApiResponse(200, [
            'ask' => $ask['name'],
            'kind' => 'decide',
            'choice' => $result->chosen,
            'source' => $result->source,
            'reason' => $result->reason,
            'probability' => round($result->probabilityOf($result->chosen), 3),
        ]);
    }
}
