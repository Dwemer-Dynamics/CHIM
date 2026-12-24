<?php

/**
 * Sends one bounded profile-evolution report through the middle-term connector.
 *
 * The prompt and the reply are not written to the LLM request log. A saved
 * OpenRouter route cannot fall through to another upstream provider.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\LlmConnector;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\NullLlmRequestRecorder;
use Chim\Workers\TextCompletion;
use RuntimeException;

final class NpcProfileEvolutionCompletion implements TextCompletion
{
    // The report asks for at most this many answer tokens.
    public const MAX_TOKENS = 4096;
    private const READ_TIMEOUT_SECONDS = 60.0;
    private const TOTAL_TIMEOUT_SECONDS = 90.0;
    private const MAX_RESPONSE_BYTES = 65536;

    /**
     * Uses this saved connector. The transport is replaced only by tests.
     */
    public function __construct(
        private readonly LlmConnector $connector,
        private readonly ?HttpTransportInterface $transport = null
    ) {
    }

    /**
     * Sends the messages once and returns the reply with the connector secret removed.
     *
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<string, mixed> $meta
     */
    public function complete(array $messages, bool $json, array $meta): string
    {
        $wrapper = LLMWrapper::fromConnector($this->connector, $this->transport, new NullLlmRequestRecorder());
        $response = $wrapper->fastRequest(new LLMRequest(
            messages: $messages,
            stream: false,
            jsonMode: $json,
            connectTimeout: 5.0,
            readTimeout: self::READ_TIMEOUT_SECONDS,
            totalTimeout: self::TOTAL_TIMEOUT_SECONDS,
            maxResponseBytes: self::MAX_RESPONSE_BYTES,
            options: ['max_tokens' => self::MAX_TOKENS] + self::openRouterRouting($this->connector),
            meta: ['omit_payload_logs' => true] + $meta,
        ));
        $text = str_replace("\0", '', $response->content);
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException('The evolution report could not be read.');
        }
        // A reply that repeats the saved key, or a key too short to strip safely, is not returned.
        $safe = $wrapper->redactConnectorTestText($text);
        if (!is_string($safe)) {
            throw new RuntimeException('The evolution report could not be read.');
        }

        return $safe;
    }

    /**
     * Keeps an OpenRouter request on one upstream attempt.
     *
     * The saved provider stays the only preferred upstream. allow_fallbacks
     * is false either way, so a failure is reported instead of hidden by
     * another upstream. Other drivers are unchanged.
     *
     * @return array<string, mixed>
     */
    private static function openRouterRouting(LlmConnector $connector): array
    {
        $driver = strtolower(trim((string) $connector->getDriver()));
        $host = strtolower((string) parse_url(trim((string) $connector->getUrl()), PHP_URL_HOST));
        if ($driver !== 'openrouterjson' && $host !== 'openrouter.ai') {
            return [];
        }
        $provider = $driver === 'openrouterjson' ? trim((string) $connector->getProvider()) : '';

        return ['provider' => ($provider === '' ? [] : ['order' => [$provider]]) + ['allow_fallbacks' => false]];
    }
}
