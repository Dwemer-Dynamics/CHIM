<?php

/**
 * Checks rating a stored reply, editing and removing the rating, its validation and the rating summary.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\System\DialogueResponses;
use Chim\Core\Entities\System\ReplyRating;
use Chim\Managers\ReplyReview\ReplyReview;
use Chim\Core\DbManager\Database;
use Chim\Tests\Llm\Support\ReplyLogFixture;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Exception\DriverException;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplyRatingTest extends TestCase
{
    private ReplyLogFixture $fixture;
    private ReplyReview $review;

    /**
     * Starts each test on an empty database with two playthroughs.
     */
    protected function setUp(): void
    {
        $this->fixture = ReplyLogFixture::create();
        $this->review = new ReplyReview(null, $this->fixture->lockDirectory);
    }

    /**
     * A reply is rated with a score, tags and both texts, and the list of the page shows the score.
     */
    public function testRatesAReplyAndListsItsScore(): void
    {
        $logId = (string) $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');
        self::assertNull($this->review->rating(ReplyLogFixture::PLAYTHROUGH, $logId)['rating']);

        $answer = $this->review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, [
            'rating' => 4,
            'tags' => ['great_line', 'in_character'],
            'note' => '  Fits her.  ',
            'expected_reply' => ' Well met, traveller. ',
        ]);

        self::assertSame($logId, $answer['log_id']);
        self::assertSame(4, $answer['rating']['rating']);
        // Tags come back in the order of the fixed list, texts without the spaces around them.
        self::assertSame(['in_character', 'great_line'], $answer['rating']['tags']);
        self::assertSame('Fits her.', $answer['rating']['note']);
        self::assertSame('Well met, traveller.', $answer['rating']['expected_reply']);
        self::assertSame(ReplyRating::TAGS, $answer['rules']['tags']);
        self::assertSame($answer['rating'], $this->review->rating(ReplyLogFixture::PLAYTHROUGH, $logId)['rating']);

        $item = DialogueResponses::page(ReplyLogFixture::PLAYTHROUGH)['items'][0];
        self::assertSame(4, $item['rating']);
        self::assertNull($item['replay_of_id']);
        self::assertSame(1, $item['connector_id']);
    }

    /**
     * Rating again changes the one rating of the reply and keeps when it was first made.
     */
    public function testEditingKeepsOneRatingPerReply(): void
    {
        $logId = (string) $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');
        $first = $this->review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, ['rating' => 5, 'tags' => ['great_line'], 'note' => 'Good.'])['rating'];

        $second = $this->review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, ['rating' => 2])['rating'];

        self::assertSame(2, $second['rating']);
        self::assertSame([], $second['tags']);
        self::assertSame('', $second['note']);
        self::assertSame($first['created_at'], $second['created_at']);
        self::assertGreaterThanOrEqual($first['updated_at'], $second['updated_at']);
        self::assertSame(1, (int) $this->fixture->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM core_reply_rating'));
    }

    /**
     * On PostgreSQL the table built by its migration keeps the score range, stores tags as JSONB and loses a
     * rating with its log entry, and rating, editing, the summary and the replay mark work there too.
     */
    public function testRatingsKeepTheirRulesOnPostgres(): void
    {
        $schema = PostgresTestSchema::create();
        if ($schema === null) {
            self::markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        try {
            $fixture = new ReplyLogFixture(Database::getEntityManager(), false);
            $review = new ReplyReview(null, $fixture->lockDirectory);
            $logId = (string) $fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');
            $replayId = (string) $fixture->addReplay((int) $logId);

            $review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, ['rating' => 2, 'tags' => ['too_long'], 'note' => 'Long.']);
            $saved = $review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, ['rating' => 4, 'tags' => ['great_line', 'in_character']])['rating'];
            $review->rate(ReplyLogFixture::PLAYTHROUGH, $replayId, ['rating' => 5]);

            self::assertSame([4, ['in_character', 'great_line'], ''], [$saved['rating'], $saved['tags'], $saved['note']]);
            self::assertSame('array', $schema->connection->fetchOne('SELECT jsonb_typeof(tags) FROM core_reply_rating WHERE log_id = ?', [(int) $logId]));
            $summary = $review->summary(ReplyLogFixture::PLAYTHROUGH, ['days' => '7']);
            self::assertSame([2, 4.5], [$summary['total'], $summary['average']]);
            self::assertSame(['in_character' => 1, 'great_line' => 1], $summary['groups'][1]['tags']);
            $items = array_column(DialogueResponses::page(ReplyLogFixture::PLAYTHROUGH)['items'], null, 'log_id');
            self::assertSame([4, 5, 'not_sent'], [$items[$logId]['rating'], $items[$replayId]['rating'], $items[$replayId]['dialogue_status']]);

            try {
                $schema->connection->executeStatement('UPDATE core_reply_rating SET rating = 6 WHERE log_id = ?', [(int) $logId]);
                self::fail('A score of 6 should break the table check.');
            } catch (DriverException $exception) {
                // 23514 is PostgreSQL's code for a broken CHECK constraint.
                self::assertSame('23514', $exception->getSQLState());
            }
            $schema->connection->executeStatement('DELETE FROM core_llm_request_log WHERE id = ?', [(int) $replayId]);
            self::assertSame(1, (int) $schema->connection->fetchOne('SELECT COUNT(*) FROM core_reply_rating'));
        } finally {
            $schema->drop();
        }
    }

    /**
     * A first rating saved while another page has just stored one replaces it instead of failing.
     */
    public function testSavingOverARatingStoredElsewhereReplacesIt(): void
    {
        $logId = (string) $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');
        self::assertNull($this->review->rating(ReplyLogFixture::PLAYTHROUGH, $logId)['rating']);
        // Another page's save lands after this one read "not rated".
        $this->fixture->entityManager->getConnection()->insert('core_reply_rating', [
            'log_id' => (int) $logId, 'rating' => 2, 'tags' => '["too_long"]', 'note' => 'Other tab.', 'expected_reply' => '',
            'created_at' => '2026-11-20 10:00:00.000000+00:00', 'updated_at' => '2026-11-20 10:00:00.000000+00:00',
        ]);

        $saved = $this->review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, ['rating' => 5, 'tags' => ['great_line']])['rating'];

        self::assertSame([5, ['great_line'], ''], [$saved['rating'], $saved['tags'], $saved['note']]);
        self::assertStringStartsWith('2026-11-20T10:00:00', $saved['created_at']);
        self::assertSame(1, (int) $this->fixture->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM core_reply_rating'));
    }

    /**
     * A rating is removed, and removing it again is not an error.
     */
    public function testRemovesARating(): void
    {
        $logId = (string) $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');
        $this->review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, ['rating' => 3]);

        self::assertNull($this->review->removeRating(ReplyLogFixture::PLAYTHROUGH, $logId)['rating']);
        self::assertNull($this->review->removeRating(ReplyLogFixture::PLAYTHROUGH, $logId)['rating']);
        self::assertNull($this->review->rating(ReplyLogFixture::PLAYTHROUGH, $logId)['rating']);
        self::assertNull(DialogueResponses::page(ReplyLogFixture::PLAYTHROUGH)['items'][0]['rating']);
    }

    /**
     * Values outside the rules are refused and nothing is stored.
     *
     * @param array<string, mixed> $values
     */
    #[DataProvider('invalidRatings')]
    public function testRefusesInvalidRatings(array $values): void
    {
        $logId = (string) $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');

        try {
            $this->review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, $values);
            self::fail('The rating should have been refused.');
        } catch (InvalidArgumentException) {
            self::assertNull(ReplyRating::findByLogId((int) $logId));
        }
    }

    /**
     * Lists rating bodies that must be refused.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidRatings(): array
    {
        return [
            'no score' => [['tags' => ['great_line']]],
            'score below the range' => [['rating' => 0]],
            'score above the range' => [['rating' => 6]],
            'score as text' => [['rating' => '3']],
            'score with decimals' => [['rating' => 3.5]],
            'unknown tag' => [['rating' => 3, 'tags' => ['brilliant']]],
            'tag given twice' => [['rating' => 3, 'tags' => ['too_long', 'too_long']]],
            'tags that are not a list' => [['rating' => 3, 'tags' => ['a' => 'too_long']]],
            'tags as text' => [['rating' => 3, 'tags' => 'too_long']],
            'note that is not text' => [['rating' => 3, 'note' => 12]],
            'note too long' => [['rating' => 3, 'note' => str_repeat('a', ReplyRating::MAX_NOTE_LENGTH + 1)]],
            'wanted reply too long' => [['rating' => 3, 'expected_reply' => str_repeat('a', ReplyRating::MAX_EXPECTED_REPLY_LENGTH + 1)]],
            'unknown field' => [['rating' => 3, 'reply' => 'Copied text.']],
        ];
    }

    /**
     * A rating cannot reach a reply through another playthrough, an unknown playthrough or a malformed ID.
     */
    public function testRatingStaysInsideItsPlaythrough(): void
    {
        $logId = (string) $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');

        $this->assertEditError(404, fn () => $this->review->rate(ReplyLogFixture::OTHER_PLAYTHROUGH, $logId, ['rating' => 1]));
        $this->assertEditError(404, fn () => $this->review->rate('33333333-3333-4333-8333-333333333333', $logId, ['rating' => 1]));
        $this->assertEditError(404, fn () => $this->review->rating(ReplyLogFixture::PLAYTHROUGH, '999'));
        $this->assertEditError(404, fn () => $this->review->removeRating(ReplyLogFixture::OTHER_PLAYTHROUGH, $logId));
        self::assertNull(ReplyRating::findByLogId((int) $logId));

        $this->expectException(InvalidArgumentException::class);
        $this->review->rate(ReplyLogFixture::PLAYTHROUGH, '1 OR 1=1', ['rating' => 1]);
    }

    /**
     * The summary counts and averages ratings per connector, model and purpose, for the chosen period and playthrough.
     */
    public function testSummaryCountsAndAveragesPerConnectorAndModel(): void
    {
        $now = new DateTimeImmutable('2026-11-20 12:00:00 UTC');
        $recent = $now->modify('-2 days');
        $rate = function (string $playthrough, int $connector, string $model, DateTimeImmutable $at, int $rating, array $tags = []): void {
            $logId = (string) $this->fixture->addReply($playthrough, 'Line.', $connector, $model, $at);
            $this->review->rate($playthrough, $logId, ['rating' => $rating, 'tags' => $tags]);
        };
        $rate(ReplyLogFixture::PLAYTHROUGH, 1, 'model-a', $recent, 5, ['great_line']);
        $rate(ReplyLogFixture::PLAYTHROUGH, 1, 'model-a', $recent, 4, ['great_line', 'too_long']);
        $rate(ReplyLogFixture::PLAYTHROUGH, 1, 'model-a', $recent, 4);
        $rate(ReplyLogFixture::PLAYTHROUGH, 1, 'model-a', $now->modify('-40 days'), 1, ['wrong_facts']);
        $rate(ReplyLogFixture::PLAYTHROUGH, 2, 'model-b', $recent, 2, ['wrong_tone']);
        $rate(ReplyLogFixture::PLAYTHROUGH, 2, 'model-b', $recent, 1);
        $rate(ReplyLogFixture::OTHER_PLAYTHROUGH, 1, 'model-a', $recent, 5);
        // An unrated reply is not part of any count.
        $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Unrated.', 1, 'model-a', $recent);

        $all = $this->review->summary(ReplyLogFixture::PLAYTHROUGH, [], $now);

        self::assertSame(6, $all['total']);
        self::assertSame(2.83, $all['average']);
        self::assertNull($all['days']);
        self::assertFalse($all['truncated']);
        self::assertCount(2, $all['groups']);
        [$best, $worst] = $all['groups'];
        self::assertSame([1, 'model-a', 'dialogue', 4, 3.5], [$best['connector_id'], $best['model'], $best['purpose'], $best['count'], $best['average']]);
        self::assertSame([1 => 1, 2 => 0, 3 => 0, 4 => 2, 5 => 1], $best['scores']);
        self::assertSame(['wrong_facts' => 1, 'too_long' => 1, 'great_line' => 2], $best['tags']);
        self::assertSame([2, 'model-b', 2, 1.5], [$worst['connector_id'], $worst['model'], $worst['count'], $worst['average']]);
        self::assertSame(['wrong_tone' => 1], $worst['tags']);

        $month = $this->review->summary(ReplyLogFixture::PLAYTHROUGH, ['days' => '30'], $now);

        self::assertSame(30, $month['days']);
        self::assertSame(5, $month['total']);
        self::assertSame(3.2, $month['average']);
        self::assertSame([3, 4.33], [$month['groups'][0]['count'], $month['groups'][0]['average']]);
        self::assertSame([1 => 0, 2 => 0, 3 => 0, 4 => 2, 5 => 1], $month['groups'][0]['scores']);

        $day = $this->review->summary(ReplyLogFixture::PLAYTHROUGH, ['days' => '1'], $now);
        self::assertSame([0, null, []], [$day['total'], $day['average'], $day['groups']]);
    }

    /**
     * The summary refuses other periods, other options and unknown playthroughs.
     */
    public function testSummaryRefusesOtherOptions(): void
    {
        foreach ([['days' => '2'], ['days' => 7], ['days' => '7', 'limit' => '5'], ['from' => '2026-01-01']] as $query) {
            try {
                $this->review->summary(ReplyLogFixture::PLAYTHROUGH, $query);
                self::fail('The summary options should have been refused: ' . json_encode($query));
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertEditError(404, fn () => $this->review->summary('33333333-3333-4333-8333-333333333333', []));
    }

    /**
     * The generic edit API lists ratings but cannot write them, so the rules of the rating routes cannot be bypassed.
     */
    public function testCatalogListsRatingsReadOnly(): void
    {
        $logId = (string) $this->fixture->addReply(ReplyLogFixture::PLAYTHROUGH, 'Well met.');
        $this->review->rate(ReplyLogFixture::PLAYTHROUGH, $logId, ['rating' => 4, 'tags' => ['great_line']]);
        $editor = new EntityEditor($this->fixture->entityManager);

        self::assertSame(['list', 'read'], $editor->describe('reply-rating')['operations']);
        self::assertSame(['log_id'], $editor->describe('reply-rating')['key']);
        $listed = $editor->list('reply-rating', [])['items'][0];
        self::assertSame(4, $listed['rating']);
        self::assertSame(['great_line'], $listed['tags']);
        $this->assertEditError(405, fn () => $editor->create('reply-rating', ['log_id' => 99, 'rating' => 9]));
        $this->assertEditError(405, fn () => $editor->update('reply-rating', [$logId], ['rating' => 9]));
        $this->assertEditError(405, fn () => $editor->delete('reply-rating', [$logId]));
    }

    /**
     * Runs an action that must be refused with the given status.
     */
    private function assertEditError(int $status, callable $action): void
    {
        try {
            $action();
            self::fail("An edit error with status {$status} was expected.");
        } catch (EditError $error) {
            self::assertSame($status, $error->getStatus(), $error->getMessage());
        }
    }
}
