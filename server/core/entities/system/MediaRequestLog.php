<?php

/**
 * Stores one speech, transcription or vision call in core_media_request_log.
 *
 * Logging must never break a line of speech: any storage error is written to the
 * application log and the call carries on unrecorded.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\MediaRequestLogDAO;
use Chim\Core\Entities\Base\AbstractMediaRequestLog;
use Chim\Lib\Logger;
use DateTimeImmutable;
use Throwable;

final class MediaRequestLog
{
    /**
     * Records a call that has ended, tagged with the application request it belongs to.
     *
     * $started is the microtime(true) of the call's start. A null $error means it completed.
     *
     * @param array<string, mixed> $details Voice, language, sizes, HTTP status and other facts of the call.
     */
    public static function record(
        string $kind,
        float $started,
        ?int $connectorId,
        string $driver,
        string $model,
        ?string $inputText,
        ?string $outputText,
        array $details,
        ?Throwable $error = null
    ): void {
        try {
            MediaRequestLogDAO::add(
                new DateTimeImmutable(),
                (int) round((microtime(true) - $started) * 1000),
                $kind,
                $error === null ? AbstractMediaRequestLog::STATUS_COMPLETED : AbstractMediaRequestLog::STATUS_FAILED,
                Logger::requestId(),
                $connectorId,
                $driver,
                $model,
                $inputText,
                $outputText,
                $details,
                $error?->getMessage()
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'MediaRequestLog', "Could not record the {$kind} call: " . $exception->getMessage());
        }
    }
}
