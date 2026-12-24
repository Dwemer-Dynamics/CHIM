<?php

/**
 * A deferred event waiting to be handed to one plugin by the plugin-events worker.
 *
 * When a deferred hook fires, one row is added for each enabled plugin
 * that declared the hook. A delivered row is deleted. A failed delivery is
 * retried later, waiting longer each time; after too many attempts the row
 * keeps failed_at and its last error so someone can look at it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_plugin_events')]
#[ORM\Index(name: 'core_plugin_events_due_idx', columns: ['available_at'])]
class AbstractPluginEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'plugin_id', type: 'text')]
    protected string $pluginId;

    #[ORM\Column(type: 'text')]
    protected string $hook;

    /** @var array<string, mixed> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $payload = [];

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $attempts = 0;

    #[ORM\Column(name: 'last_error', type: 'text', nullable: true)]
    protected ?string $lastError = null;

    #[ORM\Column(name: 'available_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $availableAt;

    #[ORM\Column(name: 'failed_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $failedAt = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    /**
     * Returns the id of the row.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the plugin the event is for.
     */
    public function getPluginId(): string
    {
        return $this->pluginId;
    }

    /**
     * Returns the deferred hook, such as "npc.registered".
     */
    public function getHook(): string
    {
        return $this->hook;
    }

    /**
     * Returns the stored payload, as DeferredEvent::toArray() wrote it.
     *
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * Returns how many deliveries failed so far.
     */
    public function getAttempts(): int
    {
        return $this->attempts;
    }

    /**
     * Returns the error of the last failed delivery.
     */
    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Returns when the next delivery may be tried.
     */
    public function getAvailableAt(): DateTimeImmutable
    {
        return $this->availableAt;
    }

    /**
     * Returns when chim gave up on the event, or null while it is still retried.
     */
    public function getFailedAt(): ?DateTimeImmutable
    {
        return $this->failedAt;
    }

    /**
     * Returns when the event fired.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }
}
