<?php

/**
 * Tests that what a drunk NPC is told about itself is offered in the Prompts Manager, with the former text as its default.
 */
declare(strict_types=1);

namespace Chim\Tests\PromptManager;

use Chim\Managers\CharacterManager\DrunkState;
use Chim\Managers\PromptManager\PromptTemplateCatalog;
use PHPUnit\Framework\TestCase;

final class DrunkPromptTest extends TestCase
{
    public function testDrunkWordingIsEditableWithTheFormerTextAsDefault(): void
    {
        $entry = (new PromptTemplateCatalog())->detail('npc_drunk');

        self::assertNotNull($entry);
        self::assertTrue($entry['editable']);
        self::assertSame('dialogue', $entry['feature']);
        self::assertSame(DrunkState::DEFAULT_DESCRIPTION, $entry['source']);
        self::assertStringStartsWith('You have had too much to drink and you are drunk.', DrunkState::DEFAULT_DESCRIPTION);
        // Without a database the shipped wording is used.
        self::assertSame(DrunkState::DEFAULT_DESCRIPTION, DrunkState::describe());
    }

    public function testDrunkTurnReminderIsEditable(): void
    {
        $entry = (new PromptTemplateCatalog())->detail('npc_drunk_turn');

        self::assertNotNull($entry);
        self::assertTrue($entry['editable']);
        self::assertSame('dialogue', $entry['feature']);
        self::assertSame(DrunkState::DEFAULT_TURN_REMINDER, $entry['source']);
    }
}
