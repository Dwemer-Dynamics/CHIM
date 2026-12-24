<?php

/**
 * Voices game dialogue lines that have no voice file with the speaking NPC's own TTS voice.
 *
 * Mods often ship dialogue as text only: the game shows a subtitle and the
 * NPC's mouth stays still. The game checks each line for a voice file itself
 * and sends only the lines that have none, with the speaker's runtime ID, so a
 * line with a voice file is never voiced twice. The speaker must be an NPC the
 * server knows; its connector, voice and filter are the ones its AI lines use
 * (NpcVoice, Npc::findVoiceId(), Npc::findVoiceFilter()).
 *
 * The flow is the one of PlayerMenuVoice: the game sends the NPC replies of
 * the visible dialogue-menu choices (prefetch), their audio is made in the
 * background one line at a time and published in the shared audio cache, and
 * when a line begins the game asks for it (lookup) and plays it if it is
 * ready. A lookup never synthesizes. A small index under cache/silent-voice
 * maps each line, in that NPC's current voice, to its audio file, so a line
 * made once is reused in every later conversation. Per-session state names
 * the conversation (chain) being prepared; a new chain or a cancel stops the
 * older preparation before its next line. Nothing here touches the database
 * beyond reading the NPC's voice settings.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\Entities\System\Npc;
use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Lib\Logger;
use Chim\Lib\SoftFailure;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Closure;
use RuntimeException;
use Throwable;

final class SilentLineVoice
{
    // Most lines one prefetch may name: a menu rarely shows more than eight choices.
    public const MAX_LINES = 12;
    // Longest line accepted, in characters; a game response is far shorter.
    public const MAX_LINE_CHARS = 500;
    public const SCOPE_MENU = 'menu';
    public const SCOPE_MENU_AND_SCENES = 'menu_and_scenes';
    public const ADMIT_START = 'start';
    public const ADMIT_MERGED = 'merged';
    public const ADMIT_REFUSED = 'refused';
    // Prefetches one game session may start per minute; more are answered without new work.
    private const PREFETCHES_PER_MINUTE = 40;
    private const STALE_SESSION_SECONDS = 86400;
    private const KEY_VERSION = 1;
    private const WORKER_STALE_SECONDS = 90;

    private readonly string $directory;
    private readonly AudioCache $audio;
    /** @var Closure(string): ?int */
    private readonly Closure $resolveSpeaker;
    /** @var Closure(int): ?array{connector_id: int, voice_id: string, filter_id: string} */
    private readonly Closure $voiceOf;
    /** @var Closure(string, int, array): string */
    private readonly Closure $synthesize;

    /**
     * Uses cache/silent-voice beside the audio cache, the server's NPC links, voice settings and TTS,
     * unless a test gives its own.
     *
     * @param (Closure(string): ?int)|null $resolveSpeaker Runtime ID to character ID, or null when not an NPC the server knows.
     * @param (Closure(int): ?array{connector_id: int, voice_id: string, filter_id: string})|null $voiceOf
     * @param (Closure(string, int, array): string)|null $synthesize Speaker rid, character ID, voice; returns the published audio file.
     */
    public function __construct(
        ?string $directory = null,
        ?AudioCache $audio = null,
        ?Closure $resolveSpeaker = null,
        ?Closure $voiceOf = null,
        ?Closure $synthesize = null,
    ) {
        $this->directory = $directory ?? dirname(AudioCache::getDefaultDirectory()) . '/silent-voice';
        $this->audio = $audio ?? new AudioCache(AudioCache::getDefaultDirectory());
        $this->resolveSpeaker = $resolveSpeaker ?? self::serverSpeaker(...);
        $this->voiceOf = $voiceOf ?? self::npcVoice(...);
        $this->synthesize = $synthesize ?? self::npcSynthesize(...);
    }

    /**
     * Reads the settings the game needs.
     *
     * @return array{enabled: bool, scope: string, cold_wait_ms: int, hold_next_choice: bool}
     */
    public static function settings(?ConfigManager $config = null): array
    {
        $config ??= new ConfigManager();
        $scope = $config->get(ConfigManager::NPC_SILENT_VOICE_SCOPE) === self::SCOPE_MENU_AND_SCENES ? self::SCOPE_MENU_AND_SCENES : self::SCOPE_MENU;

        return [
            'enabled' => $config->get(ConfigManager::NPC_SILENT_VOICE) === true,
            'scope' => $scope,
            'cold_wait_ms' => (int) $config->get(ConfigManager::NPC_SILENT_VOICE_COLD_WAIT_MS),
            'hold_next_choice' => $config->get(ConfigManager::NPC_SILENT_VOICE_HOLD_NEXT_CHOICE) === true,
        ];
    }

    /**
     * Returns the words of a game line to speak, or '' when it has nothing to say.
     *
     * Control characters and runs of spaces become one space, and a leading or trailing
     * bracketed note such as "(whispers)" or "[laughs]" is removed. Text left without a letter
     * or digit (an ellipsis, a lone mark) gives ''.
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
            $line = trim((string) preg_replace(["/\\A{$tag}/u", "/{$tag}\\z/u"], '', $line));
        } while ($line !== $before);
        if (preg_match('/[\p{L}\p{N}]/u', $line) !== 1) {
            return '';
        }

        return mb_substr($line, 0, self::MAX_LINE_CHARS);
    }

    /**
     * Sorts the lines into ready, to-make and skipped, without calling any provider.
     *
     * Each item keeps the line's position in the request. "queue" lists the lines still to be
     * made, once each, in request order, with their speaker resolved.
     *
     * @param array{enabled: bool} $settings
     * @param list<array{speaker_rid: string, text: string}> $lines
     * @return array{items: list<array<string, mixed>>, queue: list<array{speaker_rid: string, character_id: int, text: string}>}
     */
    public function plan(array $settings, array $lines): array
    {
        $items = [];
        $queue = [];
        foreach (array_values($lines) as $index => $line) {
            $prepared = $this->prepareLine($settings, $line['speaker_rid'], $line['text']);
            if (isset($prepared['skip'])) {
                $items[] = ['index' => $index, 'state' => 'skipped', 'reason' => $prepared['skip']];
                continue;
            }
            $ready = $this->readyAudio($prepared['text'], $prepared['voice']);
            if ($ready !== null) {
                $items[] = ['index' => $index, 'state' => 'ready'] + $ready;
                continue;
            }
            $items[] = ['index' => $index, 'state' => 'queued'];
            $entry = ['speaker_rid' => $line['speaker_rid'], 'character_id' => $prepared['character_id'], 'text' => $prepared['text']];
            if (!in_array($entry, $queue, true)) {
                $queue[] = $entry;
            }
        }

        return ['items' => $items, 'queue' => $queue];
    }

    /**
     * Makes this chain the session's current one and adds the lines it still needs to its queue.
     *
     * Returns ADMIT_START when the caller must run prepare(), ADMIT_MERGED when a live worker of the same
     * chain takes the new lines, or ADMIT_REFUSED, changing nothing, when the session already started more
     * prefetches this minute than allowed. A new chain empties the old chain's queue.
     *
     * @param list<array{speaker_rid: string, character_id: int, text: string}> $queue
     */
    public function admit(string $sessionId, string $chainId, array $queue): string
    {
        $this->removeStaleSessions();

        return $this->withSessionState($sessionId, function (array $state) use ($chainId, $queue): array {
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
            $merged = $sameChain ? ($state['queue'] ?? []) : [];
            foreach ($queue as $entry) {
                if (!in_array($entry, $merged, true)) {
                    $merged[] = $entry;
                }
            }
            $state['queue'] = array_values($merged);
            $state['chain_id'] = $chainId;
            $state['cancelled'] = false;
            if (!$sameChain) {
                $state['working'] = null;
            }
            if ($workerAlive) {
                return [$state, self::ADMIT_MERGED];
            }
            $state['heartbeat'] = $now;

            return [$state, self::ADMIT_START];
        });
    }

    /**
     * Makes the chain's queued lines one at a time while the chain is still the session's current one.
     *
     * Runs after the game got its answer; lines a later prefetch of the same chain adds are taken too.
     * A failed line is logged and left unmade; the game then leaves it silent.
     */
    public function prepare(string $sessionId, string $chainId): void
    {
        $made = 0;
        while (($entry = $this->takeNextLine($sessionId, $chainId)) !== null) {
            try {
                if ($entry['character_id'] <= 0 || $entry['text'] === '') {
                    continue;
                }
                $voice = ($this->voiceOf)($entry['character_id']);
                if ($voice === null || $this->readyAudio($entry['text'], $voice) !== null) {
                    continue;
                }
                $audioFile = ($this->synthesize)($entry['speaker_rid'], $entry['character_id'], ['text' => $entry['text']] + $voice);
                $this->writeIndex($this->lineKey($entry['text'], $voice), $audioFile, $entry['text']);
                $made++;
            } catch (Throwable $exception) {
                SoftFailure::log('SilentLineVoice', 'voicing a silent game line', $exception);
            } finally {
                $this->finishLine($sessionId, $chainId);
            }
        }
        if ($made > 0) {
            Logger::log(Logger::INFO, 'SilentLineVoice', "Voiced {$made} silent game lines for chain {$chainId}.");
        }
    }

    /**
     * Tells the game whether a line can be played now.
     *
     * State is "ready" with its audio_file, the words it speaks (text) and its length (duration_ms,
     * 0 when unknown), "queued" while this session is still making it, "skipped" with a reason when it
     * is never voiced, or "missing".
     *
     * @param array{enabled: bool} $settings
     * @return array<string, mixed>
     */
    public function lookup(array $settings, string $sessionId, string $speakerRid, string $raw): array
    {
        $prepared = $this->prepareLine($settings, $speakerRid, $raw);
        if (isset($prepared['skip'])) {
            return ['state' => 'skipped', 'reason' => $prepared['skip']];
        }
        $ready = $this->readyAudio($prepared['text'], $prepared['voice']);
        if ($ready !== null) {
            return ['state' => 'ready'] + $ready;
        }
        $state = $this->readSessionState($sessionId);
        $workerAlive = ($state['heartbeat'] ?? 0) > time() - self::WORKER_STALE_SECONDS;
        $entry = ['speaker_rid' => $speakerRid, 'character_id' => $prepared['character_id'], 'text' => $prepared['text']];
        $queued = $workerAlive && ($state['cancelled'] ?? false) !== true
            && (in_array($entry, $state['queue'] ?? [], true) || ($state['working'] ?? null) === $entry);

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
     * Checks one line: the switch, the words, the speaker and its voice.
     *
     * @param array{enabled: bool} $settings
     * @return array{skip: string}|array{text: string, character_id: int, voice: array{connector_id: int, voice_id: string, filter_id: string}}
     */
    private function prepareLine(array $settings, string $speakerRid, string $raw): array
    {
        if (!$settings['enabled']) {
            return ['skip' => 'disabled'];
        }
        $text = self::cleanLine($raw);
        if ($text === '') {
            return ['skip' => 'empty'];
        }
        $rid = RuntimeId::tryParse($speakerRid);
        if ($rid === null || $rid->isPlayer()) {
            return ['skip' => 'not_an_npc'];
        }
        $characterId = ($this->resolveSpeaker)($rid->value);
        if ($characterId === null) {
            return ['skip' => 'unknown_speaker'];
        }
        $voice = ($this->voiceOf)($characterId);
        if ($voice === null) {
            return ['skip' => 'voice_unavailable'];
        }

        return ['text' => $text, 'character_id' => $characterId, 'voice' => $voice];
    }

    /**
     * Returns the audio already made for this line in this voice, or null.
     *
     * @param array{connector_id: int, voice_id: string, filter_id: string} $voice
     * @return array{audio_file: string, text: string, duration_ms: int}|null
     */
    private function readyAudio(string $text, array $voice): ?array
    {
        $entry = $this->readJson($this->directory . '/line-' . $this->lineKey($text, $voice) . '.json');
        $audioFile = $entry['audio_file'] ?? null;
        if (!is_string($audioFile) || $audioFile === '' || !$this->audio->exists($audioFile)) {
            return null;
        }

        return ['audio_file' => $audioFile, 'text' => $text, 'duration_ms' => PlayerMenuVoice::wavDurationMs($this->audio->getPath($audioFile))];
    }

    /**
     * Names one line in one voice; the index file of the line uses this name.
     *
     * @param array{connector_id: int, voice_id: string, filter_id: string} $voice
     */
    private function lineKey(string $text, array $voice): string
    {
        return hash('sha256', json_encode(
            [self::KEY_VERSION, $text, $voice['connector_id'], $voice['voice_id'], $voice['filter_id']],
            JSON_THROW_ON_ERROR
        ));
    }

    /**
     * Returns the character ID linked to a runtime actor ID, or null when the server does not know it.
     */
    private static function serverSpeaker(string $rid): ?int
    {
        try {
            $actor = RuntimeReferenceResolver::createDefault()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid);
        } catch (Throwable $exception) {
            SoftFailure::log('SilentLineVoice', 'resolving the speaker', $exception);

            return null;
        }

        return $actor->isResolved() && is_int($actor->stableId) && $actor->stableId > 0 ? $actor->stableId : null;
    }

    /**
     * Returns the NPC's voice as its AI lines use it, or null when it has no connector.
     *
     * @return array{connector_id: int, voice_id: string, filter_id: string}|null
     */
    private static function npcVoice(int $characterId): ?array
    {
        try {
            $connectorId = NpcVoice::connectorId($characterId);
            if (!is_int($connectorId)) {
                return null;
            }
            $voiceId = Npc::findVoiceId($characterId);

            return ['connector_id' => $connectorId, 'voice_id' => is_string($voiceId) ? $voiceId : '', 'filter_id' => Npc::findVoiceFilter($characterId)];
        } catch (Throwable $exception) {
            SoftFailure::log('SilentLineVoice', 'the NPC voice settings', $exception);

            return null;
        }
    }

    /**
     * Synthesizes one line in the NPC's voice through the same path as its AI lines and returns the audio file.
     *
     * @param array{text: string, connector_id: int, voice_id: string, filter_id: string} $line
     */
    private static function npcSynthesize(string $speakerRid, int $characterId, array $line): string
    {
        $voice = ['voice_id' => $line['voice_id'], 'fallback_voice_id' => null];
        $filter = $line['filter_id'] === VoiceFilterCatalog::NONE ? null : new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));
        $result = NpcDialogueAudio::synthesize(
            [],
            ['character' => 'silent-line:' . $characterId],
            $line['text'],
            $voice,
            $line['connector_id'],
            $filter,
            $line['filter_id'],
            'silent-line',
            PronunciationSpeaker::fromVerifiedSpeaker($speakerRid, $characterId)
        );

        return (string) $result['cache_key'];
    }

    /**
     * Records which audio file holds the line, replacing the entry atomically.
     */
    private function writeIndex(string $key, string $audioFile, string $text): void
    {
        $this->ensureDirectory();
        $path = $this->directory . '/line-' . $key . '.json';
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $body = json_encode(['audio_file' => $audioFile, 'spoken' => $text, 'created_at' => gmdate('c')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($temporary, $body) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('The silent line voice index could not be written.');
        }
    }

    /**
     * Takes the chain's next queued line and marks it as being made, or returns null when the chain was
     * cancelled or replaced or its queue is empty (the worker then ends and gives up its claim).
     *
     * @return array{speaker_rid: string, character_id: int, text: string}|null
     */
    private function takeNextLine(string $sessionId, string $chainId): ?array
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
            $entry = $state['working'];
            $valid = is_array($entry) && is_string($entry['speaker_rid'] ?? null) && is_int($entry['character_id'] ?? null) && is_string($entry['text'] ?? null);

            return [$state, $valid ? $entry : ['speaker_rid' => '', 'character_id' => 0, 'text' => '']];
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
     * Reads the session state under a shared lock; a missing or unreadable file reads as empty.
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
            throw new RuntimeException('The silent line voice session state could not be opened.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('The silent line voice session state could not be locked.');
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
            throw new RuntimeException('The silent line voice folder could not be created.');
        }
    }
}
