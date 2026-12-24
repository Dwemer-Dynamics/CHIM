<?php

/**
 * llm(): lets a plugin call one of the user's chat connectors, or ask a decision model to pick an option.
 *
 * The call blocks until the reply is complete, so it belongs in workers, routes and
 * deferred hooks. Inside a filter, event or action the game waits on it throws a LogicException. It uses core's fallback order:
 * the chosen connector first, then the Global dialogue fallback connector once. decide() uses the decision service,
 * including its Small background fallback.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Core\DbManager\Database;
use Chim\Drivers\Llm\LLMFailover;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Managers\PluginManager\PluginHost;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class LlmService
{
    private const ROLES = ['system', 'user', 'assistant'];
    private const OPTIONS = ['max_tokens', 'temperature', 'json'];
    private const MAX_TOKENS = 32000;
    private const TOTAL_TIMEOUT_SECONDS = 120.0;
    private const DECIDE_OPTIONS = ['allow_none', 'none_description', 'timeout_ms'];

    /**
     * @param Closure(string, string): int $connectorOf Returns the connector id a setting of the given type
     *        (llm_connector or decision_connector) holds; 0 means none.
     *
     * @internal Built by the plugin context; plugins call $context->llm().
     */
    public function __construct(private readonly string $pluginId, private readonly Closure $connectorOf)
    {
    }

    /**
     * Sends the messages to the connector the setting points at and returns the reply text.
     *
     * $connectorSetting names a setting of type llm_connector; null, or a setting holding 0, uses the Global dialogue
     * connector. Options: max_tokens (1 to 32000), temperature (0 to 2), json (ask for one JSON object).
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array{max_tokens?: int, temperature?: float|int, json?: bool} $options
     * @throws InvalidArgumentException When a message, the setting or an option is not acceptable.
     * @throws LlmCallFailedException When the connector cannot be used or every route failed.
     * @throws LogicException When called inside a filter, event or action the game waits on.
     */
    public function chat(array $messages, ?string $connectorSetting = null, array $options = []): string
    {
        if (PluginHost::inSynchronousHook()) {
            throw new LogicException('llm()->chat() blocks for seconds, so it cannot run in a filter, event or action the game waits on.'
                . ' Call it from a deferred event, a worker or a route.');
        }
        if ($messages === [] || !array_is_list($messages)) {
            throw new InvalidArgumentException('chat() needs at least one message.');
        }
        foreach ($messages as $message) {
            if (!is_array($message) || !in_array($message['role'] ?? null, self::ROLES, true) || !is_string($message['content'] ?? null)) {
                throw new InvalidArgumentException('Every message needs a role (system, user or assistant) and a text content.');
            }
        }
        $unknown = array_diff(array_keys($options), self::OPTIONS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown chat() option: ' . implode(', ', $unknown) . '.');
        }
        $providerOptions = [];
        if (array_key_exists('max_tokens', $options)) {
            if (!is_int($options['max_tokens']) || $options['max_tokens'] < 1 || $options['max_tokens'] > self::MAX_TOKENS) {
                throw new InvalidArgumentException('max_tokens is a whole number from 1 to ' . self::MAX_TOKENS . '.');
            }
            $providerOptions['max_tokens'] = $options['max_tokens'];
        }
        if (array_key_exists('temperature', $options)) {
            if ((!is_int($options['temperature']) && !is_float($options['temperature'])) || $options['temperature'] < 0 || $options['temperature'] > 2) {
                throw new InvalidArgumentException('temperature is a number from 0 to 2.');
            }
            $providerOptions['temperature'] = (float) $options['temperature'];
        }
        if (array_key_exists('json', $options) && !is_bool($options['json'])) {
            throw new InvalidArgumentException('json is true or false.');
        }
        $selected = $connectorSetting === null ? 0 : ($this->connectorOf)($connectorSetting, 'llm_connector');

        try {
            Database::boot();
            $connectorId = $selected > 0 ? $selected : NpcDialogueModel::connectorFor(null, NpcDialogueModel::activeMode())['connector_id'];
            $backup = (new ConfigManager())->get(ConfigManager::DIALOGUE_FALLBACK_CONNECTOR_ID);
            $request = new LLMRequest(
                messages: $messages,
                stream: false,
                jsonMode: ($options['json'] ?? false) === true,
                // Nothing arrives until a non-streamed reply is complete, so the read limit must not be shorter.
                readTimeout: self::TOTAL_TIMEOUT_SECONDS,
                totalTimeout: self::TOTAL_TIMEOUT_SECONDS,
                options: $providerOptions,
                meta: ['purpose' => 'plugin:' . $this->pluginId, 'omit_payload_logs' => true],
            );
            $response = LLMFailover::forDialogue(
                is_int($connectorId) ? $connectorId : null,
                is_int($backup) ? $backup : null,
                new DatabaseLlmRequestRecorder()
            )->run($request, static fn (): Closure => static fn (): bool => true);
        } catch (Throwable $exception) {
            throw new LlmCallFailedException('The LLM call failed (' . $exception::class . ').', 0, $exception);
        }
        if ($response === null) {
            throw new LlmCallFailedException('The LLM call was cancelled.');
        }

        return $response->content;
    }

    /**
     * Asks a decision model to pick one of a closed list of choices, and always answers.
     *
     * The answer is the model's choice when it is usable and sure enough, otherwise $fallback; "source" and "reason"
     * say which. A model failure never throws. $purpose is lowercase dotted words, logged as
     * decision.plugin.<id>.<purpose>. $choices holds 1 to 12 entries, each a unique "id" and a one-line
     * "description" of at most 300 characters; the instruction is at most 2,000 characters and the context is sent as
     * JSON the model treats as untrusted text.
     *
     * $connectorSetting names a setting of type decision_connector; null, or a setting holding 0, uses the Global
     * Decisions connector. Options: allow_none (true makes "none" a possible answer and fallback), none_description
     * (one line saying when nothing should happen; needs allow_none) and timeout_ms (200 to 10000).
     *
     * @param array<string, mixed> $context
     * @param list<array{id: string, description: string}> $choices
     * @param array{allow_none?: bool, none_description?: string, timeout_ms?: int} $options
     * @return array{chosen: string, source: string, reason: ?string, probability: float, options: list<array{id: string, probability: float}>, duration_ms: int}
     * @throws InvalidArgumentException When the question, the setting or an option is not acceptable.
     * @throws LogicException When called inside a filter, event or action the game waits on.
     */
    public function decide(
        string $purpose,
        string $instruction,
        array $context,
        array $choices,
        string $fallback,
        ?string $connectorSetting = null,
        array $options = [],
    ): array {
        if (PluginHost::inSynchronousHook()) {
            throw new LogicException('llm()->decide() waits for a model, so it cannot run in a filter, event or action the game waits on.'
                . ' Call it from a deferred event, a worker or a route.');
        }
        $unknown = array_diff(array_keys($options), self::DECIDE_OPTIONS);
        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown decide() option: ' . implode(', ', $unknown) . '.');
        }
        if (array_key_exists('allow_none', $options) && !is_bool($options['allow_none'])) {
            throw new InvalidArgumentException('allow_none is true or false.');
        }
        if (array_key_exists('none_description', $options) && !is_string($options['none_description'])) {
            throw new InvalidArgumentException('none_description is a text.');
        }
        if (array_key_exists('timeout_ms', $options) && !is_int($options['timeout_ms'])) {
            throw new InvalidArgumentException('timeout_ms is a whole number of milliseconds.');
        }
        // The question checks every part of itself before any model call.
        $question = new ChoiceQuestion(
            purpose: 'plugin.' . str_replace('-', '_', $this->pluginId) . '.' . $purpose,
            instruction: $instruction,
            context: $context,
            options: $choices,
            fallback: $fallback,
            allowNone: $options['allow_none'] ?? false,
            timeoutMs: $options['timeout_ms'] ?? null,
            noneDescription: $options['none_description'] ?? null,
        );
        $selected = $connectorSetting === null ? 0 : ($this->connectorOf)($connectorSetting, 'decision_connector');

        Database::boot();
        $service = $selected > 0 ? TypedChoice::forDecisionConnector($selected) : TypedChoice::forConnector();
        $result = $service->choose($question);

        return [
            'chosen' => $result->chosen,
            'source' => $result->source,
            'reason' => $result->reason,
            'probability' => $result->probabilityOf($result->chosen),
            'options' => $result->options,
            'duration_ms' => $result->durationMs,
        ];
    }
}
