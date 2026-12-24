<?php

/**
 * Stores the donor race and gender voice overrides.
 *
 * The built-in voices match HerikaServer TTSFallback and NpcVoiceFallback.
 * A saved cell replaces that built-in voice. An empty saved cell skips the
 * race fallback for that gender. Nothing is saved until the Studio page
 * writes a full matrix. NpcVoiceFallback reads these values at runtime.
 */
declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use DomainException;
use InvalidArgumentException;

final class StudioFallbackOverrides
{
    public const KEY = 'tts.studio.fallback_overrides';

    /**
     * Race EditorID, label, aliases, and the built-in male and female voices.
     *
     * @var array<string, array{label: string, aliases: list<string>, male: string, female: string}>
     */
    public const RACES = [
        'NordRace' => ['label' => 'Nord', 'aliases' => ['Nord'], 'male' => 'malenord', 'female' => 'femalenord'],
        'ImperialRace' => ['label' => 'Imperial', 'aliases' => ['Imperial'], 'male' => 'maleeventoned', 'female' => 'femaleeventoned'],
        'BretonRace' => ['label' => 'Breton', 'aliases' => ['Breton'], 'male' => 'maleeventoned', 'female' => 'femaleeventoned'],
        'RedguardRace' => ['label' => 'Redguard', 'aliases' => ['Redguard'], 'male' => 'maleeventonedaccented', 'female' => 'femaleeventoned'],
        'HighElfRace' => ['label' => 'High Elf', 'aliases' => ['High Elf', 'Altmer'], 'male' => 'maleelfhaughty', 'female' => 'femaleelfhaughty'],
        'WoodElfRace' => ['label' => 'Wood Elf', 'aliases' => ['Wood Elf', 'Bosmer'], 'male' => 'maleyoungeager', 'female' => 'femaleyoungeager'],
        'DarkElfRace' => ['label' => 'Dark Elf', 'aliases' => ['Dark Elf', 'Dunmer'], 'male' => 'maledarkelf', 'female' => 'femaledarkelf'],
        'OrcRace' => ['label' => 'Orc', 'aliases' => ['Orc', 'Orsimer'], 'male' => 'maleorc', 'female' => 'femaleorc'],
        'ArgonianRace' => ['label' => 'Argonian', 'aliases' => ['Argonian'], 'male' => 'maleargonian', 'female' => 'femaleargonian'],
        'KhajiitRace' => ['label' => 'Khajiit', 'aliases' => ['Khajiit'], 'male' => 'malekhajiit', 'female' => 'femalekhajiit'],
        'ElderRace' => ['label' => 'Elder', 'aliases' => ['Elder', 'Old People Race', 'OldPeopleRace'], 'male' => 'maleoldkindly', 'female' => 'femaleoldkindly'],
        'NordRaceChild' => ['label' => 'Nord Child', 'aliases' => ['Nord Child', 'NordChildRace'], 'male' => 'malechild', 'female' => 'femalechild'],
        'ImperialRaceChild' => ['label' => 'Imperial Child', 'aliases' => ['Imperial Child', 'ImperialChildRace'], 'male' => 'malechild', 'female' => 'femalechild'],
        'BretonRaceChild' => ['label' => 'Breton Child', 'aliases' => ['Breton Child', 'BretonChildRace'], 'male' => 'malechild', 'female' => 'femalechild'],
        'RedguardRaceChild' => ['label' => 'Redguard Child', 'aliases' => ['Redguard Child', 'RedguardChildRace'], 'male' => 'malechild', 'female' => 'femalechild'],
    ];

    public function __construct(private readonly StudioStateStore $state)
    {
    }

    /**
     * Returns the saved voice for one race and gender, or null when nothing has been saved for it.
     *
     * Null means the built-in voice still applies. An empty string is a saved
     * blank and means that race and gender should not fall back.
     */
    public function override(string $race, string $gender): ?string
    {
        $race = $this->raceKey($race);
        $gender = $gender === 'male' || $gender === 'female' ? $gender : '';
        if ($race === '' || $gender === '') {
            return null;
        }
        $stored = $this->stored();
        if ($stored === null || !isset($stored[$race][$gender]) || !is_string($stored[$race][$gender])) {
            return null;
        }

        return $stored[$race][$gender];
    }

    /**
     * Returns every race with the voice that applies now and whether it was saved.
     *
     * @return array{consumed_by_runtime: true, races: list<array<string, mixed>>}
     */
    public function matrix(): array
    {
        $stored = $this->stored();
        $races = [];
        foreach (self::RACES as $race => $definition) {
            $row = ['race' => $race, 'label' => $definition['label']];
            foreach (['male', 'female'] as $gender) {
                $saved = is_array($stored) && isset($stored[$race][$gender]) && is_string($stored[$race][$gender]);
                $row[$gender] = [
                    'voice_id' => $saved ? $stored[$race][$gender] : $definition[$gender],
                    'source' => $saved ? 'override' : 'builtin',
                    'builtin' => $definition[$gender],
                ];
            }
            $races[] = $row;
        }

        return ['consumed_by_runtime' => true, 'races' => $races];
    }

    /**
     * Replaces the saved matrix. Every known race must be present, and no other race.
     *
     * @param array<string, mixed> $submitted
     * @return array{consumed_by_runtime: true, races: list<array<string, mixed>>}
     */
    public function save(array $submitted): array
    {
        $races = array_keys(self::RACES);
        $given = array_keys($submitted);
        sort($races);
        sort($given);
        if ($given !== $races) {
            throw new DomainException('invalid_input');
        }
        $matrix = [];
        foreach (self::RACES as $race => $definition) {
            $cell = $submitted[$race];
            if (!is_array($cell) || array_is_list($cell)) {
                throw new DomainException('invalid_input');
            }
            $genders = array_keys($cell);
            sort($genders);
            if ($genders !== ['female', 'male']) {
                throw new DomainException('invalid_input');
            }
            $matrix[$race] = [
                'male' => $this->voice($cell['male']),
                'female' => $this->voice($cell['female']),
            ];
        }
        $this->state->write(self::KEY, $matrix);

        return $this->matrix();
    }

    /**
     * @return array<string, array{male: string, female: string}>|null
     */
    private function stored(): ?array
    {
        $value = $this->state->read(self::KEY);
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            return null;
        }

        return $value;
    }

    private function raceKey(string $race): string
    {
        $token = $this->token($race);
        if ($token === '') {
            return '';
        }
        foreach (self::RACES as $raceKey => $definition) {
            foreach ([$raceKey, $definition['label'], ...$definition['aliases']] as $name) {
                if ($this->token($name) === $token) {
                    return $raceKey;
                }
            }
        }

        return '';
    }

    private function token(string $value): string
    {
        $value = strtolower($value);

        return (string) preg_replace('/[^a-z0-9]/', '', $value);
    }

    private function voice(mixed $voice): string
    {
        if (!is_string($voice)) {
            throw new DomainException('invalid_input');
        }
        if (trim($voice) === '') {
            return '';
        }
        try {
            return VoiceSampleCache::normalizeVoiceId($voice);
        } catch (InvalidArgumentException) {
            throw new DomainException('invalid_input');
        }
    }
}
