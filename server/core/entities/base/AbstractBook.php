<?php

/**
 * Stores one readable text: a book, note or letter, with its title and full content.
 *
 * A book is the same in every playthrough, so it has no playthrough_id; each
 * read is a book.read context event naming the book_id, so it
 * follows the save timeline like any other event. source says where the text
 * comes from and source_key identifies it within that source, so each text is
 * stored once:
 *
 * - "game": a book record of a plugin. source_key is "<plugin>:<base_id>",
 *   such as "skyrim.esm:0001AFEF", and plugin and base_id hold the two parts.
 * - "dynamic": reserved for notes and letters written outside the game, such
 *   as by an NPC. Nothing writes them yet; they will leave plugin and base_id
 *   empty and use their own source_key.
 *
 * content is the text as the game shows it, markup such as <p> or [pagebreak]
 * included. metadata keeps optional details, such as the skill or spell a
 * book teaches.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_book')]
#[ORM\UniqueConstraint(name: 'core_book_source_idx', columns: ['source', 'source_key'])]
#[ORM\Index(name: 'core_book_title_idx', columns: ['title'])]
class AbstractBook
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(type: 'text')]
    protected string $source;

    #[ORM\Column(name: 'source_key', type: 'text')]
    protected string $sourceKey;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $plugin = null;

    #[ORM\Column(name: 'base_id', type: 'text', nullable: true)]
    protected ?string $baseId = null;

    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(type: 'text')]
    protected string $title;

    #[ORM\Column(type: 'text')]
    protected string $content;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $metadata = [];

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the database ID.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns where the text comes from: "game" for a plugin record, "dynamic" for text written outside the game.
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * Returns the key that identifies the text within its source.
     */
    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }

    /**
     * Returns the canonical plugin name of a game book, or null for other sources.
     */
    public function getPlugin(): ?string
    {
        return $this->plugin;
    }

    /**
     * Returns the FormID local to the plugin of a game book, or null for other sources.
     */
    public function getBaseId(): ?string
    {
        return $this->baseId;
    }

    /**
     * Returns "book" for a bound book or "note" for a note, letter or scroll.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * Returns the title the game shows.
     */
    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Returns the full text as the game shows it, markup included.
     */
    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * Returns optional details, such as the skill or spell the book teaches.
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * Returns when the text was first stored.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns when the text was last stored or changed.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
