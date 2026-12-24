<?php

/** Resolves the mood and strength a dialogue model gave a line to a facial expression the game can show. */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Drivers\Tts\DeliveryCues;

final class SpeechExpression
{
    // The emotions an expression can show, each with the game expression the plugin sets for it.
    public const EXPRESSIONS = [
        'happy' => 'DialogueHappy',
        'sad' => 'DialogueSad',
        'angry' => 'DialogueAnger',
        'fearful' => 'DialogueFear',
        'surprised' => 'DialogueSurprise',
        'puzzled' => 'DialoguePuzzled',
        'disgusted' => 'DialogueDisgusted',
        'neutral' => 'MoodNeutral',
    ];
    // Every expression name the plugin knows, written as it is, with the emotion it shows.
    private const GAME_EXPRESSIONS = [
        'DialogueAnger' => 'angry', 'DialogueFear' => 'fearful', 'DialogueHappy' => 'happy', 'DialogueSad' => 'sad',
        'DialogueSurprise' => 'surprised', 'DialoguePuzzled' => 'puzzled', 'DialogueDisgusted' => 'disgusted',
        'MoodNeutral' => 'neutral', 'MoodAnger' => 'angry', 'MoodFear' => 'fearful', 'MoodHappy' => 'happy',
        'MoodSad' => 'sad', 'MoodSurprise' => 'surprised', 'MoodPuzzled' => 'puzzled', 'MoodDisgusted' => 'disgusted',
        'CombatAnger' => 'angry', 'CombatShout' => 'angry',
    ];
    public const WEAK = 0.33;
    public const MEDIUM = 0.66;
    public const STRONG = 1.0;
    // The game expression strength for no intensity; a strong emotion reaches 1.0.
    private const BASE_STRENGTH = 0.4;
    // Mood words to their emotion. A second value caps the intensity, so a smug or sarcastic line only smirks.
    private const MOODS = [
        // happy
        'happy' => ['happy'], 'joy' => ['happy'], 'joyful' => ['happy'], 'glad' => ['happy'], 'cheerful' => ['happy'],
        'amused' => ['happy'], 'playful' => ['happy'], 'pleased' => ['happy'], 'content' => ['happy', self::WEAK],
        'delighted' => ['happy'], 'excited' => ['happy'], 'elated' => ['happy'], 'grateful' => ['happy'],
        'thankful' => ['happy'], 'proud' => ['happy'], 'relieved' => ['happy'], 'hopeful' => ['happy', self::MEDIUM],
        'affectionate' => ['happy'], 'loving' => ['happy'], 'love' => ['happy'], 'fond' => ['happy'], 'adoring' => ['happy'],
        'flirty' => ['happy'], 'flirtatious' => ['happy'], 'seductive' => ['happy', self::MEDIUM],
        'friendly' => ['happy', self::MEDIUM], 'warm' => ['happy', self::MEDIUM], 'enthusiastic' => ['happy'],
        'eager' => ['happy'], 'triumphant' => ['happy'], 'laughing' => ['happy'], 'giggling' => ['happy'],
        'smug' => ['happy', self::MEDIUM], 'sarcastic' => ['happy', self::WEAK], 'teasing' => ['happy', self::MEDIUM],
        'mischievous' => ['happy', self::MEDIUM], 'wry' => ['happy', self::WEAK], 'smirking' => ['happy', self::WEAK],
        'cocky' => ['happy', self::MEDIUM], 'confident' => ['happy', self::WEAK], 'charmed' => ['happy'],
        // sad
        'sad' => ['sad'], 'sorrowful' => ['sad'], 'melancholy' => ['sad'], 'melancholic' => ['sad'], 'grieving' => ['sad'],
        'grief' => ['sad'], 'mournful' => ['sad'], 'depressed' => ['sad'], 'disappointed' => ['sad'], 'regretful' => ['sad'],
        'remorseful' => ['sad'], 'guilty' => ['sad'], 'ashamed' => ['sad'], 'lonely' => ['sad'], 'hurt' => ['sad'],
        'heartbroken' => ['sad'], 'somber' => ['sad'], 'sombre' => ['sad'], 'gloomy' => ['sad'], 'despairing' => ['sad'],
        'hopeless' => ['sad'], 'tired' => ['sad', self::WEAK], 'weary' => ['sad', self::WEAK],
        'resigned' => ['sad', self::WEAK], 'wistful' => ['sad', self::WEAK], 'nostalgic' => ['sad', self::WEAK],
        'sympathetic' => ['sad', self::WEAK], 'apologetic' => ['sad', self::WEAK], 'embarrassed' => ['sad', self::WEAK],
        // angry
        'angry' => ['angry'], 'anger' => ['angry'], 'annoyed' => ['angry', self::MEDIUM], 'irritated' => ['angry', self::MEDIUM],
        'frustrated' => ['angry'], 'furious' => ['angry'], 'enraged' => ['angry'], 'rage' => ['angry'], 'mad' => ['angry'],
        'hostile' => ['angry'], 'aggressive' => ['angry'], 'resentful' => ['angry'], 'offended' => ['angry'],
        'indignant' => ['angry'], 'bitter' => ['angry', self::MEDIUM], 'defiant' => ['angry', self::MEDIUM],
        'threatening' => ['angry'], 'menacing' => ['angry'], 'vengeful' => ['angry'], 'jealous' => ['angry', self::MEDIUM],
        'hateful' => ['angry'], 'stern' => ['angry', self::WEAK], 'impatient' => ['angry', self::WEAK],
        'grumpy' => ['angry', self::WEAK],
        // fearful
        'fear' => ['fearful'], 'fearful' => ['fearful'], 'afraid' => ['fearful'], 'scared' => ['fearful'],
        'frightened' => ['fearful'], 'terrified' => ['fearful'], 'anxious' => ['fearful'], 'nervous' => ['fearful'],
        'worried' => ['fearful'], 'uneasy' => ['fearful', self::MEDIUM], 'panicked' => ['fearful'], 'horrified' => ['fearful'],
        'alarmed' => ['fearful'], 'apprehensive' => ['fearful', self::MEDIUM], 'tense' => ['fearful', self::MEDIUM],
        'timid' => ['fearful', self::MEDIUM], 'shy' => ['fearful', self::WEAK], 'paranoid' => ['fearful'],
        'desperate' => ['fearful'], 'concerned' => ['fearful', self::WEAK], 'cautious' => ['fearful', self::WEAK],
        'wary' => ['fearful', self::WEAK],
        // surprised
        'surprise' => ['surprised'], 'surprised' => ['surprised'], 'shocked' => ['surprised'], 'astonished' => ['surprised'],
        'amazed' => ['surprised'], 'startled' => ['surprised'], 'stunned' => ['surprised'], 'awed' => ['surprised'],
        'incredulous' => ['surprised'], 'impressed' => ['surprised', self::WEAK],
        // puzzled
        'puzzled' => ['puzzled'], 'confused' => ['puzzled'], 'curious' => ['puzzled', self::MEDIUM], 'perplexed' => ['puzzled'],
        'bewildered' => ['puzzled'], 'thoughtful' => ['puzzled', self::WEAK], 'pensive' => ['puzzled', self::WEAK],
        'contemplative' => ['puzzled', self::WEAK], 'skeptical' => ['puzzled'], 'sceptical' => ['puzzled'],
        'suspicious' => ['puzzled'], 'doubtful' => ['puzzled'], 'uncertain' => ['puzzled', self::MEDIUM],
        'unsure' => ['puzzled', self::MEDIUM], 'hesitant' => ['puzzled', self::MEDIUM], 'inquisitive' => ['puzzled', self::MEDIUM],
        'intrigued' => ['puzzled', self::MEDIUM], 'interested' => ['puzzled', self::WEAK],
        // disgusted
        'disgust' => ['disgusted'], 'disgusted' => ['disgusted'], 'revolted' => ['disgusted'], 'repulsed' => ['disgusted'],
        'contempt' => ['disgusted'], 'contemptuous' => ['disgusted'], 'disdainful' => ['disgusted'],
        'scornful' => ['disgusted'], 'disapproving' => ['disgusted', self::MEDIUM], 'condescending' => ['disgusted', self::MEDIUM],
        'haughty' => ['disgusted', self::MEDIUM], 'arrogant' => ['disgusted', self::MEDIUM], 'dismissive' => ['disgusted', self::WEAK],
        // neutral
        'neutral' => ['neutral'], 'calm' => ['neutral'], 'serene' => ['neutral'], 'relaxed' => ['neutral'],
        'composed' => ['neutral'], 'stoic' => ['neutral'], 'indifferent' => ['neutral'], 'bored' => ['neutral'],
        'apathetic' => ['neutral'], 'focused' => ['neutral'], 'determined' => ['neutral'], 'serious' => ['neutral'],
        'solemn' => ['neutral'], 'matter of fact' => ['neutral'], 'polite' => ['neutral'], 'formal' => ['neutral'],
        'respectful' => ['neutral'], 'sleepy' => ['neutral'], 'normal' => ['neutral'], 'none' => ['neutral'],
    ];
    // Strength words the model writes in emotion_intensity, or before the mood ("slightly annoyed").
    private const INTENSITY_WORDS = [
        'weak' => self::WEAK, 'low' => self::WEAK, 'slight' => self::WEAK, 'slightly' => self::WEAK, 'mild' => self::WEAK,
        'mildly' => self::WEAK, 'light' => self::WEAK, 'subtle' => self::WEAK, 'faint' => self::WEAK, 'soft' => self::WEAK,
        'little' => self::WEAK, 'minor' => self::WEAK, 'somewhat' => self::WEAK, 'bit' => self::WEAK,
        'medium' => self::MEDIUM, 'moderate' => self::MEDIUM, 'moderately' => self::MEDIUM, 'normal' => self::MEDIUM,
        'average' => self::MEDIUM, 'mid' => self::MEDIUM, 'noticeable' => self::MEDIUM, 'fairly' => self::MEDIUM,
        'quite' => self::MEDIUM,
        'strong' => self::STRONG, 'high' => self::STRONG, 'intense' => self::STRONG, 'very' => self::STRONG,
        'extreme' => self::STRONG, 'extremely' => self::STRONG, 'overwhelming' => self::STRONG, 'deep' => self::STRONG,
        'deeply' => self::STRONG, 'powerful' => self::STRONG, 'severe' => self::STRONG, 'heavy' => self::STRONG,
        'max' => self::STRONG, 'maximum' => self::STRONG, 'really' => self::STRONG, 'incredibly' => self::STRONG,
        'utterly' => self::STRONG, 'totally' => self::STRONG,
    ];
    // DeliveryCues' voice emotions that are not an expression's own emotion.
    private const VOICE_EMOTIONS = ['calm' => 'neutral'];

    /**
     * Returns the expression the game should show for a line, or null when the mood names no known emotion.
     *
     * The mood and intensity are the model's own words; an empty or unknown intensity counts as medium,
     * as the plugin reads it today.
     *
     * @return array{name: string, emotion: string, intensity: float, strength: float, clear_on_end: bool}|null
     */
    public static function resolve(mixed $mood, mixed $intensity = ''): ?array
    {
        if (!is_string($mood) || trim($mood) === '') {
            return null;
        }
        $mood = trim($mood);
        // An exact game expression name keeps its own expression, as the plugin accepts one today.
        $name = null;
        foreach (self::GAME_EXPRESSIONS as $expression => $emotion) {
            if (strcasecmp($expression, $mood) === 0) {
                $name = $expression;
                break;
            }
        }
        $found = $name === null ? self::moodEmotion($mood) : [self::GAME_EXPRESSIONS[$name], null, null];
        if ($found === null) {
            return null;
        }
        [$emotion, $cap, $moodIntensity] = $found;
        $value = self::intensity($intensity) ?? $moodIntensity ?? self::MEDIUM;
        if ($cap !== null) {
            $value = min($value, $cap);
        }

        return [
            'name' => $name ?? self::EXPRESSIONS[$emotion],
            'emotion' => $emotion,
            'intensity' => round($value, 2),
            'strength' => round(self::BASE_STRENGTH + (1.0 - self::BASE_STRENGTH) * $value, 2),
            // A line's expression belongs to that line; the plugin lets the face go when the line ends.
            'clear_on_end' => true,
        ];
    }

    /**
     * Reads the model's emotion_intensity as a value from 0 to 1, or null when it says nothing usable.
     *
     * Words such as "weak" or "strong" and numbers such as 0.8, 8 (of 10) or 80% are understood.
     */
    public static function intensity(mixed $intensity): ?float
    {
        if (is_int($intensity) || is_float($intensity)) {
            $intensity = (string) $intensity;
        }
        if (!is_string($intensity)) {
            return null;
        }
        $text = strtolower(trim($intensity));
        if ($text === '') {
            return null;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(%|\/\s*10|\/\s*100)?$/D', $text, $match) === 1) {
            $number = (float) $match[1];
            $scale = str_replace(' ', '', $match[2] ?? '');
            $number = match (true) {
                $scale === '%', $scale === '/100' => $number / 100,
                $scale === '/10' => $number / 10,
                $number <= 1.0 => $number,
                $number <= 10.0 => $number / 10,
                default => $number / 100,
            };

            return max(0.0, min(1.0, $number));
        }
        // The strongest word decides, so "very strong" is strong and "low to medium" is medium.
        $found = null;
        foreach (self::words($text) as $word) {
            if (isset(self::INTENSITY_WORDS[$word])) {
                $found = max($found ?? 0.0, self::INTENSITY_WORDS[$word]);
            }
        }

        return $found;
    }

    /**
     * Finds the emotion a mood names: the whole mood first, then its first known word.
     *
     * @return array{0: string, 1: float|null, 2: float|null}|null The emotion, its intensity cap, and the
     *     intensity a word in the mood gave ("very angry"), or null when no word is known.
     */
    private static function moodEmotion(string $mood): ?array
    {
        $words = self::words(strtolower($mood));
        $whole = implode(' ', $words);
        $known = self::MOODS[$whole] ?? self::voiceEmotion($whole);
        if ($known !== null) {
            return [$known[0], $known[1] ?? null, null];
        }
        $moodIntensity = null;
        foreach ($words as $word) {
            $known = self::MOODS[$word] ?? self::voiceEmotion($word);
            if ($known !== null) {
                return [$known[0], $known[1] ?? null, $moodIntensity];
            }
            if (isset(self::INTENSITY_WORDS[$word])) {
                $moodIntensity = self::INTENSITY_WORDS[$word];
            }
        }

        return null;
    }

    /**
     * Uses the voice emotions DeliveryCues already maps, so a word known to TTS is known to the face too.
     *
     * @return array{0: string}|null
     */
    private static function voiceEmotion(string $word): ?array
    {
        $emotion = DeliveryCues::emotion($word);
        if ($emotion === null) {
            return null;
        }
        $emotion = self::VOICE_EMOTIONS[$emotion] ?? $emotion;

        return isset(self::EXPRESSIONS[$emotion]) ? [$emotion] : null;
    }

    /**
     * Splits lower-case text into its words, so "matter-of-fact" and "slightly_annoyed" read as words.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
