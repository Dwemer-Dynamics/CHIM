<?php

/**
 * Holds the knowledge tags one NPC topic carries when that NPC reads Oghma articles (its reader tags).
 *
 * Rows come only from a catalog package import (reader_tags.json). tags is a comma-separated tag list in canonical form.
 * Retrieval joins them to the speaking NPC through its subject bindings (core_oghma_subject).
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_oghma_reader_tags')]
class AbstractOghmaReaderTags
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $topic;

    #[ORM\Column(type: 'text')]
    protected string $tags;

    #[ORM\Column(name: 'catalog_version', type: 'text')]
    protected string $catalogVersion;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the canonical topic of the NPC these tags belong to.
     */
    public function getTopic(): string
    {
        return $this->topic;
    }

    /**
     * Returns the tags as a comma-separated list.
     */
    public function getTags(): string
    {
        return $this->tags;
    }
}
