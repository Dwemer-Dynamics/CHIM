<?php

/**
 * Maps core_plugins: one row per server plugin found in the plugins folder.
 *
 * The folder holds the code; this row holds the decisions about it: the
 * installed version, whether it may run, its saved settings, and the recent
 * failures used to switch off a plugin that keeps breaking. A mod
 * plugin's code lives in the plugin store; store_path and folder_hash
 * name its active copy.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_plugins')]
class AbstractPlugin
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $id;

    #[ORM\Column(type: 'text')]
    protected string $name;

    #[ORM\Column(type: 'text')]
    protected string $version;

    #[ORM\Column(type: 'text')]
    protected string $state;

    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '{}'])]
    protected array $settings = [];

    #[ORM\Column(name: 'failure_count', type: 'integer', options: ['default' => 0])]
    protected int $failureCount = 0;

    #[ORM\Column(name: 'failures_since', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $failuresSince = null;

    #[ORM\Column(name: 'last_error', type: 'text', nullable: true)]
    protected ?string $lastError = null;

    #[ORM\Column(name: 'last_error_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $lastErrorAt = null;

    #[ORM\Column(type: 'text', options: ['default' => 'manual'])]
    protected string $source = 'manual';

    #[ORM\Column(name: 'folder_hash', type: 'text', nullable: true)]
    protected ?string $folderHash = null;

    #[ORM\Column(name: 'store_path', type: 'text', nullable: true)]
    protected ?string $storePath = null;

    #[ORM\Column(name: 'user_disabled', type: 'boolean', options: ['default' => false])]
    protected bool $userDisabled = false;

    #[ORM\Column(name: 'state_reason', type: 'text', nullable: true)]
    protected ?string $stateReason = null;

    #[ORM\Column(name: 'last_seen_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(name: 'installed_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $installedAt;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    /**
     * Creates the row of a newly found plugin.
     */
    public function __construct(string $id, string $name, string $version, string $state, DateTimeImmutable $now)
    {
        $this->id = $id;
        $this->name = $name;
        $this->version = $version;
        $this->state = $state;
        $this->installedAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Returns the plugin id, which is also its folder name.
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Returns the display name from the manifest.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Returns the installed version, which can be older than the folder's until an upgrade runs.
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    /**
     * Returns the stored state, one of the PluginState values.
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Returns the saved setting values by name; settings never saved are absent.
     *
     * @return array<string, mixed>
     */
    public function getSettings(): array
    {
        return $this->settings;
    }

    /**
     * Returns how many failures were counted since getFailuresSince().
     */
    public function getFailureCount(): int
    {
        return $this->failureCount;
    }

    /**
     * Returns when the current count of failures started, or null when there are none.
     */
    public function getFailuresSince(): ?DateTimeImmutable
    {
        return $this->failuresSince;
    }

    /**
     * Returns the last error message, kept until the plugin is enabled again.
     */
    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Returns when the last error happened.
     */
    public function getLastErrorAt(): ?DateTimeImmutable
    {
        return $this->lastErrorAt;
    }

    /**
     * Returns when the plugin was first found.
     */
    public function getInstalledAt(): DateTimeImmutable
    {
        return $this->installedAt;
    }

    /**
     * Returns when the row last changed.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    /**
     * Returns where the active copy came from: mod, bundled, manual or linked.
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * Returns the folder hash of the active mod copy, or null for other sources.
     */
    public function getFolderHash(): ?string
    {
        return $this->folderHash;
    }

    /**
     * Returns the folder of the active copy in the plugin store, or null when it lives in chim's plugins/ folder.
     */
    public function getStorePath(): ?string
    {
        return $this->storePath;
    }

    /**
     * Tells whether the user switched the plugin off; a sync never switches it back on.
     */
    public function isUserDisabled(): bool
    {
        return $this->userDisabled;
    }

    /**
     * Returns the short reason code of the current state (sync.md reasons), or null.
     */
    public function getStateReason(): ?string
    {
        return $this->stateReason;
    }

    /**
     * Returns when a sync from the game last listed the plugin.
     */
    public function getLastSeenAt(): ?DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    /**
     * Points the row at a new active copy: its source, and for a mod copy its folder hash and store folder.
     */
    public function setCopy(string $source, ?string $folderHash, ?string $storePath, DateTimeImmutable $now): void
    {
        $this->source = $source;
        $this->folderHash = $folderHash;
        $this->storePath = $storePath;
        $this->updatedAt = $now;
    }

    /**
     * Records or clears the user's choice to keep the plugin off.
     */
    public function setUserDisabled(bool $userDisabled, DateTimeImmutable $now): void
    {
        $this->userDisabled = $userDisabled;
        $this->updatedAt = $now;
    }

    /**
     * Records the reason code of the current state; null clears it.
     */
    public function setStateReason(?string $stateReason, DateTimeImmutable $now): void
    {
        $this->stateReason = $stateReason;
        $this->updatedAt = $now;
    }

    /**
     * Records that a sync listed the plugin.
     */
    public function setLastSeenAt(DateTimeImmutable $now): void
    {
        $this->lastSeenAt = $now;
    }

    /**
     * Records the name and version found in the plugin's folder.
     */
    public function setNameAndVersion(string $name, string $version, DateTimeImmutable $now): void
    {
        $this->name = $name;
        $this->version = $version;
        $this->updatedAt = $now;
    }

    /**
     * Changes the state, with an optional reason kept as the last error.
     */
    public function setState(string $state, ?string $reason, DateTimeImmutable $now): void
    {
        $this->state = $state;
        if ($reason !== null) {
            $this->lastError = $reason;
            $this->lastErrorAt = $now;
        }
        $this->updatedAt = $now;
    }

    /**
     * Replaces the saved setting values.
     *
     * @param array<string, mixed> $settings
     */
    public function setSettings(array $settings, DateTimeImmutable $now): void
    {
        $this->settings = $settings;
        $this->updatedAt = $now;
    }

    /**
     * Counts one failure; a failure older than the window starts a new count.
     */
    public function addFailure(string $error, DateTimeImmutable $now, int $windowSeconds): void
    {
        if ($this->failuresSince === null || $now->getTimestamp() - $this->failuresSince->getTimestamp() > $windowSeconds) {
            $this->failureCount = 0;
            $this->failuresSince = $now;
        }
        $this->failureCount++;
        $this->lastError = $error;
        $this->lastErrorAt = $now;
        $this->updatedAt = $now;
    }

    /**
     * Forgets the counted failures and the last error, for example when the user enables the plugin again.
     */
    public function clearFailures(DateTimeImmutable $now): void
    {
        $this->failureCount = 0;
        $this->failuresSince = null;
        $this->lastError = null;
        $this->lastErrorAt = null;
        $this->updatedAt = $now;
    }
}
