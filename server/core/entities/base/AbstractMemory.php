<?php

/**
 * Stores one long-term memory of a playthrough: a summarized context window, or a copied diary, thought or letter.
 *
 * gamets and gametm are the moment the memory belongs to, so loading an
 * earlier save deletes the memories after it. source_type and source_key say
 * what produced it, and together with episode they can only occur once, which
 * keeps every source from entering memory twice. character_ids lists the
 * characters who lived it; owner_character_id marks a private memory, such as
 * a diary, that only its owner remembers. emotion, importance and memory_type
 * say how the memory felt, how much it mattered and what kind of event it
 * was; memory search uses them to order what it found. plugin_id names
 * the plugin that added the memory (null for core's own); while that
 * plugin is not enabled nobody recalls it, and it returns when it is.
 *
 * The table also has search columns that are not mapped here, because only
 * SQL reads and writes them (see MemoryDAO::search()): search_fts, a
 * full-text vector PostgreSQL generates from text and tags, and
 * embedding_384 with embedding_model and embedded_at.
 * The memory-embedding worker fills embedding_384 for minime-384 only.
 * Loading the vectors into every memory object would only cost time.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_memory')]
#[ORM\UniqueConstraint(name: 'core_memory_source_idx', columns: ['playthrough_id', 'source_type', 'source_key', 'episode'])]
#[ORM\Index(name: 'core_memory_time_idx', columns: ['playthrough_id', 'gamets'])]
#[ORM\Index(name: 'core_memory_owner_idx', columns: ['owner_character_id'])]
class AbstractMemory
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(type: 'bigint')]
    protected int $gametm;

    #[ORM\Column(name: 'from_gamets', type: 'bigint')]
    protected int $fromGamets;

    #[ORM\Column(name: 'source_type', type: 'text')]
    protected string $sourceType;

    #[ORM\Column(name: 'source_key', type: 'text')]
    protected string $sourceKey;

    #[ORM\Column(name: 'source_id_from', type: 'bigint', nullable: true)]
    protected ?int $sourceIdFrom = null;

    #[ORM\Column(name: 'source_id_to', type: 'bigint', nullable: true)]
    protected ?int $sourceIdTo = null;

    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    protected int $episode = 1;

    #[ORM\Column(name: 'owner_character_id', type: 'integer', nullable: true)]
    protected ?int $ownerCharacterId = null;

    /** @var array<int, int> */
    #[ORM\Column(name: 'character_ids', type: 'json', options: ['jsonb' => true, 'default' => '[]'])]
    protected array $characterIds = [];

    #[ORM\Column(name: 'location_id', type: 'bigint', nullable: true)]
    protected ?int $locationId = null;

    #[ORM\Column(type: 'text')]
    protected string $text;

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    protected string $tags = '';

    #[ORM\Column(type: 'text', options: ['default' => ''])]
    protected string $emotion = '';

    #[ORM\Column(type: 'float', options: ['default' => 0.5])]
    protected float $importance = 0.5;

    #[ORM\Column(name: 'memory_type', type: 'text', options: ['default' => 'experience'])]
    protected string $memoryType = 'experience';

    // 'active', or 'forgotten' from the Memories page: kept so no worker writes it again, but never recalled.
    #[ORM\Column(type: 'text', options: ['default' => 'active'])]
    protected string $status = 'active';

    // Counts edits from the Memories page, so a stale edit is refused.
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $revision = 0;

    // The plugin that added the memory; null for core's own memories.
    #[ORM\Column(name: 'plugin_id', type: 'text', nullable: true)]
    protected ?string $pluginId = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    /**
     * Returns the database ID.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the playthrough the memory belongs to.
     */
    public function getPlaythroughId(): string
    {
        return $this->playthroughId;
    }

    /**
     * Returns the game time the memory belongs to.
     */
    public function getGamets(): int
    {
        return $this->gamets;
    }

    /**
     * Returns the PC clock time (ns since boot) that orders the memory's moment within one gamets.
     */
    public function getGametm(): int
    {
        return $this->gametm;
    }

    /**
     * Returns where the memory's time span starts; the same as getGamets() for copied entries.
     */
    public function getFromGamets(): int
    {
        return $this->fromGamets;
    }

    /**
     * Returns the kind of source that produced the memory, such as "context" or "diary".
     */
    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    /**
     * Returns the key of the source row or window that produced the memory.
     */
    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }

    /**
     * Returns the position of the memory among the episodes of the same source.
     */
    public function getEpisode(): int
    {
        return $this->episode;
    }

    /**
     * Returns the owner of a private memory, or null for a shared one.
     */
    public function getOwnerCharacterId(): ?int
    {
        return $this->ownerCharacterId;
    }

    /**
     * Returns the plugin that added the memory, or null for one core made.
     */
    public function getPluginId(): ?string
    {
        return $this->pluginId;
    }

    /**
     * Returns the characters who lived the memory.
     *
     * @return array<int, int>
     */
    public function getCharacterIds(): array
    {
        return $this->characterIds;
    }

    /**
     * Returns the memory text.
     */
    public function getText(): string
    {
        return $this->text;
    }

    /**
     * Returns the memory tags, separated by commas.
     */
    public function getTags(): string
    {
        return $this->tags;
    }

    /**
     * Returns how the memory felt, as one of Memory::EMOTIONS, or '' when it has no clear emotion.
     */
    public function getEmotion(): string
    {
        return $this->emotion;
    }

    /**
     * Returns how much the memory mattered, from 0 (routine) to 1 (life-changing).
     */
    public function getImportance(): float
    {
        return $this->importance;
    }

    /**
     * Returns what kind of event the memory is, as one of Memory::TYPES.
     */
    public function getMemoryType(): string
    {
        return $this->memoryType;
    }
}
