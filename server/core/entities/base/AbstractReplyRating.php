<?php

/**
 * Records what the player thought of one reply stored in the LLM request log.
 *
 * The row is keyed by the log entry it rates, so a reply has at most one
 * rating. It holds the score and the player's remarks only; the prompt and
 * the reply stay in core_llm_request_log.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_reply_rating')]
class AbstractReplyRating
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    #[ORM\Column(name: 'log_id', type: 'bigint')]
    protected int $logId;

    #[ORM\Column(type: 'smallint')]
    protected int $rating;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $tags = [];

    #[ORM\Column(type: 'text')]
    protected string $note = '';

    #[ORM\Column(name: 'expected_reply', type: 'text')]
    protected string $expectedReply = '';

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Creates the rating of a log entry at the given moment.
     *
     * @param list<string> $tags
     */
    public function __construct(int $logId, int $rating, array $tags, string $note, string $expectedReply, DateTimeImmutable $now)
    {
        $this->logId = $logId;
        $this->createdAt = $now;
        $this->change($rating, $tags, $note, $expectedReply, $now);
    }

    /**
     * Replaces the score and remarks, keeping when the rating was first made.
     *
     * @param list<string> $tags
     */
    public function change(int $rating, array $tags, string $note, string $expectedReply, DateTimeImmutable $now): void
    {
        $this->rating = $rating;
        $this->tags = $tags;
        $this->note = $note;
        $this->expectedReply = $expectedReply;
        $this->updatedAt = $now;
    }

    /**
     * Returns the ID of the rated log entry.
     */
    public function getLogId(): int
    {
        return $this->logId;
    }

    /**
     * Returns the score, from 1 (worst) to 5 (best).
     */
    public function getRating(): int
    {
        return $this->rating;
    }

    /**
     * Returns the chosen tags.
     *
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    /**
     * Returns the player's note, or an empty text.
     */
    public function getNote(): string
    {
        return $this->note;
    }

    /**
     * Returns what the player says the reply should have been, or an empty text.
     */
    public function getExpectedReply(): string
    {
        return $this->expectedReply;
    }

    /**
     * Returns when the reply was first rated.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns when the rating was last saved.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
