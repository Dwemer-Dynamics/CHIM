<?php

/**
 * Renders and keeps the distro assistant's in-game speech, outside the public dialogue cache.
 *
 * Mirrors the private narrator audio rules: a private 0700 directory, files named by a random token,
 * kept RETENTION_SECONDS, at most MAX_BYTES. The connector is the NPC voice connector and the voice is
 * AssistantSettings::VOICE.
 */
declare(strict_types=1);

namespace Chim\Managers\AssistantManager;

use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use RuntimeException;

final class AssistantAudio
{
    private const MAX_BYTES = 4 * 1024 * 1024;
    private const RETENTION_SECONDS = 600;

    /**
     * Synthesizes $text and returns its token, or null when no voice is configured or synthesis fails.
     */
    public static function prepare(string $text): ?string
    {
        $connectorId = AssistantSettings::ttsConnectorId();
        $connector = $connectorId === null ? null : TtsConnector::findById($connectorId);
        if ($connector === null || trim($text) === '') {
            return null;
        }
        $directory = self::directory();
        if ((!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            || is_link($directory) || (fileperms($directory) & 0077) !== 0) {
            throw new RuntimeException('Assistant audio storage is unavailable.');
        }
        self::sweep($directory);
        $token = bin2hex(random_bytes(16));
        $tts = TTSWrapper::fromConnector($connector, audioCache: new AudioCache($directory));
        $job = $tts->open(new TTSRequest(
            text: $text,
            cacheKey: bin2hex(random_bytes(16)) . '.wav',
            voiceId: $tts->resolveVoiceId(AssistantSettings::VOICE),
            connectTimeout: 4.0,
            readTimeout: 18.0,
            totalTimeout: 24.0,
            maxResponseBytes: self::MAX_BYTES,
            omitPayloadLogs: true,
        ), applyTextHook: false);
        try {
            $result = $tts->process($job);
            if (!$result->isCompleted() || $result->audioPath === null
                || dirname($result->audioPath) !== $directory || !@rename($result->audioPath, $directory . '/' . $token . '.wav')) {
                return null;
            }
        } finally {
            $tts->close($job);
        }

        return $token;
    }

    /**
     * Returns the base64 WAV of a token, or null when it is unknown, expired or too large.
     */
    public static function read(string $token): ?string
    {
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            return null;
        }
        $path = self::directory() . '/' . $token . '.wav';
        $modified = is_link(dirname($path)) || is_link($path) ? false : @filemtime($path);
        if ($modified === false || $modified < time() - self::RETENTION_SECONDS) {
            return null;
        }
        $audio = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);

        return $audio !== false && $audio !== '' && strlen($audio) <= self::MAX_BYTES ? base64_encode($audio) : null;
    }

    /**
     * Removes expired files, bounded per call.
     */
    private static function sweep(string $directory): void
    {
        $expired = time() - self::RETENTION_SECONDS;
        $scanned = 0;
        foreach (new \FilesystemIterator($directory) as $file) {
            if (++$scanned > 128) {
                break;
            }
            if ($file->isFile() && !$file->isLink() && $file->getMTime() < $expired) {
                @unlink($file->getPathname());
            }
        }
    }

    /**
     * Returns the private audio directory of this installation.
     */
    private static function directory(): string
    {
        return sys_get_temp_dir() . '/chim-assistant-' . hash('sha256', __DIR__);
    }
}
