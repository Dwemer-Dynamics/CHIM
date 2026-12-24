<?php

/**
 * Turns a Skyrim voice file (.fuz, .xwm or .wav) into the WAV sample TTS providers clone a voice from.
 *
 * Skyrim stores dialogue as .fuz files (lip data followed by xWMA audio), as
 * plain .xwm, or sometimes as .wav. Providers want short 16-bit mono PCM, so
 * the audio is decoded with ffmpeg into 24 kHz mono WAV of at most
 * MAX_SECONDS. The drivers never run ffmpeg: it is started through
 * FfmpegProcess (no shell, a time limit) on temporary files this class
 * creates, and its output is checked before it is returned.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Audio;

use Chim\Drivers\Tts\Exception\TTSFileException;
use InvalidArgumentException;
use UnexpectedValueException;

final class VoiceSampleConverter
{
    public const FORMATS = ['fuz', 'xwm', 'wav'];
    // The largest game voice file accepted; Skyrim's longest lines are well below it.
    public const MAX_INPUT_BYTES = 4194304;
    // Long enough for a provider to learn the voice, short enough to send inline to a remote
    // audio.cpp service (1 MiB request limit, 24 kHz 16-bit mono is 48000 bytes a second).
    public const MAX_SECONDS = 15;
    public const SAMPLE_RATE = 24000;
    // MAX_SECONDS of 16-bit mono samples plus room for the WAV header ffmpeg writes.
    private const MAX_OUTPUT_BYTES = self::MAX_SECONDS * self::SAMPLE_RATE * 2 + 4096;
    private const TIMEOUT_SECONDS = 20.0;
    private const FUZ_HEADER_BYTES = 12;

    /**
     * Creates a converter that runs the given ffmpeg program, found on PATH by default.
     */
    public function __construct(private readonly string $ffmpeg = 'ffmpeg')
    {
    }

    /**
     * Returns the audio as 24 kHz 16-bit mono WAV, cut to MAX_SECONDS.
     *
     * @param string $format "fuz", "xwm" or "wav", from the game file's extension.
     * @throws InvalidArgumentException When the format is unknown or the data is not that kind of file.
     * @throws TTSFileException When ffmpeg cannot be run, fails, or produces no audio, malformed audio or only silence.
     */
    public function convert(string $audio, string $format): string
    {
        $format = strtolower(trim($format));
        if (!in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException('The voice sample format must be one of: ' . implode(', ', self::FORMATS) . '.');
        }
        if ($audio === '' || strlen($audio) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('The voice sample must hold 1 to ' . self::MAX_INPUT_BYTES . ' bytes.');
        }

        // A .fuz file is a .xwm file with a header and lip data in front.
        if ($format === 'fuz') {
            $audio = $this->extractFuzAudio($audio);
        }
        // The RIFF type, not the plugin, decides how ffmpeg reads it: mods ship WAV data under any name.
        $riffType = str_starts_with($audio, 'RIFF') ? substr($audio, 8, 4) : '';
        if ($riffType !== 'WAVE' && $riffType !== 'XWMA') {
            throw new InvalidArgumentException("The voice sample is not a valid .{$format} file.");
        }

        return $this->runFfmpeg($audio, $riffType === 'XWMA' ? 'xwma' : 'wav');
    }

    /**
     * Returns the xWMA audio inside a .fuz file.
     *
     * Layout: "FUZE", 4 bytes of version, the lip data size as a 32-bit
     * little-endian number, the lip data, then the xWMA audio.
     *
     * @throws InvalidArgumentException
     */
    private function extractFuzAudio(string $fuz): string
    {
        if (strlen($fuz) <= self::FUZ_HEADER_BYTES || !str_starts_with($fuz, 'FUZE')) {
            throw new InvalidArgumentException('The voice sample is not a valid .fuz file.');
        }
        $lipBytes = unpack('V', substr($fuz, 8, 4))[1];
        if ($lipBytes < 0 || self::FUZ_HEADER_BYTES + $lipBytes >= strlen($fuz)) {
            throw new InvalidArgumentException('The .fuz voice sample has no audio after its lip data.');
        }

        return substr($fuz, self::FUZ_HEADER_BYTES + $lipBytes);
    }

    /**
     * Decodes the audio with ffmpeg and returns the WAV it wrote.
     *
     * The input and output are temporary files removed in every case; ffmpeg's
     * own messages are kept out of the error, which only gives its exit code.
     *
     * @throws TTSFileException
     */
    private function runFfmpeg(string $audio, string $inputFormat): string
    {
        $inputPath = $this->createTemporaryFile();
        $outputPath = $inputPath . '.wav';
        try {
            if (file_put_contents($inputPath, $audio) !== strlen($audio)) {
                throw new TTSFileException('Unable to write the voice sample for conversion.');
            }

            $exitCode = FfmpegProcess::run($this->ffmpeg, [
                '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-f', $inputFormat, '-i', $inputPath,
                '-t', (string) self::MAX_SECONDS, '-ac', '1', '-ar', (string) self::SAMPLE_RATE,
                '-sample_fmt', 's16', '-map_metadata', '-1', '-fflags', '+bitexact', '-flags:a', '+bitexact',
                '-f', 'wav', $outputPath,
            ], self::TIMEOUT_SECONDS, 'convert the voice sample');
            if ($exitCode !== 0) {
                throw new TTSFileException("ffmpeg could not convert the voice sample (exit code {$exitCode}).");
            }

            if (!is_file($outputPath)) {
                throw new TTSFileException('ffmpeg produced no audio for the voice sample.');
            }
            $format = $this->checkOutput($outputPath);
            $wav = file_get_contents($outputPath);
            if (!is_string($wav) || strlen($wav) < $format['dataOffset'] + $format['dataBytes']) {
                throw new TTSFileException('The converted voice sample could not be read.');
            }
            // Silence teaches a provider nothing: refuse data that is all zero samples, keep anything else.
            $data = substr($wav, $format['dataOffset'], $format['dataBytes']);
            if (strspn($data, "\0") === strlen($data)) {
                throw new TTSFileException('The converted voice sample is silent.');
            }

            return $wav;
        } finally {
            @unlink($inputPath);
            @unlink($outputPath);
        }
    }

    /**
     * Checks ffmpeg wrote one complete 24 kHz 16-bit mono PCM WAV within MAX_OUTPUT_BYTES and returns its format.
     *
     * @return array{format: int, extensible: bool, channels: int, rate: int, bits: int, dataOffset: int, dataBytes: int}
     * @throws TTSFileException
     */
    private function checkOutput(string $path): array
    {
        try {
            $format = PcmWavValidator::check($path, self::MAX_OUTPUT_BYTES);
        } catch (UnexpectedValueException $exception) {
            throw new TTSFileException("ffmpeg produced unusable audio for the voice sample: {$exception->getMessage()}.", 0, $exception);
        }
        if ($format['format'] !== PcmWavValidator::FORMAT_PCM || $format['bits'] !== 16 || $format['channels'] !== 1 || $format['rate'] !== self::SAMPLE_RATE) {
            throw new TTSFileException('ffmpeg did not produce mono 16-bit PCM at ' . self::SAMPLE_RATE . ' Hz for the voice sample.');
        }

        return $format;
    }

    /**
     * Creates an empty temporary file for the input audio.
     *
     * @throws TTSFileException
     */
    private function createTemporaryFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'chim-voice-');
        if ($path === false) {
            throw new TTSFileException('Unable to create a temporary file for the voice sample.');
        }

        return $path;
    }
}
