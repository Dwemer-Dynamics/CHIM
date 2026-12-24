<?php

/** Requests one sung arrangement and downloads the finished audio without forwarding credentials. */
declare(strict_types=1);

namespace Chim\Managers\Bard;

use Chim\Core\Entities\System\ApiBadge;
use Chim\Drivers\Tts\Audio\FfmpegProcess;
use Chim\Drivers\Tts\Audio\PcmWavValidator;
use Chim\Drivers\Tts\Storage\AudioCache;
use Closure;
use CURLFile;
use CURLStringFile;
use ZipArchive;
use RuntimeException;

final class MusicProvider {
    private const ELEVEN = 'https://api.elevenlabs.io/v1/';
    private readonly string $singingKey;
    private readonly string $endpoint;
    private readonly string $key;
    private const MAX_BYTES = 24 * 1024 * 1024;
    private readonly float $deadline;

    /** Resolve one global key for the exact destination before spending credits on lyrics. */
    public function __construct(
        private readonly string $provider,
        private readonly string $localUrl,
        private readonly Closure $cancelled,
        private readonly string $voice = '',
        private readonly ?Closure $checkSettings = null
    ) {
        $this->deadline = microtime(true) + 180;
        if ($voice !== '' && (!extension_loaded('zip') || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $voice))) {
            throw new RuntimeException('Singing conversion requires PHP zip and a valid voice ID.');
        }
        $this->singingKey = $voice === '' ? '' : (ApiBadge::connectorKey(null, 'music', [
            'driver' => 'eleven', 'url' => self::ELEVEN . 'music/stem-separation',
        ]) ?? '');
        if ($voice !== '' && trim($this->singingKey) === '') {
            throw new RuntimeException('Configure an ElevenLabs key before converting vocals.');
        }
        if ($provider === 'ace' && !preg_match('~^https?://([a-z0-9._-]+|\[::1\])(:[0-9]{1,5})?$~iD', $localUrl)) {
            throw new RuntimeException('Invalid ACE-Step origin.');
        }
        $this->endpoint = match ($provider) {
            'eleven' => 'https://api.elevenlabs.io/v1/music?output_format=mp3_44100_128',
            'minimax' => 'https://fal.run/fal-ai/minimax-music/v2.6',
            'suno' => 'https://apibox.erweima.ai/api/v1/generate',
            'ace' => $localUrl . '/release_task',
            default => throw new RuntimeException('Unknown music provider.'),
        };
        // A local ACE-Step server needs no key, so none is looked up or sent.
        $this->key = $provider === 'ace'
            ? ''
            : ApiBadge::connectorKey(null, 'music', ['driver' => $provider, 'url' => $this->endpoint]) ?? '';
        if ($provider !== 'ace' && trim($this->key) === '') {
            throw new RuntimeException('Configure one matching music key in Global API Keys.');
        }
    }

    /** Check catalog matches only. The editor never retrieves a secret or makes a billable call. */
    public static function keyStatus(array $row): string {
        try {
            return ApiBadge::validating(static function () use ($row): string {
                $check = new self($row['driver'], $row['url'] ?? '', static fn (): bool => false);
                if ($row['conversion'] === 'eleven' && !ApiBadge::connectorKey(null, 'music', [
                    'driver' => 'eleven', 'url' => self::ELEVEN . 'music/stem-separation',
                ])) {
                    return 'Check ElevenLabs key';
                }
                if ($row['driver'] === 'ace') {
                    return 'No key needed';
                }
                return $check->key === '' ? 'Anonymous access' : 'Global key linked';
            });
        } catch (\Throwable) {
            // The constructor throws when no matching key is saved.
            return 'No key saved';
        }
    }

    /** Each connector produces a mixed vocal and accompaniment, never ordinary speech. */
    public function generate(string $lyrics, array $options): string {
        // Recheck once per submission, never on each curl progress callback.
        ($this->checkSettings)?->__invoke();
        if ($this->provider === 'eleven') {
            return $this->request($this->endpoint, [
                'model_id' => $options['model'],
                'composition_plan' => ['chunks' => [[
                    'text' => "[Verse]\n" . $lyrics, 'duration_ms' => $options['duration'] * 1000,
                    'positive_styles' => [$options['style'], 'solo vocals'],
                    'negative_styles' => ['electronic', 'instrumental only'],
                ]]],
            ], ['xi-api-key: ' . $this->key]);
        }
        if ($this->provider === 'minimax') {
            $result = $this->json($this->endpoint, [
                'prompt' => $options['style'], 'lyrics' => "[verse]\n" . $lyrics,
            ], ['Authorization: Key ' . $this->key]);
            return $this->download($result['audio']['url'] ?? '');
        }
        $headers = $this->key === '' ? [] : ['Authorization: Bearer ' . $this->key];
        $local = $this->provider === 'ace';
        // Compressed transport keeps a three-minute stereo song under the download limit.
        $job = $local
            ? $this->json($this->endpoint, [
                'prompt' => $options['style'], 'lyrics' => "[verse]\n" . $lyrics, 'audio_duration' => $options['duration'],
                'batch_size' => 1, 'audio_format' => 'mp3', 'use_format' => false,
            ], $headers)
            : $this->json($this->endpoint, [
                'model' => $options['model'], 'customMode' => true, 'instrumental' => false,
                'prompt' => $lyrics, 'style' => $options['style'], 'title' => 'Tavern ballad', 'duration' => $options['duration'],
            ], $headers);
        $id = $local ? ($job['data']['task_id'] ?? null) : ($job['data']['taskId'] ?? null);
        if (!is_string($id) || $id === '' || strlen($id) > 256) {
            throw new RuntimeException('Music request refused.');
        }
        // Never retry a paid submission. Poll only the task we were given.
        while (!$this->expired()) {
            sleep(2);
            if ($local) {
                $poll = $this->json($this->localUrl . '/query_result', ['task_id_list' => [$id]], $headers);
                $state = $poll['data'][0] ?? [];
                if (($state['status'] ?? null) === 0) {
                    continue;
                }
                $result = json_decode($state['result'] ?? '[]', true, 16, JSON_THROW_ON_ERROR);
                $file = $result[0]['file'] ?? '';
                if (($state['status'] ?? null) !== 1 || !str_starts_with($file, '/v1/audio?path=')) {
                    throw new RuntimeException('Local song unavailable.');
                }
                return $this->request($this->localUrl . $file, null, $headers);
            }
            $poll = $this->json($this->endpoint . '/record-info?taskId=' . rawurlencode($id), null, $headers);
            $state = $poll['data'] ?? [];
            if (in_array($state['status'] ?? '', ['PENDING', 'TEXT_SUCCESS', 'FIRST_SUCCESS'], true)) {
                continue;
            }
            if (($state['status'] ?? '') !== 'SUCCESS') {
                throw new RuntimeException('Song generation failed.');
            }
            $song = $state['response']['sunoData'][0] ?? [];
            return $this->download($song['audio_url'] ?? $song['audioUrl'] ?? '');
        }
        throw new RuntimeException('Song expired.');
    }

    /** Only the explicit local operator command can create a persistent account voice. */
    public function cloneAuthorisedWav(string $name, string $path): array {
        if (PHP_SAPI !== 'cli' || $this->provider !== 'eleven' || !is_file($path) || !stream_is_local($path)
            || trim($name) === '' || mb_strlen($name) > 100) {
            throw new RuntimeException('Invalid voice sample.');
        }
        $wav = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (!$wav || strlen($wav) > self::MAX_BYTES || !str_starts_with($wav, 'RIFF') || substr($wav, 8, 4) !== 'WAVE') {
            throw new RuntimeException('Expected a WAV file.');
        }
        $result = $this->json(self::ELEVEN . 'voices/add', [
            'name' => $name, 'files' => new CURLStringFile($wav, 'voice.wav', 'audio/wav'),
        ], ['xi-api-key: ' . $this->key]);
        if (!preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $result['voice_id'] ?? '')) {
            throw new RuntimeException('No voice ID returned.');
        }
        return $result;
    }

    /** Replace only the isolated singer. Never publish the original mix on a conversion failure. */
    public function convertSinging(string $mix, AudioCache $cache, int $originalBytes): void {
        if ($this->voice === '') {
            return;
        }
        $headers = ['xi-api-key: ' . $this->singingKey];
        ($this->checkSettings)?->__invoke();
        $archive = $this->request(self::ELEVEN . 'music/stem-separation?output_format=mp3_44100_128', [
            'file' => new CURLFile($mix, 'audio/wav', 'ballad.wav'), 'stem_variation_id' => 'two_stems_v1',
        ], $headers);
        $paths = [];
        try {
            foreach (['zip', 'instrumental', 'singer'] as $part) {
                $paths[$part] = $cache->createTemporaryFile('bard-' . $part . '.wav');
            }
            $zip = new ZipArchive();
            if (file_put_contents($paths['zip'], $archive) !== strlen($archive)
                || $zip->open($paths['zip'], ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Invalid separated song.');
            }
            unset($archive);
            try {
                // Read only two bounded streams. Archive names are never used as local paths.
                if ($zip->numFiles !== 2) {
                    throw new RuntimeException('Expected two stems.');
                }
                $stems = [];
                for ($i = 0; $i < 2; ++$i) {
                    $info = $zip->statIndex($i);
                    if (!$info || $info['size'] < 1 || $info['size'] > self::MAX_BYTES
                        || !preg_match('/(?:^|[ _.-])(instrumentals?|backing|no[ _-]?vocals?|vocals?)\.mp3$/iD', basename($info['name']), $match)) {
                        throw new RuntimeException('Unexpected stem.');
                    }
                    $role = str_starts_with(strtolower($match[1]), 'vocal') ? 'vocals' : 'instrumental';
                    $data = $zip->getFromIndex($i, self::MAX_BYTES);
                    if (isset($stems[$role]) || $data === false || strlen($data) !== $info['size']) {
                        throw new RuntimeException('Invalid stem data.');
                    }
                    $stems[$role] = $data;
                }
            } finally {
                $zip->close();
            }
            ($this->checkSettings)?->__invoke();
            $singer = $this->request(self::ELEVEN . 'voice-changer/' . $this->voice . '?output_format=mp3_44100_128', [
                'audio' => new CURLStringFile($stems['vocals'], 'vocals.mp3', 'audio/mpeg'),
                'model_id' => 'eleven_voice_changer_v2', 'voice_changer_mode' => 'singing',
            ], $headers);
            if (file_put_contents($paths['instrumental'], $stems['instrumental']) !== strlen($stems['instrumental'])
                || file_put_contents($paths['singer'], $singer) !== strlen($singer) || $this->expired()) {
                throw new RuntimeException('Cannot prepare singing mix.');
            }
            $status = FfmpegProcess::run('ffmpeg', [
                '-nostdin', '-y', '-protocol_whitelist', 'file', '-f', 'mp3', '-i', $paths['instrumental'],
                '-protocol_whitelist', 'file', '-f', 'mp3', '-i', $paths['singer'],
                '-filter_complex', '[0:a][1:a]amix=inputs=2:duration=shortest:normalize=0,alimiter=level=false:latency=true',
                '-map_metadata', '-1', '-t', '181', '-ac', '1', '-ar', '24000', '-c:a', 'pcm_s16le', '-f', 'wav', $mix,
            ], 15.0, 'mix bard singing');
            $bytes = PcmWavValidator::check($mix, 9_000_000)['dataBytes'];
            if ($status !== 0 || $this->expired() || $bytes < 144000 || $bytes > 8640000 || abs($bytes - $originalBytes) > 48000) {
                throw new RuntimeException('Invalid singing mix.');
            }
        } finally {
            foreach ($paths as $path) {
                $cache->discard($path);
            }
        }
    }

    /** Pin a public address for returned media links. No redirects, private addresses or API headers. */
    private function download(string $url): string {
        if (!preg_match('~^https://([a-z0-9.-]+)/[^\s\\\\]*$~iD', $url, $parts)) {
            throw new RuntimeException('Invalid music link.');
        }
        $host = $parts[1];
        $address = gethostbyname($host);
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
            throw new RuntimeException('Invalid music host.');
        }
        return $this->request($url, null, [], ["{$host}:443:{$address}"]);
    }

    /** Share the time limit across generation, polling and the media download. */
    private function expired(): bool {
        return microtime(true) >= $this->deadline || ($this->cancelled)();
    }

    /** Reject malformed job envelopes before looking at their fields. */
    private function json(string $url, ?array $body, array $headers): array {
        return json_decode($this->request($url, $body, $headers), true, 32, JSON_THROW_ON_ERROR);
    }

    /** Bound the transfer, including chunked responses, and stop when the game abandons this turn. */
    private function request(string $url, ?array $body, array $headers, array $resolve = []): string {
        if ($this->expired()) {
            throw new RuntimeException('Song cancelled.');
        }
        $handle = curl_init($url);
        $bytes = '';
        $multipart = isset($body['file']) || isset($body['audio']) || isset($body['files']);
        if (!$multipart) {
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => $headers, CURLOPT_RESOLVE => $resolve, CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => max(1, (int) ($this->deadline - microtime(true))),
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => fn (): int => (int) $this->expired(),
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $multipart ? $body : json_encode($body, JSON_THROW_ON_ERROR));
        }
        if (!curl_exec($handle) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200 || $bytes === '') {
            throw new RuntimeException('Music transfer failed.');
        }
        return $bytes;
    }
}
