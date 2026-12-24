<?php

/**
 * Applies the player's voice filter to finished player speech, falling back to the dry audio.
 *
 * Only for the player's own synthesis. The caller passes the completed result
 * and the stored preset as it was read; this class reads no database or
 * configuration and does not change how any provider synthesizes. The preset
 * goes through VoiceFilterCatalog::normalize(), so "none", a missing, unknown
 * or non-text value returns the dry result itself, untouched. Any other preset
 * is applied by VoiceFilter in the default audio cache (or the filter given),
 * which publishes the filtered file under its own key and never changes the
 * dry file. Any failure is logged without the speech text or file paths, and
 * the dry result is returned.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSProcessResult;
use Chim\Lib\Logger;
use Throwable;

final class PlayerVoiceFilter
{
    private const LOG_CLASSIFIER = 'PlayerVoiceFilter';
    // Request IDs are logged only when they are short plain tokens.
    private const REQUEST_ID_PATTERN = '/\A[A-Za-z0-9._:-]{1,64}\z/';

    private function __construct()
    {
    }

    /**
     * Returns the filtered speech, or $dry itself for no filter or on any failure.
     *
     * @param mixed $preset The stored player preset, normalized here.
     * @param VoiceFilter|null $filter A filter to use instead of one on the default audio cache.
     */
    public static function apply(TTSProcessResult $dry, mixed $preset, ?VoiceFilter $filter = null, string $requestId = ''): TTSProcessResult
    {
        $filterId = VoiceFilterCatalog::normalize($preset);
        if ($filterId === VoiceFilterCatalog::NONE) {
            return $dry;
        }

        try {
            $filter ??= new VoiceFilter(new AudioCache(AudioCache::getDefaultDirectory()));

            return $filter->apply($dry, $filterId);
        } catch (Throwable $failure) {
            $request = preg_match(self::REQUEST_ID_PATTERN, $requestId) === 1 ? "Request {$requestId}: " : '';
            Logger::log(Logger::ERROR, self::LOG_CLASSIFIER,
                "{$request}player voice filter \"{$filterId}\" failed (" . $failure::class . '), sending dry audio.');

            return $dry;
        }
    }
}
