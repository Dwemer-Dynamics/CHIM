<?php

/**
 * Maps one speech, transcription or vision call: the text sent, the text that came back and how it ended.
 *
 * "input_text" is the line spoken (TTS) or the instruction given with the image (vision);
 * "output_text" is the transcript (STT) or the scene description (vision). Audio and images
 * are never stored, only their sizes in "details". API keys are never stored.
 * Rows are written by MediaRequestLogDAO with plain SQL; this mapping lets the edit API list and read them.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_media_request_log')]
#[ORM\Index(name: 'core_media_request_log_created_idx', columns: ['created_at'])]
#[ORM\Index(name: 'core_media_request_log_correlation_idx', columns: ['correlation_id'])]
class AbstractMediaRequestLog
{
    public const KIND_TTS = 'tts';
    public const KIND_STT = 'stt';
    public const KIND_VISION = 'vision';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    protected ?int $id = null;

    #[ORM\Column(name: 'created_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'duration_ms', type: 'integer')]
    protected int $durationMs;

    #[ORM\Column(type: 'text')]
    protected string $kind;

    #[ORM\Column(type: 'text')]
    protected string $status;

    #[ORM\Column(name: 'correlation_id', type: 'text', nullable: true)]
    protected ?string $correlationId;

    #[ORM\Column(name: 'connector_id', type: 'integer', nullable: true)]
    protected ?int $connectorId;

    #[ORM\Column(type: 'text')]
    protected string $driver;

    #[ORM\Column(type: 'text')]
    protected string $model;

    #[ORM\Column(name: 'input_text', type: 'text', nullable: true)]
    protected ?string $inputText;

    #[ORM\Column(name: 'output_text', type: 'text', nullable: true)]
    protected ?string $outputText;

    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    protected array $details;

    #[ORM\Column(name: 'error_message', type: 'text', nullable: true)]
    protected ?string $errorMessage;
}
