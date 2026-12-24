<?php

/**
 * Keeps one WAV voice sample per voice name, so TTS providers that speak from a sample can use it.
 *
 * The samples come from the game (the DLL's voice export) and are stored as
 * "<voice>.wav" with a "<voice>.json" file beside it that says where the
 * sample came from. Voice names are the lowercased voice type editor IDs the
 * server already stores in core_npc.voiceid, such as "femalenord".
 *
 * Every write holds one lock, ".samples.lock" in the directory, so a write
 * that must not replace a sample someone else just stored (storeIfCurrent())
 * compares and replaces it as one step, also against the DLL's export.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Storage;

use Chim\Drivers\Tts\Exception\TTSFileException;
use InvalidArgumentException;

final class VoiceSampleCache
{
    // Same limit as the voice_id accepted by POST /api/v1/npc/add.
    public const MAX_VOICE_ID_LENGTH = 128;
    // A WAV header alone is 44 bytes; a sample must hold audio after it.
    private const MIN_SAMPLE_BYTES = 45;
    private const TEMPORARY_SUFFIX = '.part';
    // Held by every write; hidden, so list() never takes it for a sample.
    private const LOCK_FILE = '.samples.lock';
    // The game's voice types as its last voice list sent them (storeVoiceTypes()); hidden like the lock.
    private const VOICE_TYPES_FILE = '.voice-types.json';

    private readonly string $directory;

    /**
     * Creates the cache for a directory, which is created on first store when it does not exist.
     */
    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/');
    }

    /**
     * Returns the voice sample directory used by the application.
     */
    public static function getDefaultDirectory(): string
    {
        return dirname(__DIR__, 3) . '/cache/voices';
    }

    /**
     * Turns a voice name into the form samples are stored under: trimmed, lowercased, spaces as "_".
     *
     * Only letters, digits, "_", "-" and "." are kept valid, and the name may not
     * start with a dot, so it is always a plain file name.
     *
     * @throws InvalidArgumentException When the name is empty, too long, or has other characters.
     */
    public static function normalizeVoiceId(string $voiceId): string
    {
        $normalized = str_replace(' ', '_', strtolower(trim($voiceId)));
        $normalized = preg_replace('/\.wav$/', '', $normalized);
        if ($normalized === '' || strlen($normalized) > self::MAX_VOICE_ID_LENGTH) {
            throw new InvalidArgumentException('A voice name needs 1 to ' . self::MAX_VOICE_ID_LENGTH . ' characters.');
        }
        if (preg_match('/^[a-z0-9_-][a-z0-9_.-]*$/', $normalized) !== 1 || str_contains($normalized, '..')) {
            throw new InvalidArgumentException("\"{$voiceId}\" is not a valid voice name; use letters, digits, \"_\", \"-\" and \".\".");
        }

        return $normalized;
    }

    /**
     * Returns the stored sample for a voice, or null when there is none or the name cannot be a sample.
     */
    public function find(string $voiceId): ?string
    {
        try {
            $path = $this->getSamplePath(self::normalizeVoiceId($voiceId));
        } catch (InvalidArgumentException) {
            return null;
        }

        return is_file($path) && is_readable($path) && filesize($path) >= self::MIN_SAMPLE_BYTES ? $path : null;
    }

    /**
     * Stores a WAV sample for a voice, replacing any earlier one, and returns its path.
     *
     * The sample and its details are written to temporary files first and then
     * renamed into place, so a reader never sees a half-written sample and a
     * failed write leaves the earlier sample as it was.
     *
     * @param array<string, scalar|null> $details Where the sample came from, such as "source_path".
     * @throws InvalidArgumentException When the voice name or the WAV data is not valid.
     * @throws TTSFileException When the files cannot be written.
     */
    public function store(string $voiceId, string $wav, array $details = []): string
    {
        $voiceId = self::normalizeVoiceId($voiceId);
        $detailsJson = $this->detailsJson($voiceId, $wav, $details);

        return $this->whileLocked(fn (): string => $this->publish($voiceId, $wav, $detailsJson));
    }

    /**
     * Stores a WAV sample only when the voice's current sample is still the one the caller saw, and returns its path.
     *
     * $expectedSha256 is the SHA-256 of the sample file the caller saw, or
     * null when it saw none. The comparison and the replacement happen under
     * the lock every write takes, so a sample stored meanwhile, by the DLL's
     * export too, is never overwritten: the call fails and keeps it.
     *
     * @param array<string, scalar|null> $details Where the sample came from.
     * @throws InvalidArgumentException When the voice name or the WAV data is not valid.
     * @throws VoiceSampleConflictException When the current sample is another one, or there is none or one where none was expected.
     * @throws TTSFileException When the files cannot be written.
     */
    public function storeIfCurrent(string $voiceId, string $wav, ?string $expectedSha256, array $details = []): string
    {
        $voiceId = self::normalizeVoiceId($voiceId);
        $detailsJson = $this->detailsJson($voiceId, $wav, $details);

        return $this->whileLocked(function () use ($voiceId, $wav, $expectedSha256, $detailsJson): string {
            $currentSha256 = $this->currentSha256($voiceId);
            if ($currentSha256 !== $expectedSha256) {
                throw new VoiceSampleConflictException($voiceId, $currentSha256);
            }

            return $this->publish($voiceId, $wav, $detailsJson);
        });
    }

    /**
     * Stores a sample sent automatically, scored $score, unless the voice has one that must stay, and returns its path.
     *
     * The comparison and the write happen under the lock every write takes,
     * as for storeIfCurrent(). The score is stored with the details as
     * "auto_score", so a later automatic sample can replace this one when it
     * scores higher.
     *
     * @param array<string, scalar|null> $details Where the sample came from.
     * @throws InvalidArgumentException When the voice name or the WAV data is not valid.
     * @throws VoiceSampleConflictException When the current sample stays (see wouldReplace()).
     * @throws TTSFileException When the files cannot be written.
     */
    public function storeIfBetter(string $voiceId, string $wav, float $score, array $details = []): string
    {
        $voiceId = self::normalizeVoiceId($voiceId);
        $detailsJson = $this->detailsJson($voiceId, $wav, ['auto_score' => $score] + $details);

        return $this->whileLocked(function () use ($voiceId, $wav, $score, $detailsJson): string {
            if (!$this->wouldReplace($voiceId, $score)) {
                throw new VoiceSampleConflictException($voiceId, $this->currentSha256($voiceId));
            }

            return $this->publish($voiceId, $wav, $detailsJson);
        });
    }

    /**
     * Tells whether an automatic sample scored $score would be stored: when the voice has no sample, or only an automatic one that scored lower.
     *
     * A sample without "auto_score" came from the voice export or TTS Studio and always stays.
     *
     * @throws InvalidArgumentException When the voice name is not valid.
     */
    public function wouldReplace(string $voiceId, float $score): bool
    {
        $voiceId = self::normalizeVoiceId($voiceId);
        if (!is_file($this->getSamplePath($voiceId))) {
            return true;
        }
        $detailsPath = $this->getDetailsPath($voiceId);
        $details = is_file($detailsPath) ? json_decode((string) @file_get_contents($detailsPath, false, null, 0, 65536), true) : null;
        $current = is_array($details) ? ($details['auto_score'] ?? null) : null;

        return (is_int($current) || is_float($current)) && $score > $current;
    }

    /**
     * Returns the SHA-256 of the voice's sample file, or null when there is no file of that name.
     *
     * The file itself is hashed, not the details beside it, so the value is
     * the one storeIfCurrent() compares.
     *
     * @throws InvalidArgumentException When the voice name is not valid.
     * @throws TTSFileException When the file exists but cannot be read.
     */
    public function currentSha256(string $voiceId): ?string
    {
        $path = $this->getSamplePath(self::normalizeVoiceId($voiceId));
        if (!is_file($path)) {
            return null;
        }
        $sha256 = @hash_file('sha256', $path);
        if ($sha256 === false) {
            throw new TTSFileException('Unable to read the voice sample file "' . basename($path) . '".');
        }

        return $sha256;
    }

    /**
     * Returns the voice's sample file and its details, or null when there is none or it is larger than $maxBytes.
     *
     * At most $maxBytes + 1 bytes are read. The details are those stored beside
     * the sample; they may describe an earlier one, so callers take the size
     * and hash from the returned audio.
     *
     * @return array{audio: string, details: array<string, mixed>}|null
     * @throws InvalidArgumentException When the voice name is not valid.
     * @throws TTSFileException When the file exists but cannot be read.
     */
    public function read(string $voiceId, int $maxBytes): ?array
    {
        $voiceId = self::normalizeVoiceId($voiceId);
        $path = $this->getSamplePath($voiceId);
        if (!is_file($path)) {
            return null;
        }
        $audio = @file_get_contents($path, false, null, 0, $maxBytes + 1);
        if ($audio === false) {
            throw new TTSFileException('Unable to read the voice sample file "' . basename($path) . '".');
        }
        if (strlen($audio) > $maxBytes) {
            return null;
        }
        $detailsPath = $this->getDetailsPath($voiceId);
        $details = is_file($detailsPath) ? json_decode((string) @file_get_contents($detailsPath, false, null, 0, 65536), true) : null;

        return ['audio' => $audio, 'details' => is_array($details) ? $details : []];
    }

    /**
     * Lists the stored samples with their details, sorted by voice name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        $samples = [];
        foreach (glob($this->directory . '/*.wav') ?: [] as $path) {
            $voiceId = basename($path, '.wav');
            $details = is_file($this->getDetailsPath($voiceId))
                ? json_decode((string) file_get_contents($this->getDetailsPath($voiceId)), true)
                : null;
            $samples[] = (is_array($details) ? $details : []) + ['voice_id' => $voiceId, 'bytes' => (int) filesize($path)];
        }
        usort($samples, static fn (array $first, array $second): int => strcmp((string) $first['voice_id'], (string) $second['voice_id']));

        return $samples;
    }

    /**
     * Keeps the game's voice type list, so Initialize CHIM can tell which voice types still have no sample.
     *
     * @param array{voice_ids: list<string>, load_order_fingerprint: ?string, complete: bool, unavailable: int, updated_at: string} $voiceTypes
     * @throws TTSFileException
     */
    public function storeVoiceTypes(array $voiceTypes): void
    {
        $json = json_encode($voiceTypes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->whileLocked(function () use ($json): void {
            $path = $this->directory . '/' . self::VOICE_TYPES_FILE;
            if (!@rename($this->writeTemporaryFile($path, $json), $path)) {
                throw new TTSFileException('Unable to publish the voice type list.');
            }
        });
    }

    /**
     * Returns the voice type list storeVoiceTypes() kept, or null before the game sent one.
     *
     * @return array{voice_ids: list<string>, load_order_fingerprint: ?string, complete: bool, unavailable: int, updated_at: string}|null
     */
    public function voiceTypes(): ?array
    {
        $path = $this->directory . '/' . self::VOICE_TYPES_FILE;
        $voiceTypes = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($voiceTypes) && is_array($voiceTypes['voice_ids'] ?? null) ? $voiceTypes : null;
    }

    /**
     * Returns the voice names of argVoiceIds that have no stored sample.
     *
     * @param list<string> $voiceIds
     * @return list<string>
     */
    public function missing(array $voiceIds): array
    {
        return array_values(array_filter($voiceIds, fn (string $voiceId): bool => !is_file($this->getSamplePath($voiceId))));
    }

    /**
     * Returns where the sample of an already normalized voice name is stored.
     */
    private function getSamplePath(string $voiceId): string
    {
        return "{$this->directory}/{$voiceId}.wav";
    }

    /**
     * Returns where the details of an already normalized voice name are stored.
     */
    private function getDetailsPath(string $voiceId): string
    {
        return "{$this->directory}/{$voiceId}.json";
    }

    /**
     * Checks the WAV data and returns the details file written beside it.
     *
     * @param array<string, scalar|null> $details
     * @throws InvalidArgumentException When the data is not a WAV file.
     */
    private function detailsJson(string $voiceId, string $wav, array $details): string
    {
        if (strlen($wav) < self::MIN_SAMPLE_BYTES || !str_starts_with($wav, 'RIFF') || substr($wav, 8, 4) !== 'WAVE') {
            throw new InvalidArgumentException("The sample for voice \"{$voiceId}\" is not a WAV file.");
        }

        return json_encode(
            ['voice_id' => $voiceId, 'bytes' => strlen($wav), 'sha256' => hash('sha256', $wav), 'stored_at' => gmdate('c')] + $details,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Writes the sample and its details to temporary files, then renames both into place; the lock is held.
     *
     * Both files are written before either is renamed, so a write that fails
     * (a full disk) leaves the earlier sample and details untouched. The
     * sample is renamed last: when that fails, the earlier sample is kept
     * beside newer details, which is why hashes are taken from the file.
     *
     * @throws TTSFileException
     */
    private function publish(string $voiceId, string $wav, string $detailsJson): string
    {
        $samplePath = $this->getSamplePath($voiceId);
        $temporaryPaths = [];
        try {
            $temporaryPaths[$this->getDetailsPath($voiceId)] = $this->writeTemporaryFile($this->getDetailsPath($voiceId), $detailsJson);
            $temporaryPaths[$samplePath] = $this->writeTemporaryFile($samplePath, $wav);
            foreach ($temporaryPaths as $path => $temporaryPath) {
                if (!@rename($temporaryPath, $path)) {
                    throw new TTSFileException('Unable to publish the voice sample file "' . basename($path) . '".');
                }
                unset($temporaryPaths[$path]);
            }
        } finally {
            foreach ($temporaryPaths as $temporaryPath) {
                @unlink($temporaryPath);
            }
        }

        return $samplePath;
    }

    /**
     * Writes a hidden temporary file beside a path and returns its own path.
     *
     * @throws TTSFileException
     */
    private function writeTemporaryFile(string $path, string $contents): string
    {
        $temporaryPath = dirname($path) . '/.' . basename($path) . '.' . bin2hex(random_bytes(8)) . self::TEMPORARY_SUFFIX;
        if (@file_put_contents($temporaryPath, $contents) !== strlen($contents)) {
            @unlink($temporaryPath);
            throw new TTSFileException('Unable to write the voice sample file "' . basename($path) . '".');
        }
        // Readable by the TTS service, which may run as another user on the same machine.
        @chmod($temporaryPath, 0644);

        return $temporaryPath;
    }

    /**
     * Runs a write while holding the lock every write of this directory takes, waiting for one already running.
     *
     * The directory is created first, because the lock file lives in it.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     * @throws TTSFileException When the lock cannot be taken.
     */
    private function whileLocked(callable $write): mixed
    {
        $this->createDirectory();
        $lock = @fopen($this->directory . '/' . self::LOCK_FILE, 'c');
        if ($lock === false) {
            throw new TTSFileException('Unable to open the voice sample lock.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new TTSFileException('Unable to lock the voice samples.');
            }
            try {
                return $write();
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Creates the sample directory when it does not exist yet.
     *
     * @throws TTSFileException
     */
    private function createDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new TTSFileException('Unable to create the voice sample directory.');
        }
    }
}
