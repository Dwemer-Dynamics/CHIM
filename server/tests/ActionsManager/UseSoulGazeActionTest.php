<?php

/**
 * Tests Soul Gaze: no model fields, a boolean result, the 300-second hold, and a delivered-message claim.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\UseSoulGazeAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class UseSoulGazeActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it. Director stays out, and the model supplies no arguments.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(
            true, true, true, true, true, null,
            false, false, false, false, false, false, false, [],
            false, false, false, false, false, false, false, false, false, false, false
        );
        $with = ActionRegistry::builtinRows(
            true, true, true, true, true, null,
            false, false, false, false, false, false, false, [],
            false, false, false, false, false, false, false, false, false, false, true
        );

        $this->assertNotContains(UseSoulGazeAction::ACTION, array_column($without, 'name'));
        $this->assertContains(UseSoulGazeAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(ComeCloserAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(UseSoulGazeAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains(UseSoulGazeAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', UseSoulGazeAction::actions()[0]);
        $this->assertSame(300, UseSoulGazeAction::COOLDOWN_SECONDS);
        $this->assertFalse((new \ReflectionClass(UseSoulGazeAction::class))->hasConstant('FOLLOW_UP'));
        $issued = 10_000_000;
        $then = ComeCloserAction::inGameSeconds($issued);
        $gamets = intdiv(($then + UseSoulGazeAction::COOLDOWN_SECONDS) * 100_000 + 863, 864);
        $this->assertTrue(UseSoulGazeAction::holding($gamets - 1, $issued));
        $this->assertFalse(UseSoulGazeAction::holding($gamets, $issued));
        $this->assertFalse(UseSoulGazeAction::holding($issued, $issued + 1));
        $this->assertTrue(UseSoulGazeAction::holding($issued, $issued));
        $this->assertSame('soulgaze', ActionRegistry::find(UseSoulGazeAction::ACTION)?->resolution);
        $declaration = ActionRegistry::find(UseSoulGazeAction::ACTION);
        $plain = ['action' => UseSoulGazeAction::ACTION, 'message' => 'I see it.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['action_target' => self::OWNER]
        )['action']);
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['amount' => 1]
        )['action']);
        $this->assertNull(UseSoulGazeAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(UseSoulGazeAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Look.']]));
        $this->assertNull(UseSoulGazeAction::origin(['type' => 'dialogue.companion_comment', 'dialogue' => ['text' => 'Look.']]));
        $this->assertStringContainsString('Leave the target blank', UseSoulGazeAction::actions()[0]['description']);
        $vision = (string) file_get_contents(dirname(__DIR__, 2) . '/api/v1/vision/soulgaze-action.php');
        $describe = (string) file_get_contents(dirname(__DIR__, 2) . '/api/v1/vision/describe.php');
        $this->assertStringContainsString('SceneDescription::describe', $vision);
        $this->assertStringContainsString('UseSoulGazeAction::fresh', $vision);
        $this->assertStringNotContainsString('dialogue/request', $vision);
        $this->assertLessThan(
            strpos($describe, "require __DIR__ . '/background.php'"),
            strpos($describe, "require __DIR__ . '/soulgaze-action.php'")
        );
    }

    /**
     * The published field is the JSON boolean true. A delivered row is claimed only when that shape matches.
     */
    public function testTheResultIsOnlyTheBooleanAndTheClaimMatchesIt(): void
    {
        $request = $this->request();
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            UseSoulGazeAction::ACTION,
            UseSoulGazeAction::result()
        );

        $this->assertSame(UseSoulGazeAction::ACTION, $payload['result']['action']);
        $this->assertTrue($payload['result']['use_soulgaze']);
        $this->assertIsBool($payload['result']['use_soulgaze']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertArrayNotHasKey('amount', $payload['result']);
        $this->assertArrayNotHasKey('cooldown_seconds', $payload['result']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $encoded = json_encode($payload['result'], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"use_soulgaze":true', $encoded);
        $this->assertStringNotContainsString('"use_soulgaze":1', $encoded);
        $this->assertTrue(ActionReceipt::covers([
            'action' => UseSoulGazeAction::ACTION,
            'fields' => UseSoulGazeAction::result(),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => UseSoulGazeAction::ACTION,
            'fields' => [UseSoulGazeAction::RESULT_FIELD => 1],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => UseSoulGazeAction::ACTION,
            'fields' => UseSoulGazeAction::result() + ['closing_message_id' => 9],
        ]));

        $row = [
            'status' => 'delivered',
            'message_type' => DialogueActions::MESSAGE_TYPE,
            'payload' => $payload,
            'request_payload' => $request,
        ];
        $this->assertNull(UseSoulGazeAction::refusal($row, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::OWNER, 42));
        $this->assertSame(
            UseSoulGazeAction::ERROR_NOT_DELIVERED,
            UseSoulGazeAction::refusal(['status' => 'completed'] + $row, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::OWNER, 42)
        );
        $integer = $payload;
        $integer['result']['use_soulgaze'] = 1;
        $this->assertSame(
            UseSoulGazeAction::ERROR_MISMATCH,
            UseSoulGazeAction::refusal(['payload' => $integer] + $row, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::OWNER, 42)
        );
        $extra = $payload;
        $extra['result']['closing_message_id'] = 9;
        $this->assertSame(
            UseSoulGazeAction::ERROR_MISMATCH,
            UseSoulGazeAction::refusal(['payload' => $extra] + $row, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::OWNER, 42)
        );
        $rechat = $request;
        $rechat['type'] = 'dialogue.rechat';
        $this->assertSame(
            UseSoulGazeAction::ERROR_MISMATCH,
            UseSoulGazeAction::refusal(['request_payload' => $rechat] + $row, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::OWNER, 42)
        );
    }

    /**
     * Returns one direct player line that can carry the action.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'gamets' => 10,
            'gametm' => 11,
            'chain_id' => self::CHAIN,
            'location' => ['cell_rid' => '000165A4'],
            'actors' => ['present' => [['rid' => self::OWNER, 'name' => 'Aela', 'distance' => 0]]],
            'dialogue' => [
                'speaker_rid' => RuntimeId::PLAYER,
                'speaker_name' => 'Varek',
                'text' => 'Look.',
                'input_mode' => 'standard',
            ],
            'routing' => [
                'target_mode' => 'direct',
                'listener_rid' => self::OWNER,
                'listener_name' => 'Aela',
            ],
        ];
    }
}
