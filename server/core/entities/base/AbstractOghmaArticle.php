<?php

/**
 * Stores one supplied Oghma article: a Skyrim knowledge topic from the pinned catalog package.
 *
 * Articles are shared by every NPC and playthrough. They are only written by
 * the explicit catalog import, never by generic CRUD, so the supplied text
 * stays exactly as the package gives it; authored additions live in
 * core_oghma_custom under the same topic.
 *
 * Each article has two levels of text. basic_text is what most people know;
 * advanced_text is what an expert knows. basic_tags and advanced_tags list
 * the knowledge tags that grant each level, comma separated, where !tag denies
 * the level to an NPC that has the tag. aliases and retrieval_phrases are the
 * other names under which the topic is found in a player's line. keywords
 * and category describe the article and never grant access. row_sha256 is
 * the package checksum of the row, so a later import can tell which rows changed.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_oghma_article')]
class AbstractOghmaArticle
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $topic;

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    protected string $aliases = '';

    #[ORM\Column(name: 'retrieval_phrases', type: 'text', options: ['default' => ''])]
    protected string $retrievalPhrases = '';

    #[ORM\Column(name: 'basic_text', type: 'text', options: ['default' => ''])]
    protected string $basicText = '';

    #[ORM\Column(name: 'basic_tags', type: 'text', options: ['default' => ''])]
    protected string $basicTags = '';

    #[ORM\Column(name: 'advanced_text', type: 'text', options: ['default' => ''])]
    protected string $advancedText = '';

    #[ORM\Column(name: 'advanced_tags', type: 'text', options: ['default' => ''])]
    protected string $advancedTags = '';

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    protected string $keywords = '';

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    protected string $category = '';

    #[ORM\Column(name: 'catalog_version', type: 'text')]
    protected string $catalogVersion;

    #[ORM\Column(name: 'row_sha256', type: 'string', length: 64)]
    protected string $rowSha256;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the canonical topic key, such as "whiterun" or "aerin's_house".
     */
    public function getTopic(): string
    {
        return $this->topic;
    }

    /**
     * Returns the other names of the topic, comma separated.
     */
    public function getAliases(): string
    {
        return $this->aliases;
    }

    /**
     * Returns extra phrases that point at the topic in a player's line, comma separated.
     */
    public function getRetrievalPhrases(): string
    {
        return $this->retrievalPhrases;
    }

    /**
     * Returns the text most people know about the topic.
     */
    public function getBasicText(): string
    {
        return $this->basicText;
    }

    /**
     * Returns the knowledge tags that grant the basic text, comma separated.
     */
    public function getBasicTags(): string
    {
        return $this->basicTags;
    }

    /**
     * Returns the text an expert knows about the topic.
     */
    public function getAdvancedText(): string
    {
        return $this->advancedText;
    }

    /**
     * Returns the knowledge tags that grant the advanced text, comma separated.
     */
    public function getAdvancedTags(): string
    {
        return $this->advancedTags;
    }

    /**
     * Returns descriptive keywords of the article; they never grant access.
     */
    public function getKeywords(): string
    {
        return $this->keywords;
    }

    /**
     * Returns the catalog category, such as "lore" or "whiterun".
     */
    public function getCategory(): string
    {
        return $this->category;
    }

    /**
     * Returns the catalog version that last wrote this row.
     */
    public function getCatalogVersion(): string
    {
        return $this->catalogVersion;
    }

    /**
     * Returns the package checksum of this row.
     */
    public function getRowSha256(): string
    {
        return $this->rowSha256;
    }

    /**
     * Returns when the article was first imported.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns when an import last changed the article.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
