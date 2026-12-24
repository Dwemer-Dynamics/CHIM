<?php

/**
 * Stores the authored additions to one Oghma topic, kept apart from the supplied article.
 *
 * kind says what the row is, and is set by the server when the row is
 * created: "addition" when a supplied article has the same topic, so its
 * text is appended to the article and its tags join the article's tags at
 * the same level; "custom_only" when no supplied article has the topic, so
 * the row is a whole topic of its own.
 *
 * source says who wrote the row: "manual" for an author in the editor,
 * "import" for a row stored from an uploaded file, "legacy" for an addition
 * taken over from an older installation after review (the library pages show
 * import and legacy as Custom, manual as Manual). Gameplay sources are
 * reserved and not written yet. provenance keeps where an
 * imported row came from; retrieval never reads it.
 *
 * plugin_id names the plugin that owns a row: one from its "content.lore"
 * (provenance {"plugin": <id>} too) or one it wrote through core()->oghma()
 * or its own SQL. Prompts read a plugin's rows only while it is enabled.
 *
 * The four text and tag columns may each be empty. An empty addition behaves
 * exactly like the supplied article alone.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_oghma_custom')]
#[ORM\Index(name: 'core_oghma_custom_kind_idx', columns: ['kind'])]
#[ORM\Index(name: 'core_oghma_custom_plugin_idx', columns: ['plugin_id'])]
class AbstractOghmaCustom
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $topic;

    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(type: 'text')]
    protected string $source;

    #[ORM\Column(name: 'basic_text', type: 'text', nullable: true)]
    protected ?string $basicText = null;

    #[ORM\Column(name: 'basic_tags', type: 'text', nullable: true)]
    protected ?string $basicTags = null;

    #[ORM\Column(name: 'advanced_text', type: 'text', nullable: true)]
    protected ?string $advancedText = null;

    #[ORM\Column(name: 'advanced_tags', type: 'text', nullable: true)]
    protected ?string $advancedTags = null;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $provenance = [];

    #[ORM\Column(name: 'plugin_id', type: 'text', nullable: true)]
    protected ?string $pluginId = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the canonical topic key the additions belong to.
     */
    public function getTopic(): string
    {
        return $this->topic;
    }

    /**
     * Returns "addition" for additions to a supplied article, or "custom_only" for a topic of its own.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * Returns who wrote the row: "manual" or "legacy".
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * Returns the authored basic text, or null when there is none.
     */
    public function getBasicText(): ?string
    {
        return $this->basicText;
    }

    /**
     * Returns the authored tags for the basic level, or null when there are none.
     */
    public function getBasicTags(): ?string
    {
        return $this->basicTags;
    }

    /**
     * Returns the authored advanced text, or null when there is none.
     */
    public function getAdvancedText(): ?string
    {
        return $this->advancedText;
    }

    /**
     * Returns the authored tags for the advanced level, or null when there are none.
     */
    public function getAdvancedTags(): ?string
    {
        return $this->advancedTags;
    }

    /**
     * Returns where an imported row came from; empty for rows written here.
     *
     * @return array<string, mixed>
     */
    public function getProvenance(): array
    {
        return $this->provenance;
    }

    /**
     * Returns the id of the plugin that owns the row, or null for a row an author or an upload made.
     */
    public function getPluginId(): ?string
    {
        return $this->pluginId;
    }

    /**
     * Returns when the row was first stored.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns when the row was last changed.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
