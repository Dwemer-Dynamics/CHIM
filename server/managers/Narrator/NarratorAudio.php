<?php

/** Keeps rendered narrator audio outside the public dialogue cache. */
declare(strict_types=1);

namespace Chim\Managers\Narrator;

use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Managers\CharacterManager\NpcVoice;
use RuntimeException;

final class NarratorAudio
{
    private const MAX_BYTES = 4 * 1024 * 1024;
    private const RETENTION_SECONDS = 600;

    public static function prepare(string $token, array $settings, string $text): void
    {
        $directory = self::directory();
        if ((!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
            || is_link($directory) || (fileperms($directory) & 0077) !== 0) {
            throw new RuntimeException('Private narrator audio storage is unavailable.');
        }

        // This directory contains only narrator audio. Bound cleanup work per reply.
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

        $connectorId = NpcVoice::forProfile($settings['profile_id'])['connector_id'];
        $connector = ($connectorId === null ? null : TtsConnector::findById($connectorId))
            ?? throw new RuntimeException('Narrator voice connector unavailable.');
        $tts = TTSWrapper::fromConnector($connector, audioCache: new AudioCache($directory));
        $job = $tts->open(new TTSRequest(
            text: $text,
            cacheKey: bin2hex(random_bytes(16)) . '.wav',
            voiceId: $tts->resolveVoiceId($settings['voice']),
            connectTimeout: 4.0,
            readTimeout: 18.0,
            totalTimeout: 24.0,
            maxResponseBytes: self::MAX_BYTES,
            omitPayloadLogs: true,
        ), applyTextHook: false);
        try {
            $result = $tts->process($job);
            if (!$result->isCompleted() || $result->audioPath === null ||
                dirname($result->audioPath) !== $directory || !@rename($result->audioPath, $directory . '/' . $token . '.wav')) {
                throw new RuntimeException('Narrator audio unavailable.');
            }
        } finally {
            $tts->close($job);
        }
    }

    public static function available(string $token): bool
    {
        $path = self::directory() . '/' . $token . '.wav';
        $modified = is_link(dirname($path)) || is_link($path) ? false : @filemtime($path);
        $size = $modified === false ? false : @filesize($path);

        return $modified !== false && $modified >= time() - self::RETENTION_SECONDS
            && $size !== false && $size > 0 && $size <= self::MAX_BYTES;
    }

    public static function read(string $token): ?string
    {
        $path = self::directory() . '/' . $token . '.wav';
        if (!self::available($token)) {
            return null;
        }
        $audio = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);

        return $audio !== false && strlen($audio) <= self::MAX_BYTES ? base64_encode($audio) : null;
    }

    private static function directory(): string
    {
        return sys_get_temp_dir() . '/chim-narrator-' . hash('sha256', __DIR__);
    }
}
