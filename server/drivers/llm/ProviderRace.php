<?php

/**
 * Chooses the upstream providers a Turbo connector races, and pins a request to one of them.
 *
 * Turbo works on services that serve one model through several independent
 * providers and let a request choose one: OpenRouter's chat endpoint and
 * NanoGPT. The providers that can serve the model are read from the service
 * and kept in a small file cache. They are ranked by how often each one won
 * this connector's recent races (from the request log), so the race settles on
 * the fastest providers by itself; a provider with no history yet is tried as
 * readily as one that wins half of its races. The connector's own provider,
 * when it is one of the candidates, always takes part.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Lib\Logger;
use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class ProviderRace
{
    // How many providers one request is sent to.
    private const LEGS = 3;
    private const OPENROUTER_CHAT_URL = 'https://openrouter.ai/api/v1/chat/completions';
    // How long a fetched provider list is used, and how long a failed fetch waits before it is retried.
    private const LIST_SECONDS = 6 * 3600;
    private const RETRY_SECONDS = 900;
    private const FETCH_TIMEOUT_MS = 2000;
    // The race history read for ranking.
    private const HISTORY_RACES = 60;
    private const HISTORY_DAYS = 7;
    // Four-bit providers answer fast but write noticeably worse text; they are used only when nothing else serves the model.
    private const LOW_PRECISION = ['fp4', 'int4'];

    /**
     * Returns the providers to race for one streamed request, best first, or an empty list when it is sent normally.
     *
     * A request is sent normally when Turbo is off, the service cannot pin a
     * provider, the caller chose its own routing, or fewer than two providers
     * serve the model.
     *
     * @param array<string, mixed> $requestOptions
     * @return list<string>
     */
    public static function providersFor(DriverSettings $settings, array $requestOptions): array
    {
        $service = self::serviceOf($settings);
        if (!$settings->turbo || $service === null || array_key_exists('provider', $requestOptions)) {
            return [];
        }
        $candidates = self::candidates($settings, $service);
        if (count($candidates) < 2) {
            return [];
        }

        $ranked = self::rank($candidates, self::history($settings->connectorId));
        $pinned = strtolower(trim((string) $settings->provider));
        if (in_array($pinned, $ranked, true)) {
            $ranked = array_values(array_unique([$pinned, ...$ranked]));
        }

        return array_slice($ranked, 0, self::LEGS);
    }

    /**
     * Returns the request body pinned to one provider, with no fallback to any other.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function pinTo(DriverSettings $settings, array $body, string $provider): array
    {
        $body['provider'] = self::serviceOf($settings) === 'nanogpt'
            ? ['only' => [$provider], 'allow_fallbacks' => false]
            : ['order' => [$provider], 'allow_fallbacks' => false];

        return $body;
    }

    /**
     * Returns the service a connector reaches when it can pin providers: "openrouter", "nanogpt", or null.
     */
    private static function serviceOf(DriverSettings $settings): ?string
    {
        $host = strtolower((string) parse_url($settings->url, PHP_URL_HOST));
        // A model variant such as ":nitro" or ":free" already chooses its own providers.
        if (str_contains($settings->model, ':')) {
            return null;
        }
        if ($settings->driver === 'openrouterjson' && rtrim($settings->url, '/') === self::OPENROUTER_CHAT_URL) {
            return 'openrouter';
        }
        if ($host === 'nano-gpt.com' || str_ends_with($host, '.nano-gpt.com')) {
            return 'nanogpt';
        }

        return null;
    }

    /**
     * Ranks the candidates by their share of races won, with a neutral start for providers that have not raced yet.
     *
     * Ties keep the service's own order, which for NanoGPT is fastest first by its published first-token time.
     *
     * @param list<string> $candidates
     * @param array<string, array{won: int, raced: int}> $history
     * @return list<string>
     */
    private static function rank(array $candidates, array $history): array
    {
        $scores = [];
        foreach ($candidates as $position => $provider) {
            $won = $history[$provider]['won'] ?? 0;
            $raced = $history[$provider]['raced'] ?? 0;
            $scores[$provider] = [($won + 1) / ($raced + 2), -$position];
        }
        uksort($scores, static fn (string $a, string $b): int => $scores[$b] <=> $scores[$a]);

        return array_keys($scores);
    }

    /**
     * Counts, per provider, the races this connector entered recently and how many of them it won.
     *
     * Legs stopped by a cancelled request say nothing about speed and are not counted.
     * Without a saved connector, or when the log cannot be read, there is no history.
     *
     * @return array<string, array{won: int, raced: int}>
     */
    private static function history(?int $connectorId): array
    {
        if ($connectorId === null) {
            return [];
        }
        try {
            $reports = LlmRequestLog::recentTurboReports(
                $connectorId,
                new DateTimeImmutable('-' . self::HISTORY_DAYS . ' days'),
                self::HISTORY_RACES
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'ProviderRace', ['event' => 'history_unreadable', 'error' => $exception::class]);

            return [];
        }

        $history = [];
        foreach ($reports as $report) {
            foreach ($report['providers'] ?? [] as $leg) {
                $provider = strtolower((string) ($leg['provider'] ?? ''));
                $outcome = $leg['outcome'] ?? 'stopped';
                if ($provider === '' || $outcome === 'stopped') {
                    continue;
                }
                $history[$provider] ??= ['won' => 0, 'raced' => 0];
                $history[$provider]['raced']++;
                if ($outcome === 'won') {
                    $history[$provider]['won']++;
                }
            }
        }

        return $history;
    }

    /**
     * Returns the providers that can serve the connector's model, from the cache or freshly from the service.
     *
     * A list that cannot be fetched is remembered as empty for a while, so a
     * service that is down costs one short wait, not one per reply.
     *
     * @return list<string>
     */
    private static function candidates(DriverSettings $settings, string $service): array
    {
        $cacheFile = sys_get_temp_dir() . '/chim-turbo-' . hash('sha256', $service . '|' . $settings->url . '|' . $settings->model) . '.json';
        $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && is_array($cached['providers'] ?? null) && ($cached['expires_at'] ?? 0) > time()) {
            return array_values(array_filter($cached['providers'], 'is_string'));
        }

        try {
            $providers = $service === 'nanogpt' ? self::fetchNanoGpt($settings) : self::fetchOpenRouter($settings);
            $lifetime = self::LIST_SECONDS;
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, 'ProviderRace', [
                'event' => 'provider_list_unavailable',
                'connector' => $settings->describe(),
                'error' => $exception->getMessage(),
            ]);
            $providers = [];
            $lifetime = self::RETRY_SECONDS;
        }

        $temporary = $cacheFile . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, json_encode(['expires_at' => time() + $lifetime, 'providers' => $providers])) !== false) {
            @rename($temporary, $cacheFile);
        }

        return $providers;
    }

    /**
     * Reads OpenRouter's endpoints for the model and keeps the ones Turbo may use.
     *
     * Endpoints that are down, flex and batch tiers (slow by design) and four-bit
     * endpoints (when better ones exist) are left out.
     *
     * @return list<string>
     */
    private static function fetchOpenRouter(DriverSettings $settings): array
    {
        $data = self::getJson('https://openrouter.ai/api/v1/models/' . $settings->model . '/endpoints', []);
        $usable = [];
        $lowPrecision = [];
        foreach ($data['data']['endpoints'] ?? [] as $endpoint) {
            $tag = strtolower(trim((string) ($endpoint['tag'] ?? '')));
            if ($tag === '' || ($endpoint['status'] ?? 0) < 0 || preg_match('#/(flex|batch)\b|:batch#', $tag) === 1) {
                continue;
            }
            if (in_array(strtolower((string) ($endpoint['quantization'] ?? '')), self::LOW_PRECISION, true)) {
                $lowPrecision[] = $tag;
            } else {
                $usable[] = $tag;
            }
        }

        return array_values(array_unique($usable === [] ? $lowPrecision : $usable));
    }

    /**
     * Reads NanoGPT's providers for the model, fastest first by its published first-token time.
     *
     * A model without provider selection has no candidates. Unavailable providers,
     * flex and batch tiers and four-bit providers (when better ones exist) are left out.
     *
     * @return list<string>
     */
    private static function fetchNanoGpt(DriverSettings $settings): array
    {
        $parts = parse_url($settings->url);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? 'api.nano-gpt.com');
        $headers = $settings->getApiKey() === '' ? [] : ['Authorization: Bearer ' . $settings->getApiKey()];
        $data = self::getJson($origin . '/api/models/' . rawurlencode($settings->model) . '/providers', $headers);
        if (($data['supportsProviderSelection'] ?? false) !== true) {
            return [];
        }

        $usable = [];
        $lowPrecision = [];
        foreach ($data['providers'] ?? [] as $entry) {
            $provider = strtolower(trim((string) ($entry['provider'] ?? '')));
            if ($provider === '' || ($entry['available'] ?? false) !== true || preg_match('#[-/](flex|batch)\b#', $provider) === 1) {
                continue;
            }
            $speed = is_numeric($entry['ttftMs'] ?? null) ? (float) $entry['ttftMs'] : INF;
            if (in_array(strtolower((string) ($entry['quantization'] ?? '')), self::LOW_PRECISION, true)) {
                $lowPrecision[$provider] = $speed;
            } else {
                $usable[$provider] = $speed;
            }
        }
        $chosen = $usable === [] ? $lowPrecision : $usable;
        asort($chosen);

        return array_keys($chosen);
    }

    /**
     * Fetches and decodes a JSON document with a short time limit.
     *
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private static function getJson(string $url, array $headers): array
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => self::FETCH_TIMEOUT_MS,
            CURLOPT_HTTPHEADER => ['Accept: application/json', ...$headers],
        ]);
        $body = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        if (!is_string($body) || $status !== 200) {
            throw new RuntimeException("Provider list request returned HTTP {$status}" . ($error === '' ? '' : ": {$error}"));
        }
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('Provider list was not valid JSON.');
        }

        return $data;
    }
}
