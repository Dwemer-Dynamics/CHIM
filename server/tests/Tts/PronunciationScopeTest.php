<?php

/**
 * Checks scoped pronunciation rules against the donor allow predicate and priority.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Core\Entities\System\PronunciationPreview;
use Chim\Lib\PronunciationDictionary;
use Chim\Lib\PronunciationScope;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PronunciationScopeTest extends TestCase
{
    public function testGlobalRulesKeepTheirJsonAndBeatBuiltIns(): void
    {
        $stored = PronunciationDictionary::normalizeRules([
            ['source' => '  Jarl ', 'spoken' => ' Jaarl '],
            ['source' => 'Dwemer', 'spoken' => 'unused', 'enabled' => false],
        ]);
        self::assertSame([
            ['source' => 'Jarl', 'spoken' => 'Jaarl', 'enabled' => true],
            ['source' => 'Dwemer', 'spoken' => 'unused', 'enabled' => false],
        ], $stored);

        $dictionary = PronunciationDictionary::fromRules($stored, true);
        self::assertSame('Jaarl Dwemer', $dictionary->apply('Jarl Dwemer'));
        self::assertSame('Jaarl Dwemer', $dictionary->apply('Jarl Dwemer', PronunciationScope::none()));
    }

    public function testNameRaceAndTagsMustAllMatchAndOutrankTheGlobal(): void
    {
        $rules = [
            ['source' => 'Jorrvaskr', 'spoken' => 'Yorvaskr', 'enabled' => true],
            [
                'source' => 'Jorrvaskr',
                'spoken' => 'Companions Hall',
                'npc_names' => 'Aela, Vilkas',
                'races' => 'NordRace',
                'oghma_tags' => 'companions, whiterun',
                'enabled' => true,
            ],
        ];
        $dictionary = PronunciationDictionary::fromRules($rules, false);
        $text = 'Visit Jorrvaskr.';

        self::assertSame('Visit Companions Hall.', $dictionary->apply($text, new PronunciationScope('Aela', 'NordRace', ['companions'])));
        self::assertSame('Visit Yorvaskr.', $dictionary->apply($text, new PronunciationScope('Lydia', 'NordRace', ['companions'])));
        self::assertSame('Visit Yorvaskr.', $dictionary->apply($text, new PronunciationScope('Aela', 'BretonRace', ['companions'])));
        self::assertSame('Visit Yorvaskr.', $dictionary->apply($text, new PronunciationScope('Aela', 'NordRace', ['mage'])));
        self::assertSame('Visit Companions Hall.', $dictionary->apply($text, new PronunciationScope('aela', 'nordrace', ['KnowAll'])));
        self::assertSame('Visit Yorvaskr.', $dictionary->apply($text));
    }

    public function testDisabledScopeDoesNotSuppressAndUnknownKeysAreRefused(): void
    {
        $dictionary = PronunciationDictionary::fromRules([
            ['source' => 'Jarl', 'spoken' => 'Yarl', 'enabled' => false, 'npc_names' => ['Aela']],
        ], true);
        self::assertSame('Yarl', $dictionary->apply('Jarl', new PronunciationScope('Aela', '', [])));

        $this->expectException(InvalidArgumentException::class);
        PronunciationDictionary::normalizeRules([['source' => 'Jarl', 'spoken' => 'Yarl', 'race' => 'Nord']]);
    }

    public function testPreviewWithoutSpeakerIgnoresScopeAndWithSpeakerAppliesIt(): void
    {
        $rules = [[
            'source' => 'Jorrvaskr',
            'spoken' => 'Companions Hall',
            'npc_names' => ['Aela'],
        ]];
        $plain = PronunciationPreview::preview(['rules' => $rules, 'defaults' => true, 'text' => 'Visit Jorrvaskr.']);
        self::assertSame(['text' => 'Visit Yorvaskr.', 'changed' => true], $plain);

        $scoped = PronunciationPreview::preview([
            'rules' => $rules,
            'defaults' => false,
            'text' => 'Visit Jorrvaskr.',
            'speaker' => ['npc_name' => 'Aela', 'knowledge_tags' => []],
        ]);
        self::assertSame(['text' => 'Visit Companions Hall.', 'changed' => true], $scoped);

        try {
            PronunciationPreview::preview([
                'rules' => $rules,
                'defaults' => false,
                'text' => 'Visit Jorrvaskr.',
                'speaker' => ['npc_name' => 'Aela', 'actor_id' => 1],
            ]);
            self::fail('An unknown speaker key should have been refused.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
    }
}
