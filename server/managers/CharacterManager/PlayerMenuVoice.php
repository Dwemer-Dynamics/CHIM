<?php

/**
 * Voices the player's vanilla dialogue-menu choices with the player's TTS voice.
 *
 * The game sends the visible choices when the dialogue menu opens (prefetch); their audio is made
 * in the background, one line at a time, and published in the shared audio cache. When the player
 * clicks a choice the game asks for that line (lookup) and plays it if it is ready. A small index
 * under cache/menu-voice maps each line, in the current voice and wording, to its audio file, so a
 * lookup never synthesizes anything and a line made once is reused in every later conversation.
 * Per-session state there names the conversation (chain) being prepared, so closing the menu or
 * opening another one stops the older preparation before its next line.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\SoftFailure;
use Chim\Managers\ConfigManager\ConfigManager;
use RuntimeException;
use Throwable;

final class PlayerMenuVoice
{
    // Most choices one prefetch may name; a vanilla menu rarely shows more than eight.
    public const MAX_LINES = 12;
    // Longest choice text accepted, in characters.
    public const MAX_LINE_CHARS = 300;
    // Prefetches one game session may start per minute; more are answered without new work.
    private const PREFETCHES_PER_MINUTE = 30;
    // Session state older than this is removed when another prefetch arrives.
    private const STALE_SESSION_SECONDS = 86400;
    // Bumped when the line key changes meaning, so older index entries are no longer read.
    private const KEY_VERSION = 1;
    // A worker that has not taken or finished a line for this long is treated as gone.
    private const WORKER_STALE_SECONDS = 90;
    // What admit() decided: start a worker, leave the lines to the chain's running worker, or refuse.
    public const ADMIT_START = 'start';
    public const ADMIT_MERGED = 'merged';
    public const ADMIT_REFUSED = 'refused';

    private readonly string $directory;
    private readonly AudioCache $audio;

    /**
     * Uses cache/menu-voice beside the audio cache unless a test gives other folders.
     */
    public function __construct(?string $directory = null, ?AudioCache $audio = null)
    {
        $this->directory = $directory ?? dirname(AudioCache::getDefaultDirectory()) . '/menu-voice';
        $this->audio = $audio ?? new AudioCache(AudioCache::getDefaultDirectory());
    }

    /**
     * Reads the menu voice settings the game needs. Enabled needs both Speak my lines and the menu switch.
     *
     * @return array{enabled: bool, mode: string, wait: string, cold_wait_ms: int, skip_goodbye: bool}
     */
    public static function settings(?ConfigManager $config = null): array
    {
        $config ??= new ConfigManager();

        return [
            'enabled' => $config->get(ConfigManager::PLAYER_TTS) === true && $config->get(ConfigManager::PLAYER_MENU_VOICE) === true,
            'mode' => (string) $config->get(ConfigManager::PLAYER_MENU_VOICE_MODE),
            'wait' => (string) $config->get(ConfigManager::PLAYER_MENU_VOICE_WAIT),
            'cold_wait_ms' => (int) $config->get(ConfigManager::PLAYER_MENU_VOICE_COLD_WAIT_MS),
            'skip_goodbye' => $config->get(ConfigManager::PLAYER_MENU_VOICE_SKIP_GOODBYE) === true,
        ];
    }

    /**
     * Returns the words of a menu choice to speak, or '' when nothing should be spoken.
     *
     * Leading and trailing tags such as "(Persuade)", "[Intimidate]", "(25 gold)" or "<Alias=Player>" and
     * arrow marks such as "< Back" are removed, and spaces are collapsed. Text left without a
     * letter or digit (an ellipsis, a lone mark) gives ''.
     */
    public static function cleanLine(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $line = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $text));
        $tag = '[\(\[\{<][^\(\)\[\]\{\}<>]{0,60}[\)\]\}>]';
        do {
            $before = $line;
            $line = trim((string) preg_replace(["/\\A{$tag}/u", "/{$tag}\\z/u", '/\A[<>]+/u', '/[<>]+\z/u'], '', $line));
        } while ($line !== $before);
        if (preg_match('/[\p{L}\p{N}]/u', $line) !== 1) {
            return '';
        }

        return mb_substr($line, 0, self::MAX_LINE_CHARS);
    }

    /**
     * Names a menu-navigation choice: "back" for leaving a branch, "goodbye" for ending the talk, else null.
     */
    public static function navigation(string $cleaned): ?string
    {
        $words = trim((string) preg_replace('/[^\p{L}\s]+/u', '', mb_strtolower($cleaned)));
        $words = (string) preg_replace('/\s+/u', ' ', $words);

        return match ($words) {
            'back', 'go back', 'never mind', 'nevermind', 'cancel' => 'back',
            'goodbye', 'good bye', 'farewell', 'bye', 'goodbye for now' => 'goodbye',
            default => null,
        };
    }

    /**
     * Sorts the visible choices into ready, to-make and skipped, without calling any provider.
     *
     * Each item keeps the choice's position in the request. "queue" lists the cleaned lines still
     * to be made, once each, in menu order. In the in-character mode a line that only has its
     * as-written audio is reported ready (it can play now) and is still queued for its rewording.
     * "identity" is the rewording identity, or null when lines are read as written.
     *
     * @param list<string> $lines
     * @return array{items: list<array<string, mixed>>, queue: list<string>, identity: ?string}
     */
    public function plan(array $settings, array $lines, ?string $playthroughId): array
    {
        $items = [];
        $queue = [];
        $voice = $settings['enabled'] ? $this->voiceProfile($playthroughId) : null;
        $identity = $settings['enabled'] ? $this->rewriteIdentity($settings, $playthroughId) : null;
        foreach (array_values($lines) as $index => $raw) {
            $skip = $this->skipReason($settings, $raw);
            if ($skip !== null || $voice === null) {
                $items[] = ['index' => $index, 'state' => 'skipped', 'reason' => $skip ?? 'voice_unavailable'];
                continue;
            }
            $text = self::cleanLine($raw);
            $exact = $this->readyAudio($text, $voice, $identity, false);
            $ready = $exact ?? $this->readyAudio($text, $voice, $identity);
            $items[] = $ready !== null ? ['index' => $index, 'state' => 'ready'] + $ready : ['index' => $index, 'state' => 'queued'];
            if ($exact === null && !in_array($text, $queue, true)) {
                $queue[] = $text;
            }
        }

        return ['items' => $items, 'queue' => $queue, 'identity' => $identity];
    }

    /**
     * Makes this chain the session's current one and adds the lines it still needs to its queue.
     *
     * Returns ADMIT_START when the caller must run prepare(), ADMIT_MERGED when a live worker of the
     * same chain will take the new lines, or ADMIT_REFUSED, changing nothing, when the session already
     * started more prefetches this minute than allowed. A new chain empties the old chain's queue, so
     * its worker stops before its next line.
     *
     * @param list<string> $queue
     */
    public function admit(string $sessionId, string $chainId, array $queue, ?string $identity): string
    {
        $this->removeStaleSessions();

        return $this->withSessionState($sessionId, function (array $state) use ($chainId, $queue, $identity): array {
            $now = time();
            if (($state['window_start'] ?? 0) <= $now - 60) {
                $state['window_start'] = $now;
                $state['window_count'] = 0;
            }
            if (($state['window_count'] ?? 0) >= self::PREFETCHES_PER_MINUTE) {
                return [$state, self::ADMIT_REFUSED];
            }
            $state['window_count'] = ($state['window_count'] ?? 0) + 1;
            $sameChain = ($state['chain_id'] ?? null) === $chainId && ($state['cancelled'] ?? false) !== true;
            $workerAlive = $sameChain && ($state['heartbeat'] ?? 0) > $now - self::WORKER_STALE_SECONDS;
            $state['queue'] = array_values(array_unique([...($sameChain ? ($state['queue'] ?? []) : []), ...$queue]));
            $state['chain_id'] = $chainId;
            $state['cancelled'] = false;
            $state['identity'] = $identity;
            if (!$sameChain) {
                $state['working'] = null;
            }
            if ($workerAlive) {
                return [$state, self::ADMIT_MERGED];
            }
            // The caller's worker claims the chain now, so a prefetch right behind it merges instead.
            $state['heartbeat'] = $now;

            return [$state, self::ADMIT_START];
        });
    }

    /**
     * Makes the chain's queued lines one at a time, taking each from the shared queue, while the chain
     * is still the session's current one.
     *
     * Runs after the game got its answer; lines a later prefetch of the same chain adds are taken too.
     * In the in-character mode a line is reworded first; a failed rewording is spoken as written and
     * kept under the as-written key only, so a later prefetch tries the rewording again.
     */
    public function prepare(string $sessionId, string $chainId, array $settings, ?string $playthroughId): void
    {
        $voice = $this->voiceProfile($playthroughId);
        if ($voice === null) {
            return;
        }
        $respeech = $settings['mode'] === 'in_character' && $playthroughId !== null
            ? PlayerRespeech::capture($playthroughId, false)
            : null;
        $identity = $respeech?->identity();
        $made = 0;
        while (($text = $this->takeNextLine($sessionId, $chainId)) !== null) {
            try {
                if ($this->readyAudio($text, $voice, $identity, false) !== null) {
                    continue;
                }
                $spoken = $text;
                $key = $this->lineKey($text, $voice, null);
                $rewrite = $respeech?->rewrite($text);
                if ($rewrite !== null) {
                    $spoken = $rewrite;
                    $key = $this->lineKey($text, $voice, $identity);
                }
                $audioFile = $this->synthesize($spoken, $voice);
                $this->writeIndex($key, $audioFile, $spoken);
                $made++;
            } catch (Throwable $exception) {
                SoftFailure::log('PlayerMenuVoice', 'voicing a dialogue-menu line', $exception);
            } finally {
                $this->finishLine($sessionId, $chainId);
            }
        }
        if ($made > 0) {
            Logger::log(Logger::INFO, 'PlayerMenuVoice', "Voiced {$made} dialogue-menu lines for chain {$chainId}.");
        }
    }

    /**
     * Tells the game whether the clicked choice can be played now.
     *
     * State is "ready" with its audio_file, the words it speaks (text, for lip sync) and its length
     * (duration_ms, 0 when unknown), "queued" while this session is still making it,
     * "skipped" with a reason when it is never voiced, or "missing".
     *
     * @return array<string, mixed>
     */
    public function lookup(array $settings, string $sessionId, string $raw, ?string $playthroughId): array
    {
        $skip = $this->skipReason($settings, $raw);
        $voice = $skip === null ? $this->voiceProfile($playthroughId) : null;
        if ($skip !== null || $voice === null) {
            return ['state' => 'skipped', 'reason' => $skip ?? 'voice_unavailable'];
        }
        $text = self::cleanLine($raw);
        $state = $this->readSessionState($sessionId);
        // The rewording identity the last prefetch stored saves rebuilding it on the click path.
        $identity = null;
        if ($settings['mode'] === 'in_character') {
            $identity = is_string($state['identity'] ?? null) ? $state['identity'] : $this->rewriteIdentity($settings, $playthroughId);
        }
        $ready = $this->readyAudio($text, $voice, $identity);
        if ($ready !== null) {
            return ['state' => 'ready'] + $ready;
        }
        $workerAlive = ($state['heartbeat'] ?? 0) > time() - self::WORKER_STALE_SECONDS;
        $queued = $workerAlive && ($state['cancelled'] ?? false) !== true
            && (in_array($text, $state['queue'] ?? [], true) || ($state['working'] ?? null) === $text);

        return ['state' => $queued ? 'queued' : 'missing'];
    }

    /**
     * Stops the chain's preparation before its next line. Returns false when it was not the current chain.
     */
    public function cancel(string $sessionId, string $chainId): bool
    {
        return $this->withSessionState($sessionId, function (array $state) use ($chainId): array {
            if (($state['chain_id'] ?? null) !== $chainId) {
                return [$state, false];
            }
            $state['cancelled'] = true;
            $state['queue'] = [];
            $state['working'] = null;

            return [$state, true];
        });
    }

    /**
     * Returns why a raw choice is not voiced, or null when it should be.
     */
    private function skipReason(array $settings, string $raw): ?string
    {
        if (!$settings['enabled']) {
            return 'disabled';
        }
        $text = self::cleanLine($raw);
        if ($text === '') {
            return 'empty';
        }
        $navigation = self::navigation($text);
        if ($navigation === 'back' || ($navigation === 'goodbye' && $settings['skip_goodbye'])) {
            return $navigation;
        }

        return null;
    }

    /**
     * Describes the player's current voice: connector, driver, voice and filter.
     *
     * Null when the player connector cannot be used; the failure is logged once per call.
     *
     * @return array{connector_id: int, tts: TTSWrapper, voice_id: string, filter: string, fingerprint: string}|null
     */
    private function voiceProfile(?string $playthroughId): ?array
    {
        try {
            $connectorId = ConfigManager::getPlayerTtsConnectorId();
            $tts = TTSWrapper::fromConnectorId($connectorId);
            $voiceId = ConfigManager::getPlayerVoiceId();
            // As for the player's other lines: a blank Voice ID uses the game's voice type for the character.
            if ($voiceId === '' && $playthroughId !== null) {
                try {
                    $voiceId = Playthrough::findCharacterVoiceType($playthroughId);
                } catch (Throwable $exception) {
                    SoftFailure::log('PlayerMenuVoice', 'the character voice type', $exception);
                }
            }
            $filter = ConfigManager::getPlayerTtsFilterPreset();
            // Keep the old empty options slot so cached lines retain the same identity.
            $fingerprint = hash('sha256', json_encode([$connectorId, $tts->getDriverName(), $voiceId, [], $filter], JSON_THROW_ON_ERROR));

            return ['connector_id' => $connectorId, 'tts' => $tts, 'voice_id' => $voiceId, 'filter' => $filter, 'fingerprint' => $fingerprint];
        } catch (Throwable $exception) {
            SoftFailure::log('PlayerMenuVoice', 'the player TTS connector', $exception);

            return null;
        }
    }

    /**
     * Returns the rewording identity for the in-character mode, or null when lines are read as written.
     */
    private function rewriteIdentity(array $settings, ?string $playthroughId): ?string
    {
        if ($settings['mode'] !== 'in_character' || $playthroughId === null) {
            return null;
        }

        return PlayerRespeech::capture($playthroughId, false)?->identity();
    }

    /**
     * Returns the audio already made for this line in this voice, or null.
     *
     * With a rewording identity the reworded line is preferred and the as-written one is the fallback,
     * unless $allowFallback is false (used to decide whether the rewording still has to be made).
     * The answer names the file, the words it speaks and its length in milliseconds.
     *
     * @return array{audio_file: string, text: string, duration_ms: int}|null
     */
    private function readyAudio(string $text, array $voice, ?string $identity, bool $allowFallback = true): ?array
    {
        $candidates = $identity === null ? [null] : ($allowFallback ? [$identity, null] : [$identity]);
        foreach ($candidates as $candidate) {
            $entry = $this->readJson($this->directory . '/line-' . $this->lineKey($text, $voice, $candidate) . '.json');
            $audioFile = $entry['audio_file'] ?? null;
            if (is_string($audioFile) && $audioFile !== '' && $this->audio->exists($audioFile)) {
                $spoken = $entry['spoken'] ?? null;

                return [
                    'audio_file' => $audioFile,
                    'text' => is_string($spoken) && $spoken !== '' ? $spoken : $text,
                    'duration_ms' => self::wavDurationMs($this->audio->getPath($audioFile)),
                ];
            }
        }

        return null;
    }

    /**
     * Reads a WAV file's length from its header in milliseconds; 0 when the header cannot be read.
     *
     * Only the fmt byte rate and the data chunk size are read, never the samples. SilentLineVoice uses it too.
     */
    public static function wavDurationMs(string $path): int
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return 0;
        }
        try {
            $fileBytes = (int) @filesize($path);
            $header = (string) fread($handle, 12);
            if (strlen($header) !== 12 || !str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WAVE') {
                return 0;
            }
            $byteRate = 0;
            // Walks at most 16 chunks: fmt gives the byte rate, data gives the length.
            for ($chunk = 0; $chunk < 16; $chunk++) {
                $chunkHeader = (string) fread($handle, 8);
                if (strlen($chunkHeader) !== 8) {
                    return 0;
                }
                $id = substr($chunkHeader, 0, 4);
                $size = unpack('V', substr($chunkHeader, 4, 4))[1];
                if ($id === 'fmt ') {
                    if ($size < 16 || $size > 256) {
                        return 0;
                    }
                    $format = (string) fread($handle, $size);
                    $byteRate = strlen($format) >= 12 ? unpack('V', substr($format, 8, 4))[1] : 0;
                    if ($size % 2 === 1) {
                        fseek($handle, 1, SEEK_CUR);
                    }
                    continue;
                }
                if ($id === 'data') {
                    // A streamed file may carry a placeholder size (0 or 0xFFFFFFFF); the bytes actually present count.
                    $present = max(0, $fileBytes - (int) ftell($handle));
                    $size = $size === 0 || $size > $present ? $present : $size;

                    return $byteRate > 0 ? intdiv($size * 1000, $byteRate) : 0;
                }
                fseek($handle, $size + ($size % 2), SEEK_CUR);
            }

            return 0;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Names one line in one voice and wording; the index file of the line uses this name.
     */
    private function lineKey(string $text, array $voice, ?string $identity): string
    {
        return hash('sha256', json_encode([self::KEY_VERSION, $text, $voice['fingerprint'], $identity ?? 'verbatim'], JSON_THROW_ON_ERROR));
    }

    /**
     * Synthesizes one line with the player's voice and filter and returns the published audio file name.
     */
    private function synthesize(string $spoken, array $voice): string
    {
        $tts = $voice['tts'];
        $request = new TTSRequest(
            text: $spoken,
            cacheKey: hash('sha256', 'player-menu|' . $spoken . '|' . $voice['voice_id']) . '.wav',
            voiceId: $voice['voice_id'],
        );
        $job = $tts->open($request);
        try {
            $result = $tts->process($job);
            if (!$result->isCompleted() || $result->audioPath === null) {
                throw new TTSException('Player menu TTS synthesis did not produce a completed audio file.');
            }
        } finally {
            $tts->close($job);
        }
        // The voice filter gives the delivered file; a failed filter keeps the dry one.
        return PlayerVoiceFilter::apply($result, $voice['filter'])->cacheKey;
    }

    /**
     * Records which audio file holds the line, replacing the entry atomically.
     */
    private function writeIndex(string $key, string $audioFile, string $spoken): void
    {
        $this->ensureDirectory();
        $path = $this->directory . '/line-' . $key . '.json';
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $body = json_encode(['audio_file' => $audioFile, 'spoken' => $spoken, 'created_at' => gmdate('c')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($temporary, $body) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('The dialogue-menu voice index could not be written.');
        }
    }

    /**
     * Takes the chain's next queued line and marks it as being made, or returns null when the chain was
     * cancelled or replaced or its queue is empty (the worker then ends and gives up its claim).
     */
    private function takeNextLine(string $sessionId, string $chainId): ?string
    {
        return $this->withSessionState($sessionId, function (array $state) use ($chainId): array {
            if (($state['chain_id'] ?? null) !== $chainId || ($state['cancelled'] ?? false) === true) {
                return [$state, null];
            }
            $queue = $state['queue'] ?? [];
            if ($queue === []) {
                $state['working'] = null;
                $state['heartbeat'] = 0;

                return [$state, null];
            }
            $state['working'] = array_shift($queue);
            $state['queue'] = $queue;
            $state['heartbeat'] = time();

            return [$state, $state['working']];
        });
    }

    /**
     * Clears the line being made once it is done (or failed), so a lookup stops reporting it as queued.
     */
    private function finishLine(string $sessionId, string $chainId): void
    {
        $this->withSessionState($sessionId, function (array $state) use ($chainId): array {
            if (($state['chain_id'] ?? null) === $chainId) {
                $state['working'] = null;
                $state['heartbeat'] = time();
            }

            return [$state, null];
        });
    }

    /**
     * Reads the session state under a shared lock, so a write in progress is never read half done;
     * a missing or unreadable file reads as empty.
     *
     * @return array<string, mixed>
     */
    private function readSessionState(string $sessionId): array
    {
        $handle = @fopen($this->sessionPath($sessionId), 'r');
        if ($handle === false) {
            return [];
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                return [];
            }
            $decoded = json_decode((string) stream_get_contents($handle), true);
            flock($handle, LOCK_UN);

            return is_array($decoded) ? $decoded : [];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Changes the session state under an exclusive lock. $change returns [new state, result].
     */
    private function withSessionState(string $sessionId, callable $change): mixed
    {
        $this->ensureDirectory();
        $handle = fopen($this->sessionPath($sessionId), 'c+');
        if ($handle === false) {
            throw new RuntimeException('The dialogue-menu voice session state could not be opened.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('The dialogue-menu voice session state could not be locked.');
            }
            $current = json_decode((string) stream_get_contents($handle), true);
            [$state, $result] = $change(is_array($current) ? $current : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            fflush($handle);
            flock($handle, LOCK_UN);

            return $result;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Removes session state files no session has touched for a day.
     */
    private function removeStaleSessions(): void
    {
        foreach (glob($this->directory . '/session-*.json') ?: [] as $path) {
            $changed = @filemtime($path);
            if ($changed !== false && $changed < time() - self::STALE_SESSION_SECONDS) {
                @unlink($path);
            }
        }
    }

    /**
     * Returns the state file of a session; the ID is a validated UUID, so it is a plain file name.
     */
    private function sessionPath(string $sessionId): string
    {
        return $this->directory . '/session-' . $sessionId . '.json';
    }

    /**
     * Reads a small JSON object; anything missing or malformed reads as an empty array.
     *
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Creates the index folder on first use.
     */
    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new RuntimeException('The dialogue-menu voice folder could not be created.');
        }
    }
}
