<?php

/**
 * Records one request sent to an LLM, with everything needed to send it again and the result it got.
 *
 * "request" is the LLMRequest definition (messages, format, limits, options)
 * and "request_body" the exact body the driver sent, so a stored request can be
 * analysed or replayed later. API keys are never stored.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_llm_request_log')]
#[ORM\Index(name: 'core_llm_request_log_created_idx', columns: ['created_at'])]
#[ORM\Index(name: 'core_llm_request_log_correlation_idx', columns: ['correlation_id'])]
#[ORM\Index(name: 'core_llm_request_log_replay_idx', columns: ['replay_of_id'])]
class AbstractLlmRequestLog
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'finished_at', type: PreciseDateTimeType::NAME, nullable: true)]
    protected ?DateTimeImmutable $finishedAt = null;

    #[ORM\Column(name: 'duration_ms', type: 'integer', nullable: true)]
    protected ?int $durationMs = null;

    // Milliseconds from sending the request to the first generated text; null when no text arrived.
    #[ORM\Column(name: 'first_token_ms', type: 'integer', nullable: true)]
    protected ?int $firstTokenMs = null;

    #[ORM\Column(type: 'text')]
    protected string $status = self::STATUS_RUNNING;

    #[ORM\Column(type: 'text', nullable: true)]
    protected ?string $purpose = null;

    #[ORM\Column(name: 'correlation_id', type: 'text', nullable: true)]
    protected ?string $correlationId = null;

    #[ORM\Column(name: 'replay_of_id', type: 'bigint', nullable: true)]
    protected ?int $replayOfId = null;

    #[ORM\Column(name: 'connector_id', type: 'integer', nullable: true)]
    protected ?int $connectorId = null;

    #[ORM\Column(type: 'text')]
    protected string $driver;

    #[ORM\Column(type: 'text')]
    protected string $model;

    #[ORM\Column(name: 'connector_settings', type: 'json', options: ['jsonb' => true])]
    protected array $connectorSettings = [];

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $request = [];

    #[ORM\Column(name: 'request_body', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $requestBody = null;

    #[ORM\Column(name: 'http_status', type: 'integer', nullable: true)]
    protected ?int $httpStatus = null;

    #[ORM\Column(name: 'response_content', type: 'text', nullable: true)]
    protected ?string $responseContent = null;

    #[ORM\Column(name: 'response_data', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $responseData = null;

    #[ORM\Column(name: 'response_envelope', type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $responseEnvelope = null;

    #[ORM\Column(name: 'finish_reason', type: 'text', nullable: true)]
    protected ?string $finishReason = null;

    #[ORM\Column(type: 'json', nullable: true, options: ['jsonb' => true])]
    protected ?array $usage = null;

    #[ORM\Column(name: 'prompt_tokens', type: 'integer', nullable: true)]
    protected ?int $promptTokens = null;

    #[ORM\Column(name: 'completion_tokens', type: 'integer', nullable: true)]
    protected ?int $completionTokens = null;

    #[ORM\Column(name: 'total_tokens', type: 'integer', nullable: true)]
    protected ?int $totalTokens = null;

    #[ORM\Column(type: 'float', nullable: true)]
    protected ?float $cost = null;

    #[ORM\Column(name: 'error_class', type: 'text', nullable: true)]
    protected ?string $errorClass = null;

    #[ORM\Column(name: 'error_message', type: 'text', nullable: true)]
    protected ?string $errorMessage = null;

    /**
     * Creates the record of a request that has just been sent.
     *
     * @param array<string, mixed> $connectorSettings Connector settings without the API key.
     * @param array<string, mixed> $request The replayable request definition.
     * @param array<string, mixed>|null $requestBody
     */
    public function __construct(
        DateTimeImmutable $createdAt,
        string $driver,
        string $model,
        ?int $connectorId,
        array $connectorSettings,
        array $request,
        ?array $requestBody,
        ?string $purpose,
        ?string $correlationId,
        ?int $replayOfId
    ) {
        $this->createdAt = $createdAt;
        $this->driver = $driver;
        $this->model = $model;
        $this->connectorId = $connectorId;
        $this->connectorSettings = $connectorSettings;
        $this->request = $request;
        $this->requestBody = $requestBody;
        $this->purpose = $purpose;
        $this->correlationId = $correlationId;
        $this->replayOfId = $replayOfId;
    }

    /**
     * Stores how the request ended and what came back.
     *
     * @param array<string, mixed>|null $responseData
     * @param array<string, mixed>|null $responseEnvelope
     * @param array<string, mixed>|null $usage
     */
    public function recordResult(
        string $status,
        DateTimeImmutable $finishedAt,
        int $durationMs,
        ?int $httpStatus,
        ?string $responseContent,
        ?array $responseData,
        ?array $responseEnvelope,
        ?string $finishReason,
        ?array $usage,
        ?string $errorClass,
        ?string $errorMessage,
        ?int $firstTokenMs = null
    ): void {
        $this->status = $status;
        $this->finishedAt = $finishedAt;
        $this->durationMs = $durationMs;
        $this->firstTokenMs = $firstTokenMs;
        $this->httpStatus = $httpStatus;
        $this->responseContent = $responseContent;
        $this->responseData = $responseData;
        $this->responseEnvelope = $responseEnvelope;
        $this->finishReason = $finishReason;
        $this->usage = $usage;
        $this->promptTokens = self::intOrNull($usage['prompt_tokens'] ?? null);
        $this->completionTokens = self::intOrNull($usage['completion_tokens'] ?? null);
        $this->totalTokens = self::intOrNull($usage['total_tokens'] ?? null);
        $this->cost = is_numeric($usage['cost'] ?? null) ? (float) $usage['cost'] : null;
        $this->errorClass = $errorClass;
        $this->errorMessage = $errorMessage;
    }

    /**
     * Returns the log entry ID.
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Returns when the request was sent.
     */
    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * Returns when the request ended, or null while it is running.
     */
    public function getFinishedAt(): ?DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * Returns how long the request took in milliseconds, or null while it is running.
     */
    public function getDurationMs(): ?int
    {
        return $this->durationMs;
    }

    /**
     * Returns the milliseconds from sending the request to its first generated text, or null when none arrived.
     */
    public function getFirstTokenMs(): ?int
    {
        return $this->firstTokenMs;
    }

    /**
     * Returns "running", "completed", "failed" or "cancelled".
     */
    public function getStatus(): string
    {
        return $this->status;
    }

    /**
     * Returns what the request was for, such as "dialogue".
     */
    public function getPurpose(): ?string
    {
        return $this->purpose;
    }

    /**
     * Returns the ID of the application request this one belongs to, if any.
     */
    public function getCorrelationId(): ?string
    {
        return $this->correlationId;
    }

    /**
     * Returns the ID of the log entry this one repeated, or null for an original request.
     */
    public function getReplayOfId(): ?int
    {
        return $this->replayOfId;
    }

    /**
     * Returns the connector the request was sent through.
     */
    public function getConnectorId(): ?int
    {
        return $this->connectorId;
    }

    /**
     * Returns the driver name.
     */
    public function getDriver(): string
    {
        return $this->driver;
    }

    /**
     * Returns the model the connector was set to.
     */
    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Returns the connector settings as they were, without the API key.
     *
     * @return array<string, mixed>
     */
    public function getConnectorSettings(): array
    {
        return $this->connectorSettings;
    }

    /**
     * Returns the replayable request definition.
     *
     * @return array<string, mixed>
     */
    public function getRequest(): array
    {
        return $this->request;
    }

    /**
     * Returns the exact body sent to the provider.
     *
     * @return array<string, mixed>|null
     */
    public function getRequestBody(): ?array
    {
        return $this->requestBody;
    }

    /**
     * Returns the HTTP status of the provider's answer.
     */
    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    /**
     * Returns the text the model generated.
     */
    public function getResponseContent(): ?string
    {
        return $this->responseContent;
    }

    /**
     * Returns the fields the response parser validated.
     *
     * @return array<string, mixed>|null
     */
    public function getResponseData(): ?array
    {
        return $this->responseData;
    }

    /**
     * Returns the provider details of the answer (id, model, finish reason, usage).
     *
     * @return array<string, mixed>|null
     */
    public function getResponseEnvelope(): ?array
    {
        return $this->responseEnvelope;
    }

    /**
     * Returns why the provider stopped generating.
     */
    public function getFinishReason(): ?string
    {
        return $this->finishReason;
    }

    /**
     * Returns the usage details as the provider reported them.
     *
     * @return array<string, mixed>|null
     */
    public function getUsage(): ?array
    {
        return $this->usage;
    }

    /**
     * Returns the prompt token count.
     */
    public function getPromptTokens(): ?int
    {
        return $this->promptTokens;
    }

    /**
     * Returns the generated token count.
     */
    public function getCompletionTokens(): ?int
    {
        return $this->completionTokens;
    }

    /**
     * Returns the total token count.
     */
    public function getTotalTokens(): ?int
    {
        return $this->totalTokens;
    }

    /**
     * Returns the cost reported by the provider, in the provider's currency (usually USD).
     */
    public function getCost(): ?float
    {
        return $this->cost;
    }

    /**
     * Returns the class name of the error that ended the request, if it failed.
     */
    public function getErrorClass(): ?string
    {
        return $this->errorClass;
    }

    /**
     * Returns the message of the error that ended the request, if it failed.
     */
    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    /**
     * Converts a provider number to an integer, or null when it is not numeric.
     */
    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
