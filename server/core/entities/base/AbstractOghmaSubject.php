<?php

/**
 * Binds one base NPC record (plugin, local FormID) to the Oghma topic that is the article about that NPC.
 *
 * Rows come only from a catalog package import (origin "package"). The topic is a supplied article or a
 * custom-only topic; there is no foreign key, so no import or edit removes a binding by cascade. Retrieval
 * reads the bindings of the speaking NPC's base records to leave that NPC's own article out of its prompt.
 * The release schema creates the table with its checks.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_oghma_subject')]
#[ORM\Index(name: 'core_oghma_subject_topic_idx', columns: ['topic'])]
class AbstractOghmaSubject
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $plugin;

    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 8)]
    protected string $formid;

    #[ORM\Column(type: 'text')]
    protected string $topic;

    #[ORM\Column(type: 'text')]
    protected string $origin;

    #[ORM\Column(name: 'catalog_version', type: 'text')]
    protected string $catalogVersion;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the canonical (lower-case) plugin name of the base record.
     */
    public function getPlugin(): string
    {
        return $this->plugin;
    }

    /**
     * Returns the base record's FormID local to its plugin, eight upper-case hexadecimal digits.
     */
    public function getFormid(): string
    {
        return $this->formid;
    }

    /**
     * Returns the canonical topic of the NPC's article.
     */
    public function getTopic(): string
    {
        return $this->topic;
    }

    /**
     * Returns where the binding came from; "package" for a catalog import.
     */
    public function getOrigin(): string
    {
        return $this->origin;
    }

    /**
     * Returns the catalog version of the package that last wrote the binding.
     */
    public function getCatalogVersion(): string
    {
        return $this->catalogVersion;
    }
}
