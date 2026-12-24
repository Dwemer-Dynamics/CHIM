<?php

/**
 * Provides the mapped persistence fields shared by server entities.
 *
 * The id sequence is server_id_seq. The edit API calls the
 * entity "server".
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_server')]
class AbstractServer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 255)]
    private string $version;

    #[ORM\Column(name: 'release_name', type: 'string', length: 255)]
    private string $releaseName;

    #[ORM\Column(name: 'release_date', type: 'date_immutable', nullable: true)]
    private ?DateTimeImmutable $releaseDate = null;

    // The latest check of the root page: "ok" or "pending", when it ran, and its lines.
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $status = null;

    #[ORM\Column(name: 'status_checked_at', type: PreciseDateTimeType::NAME, nullable: true)]
    private ?DateTimeImmutable $statusCheckedAt = null;

    // The last Doctrine migration applied, starting with Version00000000000001.
    #[ORM\Column(name: 'schema_version', type: 'text', nullable: true)]
    private ?string $schemaVersion = null;

    /** @var array<string, mixed> */
    #[ORM\Column(name: 'status_report', type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    private array $statusReport = [];

    /**
     * Creates the shared server state with its release information.
     */
    public function __construct(string $version, string $releaseName)
    {
        $this->version = $version;
        $this->releaseName = $releaseName;
    }

    /**
     * Returns the database identifier after the entity is persisted.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the server version.
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * Updates the server version.
     */
    public function setVersion(string $version): void
    {
        $this->version = $version;
    }

    /**
     * Returns the server release name.
     */
    public function getReleaseName(): string
    {
        return $this->releaseName;
    }

    /**
     * Updates the server release name.
     */
    public function setReleaseName(string $releaseName): void
    {
        $this->releaseName = $releaseName;
    }

    /**
     * Returns the release date, if known.
     */
    public function getReleaseDate(): ?DateTimeImmutable
    {
        return $this->releaseDate;
    }

    /**
     * Updates the release date.
     */
    public function setReleaseDate(?DateTimeImmutable $releaseDate): void
    {
        $this->releaseDate = $releaseDate;
    }

    /**
     * Returns the outcome of the latest status check, or null before the first one.
     */
    public function getStatus(): ?string
    {
        return $this->status;
    }

    /**
     * Returns when the latest status check ran.
     */
    public function getStatusCheckedAt(): ?DateTimeImmutable
    {
        return $this->statusCheckedAt;
    }

    /**
     * Returns the last database migration applied when the status was checked.
     */
    public function getSchemaVersion(): ?string
    {
        return $this->schemaVersion;
    }

    /**
     * Returns every line of the latest status check.
     *
     * @return array<string, mixed>
     */
    public function getStatusReport(): array
    {
        return $this->statusReport;
    }

    /**
     * Records the outcome of a status check, replacing the previous one.
     *
     * @param array<string, mixed> $report
     */
    public function recordStatus(string $status, ?string $schemaVersion, array $report, DateTimeImmutable $checkedAt): void
    {
        $this->status = $status;
        $this->schemaVersion = $schemaVersion;
        $this->statusReport = $report;
        $this->statusCheckedAt = $checkedAt;
    }
}
