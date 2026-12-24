<?php

/**
 * Reads the game voice names a connector imported from CHIM maps to provider voice IDs.
 *
 * The map is opt-in: it is read from imported_chim_voice_compat.voice_map in
 * the connector metadata, and without that block there are no aliases.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Drivers;

use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\TTSDriverSettings;
use Closure;

final class ImportedVoiceMap
{
    /**
     * Returns the map, in lower case names to voice IDs, refusing maps whose result would be unclear.
     *
     * Names are compared without regard to case, so two names differing only in
     * case are refused, as are empty names, voices the driver's check refuses,
     * and chained names (a mapped ID that is itself a name mapped to something else).
     *
     * @param Closure(string): void $checkVoiceId Throws TTSConfigurationException for a voice ID the provider would not accept.
     * @return array<string, string>
     * @throws TTSConfigurationException
     */
    public static function read(TTSDriverSettings $settings, Closure $checkVoiceId): array
    {
        $describe = $settings->describe();
        $compat = $settings->metadata['imported_chim_voice_compat'] ?? null;
        if ($compat === null) {
            return [];
        }
        if (is_string($compat)) {
            $compat = json_decode($compat, true);
        }
        if (!is_array($compat) || !is_array($compat['voice_map'] ?? null) || ($compat['voice_map'] !== [] && array_is_list($compat['voice_map']))) {
            throw new TTSConfigurationException("{$describe} has an imported_chim_voice_compat block without a voice_map object.");
        }

        $aliases = [];
        foreach ($compat['voice_map'] as $name => $voiceId) {
            $key = strtolower(trim((string) $name));
            if ($key === '' || !is_string($voiceId)) {
                throw new TTSConfigurationException("{$describe} has an empty name or a non-text voice in imported_chim_voice_compat.voice_map.");
            }
            if (isset($aliases[$key])) {
                throw new TTSConfigurationException("{$describe} maps \"{$name}\" more than once in imported_chim_voice_compat.voice_map (names ignore case).");
            }
            $voiceId = trim($voiceId);
            $checkVoiceId($voiceId);
            $aliases[$key] = $voiceId;
        }

        foreach ($aliases as $name => $voiceId) {
            $next = $aliases[strtolower($voiceId)] ?? $voiceId;
            if ($next !== $voiceId) {
                throw new TTSConfigurationException(
                    "{$describe} maps \"{$name}\" to \"{$voiceId}\", which is mapped again to \"{$next}\"; map each name to its server voice directly."
                );
            }
        }

        return $aliases;
    }
}
