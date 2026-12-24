<?php

/**
 * Tests the configurable Rechat follow-up cap, turn order, reply checks and group conversation roster,
 * and the checks that keep a retired finished-playback report from naming a speaker on its own.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\DialogueRechat;
use Chim\Managers\ContextManager\DialogueRechatChoice;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DialogueRechatTurnsTest extends TestCase
{
    public function testMissingSettingKeepsTwoFollowUps(): void
    {
        $this->assertSame(2, DialogueRechat::maxTurns(null));
    }

    public function testRejectsInvalidSetting(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DialogueRechat::maxTurns(-1);
    }

    public function testLastTurnHonoursTheCap(): void
    {
        $root = ['request_payload' => ['rechat_max_turns' => 3]];
        $this->assertFalse(DialogueRechat::isLastTurn($root, 2));
        $this->assertTrue(DialogueRechat::isLastTurn($root, 3));
    }

    public function testOldRootsKeepTwoFollowUps(): void
    {
        $this->assertTrue(DialogueRechat::isLastTurn(['request_payload' => []], 2));
    }

    /** Follow-ups inherit the root line's stored conversation_id; an old or malformed root gives none. */
    public function testFollowUpsInheritTheRootConversation(): void
    {
        $conversation = '7c1e2a3b-4d5f-4a6b-8c7d-9e0f1a2b3c4d';
        $this->assertSame($conversation, DialogueRechat::conversationId(['request_payload' => ['conversation_id' => $conversation]]));
        $this->assertNull(DialogueRechat::conversationId(['request_payload' => []]));
        $this->assertNull(DialogueRechat::conversationId(['request_payload' => ['conversation_id' => 'not-a-uuid']]));
    }

    /** A group conversation is two or three exact audience pairs that include the NPC answering the player. */
    public function testRosterIsAnExactSubsetOfTheAudience(): void
    {
        $audience = ['0001A694' => 11, '0001A695' => 12, '0001A696' => 13, '0001A697' => 14];
        $roster = [['rid' => '0001A695', 'character_id' => 12], ['rid' => '0001A694', 'character_id' => 11]];
        $this->assertSame(['0001A694' => 11, '0001A695' => 12], DialogueRechat::roster($roster, $audience, '0001A694'));
        $refused = [
            'listener left out' => [$roster, '0001A696'],
            'single member' => [[['rid' => '0001A694', 'character_id' => 11]], '0001A694'],
            'four members' => [array_map(static fn (string $rid, int $id): array => ['rid' => $rid, 'character_id' => $id],
                array_keys($audience), $audience), '0001A694'],
            'not heard' => [[['rid' => '0001A694', 'character_id' => 11], ['rid' => '0001A699', 'character_id' => 19]], '0001A694'],
            'other registration' => [[['rid' => '0001A694', 'character_id' => 11], ['rid' => '0001A695', 'character_id' => 99]], '0001A694'],
            'not a list' => [['0001A694' => 11], '0001A694'],
        ];
        foreach ($refused as $case => [$input, $listener]) {
            try {
                DialogueRechat::roster($input, $audience, $listener);
                $this->fail('Accepted roster: ' . $case);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** Only chosen members may answer; an unselected NPC that heard the line is skipped, and ordinary exchanges keep every hearer. */
    public function testRosterLimitsWhoMayAnswer(): void
    {
        $hearers = ['0001A695' => 12, '0001A696' => 13];
        $group = ['request_payload' => ['rechat_roster' => ['0001A694' => 11, '0001A695' => 12]]];
        $this->assertSame(['0001A695' => 12], DialogueRechat::answerers($hearers, $group));
        $this->assertSame([], DialogueRechat::answerers(['0001A696' => 13], $group));
        $this->assertSame($hearers, DialogueRechat::answerers($hearers, ['request_payload' => []]));
    }

    public function testZeroMeansNoLimit(): void
    {
        $root = ['request_payload' => ['rechat_max_turns' => 0]];
        $this->assertSame(0, DialogueRechat::maxTurns(0));
        $this->assertFalse(DialogueRechat::isLastTurn($root, 500));
    }

    /**
     * Within a distance band the other hearers are tried silent-longest first: one who never answered, then the
     * oldest answer, ties in RID order. Before this the lowest RID always answered, so Hulda (0001A66E) took every
     * Bannered Mare exchange.
     */
    public function testHearersInABandAreTriedSilentLongestFirst(): void
    {
        $hearers = ['0001A66E' => 196, '0001A699' => 162, '000813BA' => 195, '000A2C94' => 307];

        $this->assertSame(['0001A699', '000813BA', '000A2C94', '0001A66E'],
            DialogueRechat::turnOrder($hearers, [196 => 341, 307 => 338, 195 => 12], []));
        $this->assertSame(['0001A66E', '0001A699', '000813BA', '000A2C94'], DialogueRechat::turnOrder($hearers, [], []));
        $this->assertSame([], DialogueRechat::turnOrder([], [196 => 1], []));
    }

    /** Hearers within 300 units come first, then within 699, then the rest and any without a distance. */
    public function testNearerBandsAnswerFirst(): void
    {
        $hearers = ['0001A66E' => 196, '0001A699' => 162, '000813BA' => 195, '000A2C94' => 307, '000D7505' => 199];
        $distances = ['0001A66E' => 980.5, '0001A699' => 665.5, '000813BA' => 300.0, '000A2C94' => 172.5];

        // Lydia answered recently but is nearest with Sinmir; Saadia has no distance and goes last.
        $this->assertSame(['000813BA', '000A2C94', '0001A699', '0001A66E', '000D7505'],
            DialogueRechat::turnOrder($hearers, [307 => 338], $distances));
    }

    /** Builds one delivered reply line as the next turn reads it, played and heard by Lydia unless told otherwise. */
    private static function line(int $index, ?int $count, ?string $target = null, string $status = 'spoken'): array
    {
        return [
            'result' => ['segment' => ['index' => $index, 'count' => $count], 'speech' => ['text' => "Line {$index}."],
                'rechat' => ['address' => '00000014', 'target' => $target, 'ordinal' => 0]],
            'status' => $status,
            'meta' => $status === 'spoken' ? ['reason' => 'played', 'rechat_hearers' => ['0000A2C8' => 7]] : null,
        ];
    }

    /**
     * Lines sent while the reply was still written never qualify without its seal: the seal is written with the
     * completion, so a completed reply without one is never released, however many of its lines were played.
     */
    public function testCompletedStreamedLinesWithoutASealFail(): void
    {
        $hearers = ['0000A2C8' => 7];

        $this->assertSame(DialogueRechat::REPLY_FAILED, DialogueRechat::checkReply([self::line(0, null), self::line(1, null)], null, $hearers)['state']);
        $this->assertSame(DialogueRechat::REPLY_FAILED,
            DialogueRechat::checkReply([self::line(0, 2, '0000A2C8'), self::line(1, null)], null, $hearers)['state']);
    }

    /** A sealed reply waits for every line to be delivered and reported, in any order, and then reads the seal's target. */
    public function testSealedReplyNeedsEveryLinePlayed(): void
    {
        $hearers = ['0000A2C8' => 7, '0001B3D9' => 9];
        $seal = ['count' => 3, 'target' => '0000A2C8'];

        $this->assertSame(DialogueRechat::REPLY_WAITING,
            DialogueRechat::checkReply([self::line(0, null), self::line(1, null)], $seal, $hearers)['state']);
        $this->assertSame(DialogueRechat::REPLY_WAITING,
            DialogueRechat::checkReply([self::line(0, null), self::line(1, null, null, 'pending'), self::line(2, 3, '0000A2C8')], $seal, $hearers)['state']);

        $played = DialogueRechat::checkReply([self::line(2, 3, '0000A2C8'), self::line(0, null), self::line(1, null)], $seal, $hearers);
        $this->assertSame(DialogueRechat::REPLY_PLAYED, $played['state']);
        $this->assertSame(['Line 0.', 'Line 1.', 'Line 2.'], $played['lines']);
        $this->assertSame('0000A2C8', $played['target']);
        $this->assertSame(['0000A2C8' => 7], $played['hearers']);
    }

    /** A duplicate line, a final line without the count, a wrong count or target, or a skipped line never qualifies. */
    public function testFinalLineMustCarryTheSealedTarget(): void
    {
        $hearers = ['0000A2C8' => 7];
        $seal = ['count' => 2, 'target' => '0000A2C8'];

        $this->assertSame(DialogueRechat::REPLY_FAILED,
            DialogueRechat::checkReply([self::line(0, null), self::line(1, 2)], $seal, $hearers)['state']);
        $this->assertSame(DialogueRechat::REPLY_PLAYED,
            DialogueRechat::checkReply([self::line(0, null), self::line(1, 2, '0000A2C8')], $seal, $hearers)['state']);
    }

    /** A duplicate line, a final line without the count, a wrong count or target, or a skipped line never qualifies. */
    public function testInconsistentLinesFailTheReply(): void
    {
        $hearers = ['0000A2C8' => 7];
        $seal = ['count' => 2, 'target' => null];

        foreach ([
            [self::line(0, null), self::line(0, null)],
            [self::line(0, null), self::line(1, null)],
            [self::line(0, null), self::line(1, 3)],
            [self::line(0, null), self::line(1, 2, '0001B3D9')],
            [self::line(0, null, '0000A2C8'), self::line(1, 2)],
            [self::line(0, null, null, 'cancelled'), self::line(1, 2)],
            [self::line(0, null), self::line(1, 2), self::line(2, 2)],
        ] as $rows) {
            $this->assertSame(DialogueRechat::REPLY_FAILED, DialogueRechat::checkReply($rows, $seal, $hearers)['state']);
        }
    }

    /** A whole batch sent before sealing existed still qualifies by the count every line carries, never by the row count. */
    public function testUnsealedBatchUsesItsOwnCount(): void
    {
        $hearers = ['0000A2C8' => 7];

        $this->assertSame(DialogueRechat::REPLY_PLAYED,
            DialogueRechat::checkReply([self::line(0, 2, '0000A2C8'), self::line(1, 2, '0000A2C8')], null, $hearers)['state']);
        $this->assertSame(DialogueRechat::REPLY_WAITING, DialogueRechat::checkReply([self::line(0, 2)], null, $hearers)['state']);
        $this->assertSame(DialogueRechat::REPLY_FAILED,
            DialogueRechat::checkReply([self::line(0, 2, '0000A2C8'), self::line(1, 2)], null, $hearers)['state']);
    }

    /** Only an exchange stored with boolean rechat_completion in conversational mode still has the retired opt-in. */
    public function testStoredCompletionOptInIsExact(): void
    {
        $this->assertTrue(DialogueRechatChoice::isUsed(['request_payload' => ['rechat_mode' => 'conversational', 'rechat_completion' => true]]));
        $this->assertFalse(DialogueRechatChoice::isUsed(['request_payload' => ['rechat_mode' => 'conversational']]));
        $this->assertFalse(DialogueRechatChoice::isUsed(['request_payload' => ['rechat_mode' => 'conversational', 'rechat_completion' => 'true']]));
        $this->assertFalse(DialogueRechatChoice::isUsed(['request_payload' => ['rechat_mode' => 'tight', 'rechat_completion' => true]]));
    }

    /** The completion report must be exactly the sealed count and name the final line the server delivered. */
    public function testCompletionReportMustNameTheSealedFinalLine(): void
    {
        $final = ['segment' => ['index' => 2, 'count' => 3]];
        $seal = ['count' => 3, 'target' => null];

        $this->assertSame(3, DialogueRechatChoice::completedCount(['count' => 3], $final, $seal));
        foreach ([
            'no seal' => [['count' => 3], $final, null],
            'other count' => [['count' => 2], $final, $seal],
            'extra field' => [['count' => 3, 'audio' => true], $final, $seal],
            'string count' => [['count' => '3'], $final, $seal],
            'not the final line' => [['count' => 3], ['segment' => ['index' => 1, 'count' => 3]], $seal],
            'streamed line' => [['count' => 3], ['segment' => ['index' => 2, 'count' => null]], $seal],
            'too many lines' => [['count' => 9], ['segment' => ['index' => 8, 'count' => 9]], ['count' => 9]],
            'not a report' => [true, $final, $seal],
        ] as $label => [$report, $segment, $sealed]) {
            $this->assertNull(DialogueRechatChoice::completedCount($report, $segment, $sealed), $label);
        }
    }

    /** The usual speaker is the first offered NPC, never a later candidate a report might prefer. */
    public function testUsualSpeakerIsTheFirstCandidate(): void
    {
        $offer = self::offer();

        $this->assertSame('0001A695', DialogueRechatChoice::usualSpeaker($offer));
    }

    /** An offer as DialogueRechatChoice::reserve() builds it: Lydia spoke, Faendal then Camilla in the usual order. */
    private static function offer(): array
    {
        return [
            'request_id' => 'req_00000000000000000000000001',
            'ordinal' => 1,
            'hearers' => ['0001A695' => 12, '0001A696' => 13],
            'speaker' => 'Lydia',
            'lines' => ['We should move on.', 'Faendal, what do you think?'],
            'candidates' => [
                ['rid' => '0001A695', 'character_id' => 12, 'name' => 'Faendal'],
                ['rid' => '0001A696', 'character_id' => 13, 'name' => 'Camilla'],
            ],
        ];
    }
}
