<?php

/**
 * Tests the private narrator's Smart Wait: the checkpoint generate's admission rules against a disposable
 * PostgreSQL schema, and the prompt's context selection on its own.
 *
 * No model is called. The generate tests stop before the model (refusals) or let the reply fail for want of a
 * dialogue connector, which shows that the wait's claim is released for a later try.
 */
declare(strict_types=1);

namespace Chim\Tests\Narrator;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\NarratorBranches;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\SmartWaitScene;
use Chim\Managers\Diary\WaitIngress;
use Chim\Managers\Narrator\NarratorCheckpoints;
use Chim\Managers\Narrator\NarratorReply;
use Chim\Managers\PromptManager\PromptTemplateOverrides;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class SmartWaitNarratorTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a78';
    private const SESSION = '0a1b2c3d-1111-4222-8333-444455556677';
    private const WAIT = '6c1f9d3e-2b4a-4c8d-9e0f-0000000000a1';
    private const NARRATOR = '7b2e4c1d-0000-4000-8000-0000000000b1';

    private ?PostgresTestSchema $schema = null;

    /**
     * Drops the temporary schema when a test made one.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * Only ordinary replies receive private dialogue and background.
     */
    public function testSmartWaitPromptLeavesOutKnowledgeAndOtherNarrators(): void
    {
        $settings = ['name' => 'Probe', 'personality' => 'Dry.', 'profile_id' => null];
        $knowledge = [['topic' => 'Whiterun', 'content' => 'A city.']];
        $others = [['name' => 'Other', 'history' => [['role' => 'narrator', 'body' => 'Elsewhere.']]]];
        $wait = ['duration' => '2 hours', 'player_description' => 'Rain on the roof.', 'people_nearby' => ['Lydia']];

        $history = [['role' => 'player', 'body' => 'An old secret.']];
        $messages = NarratorReply::messages($settings, $history, null, 'Private background.', false, knowledge: $knowledge, otherHistories: $others, wait: $wait);
        $user = $this->userContent($messages);
        $this->assertSame($wait, $user['wait']);
        $this->assertSame(SmartWaitScene::TURN, $user['request']);
        $this->assertArrayNotHasKey('knowledge', $user);
        $this->assertArrayNotHasKey('other_narrators', $user);
        $this->assertArrayNotHasKey('recent_private_dialogue', $user);
        $this->assertArrayNotHasKey('player_background', $user);
        $this->assertStringContainsString('third person', $messages[0]['content']);
        $this->assertStringNotContainsString('Address the player', $messages[0]['content']);
        $this->assertDoesNotMatchRegularExpression('/\byou\b/i', $user['request']);

        // The same call without a wait is an ordinary reply, which does read both.
        $reply = $this->userContent(NarratorReply::messages($settings, $history, null, '', false, knowledge: $knowledge, otherHistories: $others));
        $this->assertSame($history, $reply['recent_private_dialogue']);
        $this->assertArrayHasKey('knowledge', $reply);
        $this->assertArrayHasKey('other_narrators', $reply);
        $this->assertArrayNotHasKey('wait', $reply);
    }

    /**
     * The operation must be the wait, nothing else may come with it, an object never tells it, and a failed reply frees the claim.
     */
    public function testSmartWaitGenerateAdmission(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        // A two-hour wait ending at 1,833,333 began at 1,000,000. Only visible, witnessed lines belong.
        $player = [['player' => true, 'role' => 'listener']];
        foreach ([500000 => 'Ancient.', 990000 => 'The rain started.', 991000 => 'Hidden.', 992000 => 'Unheard.',
            993000 => 'Pending.', 999000 => 'Stay by the fire.', 1100000 => 'During the wait.'] as $time => $text) {
            ContextEvent::record(self::PLAYTHROUGH, 'dialogue', $time, 1, $time === 993000 ? 'pending' : 'spoken',
                $time === 992000 ? [] : $player, null, [], ['text' => $text, 'speaker_name' => 'Lydia', 'show_in_history' => $time !== 991000],
                [], null, null, new \DateTimeImmutable());
        }
        $stored = (new WaitIngress(ContextManager::createDefault()))->record([
            'type' => 'context.event', 'playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION, 'event_type' => 'time.skip',
            'gamets' => 1833333, 'gametm' => 1, 'request_id' => self::WAIT, 'payload' => ['cause' => 'wait', 'hours' => 2, 'interrupted' => false],
            'characters_present' => [['rid' => '00000014', 'role' => 'actor']], 'party' => [],
            'smart_wait' => ['text' => 'Rain on the roof.'],
        ], false);
        $this->assertIsObject($stored);
        $scene = SmartWaitScene::admit(self::PLAYTHROUGH, self::SESSION, self::WAIT);
        (new PromptTemplateOverrides(connect: fn () => $this->schema->connection))->save('smart_wait', 'Describe the fire.', 0);
        // Simulate a replacement saved before the shipped wording changed.
        $this->schema->connection->update('core_prompt_template_override', [
            'shipped_digest' => '1b8e14af2e8288012ea043de713f0e5d50d2ffc3970245586e5e595ebd90327e',
        ], ['template_id' => 'smart_wait']);
        $messages = NarratorReply::messages(['name' => 'Probe'], [], null, '', false, wait: $scene);
        $prompt = $this->userContent($messages);
        $this->assertSame('Describe the fire.', $prompt['request']);
        $this->assertStringContainsString('third person', $messages[0]['content']);
        $this->assertSame(['Lydia (to Player): The rain started.', 'Lydia (to Player): Stay by the fire.'], $prompt['wait']['before_wait']);

        $base = ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION];
        $parent = NarratorCheckpoints::handle($base + ['action' => 'edit', 'parent' => null, 'operation_id' => '7b2e4c1d-0000-4000-8000-0000000000c1',
            'narrator_id' => self::NARRATOR, 'settings' => ['name' => 'Probe']])['token'];
        $generate = static fn (array $input): array => NarratorCheckpoints::handle($base + ['action' => 'generate', 'parent' => $parent] + $input);
        $wait = ['smart_wait' => ['request_id' => self::WAIT]];

        $invalid = [
            'another operation' => ['narrator_id' => self::NARRATOR, 'operation_id' => '6c1f9d3e-2b4a-4c8d-9e0f-0000000000a2'] + $wait,
            'with a scene' => ['narrator_id' => self::NARRATOR, 'operation_id' => self::WAIT, 'scene' => ['name' => 'Whiterun']] + $wait,
            'with a trigger' => ['narrator_id' => self::NARRATOR, 'operation_id' => self::WAIT,
                'trigger' => ['kind' => 'welcome', 'occurrence_id' => self::SESSION]] + $wait,
            'with a book summary' => ['narrator_id' => self::NARRATOR, 'operation_id' => self::WAIT, 'book_summary' => ['rid' => '000A2C94']] + $wait,
            'with commentary' => ['narrator_id' => self::NARRATOR, 'operation_id' => self::WAIT, 'commentary' => true] + $wait,
            'extra key' => ['narrator_id' => self::NARRATOR, 'operation_id' => self::WAIT, 'smart_wait' => ['request_id' => self::WAIT, 'text' => 'x']],
            // A narrator entry is never bound to an item, so a binding is refused before any claim.
            'with an object' => ['narrator_id' => self::NARRATOR, 'operation_id' => self::WAIT,
                'object' => ['ref_plugin' => 'Skyrim.esm', 'ref_id' => '000A2C94', 'base_plugin' => 'Skyrim.esm', 'base_id' => '00013BA3']] + $wait,
        ];
        foreach ($invalid as $case => $input) {
            try {
                $generate($input);
                $this->fail("The Smart Wait generate {$case} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertFalse(NarratorBranches::open(self::PLAYTHROUGH)->generationClaimed(self::WAIT));

        // No dialogue connector is configured, so the reply fails after the claim; the claim is released, not kept.
        for ($try = 1; $try <= 2; $try++) {
            try {
                $generate(['narrator_id' => self::NARRATOR, 'operation_id' => self::WAIT] + $wait);
                $this->fail('The Smart Wait reply was published without a model.');
            } catch (DomainException $refused) {
                $this->fail('The Smart Wait was refused instead of failing in the model on try ' . $try . '.');
            } catch (Throwable) {
                $this->assertFalse(NarratorBranches::open(self::PLAYTHROUGH)->generationClaimed(self::WAIT));
            }
        }
    }

    /**
     * A trigger the narrator has off is skipped without a claim; a bored line is no longer gated by the NPC bored
     * chance; cancel marks only this load's claim and keeps the operation refused; retire leaves the narrator out.
     */
    public function testTriggerSkipCancelAndRetire(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $base = ['playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION];
        $parent = NarratorCheckpoints::handle($base + ['action' => 'edit', 'parent' => null, 'operation_id' => '7b2e4c1d-0000-4000-8000-0000000000d1',
            'narrator_id' => self::NARRATOR, 'settings' => ['name' => 'Probe', 'bored_enabled' => true]])['token'];
        $trigger = static fn (string $kind, string $operation): array => NarratorCheckpoints::handle($base + ['action' => 'generate', 'parent' => $parent,
            'operation_id' => $operation, 'narrator_id' => self::NARRATOR, 'scene' => ['name' => 'Whiterun'],
            'trigger' => ['kind' => $kind, 'occurrence_id' => $operation]]);
        $branches = NarratorBranches::open(self::PLAYTHROUGH);

        $random = '7b2e4c1d-0000-4000-8000-0000000000d2';
        $this->assertSame(['status' => 'skipped', 'reason' => 'disabled'], array_intersect_key($trigger('random', $random), ['status' => 1, 'reason' => 1]));
        $this->assertFalse($branches->generationClaimed($random));

        // The NPC bored chance defaults to 0, which used to refuse every narrator bored line; now only the model is missing.
        $bored = '7b2e4c1d-0000-4000-8000-0000000000d3';
        try {
            $trigger('bored', $bored);
            $this->fail('The bored line was published without a model.');
        } catch (DomainException) {
            $this->fail('The bored line was refused before the model.');
        } catch (Throwable) {
            $this->assertTrue($branches->generationClaimed($bored));
        }

        $cancel = static fn (string $operation, string $session = self::SESSION): array => NarratorCheckpoints::handle(['action' => 'cancel',
            'playthrough_id' => self::PLAYTHROUGH, 'session_id' => $session, 'operation_id' => $operation]);
        $this->assertSame(['cancelled' => false], $cancel($bored, '0a1b2c3d-1111-4222-8333-444455556678'));
        $this->assertSame(['cancelled' => true], $cancel($bored));
        $this->assertSame(['cancelled' => true], $cancel($bored));
        // A cancel that comes before its generate's claim leaves a cancelled claim, so that generate is refused;
        // another load's unknown operation is not cancelled.
        $early = '7b2e4c1d-0000-4000-8000-0000000000d4';
        $this->assertSame(['cancelled' => false], $cancel($early, '0a1b2c3d-1111-4222-8333-444455556678'));
        $this->assertSame(['cancelled' => true], $cancel($early));
        try {
            $trigger('bored', $early);
            $this->fail('A generate cancelled before its claim was admitted.');
        } catch (DomainException) {
            $this->assertTrue(NarratorBranches::open(self::PLAYTHROUGH)->generationCancelled($early));
        }
        $this->assertTrue(NarratorBranches::open(self::PLAYTHROUGH)->generationCancelled($bored));
        try {
            NarratorCheckpoints::handle(['action' => 'cancel', 'playthrough_id' => self::PLAYTHROUGH, 'session_id' => self::SESSION,
                'operation_id' => $bored, 'parent' => $parent]);
            $this->fail('A cancel with an extra key was accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $retired = NarratorCheckpoints::handle($base + ['action' => 'retire', 'parent' => $parent, 'operation_id' => '7b2e4c1d-0000-4000-8000-0000000000d5',
            'narrator_id' => self::NARRATOR]);
        $this->assertNull($retired['selected']);
        $this->assertSame([], (array) $retired['narrators']);
        // The parent still holds the narrator, so an older save keeps it.
        $this->assertSame(self::NARRATOR, NarratorCheckpoints::handle($base + ['action' => 'resolve', 'parent' => $parent])['selected']);
    }

    /**
     * Decodes the user message of a narrator prompt.
     *
     * @param list<array{role: string, content: string}> $messages
     * @return array<string, mixed>
     */
    private function userContent(array $messages): array
    {
        return json_decode($messages[1]['content'], true, 16, JSON_THROW_ON_ERROR);
    }
}
