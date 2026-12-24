<?php

/**
 * Chooses the legacy CHIM race and gender voice for an NPC without a voice of its own.
 *
 * The table is HerikaServer origin/aiagent 6b45d9f, lib/core/tts_fallback.class.php,
 * with Studio's saved overrides applied. A voice from it is only a candidate:
 * it is used only when the connector really speaks it
 * (TTSWrapper::speaksGameVoice()), never to replace a saved or requested voice.
 * After that, an explicit per-gender default on the connector
 * (default_male_voice_id or default_female_voice_id) may be requested.
 * The seeded fallback_male and fallback_female values are not read.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

use Chim\Core\DbManager\Dao\ConfigSettingDAO;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Managers\TtsStudio\StudioFallbackOverrides;
use Doctrine\DBAL\Exception;
use LogicException;

final class NpcVoiceFallback
{
    /**
     * Returns an NPC's voice and the fallback to try when that voice is '' (the provider default).
     *
     * Order: the saved voice, then the requested one (trimmed, lower case),
     * then the race and gender candidate. The candidate is proposed only when
     * the saved voice was read and is absent ($stored null; false means the
     * lookup failed and the NPC may have one), the requested voice is missing
     * or blank, and $actorDetails are those of the exact actor link the NPC
     * resolved to (null when it did not resolve). A saved voice that is '' is
     * kept: the NPC has chosen the provider default.
     *
     * When $reportGender is true and this same case applies, default_gender is
     * that exact actor's known gender ("male" or "female"), or "male" when
     * the gender is unknown. For a saved name, retain only the exact actor's
     * race and gender so an account miss can use the same defaults lazily.
     *
     * @param mixed $requested options.voice_id from the request.
     * @param array<string, mixed>|null $actorDetails
     * @return array{voice_id: string, fallback_voice_id: string|null, default_gender?: 'male'|'female', fallback_actor?: array{race: mixed, gender: mixed}}
     */
    public static function choose(string|false|null $stored, mixed $requested, ?array $actorDetails, bool $reportGender = false): array
    {
        // CHIM 3 Plugin/Misc.h maps animal voice types and voiceless actors to game voices.
        // Keep a real sample or a custom saved ID. A missing creature sample must not
        // bypass connector validation just because registration stored the editor ID.
        $type = is_string($stored) ? strtolower($stored) : '';
        $creature = preg_match('/^(?:dlc[12])?cr[a-z0-9_]*(?:voice[a-z0-9_]*|unique[a-z0-9_]+|dogdeathhound|doghusky)$|^dlc2rieklingvoice$/D', $type);
        if ($creature && (new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory()))->find($type) === null) {
            $stored = null;
        }
        if (is_string($stored)) {
            $choice = ['voice_id' => $stored, 'fallback_voice_id' => null];
            if ($reportGender && $stored !== '' && $actorDetails !== null) {
                $choice['fallback_actor'] = ['race' => $actorDetails['race'] ?? null, 'gender' => $actorDetails['gender'] ?? null];
            }

            return $choice;
        }
        $voiceId = is_string($requested) ? mb_strtolower(trim($requested)) : '';
        $mayDefault = $voiceId === '' && $stored === null && $actorDetails !== null;
        if ($mayDefault) {
            $race = self::token($actorDetails['race'] ?? null);
            $name = self::token($actorDetails['name'] ?? null);
            $animal = match ($type) {
                'crcowvoice' => 'maledrunk',
                'crchickenvoice' => 'malecoward',
                'crhorsevoice' => 'malecommoner',
                'crgoatvoice' => 'maleslycynical',
                'crdogvoice', 'crdoghusky' => 'maleyoungeager',
                'crdogdeathhound' => 'malewarlock',
                'crmudcrabvoice' => 'maleoldkindly',
                default => null,
            };
            if ($creature || preg_match('/dog|horse|husky|hound|cow|chicken|goat|mudcrab|bear|horker|wolf|sabrecat|mammoth|skeever|slaughterfish|elk|deer|fox|rabbit|dragon|draugr|falmer|giant|spriggan|atronach|dwarven|dremora|hagraven|troll|spider|skeleton|chaurus|wisp|netch|riekling|gargoyle|lurker|seeker|ashspawn|spritely|frostbite|vampirelord|werebear|icewraith/', $race)) {
                $animal = match ($name) {
                    'arvak' => 'malecommoneraccented',
                    'shadowmere' => 'malecommander',
                    'frost' => 'malecondescending',
                    default => $animal ?? match ($name) {
                        'horse', 'caballo' => 'malecommoner',
                        'chicken', 'skeever', 'venomfangskeever' => 'malecoward',
                        'cow', 'vaca' => 'maledrunk',
                        'dog', 'straydog', 'husky', 'meeko' => 'maleyoungeager',
                        'deathhound' => 'malewarlock',
                        'goat' => 'maleslycynical',
                        'mudcrab', 'mammoth' => 'maleoldkindly',
                        'bear', 'cavebear', 'snowbear' => 'maleorc',
                        'horker' => 'maleoldgrumpy',
                        'wolf', 'icewolf', 'pitwolf' => 'maleeventonedaccented',
                        'sabrecat', 'snowsabrecat', 'valesabrecat' => 'malecommander',
                        'slaughterfish' => 'maledarkelf',
                        'elk' => 'maleelfhaughty',
                        'deer', 'valedeer' => 'malecondescending',
                        'fox', 'snowfox' => 'malekhajiit',
                        'rabbit' => 'malebandit',
                        default => null,
                    },
                };
                $choice = ['voice_id' => '', 'fallback_voice_id' => $animal];
                if ($reportGender) {
                    $choice['default_gender'] = 'male';
                }
                return $choice;
            }
        }
        $fallbackVoiceId = $mayDefault
            ? self::candidate($actorDetails['race'] ?? null, $actorDetails['gender'] ?? null)
            : null;
        $choice = ['voice_id' => $voiceId, 'fallback_voice_id' => $fallbackVoiceId];
        if ($reportGender && $mayDefault) {
            $choice['default_gender'] = self::knownGender($actorDetails['gender'] ?? null) ?? 'male';
        }

        return $choice;
    }

    /**
     * Returns "male" or "female" when $gender is one of those, or null when it is missing or neither.
     *
     * The match is CHIM's: "f" or any text containing "female" is female, then
     * "m" or any text containing "male" is male. Other values are unknown.
     *
     * @return 'male'|'female'|null
     */
    public static function knownGender(mixed $gender): ?string
    {
        $genderText = is_string($gender) ? strtolower(trim($gender)) : '';

        return match (true) {
            $genderText === 'f' || ($genderText !== '' && str_contains($genderText, 'female')) => 'female',
            $genderText === 'm' || ($genderText !== '' && str_contains($genderText, 'male')) => 'male',
            default => null,
        };
    }

    /**
     * Returns the legacy voice for a race and gender, or null when either is missing or not in the table.
     *
     * Races match their EditorID or an alias, ignoring case, spaces and
     * punctuation. Gender uses knownGender().
     */
    public static function candidate(mixed $race, mixed $gender): ?string
    {
        $raceToken = self::token($race);
        $genderKey = self::knownGender($gender);
        if ($raceToken === '' || $genderKey === null) {
            return null;
        }

        foreach (StudioFallbackOverrides::RACES as $raceKey => $definition) {
            foreach ([$raceKey, ...$definition['aliases']] as $name) {
                if (self::token($name) === $raceToken) {
                    try {
                        $overrides = ConfigSettingDAO::find(StudioFallbackOverrides::KEY)?->getValue();
                    } catch (Exception | LogicException) {
                        $overrides = null;
                    }
                    $voice = $overrides[$raceKey][$genderKey] ?? $definition[$genderKey];

                    return is_string($voice) && $voice !== '' ? $voice : null;
                }
            }
        }

        return null;
    }

    /**
     * Returns the candidate when the connector really speaks it, or null so the caller keeps its own default.
     *
     * Nothing is sent to the provider: the check reads only the connector's
     * voice map and local sample files.
     */
    public static function select(TTSWrapper $tts, ?string $candidate): ?string
    {
        return $candidate !== null && $tts->speaksGameVoice($candidate) ? $candidate : null;
    }

    /**
     * Returns the voice to request, and the race voice actually used (or null).
     *
     * An explicit voice_id, including '', is kept when no race candidate is
     * proposed. A proposed race voice is used only when the connector speaks
     * it. Otherwise a default_gender of "male" or "female" selects that
     * connector's explicit default ID, still unresolved, or '' when it has
     * none. The caller passes the result through TTSWrapper::resolveVoiceId()
     * so the driver's own cache identity applies. fallback_male and
     * fallback_female are never read.
     *
     * @param array{voice_id?: mixed, fallback_voice_id?: mixed, default_gender?: mixed} $proposal
     * @return array{0: string, 1: string|null}
     */
    public static function requestedVoice(TTSWrapper $tts, array $proposal): array
    {
        $explicit = is_string($proposal['voice_id'] ?? null) ? $proposal['voice_id'] : '';
        if ($explicit !== '') {
            return [$explicit, null];
        }
        $fallbackId = $proposal['fallback_voice_id'] ?? null;
        if (is_string($fallbackId) && $fallbackId !== '') {
            $selected = self::select($tts, $fallbackId);
            if ($selected !== null) {
                return [$selected, $selected];
            }

            return [self::configuredDefault($tts, $proposal), null];
        }

        if (array_key_exists('default_gender', $proposal)) {
            return [self::configuredDefault($tts, $proposal), null];
        }

        return [$explicit, null];
    }

    /**
     * Returns the connector's explicit default for the proposal's gender, or '' when there is none.
     *
     * @param array{default_gender?: mixed} $proposal
     */
    private static function configuredDefault(TTSWrapper $tts, array $proposal): string
    {
        $gender = $proposal['default_gender'] ?? null;

        return $tts->genderDefaultVoiceId(is_string($gender) ? $gender : null);
    }

    /**
     * Reduces a race name to lower-case letters and digits, so "High Elf", "HighElf" and "highelf" match.
     */
    private static function token(mixed $value): string
    {
        return is_string($value) ? strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $value)) : '';
    }
}
