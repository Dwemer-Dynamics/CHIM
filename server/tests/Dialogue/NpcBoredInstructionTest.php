<?php

/**
 * Tests that the Director request for an idle NPC's bored line carries what the NPC recently witnessed.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Drivers\Llm\LLMRequest;
use Chim\Managers\CharacterManager\NpcBoredInstruction;
use Chim\Managers\PromptManager\PromptTemplateCatalog;
use Chim\Managers\PromptManager\PromptWording;
use PHPUnit\Framework\TestCase;

final class NpcBoredInstructionTest extends TestCase
{
    public function testRecentContextReachesTheDirector(): void
    {
        $sent = null;
        $director = new NpcBoredInstruction(static function (LLMRequest $request) use (&$sent): array {
            $sent = $request;
            return ['character' => 'Lydia', 'listener' => 'player', 'instruction' => 'Grumble about the cold road to Winterhold.'];
        });

        $instruction = $director->instruct('Lydia', ['bio' => 'Housecarl.'], 'req-1', null, [
            'The player and Lydia arrived at the road to Winterhold.',
            'The player said: "It is freezing here."',
        ]);

        self::assertSame('Grumble about the cold road to Winterhold.', $instruction);
        self::assertInstanceOf(LLMRequest::class, $sent);
        $messages = $sent->messages;
        $user = end($messages)['content'];
        self::assertStringContainsString('recently witnessed', $user);
        self::assertStringContainsString('It is freezing here.', $user);
        self::assertStringContainsString('road to Winterhold', $user);
    }

    public function testNoRecentContextLeavesOnlyTheActor(): void
    {
        $sent = null;
        $director = new NpcBoredInstruction(static function (LLMRequest $request) use (&$sent): array {
            $sent = $request;
            return ['character' => 'Lydia', 'listener' => 'player', 'instruction' => 'Sigh.'];
        });

        self::assertSame('Sigh.', $director->instruct('Lydia', [], 'req-2'));
        $messages = $sent->messages;
        $user = end($messages)['content'];
        self::assertStringStartsWith('Actor: ', $user);
        self::assertStringNotContainsString('recently witnessed', $user);
    }

    public function testSystemMessageIsTheEditableWordingFollowedByTheRequiredRules(): void
    {
        $sent = null;
        $director = new NpcBoredInstruction(static function (LLMRequest $request) use (&$sent): array {
            $sent = $request;
            return ['character' => 'Lydia', 'listener' => 'player', 'instruction' => 'Ask about the road.'];
        });

        $director->instruct('Lydia', [], 'req-3');
        // No database here, so the shipped wording is used.
        self::assertSame(PromptWording::IDLE_NPC_DIRECTIVE . ' ' . PromptWording::OWNED_RULES['idle_npc_directive'], $sent->messages[0]['content']);
    }

    public function testPromptsManagerOffersTheWholeDirectiveWithTheRulesProtected(): void
    {
        $entry = (new PromptTemplateCatalog())->detail('idle_npc_directive');

        self::assertTrue($entry['editable']);
        self::assertSame(PromptWording::IDLE_NPC_DIRECTIVE, $entry['source']);
        self::assertSame(PromptWording::OWNED_RULES['idle_npc_directive'], $entry['protected_format']);
        self::assertStringContainsString('npc_bored.instruction', $entry['use']);
    }
}
