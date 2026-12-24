<?php

/**
 * Decides which global API key providers a connector may use, from its saved kind, driver and URL only.
 *
 * Each connector driver allows a fixed family of DwemerDistro Core provider
 * IDs, limited to the IDs Core's CHIM contract names. A linked badge is
 * usable by a connector only when the provider it was bound for is in that
 * family and the key's origin is exactly the origin of the URL the driver
 * calls. An openaijson LLM connector may use a Ploofy global key; speech,
 * vision and the other drivers keep their own families. Labels are never
 * read, no provider is guessed from a URL, and a refused key is never
 * retried under another provider. A decision
 * connector whose effective decisions endpoint is on a known decisions
 * origin (DECISION_ORIGINS: OpenRouter, NanoGPT) may use that service's keys
 * there; drivers without a family (decision connectors on any other host,
 * local TTS services and local Whisper) keep working with the key on their
 * own badge only.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Tts\TTSWrapper;

final class ApiKeyPolicy
{
    public const KINDS = ['llm', 'tts', 'stt', 'itt'];

    /** The driver name policy uses for LLM decision connectors off the known decisions origins, which never take a global key. */
    public const DECISION_DRIVER = 'decision';

    /** The driver name policy uses for LLM decision connectors whose decisions endpoint is on OpenRouter's official origin. */
    public const OPENROUTER_DECISION_DRIVER = 'decision_openrouter';

    /** The driver name policy uses for LLM decision connectors whose decisions endpoint is on NanoGPT's official origin. */
    public const NANOGPT_DECISION_DRIVER = 'decision_nanogpt';

    /**
     * Exact HTTPS decisions origin => [policy driver, providers whose global keys it may use]. A new known host is one row.
     *
     * The key's origin must still be exactly the row's origin, so no other host receives it. OpenRouter takes only
     * OpenRouter keys; NanoGPT takes the keys of the openaijson NanoGPT chat connectors, without Ploofy. Kept out of
     * table() so clients offer no new choice.
     */
    private const DECISION_ORIGINS = [
        'https://openrouter.ai' => [self::OPENROUTER_DECISION_DRIVER, ['openrouter']],
        'https://api.nano-gpt.com' => [self::NANOGPT_DECISION_DRIVER, ['openai', 'custom_openai']],
    ];

    /** Kind => connector driver => the Core provider IDs whose global keys it may use. */
    private const PROVIDERS = [
        'llm' => [
            // Ploofy speaks the OpenAI chat API, so its global key belongs to this driver alone.
            'openaijson' => ['openai', 'custom_openai', 'ploofy'],
            'openrouterjson' => ['openrouter'],
        ],
        'tts' => [
            'inworld' => ['inworld'],
            'cartesia' => ['cartesia'],
        ],
        'stt' => [
            'openai' => ['openai', 'custom_openai'],
            'deepgram' => ['deepgram'],
            'inworld' => ['inworld'],
        ],
        'itt' => [
            'openrouter' => ['openrouter'],
            'openai' => ['openai'],
            'local' => ['custom_openai'],
        ],
    ];

    /**
     * Returns the Core providers whose global keys a connector of this kind and driver may use.
     *
     * @return list<string>
     */
    public static function providers(string $kind, string $driver): array
    {
        // Music uses the single global default at dispatch. It has no editable badge binding.
        if ($kind === 'music') {
            return match ($driver) {
                'suno' => ['sunoapi'],
                'minimax' => ['fal'],
                'eleven' => ['elevenlabs'],
                default => [],
            };
        }
        if ($kind === 'llm') {
            foreach (self::DECISION_ORIGINS as [$decisionDriver, $providers]) {
                if ($driver === $decisionDriver) {
                    return $providers;
                }
            }
        }

        return self::PROVIDERS[$kind][$driver] ?? [];
    }

    /**
     * Returns the whole policy, for clients that offer only allowed choices.
     *
     * @return array<string, array<string, list<string>>>
     */
    public static function table(): array
    {
        return self::PROVIDERS;
    }

    /**
     * Tells whether a key bound for $provider may serve a connector of this kind and driver.
     */
    public static function allows(string $kind, string $driver, ?string $provider): bool
    {
        return $provider !== null && in_array($provider, self::providers($kind, $driver), true);
    }

    /**
     * Describes how a saved connector uses a key: its driver for policy, the URL its driver calls and that URL's origin.
     *
     * $row holds the saved driver and url columns, and model for LLM connectors.
     * The endpoint is exactly the URL the runtime driver sends to, so a key is
     * resolved and bound for the actual call, never for a URL a client typed.
     * A decision connector's endpoint is DecisionModelDriver's effective URL
     * (a legacy OpenRouter chat URL maps to the decisions URL); only when that
     * URL is exactly on a DECISION_ORIGINS origin may it take that service's
     * keys. On any other host it takes only the key on its own badge.
     *
     * @param array<string, mixed> $row
     * @return array{kind: string, driver: string, endpoint: string, origin: ?string, providers: list<string>}
     */
    public static function connectorUse(string $kind, array $row): array
    {
        $driver = strtolower(trim((string) ($row['driver'] ?? '')));
        $url = trim((string) ($row['url'] ?? ''));
        if ($kind === 'llm' && LLMWrapper::isDecisionOnly(is_string($row['model'] ?? null) ? $row['model'] : null, parse_url($url) ?: [])) {
            $effective = DecisionModelDriver::effectiveEndpoint($url);
            $url = $effective ?? $url;
            $origin = $effective === null ? null : self::origin($effective);
            $driver = self::DECISION_ORIGINS[$origin ?? ''][0] ?? self::DECISION_DRIVER;
        }
        if ($kind === 'tts') {
            $url = TTSWrapper::effectiveUrl($driver, $url);
        }

        return ['kind' => $kind, 'driver' => $driver, 'endpoint' => $url, 'origin' => self::origin($url),
            'providers' => self::providers($kind, $driver)];
    }

    /**
     * Returns the origin of an HTTP(S) URL as scheme://host[:port], lower case and without a default port.
     */
    public static function origin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $port = $parts['port'] ?? null;
        $default = $scheme === 'https' ? 443 : 80;

        return $scheme . '://' . $host . ($port === null || $port === $default ? '' : ':' . $port);
    }
}
