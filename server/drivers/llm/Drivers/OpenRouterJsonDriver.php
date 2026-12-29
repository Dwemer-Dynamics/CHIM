<?php

/**
 * Adds OpenRouter's routing and sampling options to the OpenAI-compatible request.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Drivers;

use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\LLMRequest;

final class OpenRouterJsonDriver extends OpenAiJsonDriver
{
    private const APPLICATION_TITLE = 'CHIM';
    // Google models block content at their own default thresholds unless told otherwise.
    private const GOOGLE_SAFETY_CATEGORIES = [
        'HARM_CATEGORY_HARASSMENT',
        'HARM_CATEGORY_HATE_SPEECH',
        'HARM_CATEGORY_SEXUALLY_EXPLICIT',
        'HARM_CATEGORY_DANGEROUS_CONTENT',
    ];
    // Values OpenRouter accepts in reasoning.effort and reasoning.mode.
    private const REASONING_EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'];
    private const REASONING_MODES = ['standard', 'pro'];

    /**
     * Returns the driver name stored in the connector.
     */
    public function getName(): string
    {
        return 'openrouterjson';
    }

    /**
     * Adds the OpenRouter-only parameters to the common request body.
     *
     * The connector's provider value, such as "deepinfra/fp8", becomes the
     * preferred upstream provider. The reasoning object comes from the
     * connector's metadata.reasoning; "Reasoning Model Fix" (reasoning_model)
     * still asks the model to leave its reasoning text out of the reply when
     * metadata.reasoning does not set exclude itself.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @return array<string, mixed>
     */
    protected function buildRequestBody(LLMRequest $request, array $messages): array
    {
        $body = parent::buildRequestBody($request, $messages);

        $openRouterOptions = array_filter([
            'top_k' => $this->settings->topK,
            'min_p' => $this->settings->minP,
            'top_a' => $this->settings->topA,
            'repetition_penalty' => $this->settings->repetitionPenalty,
        ], static fn (mixed $value): bool => $value !== null);

        $provider = trim((string) $this->settings->provider);
        if ($provider !== '') {
            $openRouterOptions['provider'] = ['order' => [$provider]];
        }

        $reasoning = $this->buildReasoning();
        if ($reasoning !== []) {
            $openRouterOptions['reasoning'] = $reasoning;
        }

        // Hidden reasoning still consumes the answer budget. Use the effective limit after prompt overrides.
        if ($this->settings->model === 'deepseek/deepseek-v4.1-flash'
            && $this->settings->reasoningModel
            && ($this->settings->metadata['reasoning'] ?? []) === []
            && !array_intersect(['reasoning', 'reasoning_effort', 'include_reasoning', 'thinking'], array_keys($request->options))
            && self::usesShortJobBudget($request->meta['purpose'] ?? null, $body['max_tokens'] ?? null)
        ) {
            $openRouterOptions['reasoning'] = ['enabled' => false, 'exclude' => true];
        }

        if (($this->settings->metadata['block_none'] ?? false) === true && $this->isGoogleModel()) {
            $openRouterOptions['safety_settings'] = array_map(
                static fn (string $category): array => ['category' => $category, 'threshold' => 'BLOCK_NONE'],
                self::GOOGLE_SAFETY_CATEGORIES
            );
        }

        $openRouterOptions['usage'] = ['include' => true];

        // Options passed with the request take priority over connector defaults.
        return array_replace($body, array_diff_key($openRouterOptions, $request->options));
    }

    /** Match only the built-in short jobs at their shipped limits, including chat fallback for decisions. */
    private static function usesShortJobBudget(mixed $purpose, mixed $limit): bool
    {
        $starterLimit = in_array($limit, [300, 400, 500], true);

        return match ($purpose) {
            'player_auto_chat_suggestions' => $limit === 128,
            'player_auto_chat', 'player_auto_chat_continue', 'player_respeech', 'narrator_reply' => $limit === 384,
            'npc_bored.instruction', 'npc_bored', 'npc_greeting', 'combat_bark', 'companion_comment',
            'event_comment', 'quest_comment', 'book_comment', 'interact_planner', 'interact_reaction',
            'dialogue.director.scene', 'dialogue.director.scene.line', 'dialogue.director.line',
            'reply.rating.insight' => $starterLimit,
            default => $starterLimit && is_string($purpose) && str_starts_with($purpose, 'decision.')
                && !str_starts_with($purpose, 'decision.plugin.'),
        };
    }

    /**
     * Adds the header OpenRouter uses to show which application sent the request.
     *
     * @return array<string, string>
     */
    protected function buildHeaders(LLMRequest $request): array
    {
        return parent::buildHeaders($request) + ['X-Title' => self::APPLICATION_TITLE];
    }

    /**
     * Requires an API key in addition to the common settings, since OpenRouter rejects anonymous requests,
     * and a valid metadata.reasoning object when the connector has one.
     *
     * @throws DriverConfigurationException
     */
    protected function validateSettings(): void
    {
        parent::validateSettings();
        $this->validateReasoning();

        if ($this->settings->getApiKey() === '') {
            throw new DriverConfigurationException(
                "{$this->settings->describe()} needs an API key; assign an API badge to the connector."
            );
        }
    }

    /**
     * Builds OpenRouter's reasoning object from metadata.reasoning and the reasoning_model flag.
     *
     * Only the keys the connector sets are sent, so the model keeps its own
     * default for the rest. OpenRouter takes either effort or max_tokens, so
     * max_tokens wins when both are set. With enabled false only enabled and
     * exclude are sent.
     *
     * @return array<string, bool|int|string>
     */
    private function buildReasoning(): array
    {
        $configured = $this->settings->metadata['reasoning'] ?? null;
        $configured = is_array($configured) ? $configured : [];
        $reasoning = [];

        foreach (['enabled', 'exclude'] as $flag) {
            if (is_bool($configured[$flag] ?? null)) {
                $reasoning[$flag] = $configured[$flag];
            }
        }
        if (!array_key_exists('exclude', $reasoning) && $this->settings->reasoningModel) {
            $reasoning['exclude'] = true;
        }
        if (($reasoning['enabled'] ?? null) === false) {
            return $reasoning;
        }

        $maxTokens = $configured['max_tokens'] ?? null;
        if (is_int($maxTokens) && $maxTokens > 0) {
            $reasoning['max_tokens'] = $maxTokens;
        } elseif (is_string($configured['effort'] ?? null) && in_array($configured['effort'], self::REASONING_EFFORTS, true)) {
            $reasoning['effort'] = $configured['effort'];
        }
        if (is_string($configured['mode'] ?? null) && in_array($configured['mode'], self::REASONING_MODES, true)) {
            $reasoning['mode'] = $configured['mode'];
        }

        return $reasoning;
    }

    /**
     * Rejects a metadata.reasoning value OpenRouter would refuse or this driver would ignore.
     *
     * @throws DriverConfigurationException
     */
    private function validateReasoning(): void
    {
        if (!array_key_exists('reasoning', $this->settings->metadata) || $this->settings->metadata['reasoning'] === null) {
            return;
        }

        $reasoning = $this->settings->metadata['reasoning'];
        $where = "{$this->settings->describe()} metadata.reasoning";
        if (!is_array($reasoning) || ($reasoning !== [] && array_is_list($reasoning))) {
            throw new DriverConfigurationException("{$where} must be an object.");
        }

        $unknown = array_diff(array_keys($reasoning), ['enabled', 'effort', 'max_tokens', 'exclude', 'mode']);
        if ($unknown !== []) {
            throw new DriverConfigurationException(
                "{$where} has unknown keys: " . implode(', ', $unknown) . '. Use enabled, effort, max_tokens, exclude or mode.'
            );
        }
        foreach (['enabled', 'exclude'] as $flag) {
            if (isset($reasoning[$flag]) && !is_bool($reasoning[$flag])) {
                throw new DriverConfigurationException("{$where}.{$flag} must be true or false.");
            }
        }
        if (isset($reasoning['effort']) && !in_array($reasoning['effort'], self::REASONING_EFFORTS, true)) {
            throw new DriverConfigurationException("{$where}.effort must be one of: " . implode(', ', self::REASONING_EFFORTS) . '.');
        }
        if (isset($reasoning['max_tokens']) && (!is_int($reasoning['max_tokens']) || $reasoning['max_tokens'] < 1)) {
            throw new DriverConfigurationException("{$where}.max_tokens must be a whole number of at least 1.");
        }
        if (isset($reasoning['mode']) && !in_array($reasoning['mode'], self::REASONING_MODES, true)) {
            throw new DriverConfigurationException("{$where}.mode must be standard or pro.");
        }
    }

    /**
     * Returns whether the configured model is served by Google.
     */
    private function isGoogleModel(): bool
    {
        return preg_match('/google|gemini/i', $this->settings->model) === 1;
    }
}
