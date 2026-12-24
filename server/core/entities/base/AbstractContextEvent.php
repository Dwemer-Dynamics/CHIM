<?php

/**
 * Stores one game event recorded for the dialogue context of a playthrough.
 *
 * gamets is game time (days passed × 10,000,000). gametm is the PC's
 * monotonic clock in nanoseconds since boot, taken when the event happened;
 * it only orders events within one gamets and resets on reboot. Both come
 * from the game; recorded_at is only the server's audit time. Characters are stored by
 * character_id, never by runtime ID, except the player, who is not an NPC and
 * is stored as {"player": true}. The location is the LocationManager's
 * location_id. The original payload is kept unchanged for tracing.
 * expires_gamets is the game time from which a short-lived event is no longer
 * offered to prompts; most events have none.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_context_event')]
#[ORM\Index(name: 'core_context_event_time_idx', columns: ['playthrough_id', 'gamets', 'gametm'])]
#[ORM\Index(name: 'core_context_event_type_idx', columns: ['playthrough_id', 'event_type', 'gamets', 'gametm'])]
#[ORM\Index(name: 'core_context_event_status_idx', columns: ['playthrough_id', 'dialogue_status', 'gamets', 'gametm'])]
#[ORM\Index(name: 'core_context_event_request_idx', columns: ['request_id'])]
#[ORM\Index(name: 'core_context_event_chain_idx', columns: ['chain_id'])]
#[ORM\Index(name: 'core_context_event_reanimation_idx', columns: ['playthrough_id', 'gamets'], options: ['where' => "(payload->>'action') IN ('reanimate', 'reanimated', 'reanimation_end')"])]
#[ORM\Index(name: 'core_context_event_expiry_idx', columns: ['playthrough_id', 'expires_gamets'], options: ['where' => 'expires_gamets IS NOT NULL'])]
class AbstractContextEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'playthrough_id', type: 'guid')]
    protected string $playthroughId;

    #[ORM\Column(name: 'event_type', type: 'text')]
    protected string $eventType;

    #[ORM\Column(type: 'bigint')]
    protected int $gamets;

    #[ORM\Column(type: 'bigint')]
    protected int $gametm;

    #[ORM\Column(name: 'recorded_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $recordedAt;

    #[ORM\Column(name: 'dialogue_status', type: 'text', nullable: true)]
    protected ?string $dialogueStatus;

    /** @var array<int, array{character_id?: int, player?: true, role: string, rid?: string}> */
    #[ORM\Column(name: 'characters_present', type: 'json', options: ['jsonb' => true])]
    protected array $charactersPresent;

    #[ORM\Column(name: 'location_id', type: 'bigint', nullable: true)]
    protected ?int $locationId;

    /** @var array<int, array{character_id?: int, player?: true, rid?: string}> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $party;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $payload;

    #[ORM\Column(name: 'context_metadata', type: 'json', options: ['jsonb' => true])]
    protected array $contextMetadata;

    #[ORM\Column(name: 'request_id', type: 'text', nullable: true)]
    protected ?string $requestId;

    #[ORM\Column(name: 'chain_id', type: 'text', nullable: true)]
    protected ?string $chainId;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    #[ORM\Column(name: 'expires_gamets', type: 'bigint', nullable: true)]
    protected ?int $expiresGamets = null;

    /**
     * Creates one event row from already validated and resolved values.
     *
     * @param array<int, array{character_id?: int, player?: true, role: string, rid?: string}> $charactersPresent
     * @param array<int, array{character_id?: int, player?: true, rid?: string}> $party
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $contextMetadata
     * @param int|null $expiresGamets The game time from which the event is no longer offered to prompts.
     */
    public function __construct(
        string $playthroughId,
        string $eventType,
        int $gamets,
        int $gametm,
        ?string $dialogueStatus,
        array $charactersPresent,
        ?int $locationId,
        array $party,
        array $payload,
        array $contextMetadata,
        ?string $requestId,
        ?string $chainId,
        DateTimeImmutable $recordedAt,
        ?int $expiresGamets = null,
    ) {
        $this->playthroughId = $playthroughId;
        $this->eventType = $eventType;
        $this->gamets = $gamets;
        $this->gametm = $gametm;
        $this->dialogueStatus = $dialogueStatus;
        $this->charactersPresent = $charactersPresent;
        $this->locationId = $locationId;
        $this->party = $party;
        $this->payload = $payload;
        $this->contextMetadata = $contextMetadata;
        $this->requestId = $requestId;
        $this->chainId = $chainId;
        $this->recordedAt = $recordedAt;
        $this->updatedAt = $recordedAt;
        $this->expiresGamets = $expiresGamets;
    }

    /**
     * Returns the database ID.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns the playthrough the event belongs to.
     */
    public function getPlaythroughId(): string
    {
        return $this->playthroughId;
    }

    /**
     * Returns the event type, one of ContextEventType's values.
     */
    public function getEventType(): string
    {
        return $this->eventType;
    }

    /**
     * Returns the in-game time of the event.
     */
    public function getGamets(): int
    {
        return $this->gamets;
    }

    /**
     * Returns the PC clock time of the event (ns since boot); it only orders events within one gamets.
     */
    public function getGametm(): int
    {
        return $this->gametm;
    }

    /**
     * Returns when the server recorded the event; it is not game time.
     */
    public function getRecordedAt(): DateTimeImmutable
    {
        return $this->recordedAt;
    }

    /**
     * Returns the dialogue status, or null for events that are not dialogue.
     */
    public function getDialogueStatus(): ?string
    {
        return $this->dialogueStatus;
    }

    /**
     * Returns the characters taking part, with their role in the event.
     *
     * @return array<int, array{character_id?: int, player?: true, role: string, rid?: string}>
     */
    public function getCharactersPresent(): array
    {
        return $this->charactersPresent;
    }

    /**
     * Returns the stable location ID, when the event has one.
     */
    public function getLocationId(): ?int
    {
        return $this->locationId;
    }

    /**
     * Returns the player's party at the time of the event.
     *
     * @return array<int, array{character_id?: int, player?: true, rid?: string}>
     */
    public function getParty(): array
    {
        return $this->party;
    }

    /**
     * Returns the event as the game described it.
     *
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * Returns the server's notes on the event, such as unresolved references or how a line became spoken.
     *
     * @return array<string, mixed>
     */
    public function getContextMetadata(): array
    {
        return $this->contextMetadata;
    }

    /**
     * Returns the MessageHandler request ID, when the event came with one.
     */
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * Returns the conversation chain, when the event belongs to one.
     */
    public function getChainId(): ?string
    {
        return $this->chainId;
    }

    /**
     * Returns the game time from which the event is no longer offered to prompts, or null when it never expires.
     */
    public function getExpiresGamets(): ?int
    {
        return $this->expiresGamets;
    }
}
