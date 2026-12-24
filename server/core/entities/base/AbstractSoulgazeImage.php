<?php

/**
 * One picture or video of the Soulgaze gallery (core_soulgaze_image); the file is cache/soulgaze-gallery/<image_id>.<ext>.
 *
 * source says how it came: 'scene' (the Soulgaze key's describe), 'capture' (a place capture), 'portrait' (an NPC
 * capture), 'action' (the Use Soul Gaze action), 'upload', or 'reimagine' / 'animate' (made from parent_image_id
 * with prompt). playthrough_id is the playthrough a game frame came from, '' for an upload. subject_* and
 * location_name record what the frame was of; description is the vision text, editable on the gallery page.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_soulgaze_image')]
#[ORM\Index(name: 'core_soulgaze_image_created_idx', columns: ['created_at'])]
class AbstractSoulgazeImage
{
    #[ORM\Id]
    #[ORM\Column(name: 'image_id', type: 'string', length: 36)]
    protected string $imageId;

    #[ORM\Column(type: 'string', length: 16)]
    protected string $source;

    #[ORM\Column(name: 'playthrough_id', type: 'string', length: 36, options: ['default' => ''])]
    protected string $playthroughId = '';

    #[ORM\Column(name: 'subject_kind', type: 'string', length: 16, nullable: true)]
    protected ?string $subjectKind = null;

    #[ORM\Column(name: 'subject_id', type: 'bigint', nullable: true)]
    protected ?int $subjectId = null;

    #[ORM\Column(name: 'subject_name', type: 'text', nullable: true)]
    protected ?string $subjectName = null;

    #[ORM\Column(name: 'location_name', type: 'text', nullable: true)]
    protected ?string $locationName = null;

    #[ORM\Column(type: 'bigint', nullable: true)]
    protected ?int $gamets = null;

    #[ORM\Column(type: 'string', length: 32)]
    protected string $mime;

    #[ORM\Column(type: 'integer')]
    protected int $bytes;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $width = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    protected ?int $height = null;

    #[ORM\Column(type: 'string', length: 64, options: ['fixed' => true])]
    protected string $sha256;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $description = null;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $prompt = null;

    #[ORM\Column(name: 'parent_image_id', type: 'string', length: 36, nullable: true)]
    protected ?string $parentImageId = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $updatedAt;

    /**
     * Returns the image's id.
     */
    public function getImageId(): string
    {
        return $this->imageId;
    }
}
