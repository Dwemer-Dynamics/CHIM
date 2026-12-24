<?php

/**
 * Provider administration for TTS Studio, following the HerikaServer voice page.
 *
 * The browser names a connector. Every provider call uses that connector's
 * stored URL and credential. Nothing in the request may supply an address,
 * and replies never include the address, the credential, or the workspace.
 * Local samples and provider voices stay separate. audio.cpp speaks the
 * sample by reference. The older local servers use /upload_sample and
 * DELETE /voices/{name}. Cartesia and Inworld keep a voice-id ledger in
 * configuration; unsync forgets it, and delete removes only a clone this
 * server created. The page repeats one voice at a time.
 */
declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

use Chim\Core\Entities\System\ApiBadge;
use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Drivers\CartesiaDriver;
use Chim\Drivers\Tts\Drivers\ChatterboxDriver;
use Chim\Drivers\Tts\Drivers\HiggsTtsDriver;
use Chim\Drivers\Tts\Drivers\InworldDriver;
use Chim\Drivers\Tts\Drivers\OmniVoiceDriver;
use Chim\Drivers\Tts\Drivers\PocketTtsDriver;
use Chim\Drivers\Tts\Drivers\XttsFastApiDriver;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Exception\TTSTimeoutException;
use Chim\Drivers\Tts\Http\CurlTtsTransport;
use Chim\Drivers\Tts\Http\TTSHttpTransportInterface;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Storage\AudioCacheInterface;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\TTSDriverInterface;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Lib\SharedKeyUnavailableException;
use Closure;
use DomainException;
use InvalidArgumentException;
use JsonException;

final class StudioAdmin
{
    public const LEDGER_KEY = StudioVoiceBindings::KEY;
    public const LANGUAGE_KEY = 'tts.studio.omnivoice_language';

    private const JSON_BYTES = 524288;
    private const CLONE_BYTES = 1048576;

    /** @var array<string, class-string<TTSDriverInterface>> */
    private const DRIVER_CLASSES = [
        'pockettts' => PocketTtsDriver::class,
        'chatterbox' => ChatterboxDriver::class,
        'xtts-fastapi' => XttsFastApiDriver::class,
        'higgs' => HiggsTtsDriver::class,
        'omnivoice' => OmniVoiceDriver::class,
        'cartesia' => CartesiaDriver::class,
        'inworld' => InworldDriver::class,
    ];

    private readonly VoiceSampleCache $samples;
    private readonly StudioExchange $exchange;
    private readonly StudioFallbackOverrides $fallbacks;
    private readonly TTSHttpTransportInterface $transport;
    private readonly AudioCacheInterface $audioCache;
    private readonly StudioStateStore $state;

    /**
     * @param Closure(TtsConnector, string, string): string|null $apiKeyResolver Replaces badge lookup in tests.
     */
    public function __construct(
        ?VoiceSampleCache $samples = null,
        ?StudioStateStore $state = null,
        ?TTSHttpTransportInterface $transport = null,
        ?AudioCacheInterface $audioCache = null,
        private readonly ?Closure $apiKeyResolver = null,
    ) {
        $this->samples = $samples ?? new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());
        $state ??= new ConfigStudioState();
        $this->fallbacks = new StudioFallbackOverrides($state);
        $this->transport = $transport ?? new CurlTtsTransport();
        $this->exchange = new StudioExchange($this->transport);
        $this->audioCache = $audioCache ?? new AudioCache(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'chim-tts-studio');
        $this->state = $state;
    }

    /**
     * Lists the Studio providers and supported saved connectors, without contacting a provider.
     *
     * @param iterable<TtsConnector> $connectors
     * @return array<string, mixed>
     */
    public function inventory(iterable $connectors): array
    {
        $order = array_flip(TTSWrapper::driverNames());
        $shown = [];
        foreach ($connectors as $connector) {
            if ($connector->getId() === null) {
                continue;
            }
            $driver = strtolower(trim((string) $connector->getDriver()));
            if (!isset($order[$driver])) {
                continue;
            }
            $shown[] = [
                'id' => (int) $connector->getId(),
                'label' => self::shown((string) $connector->getLabel()),
                'driver' => self::shown($driver),
                'provider' => StudioCatalog::idForDriver($driver),
                'endpoint_present' => TTSWrapper::effectiveUrl($driver, $connector->getUrl()) !== '',
                'credential_present' => $this->credentialPresent($connector),
                'workspace_present' => $this->workspacePresent($connector),
                'hinted_mode' => $this->hintedMode($connector),
            ];
        }
        usort($shown, static fn (array $first, array $second): int =>
            ($order[$first['driver']] <=> $order[$second['driver']]) ?: ($first['id'] <=> $second['id'])
        );

        return [
            'providers' => StudioCatalog::inventory(),
            'connectors' => $shown,
            'batch' => 'single',
        ];
    }

    /**
     * Reads whether the connector is configured and, for a local server, whether it answered.
     *
     * Cartesia and Inworld are not probed. A local probe never returns the address.
     *
     * @return array<string, mixed>
     */
    public function status(TtsConnector $connector): array
    {
        $provider = $this->provider($connector);
        $family = StudioCatalog::PROVIDERS[$provider]['family'];
        $base = [
            'connector_id' => (int) $connector->getId(),
            'provider' => $provider,
            'driver' => StudioCatalog::PROVIDERS[$provider]['driver'],
            'credential_present' => $this->credentialPresent($connector),
            'workspace_present' => $this->workspacePresent($connector),
            'endpoint_present' => $this->hasEndpoint($connector),
        ];
        if ($family === 'cloud') {
            $configured = $base['credential_present'] && $base['endpoint_present']
                && ($provider !== 'inworld' || $base['workspace_present']);

            return $base + [
                'configured' => $configured,
                'reachable' => null,
                'mode' => 'account',
                'detected_provider' => '',
                'code' => $configured ? 'configured' : 'not_configured',
                'message' => $configured ? 'The connector has the fields this provider requires.' : 'The connector is missing a credential or workspace.',
            ];
        }
        if (!$base['endpoint_present']) {
            return $base + [
                'configured' => false,
                'reachable' => false,
                'mode' => $this->hintedMode($connector),
                'detected_provider' => '',
                'code' => 'not_configured',
                'message' => 'No service address is stored for this connector.',
            ];
        }
        $found = match ($provider) {
            'higgs' => $this->probeHiggs($connector),
            'pockettts' => $this->probePocket($this->endpoint($connector), $connector->getMetadata() ?? []),
            default => $this->probeCompatible($this->endpoint($connector)),
        };
        $detected = (string) ($found['provider'] ?? '');
        $mismatch = $detected !== '' && $detected !== StudioCatalog::PROVIDERS[$provider]['driver'];
        $reachable = (bool) $found['reachable'] && !$mismatch;

        return $base + [
            'configured' => true,
            'reachable' => $reachable,
            'mode' => (string) $found['mode'],
            'detected_provider' => $detected,
            'code' => $mismatch ? 'identity_mismatch' : ($reachable ? 'connected' : 'not_connected'),
            'message' => $mismatch
                ? 'A different service answered.'
                : ($reachable ? 'The connector\'s service answered.' : 'The service did not answer.'),
        ];
    }

    /**
     * Lists local samples and, when the provider has a speaker route, the remote names.
     *
     * @return array<string, mixed>
     */
    public function speakers(TtsConnector $connector, ?string $language): array
    {
        $provider = $this->provider($connector);
        $mode = $this->operationMode($connector);
        if (!StudioCatalog::supports($provider, $mode, 'list_speakers')) {
            throw new DomainException('unsupported');
        }
        $local = $this->localSamples();
        $localIds = array_map(static fn (array $sample): string => (string) $sample['voice_id'], $local);
        if ($mode === 'audio_cpp') {
            $remote = $provider === 'higgs' ? $this->higgsNames($connector) : null;

            return $this->speakerReport($connector, $provider, $mode, null, $local, $localIds, $remote ?? [], $remote !== null);
        }
        if ($mode === 'account') {
            $this->requireCloud($connector, $provider);
            $remote = $provider === 'cartesia' ? $this->cartesiaNames($connector) : $this->inworldNames($connector);

            return $this->speakerReport($connector, $provider, $mode, null, $local, $localIds, $remote, true);
        }
        $language = $provider === 'omnivoice' ? $this->omnivoiceLanguage($connector, $language, true) : null;
        $remote = $this->remoteSpeakers($connector, $language);

        return $this->speakerReport($connector, $provider, $mode, $language, $local, $localIds, $remote, true);
    }

    /**
     * Lists OmniVoice libraries. A language also switches the service's active library.
     *
     * @return array<string, mixed>
     */
    public function libraries(TtsConnector $connector, ?string $language): array
    {
        $provider = $this->provider($connector);
        if ($provider !== 'omnivoice') {
            throw new DomainException('unsupported');
        }
        $endpoint = $this->endpoint($connector);
        $libraries = $this->fetchLibraries($endpoint);
        $switched = false;
        if ($language !== null) {
            $reply = $this->call('POST', $endpoint . '/active_language', ['Content-Type' => 'application/json', 'Accept' => 'application/json'], json_encode(['language' => $language], JSON_THROW_ON_ERROR), 5.0, 20.0, self::JSON_BYTES);
            if ($reply['status'] < 200 || $reply['status'] >= 300) {
                throw new DomainException('provider_failed');
            }
            $this->rememberLanguage((int) $connector->getId(), $language);
            $switched = true;
            $libraries = $this->fetchLibraries($endpoint);
        }
        $selected = $this->omnivoiceLanguage($connector, $language, false);
        if ($selected === 'en' && $libraries !== []) {
            foreach ($libraries as $library) {
                if ($library['active'] === true) {
                    $selected = $library['id'];
                    break;
                }
            }
        }

        return [
            'connector_id' => (int) $connector->getId(),
            'provider' => 'omnivoice',
            'libraries' => $libraries,
            'selected' => $selected,
            'speech_language' => $this->metadataLanguage($connector),
            'switched_remote_library' => $switched,
            'truncated' => $this->librariesTruncated,
        ];
    }

    /**
     * Runs one voice operation. Sync and resync of a local server are the same upload.
     *
     * @return array<string, mixed>
     */
    public function voice(TtsConnector $connector, string $voiceId, string $operation, ?string $language): array
    {
        if (!in_array($operation, ['sync', 'resync', 'unsync', 'delete'], true)) {
            throw new DomainException('invalid_input');
        }
        $provider = $this->provider($connector);
        $mode = $this->operationMode($connector);
        if (!StudioCatalog::supports($provider, $mode, $operation)) {
            throw new DomainException('unsupported');
        }
        if ($mode === 'account') {
            return $this->state->locked(fn (): array => $this->cloudVoice($connector, $provider, $voiceId, $operation));
        }
        $language = $provider === 'omnivoice' ? $this->omnivoiceLanguage($connector, $language, true) : null;
        if ($operation === 'delete') {
            return $this->deleteLocal($connector, $provider, $voiceId, $language);
        }

        return $this->uploadLocal($connector, $provider, $voiceId, $language, $operation);
    }

    /**
     * On first speech a key alone can reuse a unique account voice. A workspace is
     * still mandatory for creating voices and for all manual Studio operations.
     */
    public function prepareAccountVoice(TtsConnector $connector, string $voiceId, bool $lookupOnly = false): void {
        $provider = $this->provider($connector);
        // Only the original voice may create a clone. A substitute can reuse an existing account voice.
        if ($lookupOnly && $provider !== 'inworld') {
            throw new DomainException('unsupported');
        }
        if (!$lookupOnly && ($provider !== 'inworld' || $this->workspacePresent($connector))) {
            $this->voice($connector, $voiceId, 'sync', null);

            return;
        }
        if (!$this->hasEndpoint($connector) || !$this->credentialPresent($connector)) {
            throw new DomainException('not_configured');
        }
        $this->state->locked(function () use ($connector, $voiceId): void {
            // Check again under the same lock as manual sync. Never create from an unscoped lookup.
            if ($this->binding($connector, $voiceId) !== null) {
                return;
            }
            $found = $this->findInworld($connector, $voiceId);
            if ($found === '') {
                // A complete list with no match is distinct from an unconfigured connector.
                throw new DomainException('voice_not_found');
            }
            $this->putBinding($connector, $voiceId, $found, false, '');
        });
    }

    /**
     * Forgets the cached cloud voice IDs for one connector. Local samples stay.
     *
     * @return array<string, mixed>
     */
    public function clearCache(TtsConnector $connector): array
    {
        $provider = $this->provider($connector);
        $mode = $provider === 'pockettts' ? 'standard' : ($this->family($provider) === 'cloud' ? 'account' : 'standard');
        if ($provider === 'pockettts') {
            $mode = $this->hintedMode($connector) === 'audio_cpp' ? 'audio_cpp' : 'standard';
        }
        if (!StudioCatalog::supports($provider, $mode, 'clear_cache')) {
            throw new DomainException('unsupported');
        }
        return $this->state->locked(function () use ($connector, $provider): array {
            $ledger = $this->ledger();
            unset($ledger[(string) $connector->getId()]);
            $this->state->write(self::LEDGER_KEY, $ledger);

            return $this->result($connector, $provider, '', 'clear_cache', true, 'succeeded', 'cache_cleared', false, false, null, 'Cached voice IDs for this connector were forgotten.');
        });
    }

    /**
     * Speaks the donor test sentence. A failed local or cloud voice is prepared once and tried again.
     *
     * This is not an audition: pronunciation rules are not applied, and a WAV
     * here does not by itself prove the game would use that voice.
     *
     * @return array{audio: string, prepared: string}
     */
    public function providerTest(TtsConnector $connector, string $voiceId, ?string $language): array
    {
        $provider = $this->provider($connector);
        $mode = $this->operationMode($connector);
        if (!StudioCatalog::supports($provider, $mode, 'test')) {
            throw new DomainException('unsupported');
        }
        if ($mode === 'account') {
            return $this->state->locked(fn (): array => $this->testVoice($connector, $provider, $mode, $voiceId, $language));
        }

        return $this->testVoice($connector, $provider, $mode, $voiceId, $language);
    }

    /** Tests one voice and prepares a missing donor-compatible voice when required. */
    private function testVoice(TtsConnector $connector, string $provider, string $mode, string $voiceId, ?string $language): array
    {
        $prepared = 'none';
        $spokenAs = $voiceId;
        if ($mode === 'account') {
            $this->requireCloud($connector, $provider);
            $binding = $this->binding($connector, $voiceId);
            if ($binding === null) {
                $synced = $this->cloudVoice($connector, $provider, $voiceId, 'sync');
                if ($synced['success'] !== true) {
                    throw new DomainException('provider_failed');
                }
                $binding = $this->binding($connector, $voiceId);
                $prepared = (string) ($synced['effect'] === 'linked' ? 'linked' : 'cloned');
            }
            if ($binding === null) {
                throw new DomainException('provider_failed');
            }
            $spokenAs = $binding['provider_voice_id'];
        }
        if ($mode === 'audio_cpp' && $this->samples->find($voiceId) === null
            && ($provider !== 'higgs' || !in_array($voiceId, $this->higgsNames($connector) ?? [], true))) {
            throw new DomainException('unknown_sample');
        }
        try {
            $audio = $this->speak($connector, $spokenAs, $mode === 'audio_cpp');
        } catch (DomainException $exception) {
            if ($exception->getMessage() !== 'provider_failed' || $prepared !== 'none' || $mode === 'audio_cpp') {
                throw $exception;
            }
            if ($mode === 'account') {
                // A failed account-only preview cannot be repaired by rebuilding from a sample.
                if ($provider === 'inworld' && $this->samples->find($voiceId) === null) {
                    throw $exception;
                }
                $synced = $this->cloudVoice($connector, $provider, $voiceId, 'resync');
                if ($synced['success'] !== true) {
                    throw new DomainException('provider_failed');
                }
                $binding = $this->binding($connector, $voiceId) ?? throw new DomainException('provider_failed');
                $prepared = 'cloned';
                $audio = $this->speak($connector, $binding['provider_voice_id'], false);
            } else {
                $uploaded = $this->uploadLocal($connector, $provider, $voiceId, $provider === 'omnivoice' ? $this->omnivoiceLanguage($connector, $language, true) : null, 'sync');
                if ($uploaded['success'] !== true) {
                    throw new DomainException('provider_failed');
                }
                $prepared = 'uploaded';
                $audio = $this->speak($connector, $voiceId, false);
            }
        }

        return ['audio' => $audio, 'prepared' => $prepared];
    }

    /**
     * @return array{consumed_by_runtime: true, races: list<array<string, mixed>>}
     */
    public function fallbacks(): array
    {
        return $this->fallbacks->matrix();
    }

    /**
     * @param array<string, mixed> $submitted
     * @return array{consumed_by_runtime: true, races: list<array<string, mixed>>}
     */
    public function saveFallbacks(array $submitted): array
    {
        return $this->fallbacks->save($submitted);
    }

    /**
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public static function readJson(string $body, int $maxBytes, array $keys): array
    {
        if (strlen($body) > $maxBytes) {
            throw new DomainException('too_large');
        }
        try {
            $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('invalid_input');
        }
        if (!is_array($input) || array_is_list($input) || count($input) !== count($keys) || array_diff($keys, array_keys($input)) !== []) {
            throw new DomainException('invalid_input');
        }

        return $input;
    }

    public static function connectorId(mixed $value): int
    {
        if (!is_int($value) || $value <= 0) {
            throw new DomainException('invalid_input');
        }

        return $value;
    }

    public static function language(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new DomainException('invalid_input');
        }
        $clean = strtolower((string) preg_replace('/[^a-z\-]/i', '', trim($value)));
        if ($clean === '' || strlen($clean) > 32) {
            throw new DomainException('invalid_input');
        }

        return $clean;
    }

    public static function operation(mixed $value): string
    {
        if (!is_string($value) || !in_array($value, ['sync', 'resync', 'unsync', 'delete'], true)) {
            throw new DomainException('invalid_input');
        }

        return $value;
    }

    private function provider(TtsConnector $connector): string
    {
        $id = StudioCatalog::idForDriver((string) $connector->getDriver());
        if ($id === null || $connector->getId() === null) {
            throw new DomainException('unsupported');
        }

        return $id;
    }

    private function family(string $provider): string
    {
        return StudioCatalog::PROVIDERS[$provider]['family'];
    }

    private function operationMode(TtsConnector $connector): string
    {
        $provider = $this->provider($connector);
        if ($this->family($provider) === 'cloud') {
            return 'account';
        }
        if ($provider === 'higgs') {
            return 'audio_cpp';
        }
        if ($provider !== 'pockettts') {
            return 'standard';
        }
        if (!$this->hasEndpoint($connector)) {
            return $this->hintedMode($connector) ?? 'standard';
        }

        return (string) $this->probePocket($this->endpoint($connector), $connector->getMetadata() ?? [])['mode'];
    }

    private function hasEndpoint(TtsConnector $connector): bool
    {
        return TTSWrapper::effectiveUrl(strtolower(trim((string) $connector->getDriver())), $connector->getUrl()) !== '';
    }

    private function endpoint(TtsConnector $connector): string
    {
        $driver = strtolower(trim((string) $connector->getDriver()));
        $url = rtrim(TTSWrapper::effectiveUrl($driver, $connector->getUrl()), '/');
        $parts = parse_url($url);
        $scheme = strtolower((string) (is_array($parts) ? ($parts['scheme'] ?? '') : ''));
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new DomainException('connector_unusable');
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $part) {
            if (array_key_exists($part, $parts)) {
                throw new DomainException('connector_unusable');
            }
        }
        if (in_array($driver, ['cartesia', 'inworld'], true) && $scheme !== 'https') {
            throw new DomainException('connector_unusable');
        }

        return $url;
    }

    private function workspacePresent(TtsConnector $connector): bool
    {
        $metadata = $connector->getMetadata() ?? [];
        $workspace = is_scalar($metadata['workspace'] ?? null) ? trim((string) $metadata['workspace']) : '';
        $workspace = (string) preg_replace('#^workspaces/#', '', $workspace);

        return trim($workspace, '/ ') !== '';
    }

    private function hintedMode(TtsConnector $connector): ?string
    {
        $driver = strtolower(trim((string) $connector->getDriver()));
        if ($driver === 'higgs') {
            return 'audio_cpp';
        }
        if ($driver !== 'pockettts') {
            return null;
        }
        $metadata = $connector->getMetadata() ?? [];
        $format = strtolower(trim(is_scalar($metadata['api_format'] ?? null) ? (string) $metadata['api_format'] : ''));
        if ($format === 'audio_cpp' || $format === 'audiocpp') {
            return 'audio_cpp';
        }
        if ($format === 'legacy') {
            return 'standard';
        }
        $url = strtolower(rtrim(trim((string) $connector->getUrl()), '/'));

        return match (true) {
            str_ends_with($url, '/v1/audio/speech'), str_contains($url, ':8086') => 'audio_cpp',
            str_ends_with($url, '/tts_to_audio') => 'standard',
            default => null,
        };
    }

    private function requireCloud(TtsConnector $connector, string $provider): void
    {
        if (!$this->hasEndpoint($connector) || !$this->credentialPresent($connector)) {
            throw new DomainException('not_configured');
        }
        if ($provider === 'inworld' && !$this->workspacePresent($connector)) {
            throw new DomainException('not_configured');
        }
    }

    /** Checks the configured Higgs model against the service's advertised model family. */
    private function probeHiggs(TtsConnector $connector): array
    {
        $base = $this->audioCppBase($this->endpoint($connector));
        $health = $this->jsonProbe($base . '/health');
        $model = $this->driver($connector)->getCapabilities()['higgs']['model'] ?? '';
        $models = $health['ok'] ? $this->jsonProbe($base . '/v1/models') : [];
        foreach (($models['decoded']['data'] ?? []) as $entry) {
            if (is_array($entry) && ($entry['id'] ?? null) === $model && ($entry['family'] ?? null) === 'higgs_audio_tts') {
                return ['reachable' => true, 'mode' => 'audio_cpp', 'provider' => 'higgs'];
            }
        }

        return ['reachable' => false, 'mode' => 'audio_cpp', 'provider' => ''];
    }

    /** Local reference voices remain available when the remote Higgs list is unreachable. */
    private function higgsNames(TtsConnector $connector): ?array
    {
        try {
            return $this->acceptNames(array_column($this->driver($connector)->listVoices(), 'id'), true);
        } catch (TTSException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array{reachable: bool, mode: string, provider: string}
     */
    private function probePocket(string $endpoint, array $metadata): array
    {
        $base = $this->audioCppBase($endpoint);
        $health = $this->jsonProbe($base . '/health');
        $models = $health['ok'] ? $this->jsonProbe($base . '/v1/models') : ['ok' => false];
        $speakers = $this->jsonProbe($endpoint . '/speakers_list');
        if ($health['ok'] && $models['ok']) {
            return ['reachable' => true, 'mode' => 'audio_cpp', 'provider' => 'pockettts'];
        }
        if ($speakers['ok']) {
            return ['reachable' => true, 'mode' => 'standard', 'provider' => 'pockettts'];
        }
        $format = strtolower(trim(is_scalar($metadata['api_format'] ?? null) ? (string) $metadata['api_format'] : ''));
        $normalized = rtrim(strtolower($endpoint), '/');
        $mode = ($format === 'audio_cpp' || $format === 'audiocpp' || str_contains($normalized, ':8086') || str_ends_with($normalized, '/v1/audio/speech'))
            ? 'audio_cpp'
            : 'standard';

        return ['reachable' => false, 'mode' => $mode, 'provider' => ''];
    }

    /**
     * @return array{reachable: bool, mode: string, provider: string}
     */
    private function probeCompatible(string $endpoint): array
    {
        $identity = $this->jsonProbe($endpoint . '/provider_info');
        $named = is_array($identity['decoded'] ?? null) ? $this->identity((string) ($identity['decoded']['provider'] ?? '')) : '';
        if ($identity['ok'] && $named !== '') {
            return ['reachable' => true, 'mode' => 'standard', 'provider' => $named];
        }
        $openApi = $this->jsonProbe($endpoint . '/openapi.json');
        $finger = is_array($openApi['decoded'] ?? null) ? $this->fromOpenApi($openApi['decoded']) : '';
        if ($openApi['ok'] && $finger !== '') {
            return ['reachable' => true, 'mode' => 'standard', 'provider' => $finger];
        }
        if (str_contains($endpoint, ':8086') || str_contains($endpoint, '/v1/audio/speech')) {
            $base = $this->audioCppBase($endpoint);
            $health = $this->jsonProbe($base . '/health');
            $models = $this->jsonProbe($base . '/v1/models');
            if ($health['ok'] && $models['ok']) {
                return ['reachable' => true, 'mode' => 'audio_cpp', 'provider' => 'pockettts'];
            }
        }
        $speakers = $this->jsonProbe($endpoint . '/speakers_list');
        if (!$speakers['ok']) {
            return ['reachable' => false, 'mode' => 'standard', 'provider' => ''];
        }
        $flat = $this->flatSpeakers($speakers['decoded']);
        if ($flat === [] && $speakers['decoded'] !== [] && !isset($speakers['decoded']['speakers'])) {
            return ['reachable' => true, 'mode' => 'standard', 'provider' => ''];
        }
        $extended = $this->jsonProbe($endpoint . '/speakers_list_extended');
        $decoded = $extended['decoded'] ?? null;
        if ($extended['ok'] && is_array($decoded) && isset($decoded['speakers'], $decoded['count']) && is_array($decoded['speakers'])) {
            return ['reachable' => true, 'mode' => 'standard', 'provider' => 'chatterbox'];
        }
        $languages = $this->jsonProbe($endpoint . '/languages');
        $languageBody = $languages['decoded'] ?? null;
        if ($languages['ok'] && is_array($languageBody) && isset($languageBody['languages']) && is_array($languageBody['languages'])) {
            return ['reachable' => true, 'mode' => 'standard', 'provider' => 'xtts-fastapi'];
        }

        return ['reachable' => true, 'mode' => 'standard', 'provider' => 'pockettts'];
    }

    /**
     * @return array{ok: bool, decoded: ?array<mixed>}
     */
    private function jsonProbe(string $url): array
    {
        try {
            $reply = $this->call('GET', $url, ['Accept' => 'application/json'], '', 2.0, 4.0, self::JSON_BYTES);
        } catch (DomainException $exception) {
            if ($exception->getMessage() === 'too_large') {
                return ['ok' => false, 'decoded' => null];
            }
            throw $exception;
        }
        $decoded = json_decode($reply['body'], true);

        return [
            'ok' => $reply['error'] === null && $reply['status'] >= 200 && $reply['status'] < 300 && is_array($decoded),
            'decoded' => is_array($decoded) ? $decoded : null,
        ];
    }

    private function identity(string $provider): string
    {
        return match (strtolower(trim($provider))) {
            'xtts', 'xtts-fastapi' => 'xtts-fastapi',
            'pocket_tts', 'pocket-tts', 'pockettts' => 'pockettts',
            'chatterbox' => 'chatterbox',
            'omnivoice' => 'omnivoice',
            default => '',
        };
    }

    /**
     * @param array<mixed> $document
     */
    private function fromOpenApi(array $document): string
    {
        $title = strtolower(trim((string) (is_array($document['info'] ?? null) ? ($document['info']['title'] ?? '') : '')));
        $paths = is_array($document['paths'] ?? null) ? array_keys($document['paths']) : [];
        if (in_array('/languages', $paths, true) || in_array('/get_models_list', $paths, true)) {
            return 'xtts-fastapi';
        }
        if (str_contains($title, 'chatterbox') || (in_array('/sample/{file_name}', $paths, true) && in_array('/speakers_list_extended', $paths, true))) {
            return 'chatterbox';
        }
        if (in_array('/tts_to_audio_form', $paths, true) || (in_array('/tts_to_audio', $paths, true) && in_array('/voices/{voice_id}', $paths, true))) {
            return 'pockettts';
        }

        return '';
    }

    private function audioCppBase(string $endpoint): string
    {
        $suffix = '/v1/audio/speech';

        return str_ends_with($endpoint, $suffix) ? substr($endpoint, 0, -strlen($suffix)) : $endpoint;
    }

    /**
     * @param list<array<string, mixed>> $local
     * @param list<string> $localIds
     * @param list<string> $remote
     * @return array<string, mixed>
     */
    private function speakerReport(TtsConnector $connector, string $provider, string $mode, ?string $language, array $local, array $localIds, array $remote, bool $remoteSupported): array
    {
        $remote = array_values(array_unique($remote));
        $truncated = count($remote) > StudioCatalog::MAX_SPEAKERS;
        $remote = array_slice($remote, 0, StudioCatalog::MAX_SPEAKERS);
        $remoteSet = array_fill_keys($remote, true);
        $localSet = array_fill_keys($localIds, true);

        $bindings = [];
        if ($mode === 'account') {
            $rows = $this->ledger()[(string) $connector->getId()] ?? [];
            $scope = StudioVoiceBindings::scope($connector);
            // Account-only links need the same scoped cache controls as local samples.
            $voices = $provider === 'inworld' ? array_unique([...$localIds, ...$remote]) : $localIds;
            foreach ($voices as $voice) {
                $row = $rows[$voice] ?? null;
                if (!is_array($row) || ($row['scope'] ?? null) !== $scope || !is_string($row['provider_voice_id'] ?? null)) {
                    continue;
                }
                if (!isset($localSet[$voice]) && ($row['managed'] ?? false) === true) {
                    continue;
                }
                $bindings[$voice] = [
                    'provider_voice_id' => self::shown(basename($row['provider_voice_id'])),
                    'managed' => ($row['managed'] ?? false) === true,
                ];
            }
        }

        return [
            'connector_id' => (int) $connector->getId(),
            'provider' => $provider,
            'mode' => $mode,
            'language' => $language,
            'speaker_source' => $mode === 'audio_cpp' ? 'local_samples' : ($mode === 'account' ? 'account' : 'provider'),
            'remote_supported' => $remoteSupported,
            'local_samples' => $local,
            'remote_speakers' => $remote,
            'bindings' => (object) $bindings,
            'matched' => array_values(array_filter($localIds, static fn (string $id): bool => isset($remoteSet[$id]))),
            'local_only' => array_values(array_filter($localIds, static fn (string $id): bool => !isset($remoteSet[$id]))),
            'remote_only' => array_values(array_filter($remote, static fn (string $id): bool => !isset($localSet[$id]))),
            'truncated' => $truncated,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function localSamples(): array
    {
        return (new TtsStudio($this->samples))->overview([])['samples'];
    }

    /**
     * @return list<string>
     */
    private function remoteSpeakers(TtsConnector $connector, ?string $language): array
    {
        $url = $this->endpoint($connector) . '/speakers_list';
        if ($language !== null) {
            $url .= '?language=' . rawurlencode($language);
        }
        $reply = $this->call('GET', $url, ['Accept' => 'application/json'], '', 3.0, 5.0, self::JSON_BYTES);
        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw new DomainException('provider_failed');
        }
        $decoded = json_decode($reply['body'], true);

        return $this->acceptNames($this->flatSpeakers(is_array($decoded) ? $decoded : null), true);
    }

    /**
     * @return list<string>
     */
    private function cartesiaNames(TtsConnector $connector): array
    {
        $key = $this->apiKey($connector);
        $base = $this->endpoint($connector);
        $names = [];
        $after = '';
        for ($page = 0; $page < 5 && count($names) < StudioCatalog::MAX_SPEAKERS; $page++) {
            $query = ['is_owner' => 'true', 'limit' => '100'];
            if ($after !== '') {
                $query['starting_after'] = $after;
            }
            $reply = $this->call(
                'GET',
                $base . '/voices?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
                $this->cartesiaHeaders($key, '2026-03-01'),
                '',
                5.0,
                30.0,
                self::JSON_BYTES,
            );
            $decoded = json_decode($reply['body'], true);
            if (!is_array($decoded)) {
                break;
            }
            foreach (is_array($decoded['voices'] ?? null) ? $decoded['voices'] : [] as $row) {
                if (is_array($row)) {
                    $names = array_merge($names, $this->acceptNames([$this->labelOf($row)]));
                }
            }
            $after = !empty($decoded['has_more']) ? trim((string) ($decoded['next_page'] ?? '')) : '';
            if ($after === '') {
                break;
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private function inworldNames(TtsConnector $connector): array
    {
        try {
            $rows = $this->driver($connector)->listVoices();
        } catch (TTSException) {
            throw new DomainException('provider_failed');
        }
        $names = [];
        foreach (array_slice($rows, 0, StudioCatalog::MAX_SPEAKERS) as $row) {
            $names = array_merge($names, $this->acceptNames([$this->inworldName($row)]));
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function labelOf(array $row): string
    {
        foreach (['name', 'displayName', 'id'] as $key) {
            if (is_string($row[$key] ?? null) && trim($row[$key]) !== '') {
                return $row[$key];
            }
        }

        return '';
    }

    /** Validates a case-sensitive provider voice name without treating it as a path. */
    public static function providerVoiceId(mixed $voice): string
    {
        if (!is_string($voice) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $voice) !== 1) {
            throw new DomainException('invalid_input');
        }

        return $voice;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function acceptNames(array $names, bool $preserveCase = false): array
    {
        $safe = [];
        foreach ($names as $name) {
            try {
                $safe[] = $preserveCase ? self::providerVoiceId($name) : VoiceSampleCache::normalizeVoiceId($name);
            } catch (InvalidArgumentException | DomainException) {
                continue;
            }
        }

        return $safe;
    }

    /**
     * @return list<string>
     */
    private function flatSpeakers(mixed $decoded): array
    {
        if (!is_array($decoded)) {
            return [];
        }
        if ($decoded === [] || array_is_list($decoded)) {
            return array_values(array_filter($decoded, 'is_string'));
        }
        $flat = [];
        foreach ($decoded as $langData) {
            if (!is_array($langData) || !is_array($langData['speakers'] ?? null)) {
                continue;
            }
            foreach ($langData['speakers'] as $speaker) {
                if (is_string($speaker)) {
                    $flat[] = $speaker;
                }
            }
        }

        return array_values(array_unique($flat));
    }

    /**
     * @return list<array{id: string, name: string, active: bool}>
     */
    private function fetchLibraries(string $endpoint): array
    {
        try {
            $reply = $this->call('GET', $endpoint . '/voice_libraries', ['Accept' => 'application/json'], '', 2.0, 4.0, self::JSON_BYTES);
        } catch (DomainException $exception) {
            if ($exception->getMessage() === 'rate_limited') {
                throw $exception;
            }

            return [];
        }
        $decoded = json_decode($reply['body'], true);
        if ($reply['status'] < 200 || $reply['status'] >= 300 || !is_array($decoded)) {
            return [];
        }
        $libraries = [];
        $seen = 0;
        foreach ($decoded as $library) {
            if (!is_array($library)) {
                continue;
            }
            $seen++;
            if (count($libraries) >= StudioCatalog::MAX_LIBRARIES) {
                continue;
            }
            try {
                $id = self::language(is_scalar($library['id'] ?? null) ? (string) $library['id'] : null);
            } catch (DomainException) {
                continue;
            }
            if ($id === null) {
                continue;
            }
            $name = is_string($library['name'] ?? null) ? self::shown($library['name']) : $id;
            $libraries[] = ['id' => $id, 'name' => $name, 'active' => ($library['active'] ?? false) === true];
        }
        $this->librariesTruncated = $seen > count($libraries);

        return $libraries;
    }

    private bool $librariesTruncated = false;

    private function omnivoiceLanguage(TtsConnector $connector, ?string $requested, bool $mayList): string
    {
        if ($requested !== null) {
            return $requested;
        }
        $stored = $this->languageMap()[(string) $connector->getId()] ?? null;
        if (is_string($stored) && $stored !== '') {
            return $stored;
        }
        $metadata = $this->metadataLanguage($connector);
        if ($metadata !== '') {
            return $metadata;
        }
        if ($mayList) {
            foreach ($this->fetchLibraries($this->endpoint($connector)) as $library) {
                if ($library['active']) {
                    return $library['id'];
                }
            }
        }

        return 'en';
    }

    private function metadataLanguage(TtsConnector $connector): string
    {
        $metadata = $connector->getMetadata() ?? [];
        foreach (['service_language', 'language'] as $key) {
            if (!is_scalar($metadata[$key] ?? null)) {
                continue;
            }
            try {
                $clean = self::language((string) $metadata[$key]);
            } catch (DomainException) {
                continue;
            }
            if ($clean !== null) {
                return $clean;
            }
        }

        return '';
    }

    private function rememberLanguage(int $connectorId, string $language): void
    {
        $map = $this->languageMap();
        $map[(string) $connectorId] = $language;
        $this->state->write(self::LANGUAGE_KEY, $map);
    }

    /**
     * @return array<string, string>
     */
    private function languageMap(): array
    {
        $value = $this->state->read(self::LANGUAGE_KEY);

        return is_array($value) ? $value : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadLocal(TtsConnector $connector, string $provider, string $voiceId, ?string $language, string $operation): array
    {
        $sample = $this->sample($voiceId);
        [$body, $type] = $this->multipart(
            $provider === 'omnivoice'
                ? ['force' => 'true', 'language' => (string) $language, 'speaker_name' => $voiceId, 'display_name' => $voiceId]
                : ['force' => 'true'],
            ['name' => 'wavFile', 'filename' => $voiceId . '.wav', 'type' => 'audio/wav', 'bytes' => $sample],
        );
        $reply = $this->call('POST', $this->endpoint($connector) . '/upload_sample', ['Accept' => 'application/json', 'Content-Type' => $type], $body, 5.0, 30.0, self::JSON_BYTES);
        if ($reply['outcome'] === 'unknown') {
            return $this->result($connector, $provider, $voiceId, $operation, false, 'unknown', 'uploaded', true, null, null, 'The upload did not finish, so it is not known whether the voice changed.');
        }
        $parsed = $this->uploadParsed($provider, $reply['status'], $reply['body'], $operation);
        if ($parsed['success'] === true) {
            try {
                $this->remoteSpeakers($connector, $language);
            } catch (DomainException $exception) {
                if ($exception->getMessage() === 'rate_limited') {
                    throw $exception;
                }
                // The upload already finished. A stale speaker list is not a failed upload.
            }
        }
        $changed = !$parsed['success']
            ? (str_starts_with($parsed['message'], 'Uploaded, but') ? null : false)
            : $parsed['effect'] !== 'already_present';

        return $this->result($connector, $provider, $voiceId, $operation, $parsed['success'], $parsed['success'] ? 'succeeded' : 'failed', $parsed['effect'], true, $changed, null, $parsed['message']);
    }

    /**
     * @return array{success: bool, effect: string, message: string}
     */
    private function uploadParsed(string $provider, int $status, string $body, string $operation): array
    {
        if ($status === 429) {
            throw new DomainException('rate_limited');
        }
        if ($provider !== 'omnivoice') {
            $exists = $status === 400 && stripos($body, 'already exists') !== false;
            $ok = $status === 200 || $exists;

            return [
                'success' => $ok,
                'effect' => $exists ? 'already_present' : ($operation === 'resync' && $ok ? 'reuploaded' : 'uploaded'),
                'message' => $exists ? 'Voice already exists on the server.' : ($ok ? 'Voice uploaded.' : 'The server refused the voice.'),
            ];
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return ['success' => false, 'effect' => 'uploaded', 'message' => 'OmniVoice returned an unreadable response.'];
        }
        $import = strtolower(trim((string) ($decoded['import_status'] ?? $decoded['status'] ?? '')));
        if ($status >= 200 && $status < 300 && in_array($import, ['runtime_ready', 'ready', 'ok'], true)) {
            return ['success' => true, 'effect' => $operation === 'resync' ? 'reuploaded' : 'uploaded', 'message' => 'Voice imported into OmniVoice.'];
        }
        if ($import === 'needs_reference_text') {
            return ['success' => false, 'effect' => 'uploaded', 'message' => 'Uploaded, but local STT could not create reference text.'];
        }

        return ['success' => false, 'effect' => 'uploaded', 'message' => 'OmniVoice did not accept the voice.'];
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteLocal(TtsConnector $connector, string $provider, string $voiceId, ?string $language): array
    {
        $url = $this->endpoint($connector) . '/voices/' . rawurlencode($voiceId);
        if ($language !== null) {
            $url .= '?language=' . rawurlencode($language);
        }
        $reply = $this->call('DELETE', $url, ['Accept' => 'application/json'], '', 5.0, 30.0, self::JSON_BYTES);
        $local = $this->samples->find($voiceId) !== null;
        if ($reply['outcome'] === 'unknown') {
            return $this->result($connector, $provider, $voiceId, 'delete', false, 'unknown', 'remote_deleted', $local, null, null, 'The deletion did not finish, so it is not known whether the voice was removed.');
        }
        if ($reply['status'] === 429) {
            throw new DomainException('rate_limited');
        }
        $ok = $reply['status'] >= 200 && $reply['status'] < 300;
        $message = $ok
            ? 'Voice removed from the provider. The local sample was kept.'
            : ($reply['status'] === 404
                ? 'Voice was not found, or this connector version does not support deletion.'
                : 'The provider refused the deletion.');

        return $this->result($connector, $provider, $voiceId, 'delete', $ok, $ok ? 'succeeded' : 'failed', 'remote_deleted', $local, $ok ? true : false, null, $message);
    }

    /**
     * @return array<string, mixed>
     */
    private function cloudVoice(TtsConnector $connector, string $provider, string $voiceId, string $operation): array
    {
        $this->requireCloud($connector, $provider);
        $local = $this->samples->find($voiceId) !== null;
        // Inworld can reuse a voice from an earlier install without its original WAV.
        if (!$local && ($operation === 'resync' || ($operation === 'sync' && $provider !== 'inworld'))) {
            throw new DomainException('unknown_sample');
        }
        if ($operation === 'unsync') {
            // Forget only a real, scoped link. A local sample is still required for managed voices.
            if (!$local && ($provider !== 'inworld' || ($this->binding($connector, $voiceId)['managed'] ?? true) !== false)) {
                throw new DomainException('unknown_sample');
            }
            $this->forgetBinding($connector, $voiceId);

            return $this->result($connector, $provider, $voiceId, $operation, true, 'succeeded', 'cache_forgotten', $local, false, null, 'The cached voice ID was forgotten. The account voice was not deleted.');
        }
        if ($operation === 'delete') {
            return $this->deleteManaged($connector, $provider, $voiceId, $local);
        }
        $existing = $operation === 'sync' ? $this->binding($connector, $voiceId) : null;
        if ($existing !== null) {
            return $this->result($connector, $provider, $voiceId, $operation, true, 'succeeded', 'already_present', $local, false, $existing['managed'], 'The cached voice ID was kept.');
        }
        if ($operation === 'sync') {
            $found = $provider === 'cartesia' ? $this->findCartesia($connector, $voiceId) : $this->findInworld($connector, $voiceId);
            if ($found !== '') {
                $this->putBinding($connector, $voiceId, $found, false, '');

                return $this->result($connector, $provider, $voiceId, $operation, true, 'succeeded', 'linked', $local, false, false, 'An existing account voice was linked. It was not created by this server.');
            }
        }
        if (!$local) {
            throw new DomainException('unknown_sample');
        }
        $created = $provider === 'cartesia' ? $this->cloneCartesia($connector, $voiceId) : $this->cloneInworld($connector, $voiceId);
        if ($operation === 'sync') {
            $this->putBinding($connector, $voiceId, $created, true, hash('sha256', $this->sample($voiceId)));

            return $this->result($connector, $provider, $voiceId, $operation, true, 'succeeded', 'cloned', true, true, true, 'A voice was created from the local sample.');
        }
        $previous = $this->binding($connector, $voiceId);
        try {
            $this->speak($connector, $created, false);
        } catch (DomainException) {
            $this->deleteRemote($connector, $provider, $created);

            return $this->result($connector, $provider, $voiceId, $operation, false, 'failed', 'rebuilt', true, null, $previous['managed'] ?? null, 'The new voice did not speak, so it was removed and the previous ID was kept.');
        }
        $this->putBinding($connector, $voiceId, $created, true, hash('sha256', $this->sample($voiceId)));
        if ($previous !== null && $previous['managed'] === true && $previous['provider_voice_id'] !== $created) {
            $this->deleteRemote($connector, $provider, $previous['provider_voice_id']);
        }

        return $this->result($connector, $provider, $voiceId, $operation, true, 'succeeded', 'rebuilt', true, true, true, 'The voice was created again from the local sample.');
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteManaged(TtsConnector $connector, string $provider, string $voiceId, bool $local): array
    {
        $binding = $this->binding($connector, $voiceId);
        if ($binding === null || $binding['managed'] !== true) {
            throw new DomainException('not_managed');
        }
        $removed = $this->deleteRemote($connector, $provider, $binding['provider_voice_id']);
        if ($removed) {
            $this->forgetBinding($connector, $voiceId);
        }

        return $this->result(
            $connector,
            $provider,
            $voiceId,
            'delete',
            $removed,
            $removed ? 'succeeded' : 'failed',
            'remote_deleted',
            $local,
            $removed ? true : false,
            true,
            $removed ? 'The managed voice was deleted. The local sample was kept.' : 'The account refused to delete the voice. The cached ID was kept.',
        );
    }

    private function findCartesia(TtsConnector $connector, string $voiceId): string
    {
        $key = $this->apiKey($connector);
        $needle = (string) preg_replace('/[^a-z0-9]+/', '', $voiceId);
        $reply = $this->call(
            'GET',
            $this->endpoint($connector) . '/voices?' . http_build_query(['is_owner' => 'true', 'limit' => '100', 'q' => $voiceId], '', '&', PHP_QUERY_RFC3986),
            $this->cartesiaHeaders($key, '2026-03-01'),
            '',
            5.0,
            30.0,
            self::JSON_BYTES,
        );
        $decoded = json_decode($reply['body'], true);
        foreach (is_array($decoded['voices'] ?? null) ? $decoded['voices'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ([$row['name'] ?? '', $row['id'] ?? ''] as $candidate) {
                if (is_string($candidate) && preg_replace('/[^a-z0-9]+/', '', strtolower($candidate)) === $needle) {
                    return $this->remoteId((string) ($row['id'] ?? ''));
                }
            }
        }

        return '';
    }

    /** Use the workspace ID suffix when the provider omits the display name. */
    private function inworldName(array $row): string {
        $id = (string) ($row['id'] ?? '');
        $name = trim((string) ($row['name'] ?? ''));
        if (($name === '' || $name === $id) && str_contains($id, '__')) {
            return explode('__', $id, 2)[1];
        }

        return $name;
    }

    /** Reuse the exact workspace voice first, then a unique matching display name. */
    private function findInworld(TtsConnector $connector, string $voiceId): string {
        try {
            // The driver's paginated list already excludes other workspaces. The UI row limit does not apply here.
            $rows = $this->driver($connector)->listVoices();
        } catch (TTSException) {
            throw new DomainException('provider_failed');
        }
        $needle = strtolower(trim($voiceId));
        $exact = [];
        $matches = [];
        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? '');
            if (strtolower($id) === $needle || (str_contains($id, '__') && strtolower(explode('__', $id, 2)[1]) === $needle)) {
                $exact[$id] = $id;
            } elseif (in_array($needle, $this->acceptNames([$this->inworldName($row)]), true)) {
                $matches[$id] = $id;
            }
        }
        // A duplicate display name must not pick an arbitrary voice or trigger a paid clone.
        $matches = $exact ?: $matches;
        if (count($matches) > 1) {
            throw new DomainException('ambiguous_voice');
        }

        return $matches === [] ? '' : $this->remoteId(reset($matches));
    }

    private function cloneCartesia(TtsConnector $connector, string $voiceId): string
    {
        $metadata = $connector->getMetadata() ?? [];
        $language = is_scalar($metadata['language'] ?? null) ? strtolower(trim((string) $metadata['language'])) : 'en';
        if (preg_match('/^[a-z]{2}$/', $language) !== 1) {
            $language = 'en';
        }
        [$body, $type] = $this->multipart(
            [
                'name' => $voiceId,
                'description' => 'Voice generated by CHIM for NPC: ' . $voiceId,
                'language' => $language,
                'mode' => 'similarity',
            ],
            ['name' => 'clip', 'filename' => $voiceId . '.wav', 'type' => 'audio/wav', 'bytes' => $this->sample($voiceId)],
        );
        $reply = $this->call(
            'POST',
            $this->endpoint($connector) . '/voices/clone',
            ['X-API-Key' => $this->apiKey($connector), 'Cartesia-Version' => '2024-11-13', 'Accept' => 'application/json', 'Content-Type' => $type],
            $body,
            5.0,
            60.0,
            self::CLONE_BYTES,
        );
        if ($reply['status'] === 429) {
            throw new DomainException('rate_limited');
        }
        $id = json_decode($reply['body'], true)['id'] ?? '';
        if ($reply['status'] < 200 || $reply['status'] >= 300 || !is_string($id) || $id === '') {
            throw new DomainException('provider_failed');
        }

        return $this->remoteId($id);
    }

    private function cloneInworld(TtsConnector $connector, string $voiceId): string
    {
        try {
            return $this->remoteId($this->driver($connector)->cloneVoice($voiceId, $this->sample($voiceId)));
        } catch (TTSException) {
            throw new DomainException('provider_failed');
        }
    }

    private function deleteRemote(TtsConnector $connector, string $provider, string $remoteId): bool
    {
        if ($provider === 'cartesia') {
            $reply = $this->call('DELETE', $this->endpoint($connector) . '/voices/' . rawurlencode($remoteId), $this->cartesiaHeaders($this->apiKey($connector), '2026-03-01'), '', 5.0, 30.0, self::JSON_BYTES);
        } else {
            $reply = $this->call(
                'DELETE',
                $this->endpoint($connector) . '/voices/v1/voices/' . rawurlencode($remoteId),
                ['Authorization' => 'Basic ' . $this->apiKey($connector), 'Accept' => 'application/json'],
                '',
                5.0,
                30.0,
                self::JSON_BYTES,
            );
        }
        if ($reply['status'] === 429) {
            throw new DomainException('rate_limited');
        }

        return $reply['outcome'] !== 'unknown' && $reply['status'] >= 200 && $reply['status'] < 300;
    }

    /**
     * @return array<string, string>
     */
    private function cartesiaHeaders(string $key, string $version): array
    {
        return [
            'Authorization' => 'Bearer ' . $key,
            'X-API-Key' => $key,
            'Cartesia-Version' => $version,
            'Accept' => 'application/json',
        ];
    }

    private function remoteId(string $id): string
    {
        $id = trim($id);
        if ($id === '' || strlen($id) > 128 || preg_match('/[\x00-\x1f\x7f]/', $id) === 1) {
            throw new DomainException('provider_failed');
        }

        return $id;
    }

    private function sample(string $voiceId): string
    {
        try {
            $sample = $this->samples->read($voiceId, TtsStudio::MAX_SAMPLE_BYTES);
        } catch (TTSException) {
            throw new DomainException('unavailable');
        }
        if ($sample === null || !str_starts_with($sample['audio'], 'RIFF')) {
            throw new DomainException('unknown_sample');
        }

        return $sample['audio'];
    }

    private function speak(TtsConnector $connector, string $voiceId, bool $reference): string
    {
        $samplePath = $reference ? $this->samples->find($voiceId) : null;
        $request = new TTSRequest(
            text: StudioCatalog::TEST_TEXT,
            cacheKey: 'studio' . bin2hex(random_bytes(8)) . '.wav',
            voiceId: $voiceId,
            replaceExisting: true,
            maxResponseBytes: TtsStudio::MAX_SAMPLE_BYTES,
            voiceSamplePath: $samplePath,
        );
        $driver = $this->driver($connector);
        try {
            $job = $driver->open($request);
            try {
                $result = $driver->process($job);
            } finally {
                $driver->close($job);
            }
        } catch (TTSTimeoutException) {
            throw new DomainException('provider_timeout');
        } catch (TTSConfigurationException) {
            throw new DomainException('connector_unusable');
        } catch (TTSException) {
            throw new DomainException('provider_failed');
        }
        $path = (string) $result->audioPath;
        $audio = is_file($path) ? (string) file_get_contents($path) : '';
        if (is_file($path)) {
            unlink($path);
        }
        if ($audio === '' || strlen($audio) > TtsStudio::MAX_SAMPLE_BYTES || !str_starts_with($audio, 'RIFF') || substr($audio, 8, 4) !== 'WAVE') {
            throw new DomainException('provider_failed');
        }

        return $audio;
    }

    private function driver(TtsConnector $connector): TTSDriverInterface
    {
        $name = strtolower(trim((string) $connector->getDriver()));
        $class = self::DRIVER_CLASSES[$name] ?? null;
        if ($class === null) {
            throw new DomainException('unsupported');
        }
        $url = $this->endpoint($connector);
        $metadata = $this->providerMetadata($connector);
        if ($name === 'pockettts' && strtolower((string) ($metadata['api_format'] ?? '')) === 'audiocpp') {
            $metadata['api_format'] = 'audio_cpp';
        }
        $settings = new TTSDriverSettings(
            driver: $name,
            url: $url,
            apiKey: $this->driverKey($connector, $name),
            connectorId: $connector->getId(),
            label: $connector->getLabel(),
            voiceField: trim((string) $connector->getVoiceField()) !== '' ? trim((string) $connector->getVoiceField()) : 'voiceid',
            metadata: $metadata,
            apiBadgeId: $connector->getApiBadgeId(),
        );
        try {
            return new $class($settings, $this->transport, $this->audioCache);
        } catch (TTSConfigurationException) {
            throw new DomainException('connector_unusable');
        }
    }

    /**
     * Only cloud drivers send credentials.
     */
    private function driverKey(TtsConnector $connector, string $name): string
    {
        return in_array($name, ['cartesia', 'inworld'], true) ? $this->apiKey($connector) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function providerMetadata(TtsConnector $connector): array
    {
        $metadata = $connector->getMetadata() ?? [];
        if ($metadata !== [] && array_is_list($metadata)) {
            throw new DomainException('connector_unusable');
        }

        return array_filter(
            $metadata,
            static fn (mixed $value): bool => !(is_array($value) && isset($value['type']) && array_key_exists('description', $value)),
        );
    }

    /**
     * Checks the same origin-scoped key metadata as connector dispatch. A
     * Global key is checked without requesting the secret from Core.
     */
    private function credentialPresent(TtsConnector $connector): bool
    {
        if (!in_array(strtolower((string) $connector->getDriver()), ['cartesia', 'inworld'], true)) {
            return false;
        }
        try {
            return ApiBadge::validating(fn (): bool => $this->apiKey($connector) !== '');
        } catch (DomainException) {
            return false;
        }
    }

    private function apiKey(TtsConnector $connector): string
    {
        $badgeId = $connector->getApiBadgeId();
        $driver = strtolower(trim((string) $connector->getDriver()));
        $url = $this->endpoint($connector);
        try {
            if ($this->apiKeyResolver !== null) {
                $key = ($this->apiKeyResolver)($connector, $driver, $url);
            } elseif (method_exists(ApiBadge::class, 'connectorKey')) {
                $key = ApiBadge::connectorKey($badgeId, 'tts', ['driver' => $driver, 'url' => $url]);
            } else {
                $key = $badgeId === null ? null : ApiBadge::dispatchKey($badgeId, 'tts', $driver, $url);
            }
        } catch (SharedKeyUnavailableException) {
            throw new DomainException('connector_unusable');
        }
        if (!is_string($key) || trim($key) === '') {
            throw new DomainException('not_configured');
        }

        return trim($key);
    }

    /**
     * @param array<string, string> $fields
     * @param array{name: string, filename: string, type: string, bytes: string} $file
     * @return array{0: string, 1: string}
     */
    private function multipart(array $fields, array $file): array
    {
        $boundary = '----ChimStudio' . bin2hex(random_bytes(8));
        $eol = "\r\n";
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}{$eol}Content-Disposition: form-data; name=\"{$name}\"{$eol}{$eol}{$value}{$eol}";
        }
        $body .= "--{$boundary}{$eol}Content-Disposition: form-data; name=\"{$file['name']}\"; filename=\"{$file['filename']}\"{$eol}";
        $body .= "Content-Type: {$file['type']}{$eol}{$eol}{$file['bytes']}{$eol}";
        $body .= "--{$boundary}--{$eol}";

        return [$body, 'multipart/form-data; boundary=' . $boundary];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error: ?string, outcome: string}
     */
    private function call(string $method, string $url, array $headers, string $body, float $connect, float $total, int $maxBytes): array
    {
        $reply = $this->exchange->send($method, $url, $headers, $body, $connect, $total, $maxBytes);
        $unknown = ($reply['error'] ?? null) !== null || $reply['status'] === 0;
        if ($reply['status'] === 429) {
            throw new DomainException('rate_limited');
        }

        return [
            'status' => $reply['status'],
            'body' => $reply['body'],
            'error' => $reply['error'],
            'outcome' => $unknown ? 'unknown' : 'finished',
        ];
    }

    /**
     * @return array{provider_voice_id: string, managed: bool}|null
     */
    private function binding(TtsConnector $connector, string $voiceId): ?array
    {
        $row = $this->ledger()[(string) $connector->getId()][$voiceId] ?? null;
        if (!is_array($row) || ($row['scope'] ?? null) !== StudioVoiceBindings::scope($connector)
            || !is_string($row['provider_voice_id'] ?? null) || $row['provider_voice_id'] === '') {
            return null;
        }

        return ['provider_voice_id' => $row['provider_voice_id'], 'managed' => ($row['managed'] ?? false) === true];
    }

    private function putBinding(TtsConnector $connector, string $voiceId, string $remoteId, bool $managed, string $sha256): void
    {
        $ledger = $this->ledger();
        $ledger[(string) $connector->getId()][$voiceId] = [
            'provider_voice_id' => $remoteId,
            'scope' => StudioVoiceBindings::scope($connector),
            'managed' => $managed,
            'sample_sha256' => $sha256,
        ];
        $this->state->write(self::LEDGER_KEY, $ledger);
    }

    private function forgetBinding(TtsConnector $connector, string $voiceId): void
    {
        $ledger = $this->ledger();
        unset($ledger[(string) $connector->getId()][$voiceId]);
        $this->state->write(self::LEDGER_KEY, $ledger);
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function ledger(): array
    {
        $value = $this->state->read(self::LEDGER_KEY);

        return is_array($value) ? $value : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function result(
        TtsConnector $connector,
        string $provider,
        string $voiceId,
        string $operation,
        bool $success,
        string $outcome,
        string $effect,
        bool $localSample,
        ?bool $remoteChanged,
        ?bool $managed,
        string $message,
    ): array {
        Logger::log(Logger::INFO, 'TtsStudio', "Studio {$operation} for connector #{$connector->getId()} voice \"{$voiceId}\" {$outcome}.");

        return [
            'connector_id' => (int) $connector->getId(),
            'provider' => $provider,
            'voice_id' => $voiceId,
            'operation' => $operation,
            'success' => $success,
            'outcome' => $outcome,
            'effect' => $effect,
            'local_sample' => $localSample,
            'remote_changed' => $remoteChanged,
            'managed' => $managed,
            'message' => self::shown($message),
        ];
    }

    private static function shown(string $value): string
    {
        $value = (string) preg_replace('/\p{Cc}/u', '', $value);
        $value = (string) preg_replace('#https?://\S+#i', '', $value);

        return mb_substr(trim($value), 0, StudioCatalog::MAX_MESSAGE, 'UTF-8');
    }
}
