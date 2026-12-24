<?php

/** Tests SpeechExpression: mood synonyms, intensity words and numbers, caps, game names and unknown moods. */
declare(strict_types=1);

namespace Chim\Tests\CharacterManager;

use Chim\Managers\CharacterManager\SpeechExpression;
use PHPUnit\Framework\TestCase;

final class SpeechExpressionTest extends TestCase
{
    /** Synonyms the model writes resolve to the game expression of their emotion. */
    public function testSynonymsResolveToTheirExpression(): void
    {
        $expected = [
            'happy' => 'DialogueHappy', 'Playful' => 'DialogueHappy', 'sarcastic' => 'DialogueHappy',
            'worried' => 'DialogueFear', 'furious' => 'DialogueAnger', 'heartbroken' => 'DialogueSad',
            'shocked' => 'DialogueSurprise', 'suspicious' => 'DialoguePuzzled', 'contemptuous' => 'DialogueDisgusted',
            'calm' => 'MoodNeutral', 'matter-of-fact' => 'MoodNeutral', 'aroused' => 'DialogueHappy',
        ];
        foreach ($expected as $mood => $name) {
            self::assertSame($name, SpeechExpression::resolve($mood, 'medium')['name'] ?? null, $mood);
        }
    }

    /** The intensity sets the strength, and the line's expression is released at its end. */
    public function testIntensityGivesTheStrength(): void
    {
        self::assertSame(
            ['name' => 'DialogueAnger', 'emotion' => 'angry', 'intensity' => 1.0, 'strength' => 1.0, 'clear_on_end' => true],
            SpeechExpression::resolve('angry', 'strong')
        );
        self::assertSame(0.33, SpeechExpression::resolve('angry', 'slight')['intensity']);
        self::assertSame(0.66, SpeechExpression::resolve('angry', '')['intensity']);
        self::assertSame(0.8, SpeechExpression::resolve('angry', '0.8')['intensity']);
        self::assertSame(0.7, SpeechExpression::resolve('angry', '7/10')['intensity']);
        self::assertSame(0.45, SpeechExpression::resolve('angry', '45%')['intensity']);
    }

    /** A word before the mood counts when emotion_intensity is empty, and a sly mood only smirks. */
    public function testMoodWordsAndCaps(): void
    {
        self::assertSame(['DialogueAnger', 0.33], self::nameAndIntensity('slightly annoyed', ''));
        self::assertSame(['DialogueFear', 1.0], self::nameAndIntensity('very worried', ''));
        self::assertSame(['DialogueHappy', 0.33], self::nameAndIntensity('sarcastic', 'strong'));
        self::assertSame(['DialogueHappy', 0.66], self::nameAndIntensity('smug', 'strong'));
    }

    /** A game expression name passes through; an unknown or empty mood resolves to nothing. */
    public function testGameNamesAndUnknownMoods(): void
    {
        self::assertSame(['CombatShout', 0.66], self::nameAndIntensity('combatshout', ''));
        self::assertNull(SpeechExpression::resolve('purple', 'strong'));
        self::assertNull(SpeechExpression::resolve('', 'strong'));
        self::assertNull(SpeechExpression::resolve(null));
    }

    /**
     * Returns the expression name and intensity of a resolved mood.
     *
     * @return array{0: string|null, 1: float|null}
     */
    private static function nameAndIntensity(string $mood, string $intensity): array
    {
        $expression = SpeechExpression::resolve($mood, $intensity);

        return [$expression['name'] ?? null, $expression['intensity'] ?? null];
    }
}
