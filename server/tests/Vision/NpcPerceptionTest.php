<?php

declare(strict_types=1);

namespace Chim\Tests\Vision;

use Chim\Managers\VisionManager\NpcPerception;
use Chim\Managers\VisionManager\ObjectNotes;
use PHPUnit\Framework\TestCase;

final class NpcPerceptionTest extends TestCase
{
    public function testValidScanKeepsGoodTagsAndCleansGameText(): void
    {
        $checked = NpcPerception::validate([
            'owner_rid' => '0001A66E',
            'cell' => "The Bannered\x07 Mare",
            'tags' => [
                ['name' => 'Iron <Sword>', 'category' => 'item', 'distance' => 210, 'bearing' => 'ahead', 'height' => 'level', 'flags' => ['owned_by_other', 'bogus']],
                ['name' => 'Hulda', 'category' => 'actor', 'distance' => 420, 'bearing' => 'left', 'height' => 'level', 'flags' => ['sitting'], 'rid' => '0001A671'],
                ['name' => 'Cellar', 'category' => 'door', 'distance' => 700, 'bearing' => 'ahead_right', 'height' => 'below', 'flags' => ['locked'], 'leads_to' => 'Mare Cellar'],
                ['name' => 'Bad', 'category' => 'spaceship', 'distance' => 10, 'bearing' => 'ahead', 'height' => 'level', 'flags' => []],
                ['name' => 'Far', 'category' => 'item', 'distance' => 999999, 'bearing' => 'ahead', 'height' => 'level', 'flags' => []],
            ],
        ]);

        self::assertNotNull($checked);
        self::assertSame('The Bannered Mare', $checked['cell']);
        self::assertCount(3, $checked['tags']);
        self::assertSame('Iron Sword', $checked['tags'][0]['name']);
        self::assertSame(['owned_by_other'], $checked['tags'][0]['flags']);
        self::assertSame('0001A671', $checked['tags'][1]['rid']);
        self::assertSame('Mare Cellar', $checked['tags'][2]['leads_to']);
        self::assertSame([
            '- ahead, 3 m: Iron Sword (item, not yours)',
            '- to your left, 6 m: Hulda (person, sitting)',
            '- ahead to your right, 10 m, below you: Cellar (door, locked, leads to Mare Cellar)',
        ], NpcPerception::lines($checked['tags']));
    }

    public function testWrongEnvelopeDropsTheWholeScan(): void
    {
        self::assertNull(NpcPerception::validate(['owner_rid' => '0001A66E', 'tags' => 'nope']));
        self::assertNull(NpcPerception::validate(['owner_rid' => '0001A66E', 'tags' => [], 'extra' => 1]));
        self::assertNull(NpcPerception::validate(['owner_rid' => '0001A66E', 'tags' => ['a' => []]]));
        self::assertNull(NpcPerception::validate(['owner_rid' => '0001A66E', 'tags' => array_fill(0, 60, [])]));
    }

    public function testOnlyTheAnsweringNpcsScanIsAccepted(): void
    {
        $scan = ['owner_rid' => '0001A66E', 'tags' => []];

        self::assertSame(NpcPerception::INVALID, NpcPerception::storeFromDialogue(
            ['type' => 'dialogue.request', 'routing' => ['listener_rid' => '0001A671']], $scan));
        self::assertSame(NpcPerception::INVALID, NpcPerception::storeFromDialogue(
            ['type' => 'dialogue.rechat', 'responder_rid' => '0001A671'], $scan));
        self::assertSame(NpcPerception::INVALID, NpcPerception::storeFromDialogue(
            ['type' => 'dialogue.companion_comment', 'speaker_rid' => '0001A671'], $scan));
        // A request kind that is not a reply of one NPC never stores a scan.
        self::assertSame(NpcPerception::INVALID, NpcPerception::storeFromDialogue(
            ['type' => 'dialogue.quest_comment', 'speaker_rid' => '0001A66E'], $scan));
    }

    public function testFixturesGetNotesAndItemsOnlyFromDescriptions(): void
    {
        self::assertSame('used to enchant weapons and armor', ObjectNotes::noteFor(['category' => 'furniture', 'name' => 'Arcane Enchanter']));
        self::assertSame('pray here for a blessing; worshipping Talos is outlawed by the Thalmor',
            ObjectNotes::noteFor(['category' => 'activator', 'name' => 'Shrine of Talos']));
        self::assertNull(ObjectNotes::noteFor(['category' => 'actor', 'name' => 'Chair Guard']));
        self::assertNull(ObjectNotes::noteFor(['category' => 'item', 'name' => 'Sack of flour']));
        self::assertSame(['- ahead, 3 m: Alchemy Lab (furniture) - used to brew potions and poisons'], NpcPerception::lines([
            ['name' => 'Alchemy Lab', 'category' => 'furniture', 'distance' => 210, 'bearing' => 'ahead', 'height' => 'level', 'flags' => [],
                'note' => 'used to brew potions and poisons'],
        ]));
    }

    public function testBaseKeyIsCheckedAndBadKeysAreDropped(): void
    {
        $checked = NpcPerception::validate(['owner_rid' => '0001A66E', 'tags' => [
            ['name' => 'Iron Sword', 'category' => 'item', 'distance' => 100, 'bearing' => 'ahead', 'height' => 'level', 'flags' => [],
                'base' => ['plugin' => 'Skyrim.esm', 'baseid' => '00012eb7']],
            ['name' => 'Odd', 'category' => 'item', 'distance' => 100, 'bearing' => 'ahead', 'height' => 'level', 'flags' => [],
                'base' => ['plugin' => 'Skyrim.esm', 'baseid' => 'nope']],
        ]]);

        self::assertNotNull($checked);
        self::assertSame(['plugin' => 'skyrim.esm', 'baseid' => '00012EB7'], $checked['tags'][0]['base']);
        self::assertArrayNotHasKey('base', $checked['tags'][1]);
    }

    public function testViewInstructionNamesTheNpcAndTheMarks(): void
    {
        $text = NpcPerception::viewInstruction('Lydia', [['name' => 'Iron Sword', 'x' => 0.42, 'y' => 0.61]]);

        self::assertStringContainsString('what Lydia sees', $text);
        self::assertStringContainsString('[1] Iron Sword at (0.42, 0.61)', $text);
        self::assertStringContainsString('UNSEEN', $text);
    }

    public function testTagsAreCappedAtTheLimit(): void
    {
        $tag = ['name' => 'Chair', 'category' => 'furniture', 'distance' => 100, 'bearing' => 'ahead', 'height' => 'level', 'flags' => []];
        $checked = NpcPerception::validate(['owner_rid' => '0001A66E', 'tags' => array_fill(0, 30, $tag)]);

        self::assertNotNull($checked);
        self::assertCount(NpcPerception::MAX_TAGS, $checked['tags']);
    }
}
