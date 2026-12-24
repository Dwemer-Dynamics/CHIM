<?php

/**
 * Represents the player's rating of one stored reply, used by application code.
 *
 * It also owns the rules of a rating: the score range, the fixed tag list
 * and the length of the two free texts.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\ReplyRatingDAO;
use Chim\Core\Entities\Base\AbstractReplyRating;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class ReplyRating extends AbstractReplyRating
{
    use CopiesMappedEntity;

    public const MIN_RATING = 1;
    public const MAX_RATING = 5;
    public const MAX_NOTE_LENGTH = 2000;
    public const MAX_EXPECTED_REPLY_LENGTH = 4000;

    // The only tags a rating may carry, in the order the page shows them.
    public const TAGS = [
        'in_character',
        'out_of_character',
        'wrong_facts',
        'forgot_context',
        'too_long',
        'too_short',
        'repetitive',
        'wrong_tone',
        'bad_action',
        'great_line',
    ];

    /**
     * Returns the rules a page needs to build its rating form.
     *
     * @return array{min_rating: int, max_rating: int, tags: list<string>, max_note_length: int, max_expected_reply_length: int}
     */
    public static function rules(): array
    {
        return [
            'min_rating' => self::MIN_RATING,
            'max_rating' => self::MAX_RATING,
            'tags' => self::TAGS,
            'max_note_length' => self::MAX_NOTE_LENGTH,
            'max_expected_reply_length' => self::MAX_EXPECTED_REPLY_LENGTH,
        ];
    }

    /**
     * Checks submitted rating values and returns them in their stored form.
     *
     * Only "rating", "tags", "note" and "expected_reply" are accepted. The
     * score must be a whole number; tags must come from the fixed list and are
     * stored once each, in list order; the texts are trimmed.
     *
     * @param array<string, mixed> $values
     * @return array{rating: int, tags: list<string>, note: string, expected_reply: string}
     * @throws InvalidArgumentException When a value is missing, unknown or out of range.
     */
    public static function validate(array $values): array
    {
        $unknown = array_diff(array_keys($values), ['rating', 'tags', 'note', 'expected_reply']);
        if ($unknown !== []) {
            throw new InvalidArgumentException('A rating accepts only rating, tags, note and expected_reply.');
        }
        $rating = $values['rating'] ?? null;
        if (!is_int($rating) || $rating < self::MIN_RATING || $rating > self::MAX_RATING) {
            throw new InvalidArgumentException('rating must be a whole number from ' . self::MIN_RATING . ' to ' . self::MAX_RATING . '.');
        }

        $tags = $values['tags'] ?? [];
        if (!is_array($tags) || !array_is_list($tags) || array_diff($tags, self::TAGS) !== [] || count($tags) !== count(array_unique($tags))) {
            throw new InvalidArgumentException('tags must be a list of different tags from: ' . implode(', ', self::TAGS) . '.');
        }

        return [
            'rating' => $rating,
            'tags' => array_values(array_intersect(self::TAGS, $tags)),
            'note' => self::text($values, 'note', self::MAX_NOTE_LENGTH),
            'expected_reply' => self::text($values, 'expected_reply', self::MAX_EXPECTED_REPLY_LENGTH),
        ];
    }

    /**
     * Returns the rating of a log entry, or null when it has none.
     */
    public static function findByLogId(int $logId): ?self
    {
        $rating = ReplyRatingDAO::find($logId);

        return $rating === null ? null : self::copyOf($rating);
    }

    /**
     * Returns the ratings of several log entries, indexed by log ID.
     *
     * @param list<int> $logIds
     * @return array<int, self>
     */
    public static function findForLogs(array $logIds): array
    {
        return array_map(
            static fn (AbstractReplyRating $rating): self => self::copyOf($rating),
            ReplyRatingDAO::findForLogs($logIds)
        );
    }

    /**
     * Stores already validated values as the one rating of a log entry.
     *
     * @param array{rating: int, tags: list<string>, note: string, expected_reply: string} $values From validate().
     */
    public static function save(int $logId, array $values): self
    {
        return self::copyOf(ReplyRatingDAO::save(
            $logId,
            $values['rating'],
            $values['tags'],
            $values['note'],
            $values['expected_reply'],
            new DateTimeImmutable('now', new DateTimeZone('UTC'))
        ));
    }

    /**
     * Tells whether a playthrough with this ID exists, without reading its replies.
     */
    public static function playthroughExists(string $playthroughId): bool
    {
        return ReplyRatingDAO::playthroughExists($playthroughId);
    }

    /**
     * Removes the rating of a log entry. Returns false when it had none.
     */
    public static function remove(int $logId): bool
    {
        return ReplyRatingDAO::delete($logId);
    }

    /**
     * Lists the rated replies of a playthrough, newest reply first.
     *
     * @return list<array<string, mixed>> Rows as described in ReplyRatingDAO::ratedReplies().
     */
    public static function ratedReplies(
        string $playthroughId,
        ?DateTimeImmutable $from,
        int $limit,
        ?int $minRating = null,
        ?int $maxRating = null,
        int $replyLength = 0
    ): array {
        return ReplyRatingDAO::ratedReplies($playthroughId, $from, $limit, $minRating, $maxRating, $replyLength);
    }

    /**
     * Returns the rating as the API sends it.
     *
     * @return array{log_id: string, rating: int, tags: list<string>, note: string, expected_reply: string, created_at: string, updated_at: string}
     */
    public function toArray(): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'log_id' => (string) $this->getLogId(),
            'rating' => $this->getRating(),
            'tags' => $this->getTags(),
            'note' => $this->getNote(),
            'expected_reply' => $this->getExpectedReply(),
            'created_at' => $this->getCreatedAt()->setTimezone($utc)->format('Y-m-d\TH:i:s.uP'),
            'updated_at' => $this->getUpdatedAt()->setTimezone($utc)->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    /**
     * Reads an optional text value, trimmed, and refuses one that is not text or is too long.
     *
     * @param array<string, mixed> $values
     */
    private static function text(array $values, string $name, int $maxLength): string
    {
        $text = $values[$name] ?? '';
        if (!is_string($text)) {
            throw new InvalidArgumentException("{$name} must be text.");
        }
        $text = trim($text);
        if (mb_strlen($text) > $maxLength) {
            throw new InvalidArgumentException("{$name} must be at most {$maxLength} characters.");
        }

        return $text;
    }
}
