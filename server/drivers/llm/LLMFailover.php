<?php

/**
 * Runs one streamed LLM request on a connector and, when the provider fails, once more on a configured backup.
 *
 * This is opt-in: callers that keep using LLMWrapper::run() see no change.
 * The backup is tried only after a real provider failure (no connection,
 * timeout, an HTTP error of any status, a reply that is not valid, or no reply
 * text before the first-text deadline), only while the caller has not committed
 * anything the player can see, and only within the time the request allows in
 * total. Local configuration problems, request recorder failures and anything
 * the caller's own update code throws are never retried.
 *
 * Attempts run one after the other in this process. An attempt that is given up
 * is closed before the next one opens, so nothing it would still have sent can
 * reach the caller.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm;

use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\FirstTextTimeoutException;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Closure;
use ReflectionClass;

final class LLMFailover
{
    public const PRIMARY_ATTEMPT = 1;
    public const BACKUP_ATTEMPT = 2;

    private ?LLMWrapper $backup = null;
    private bool $usedBackup = false;

    /**
     * Wraps the first connector to ask and, when there is one, the way to create the connector asked second.
     *
     * The second connector is created only when it is needed, so one that is never
     * used costs nothing and its settings are checked at the moment of use.
     *
     * @param (Closure(): LLMWrapper)|null $createBackup Null switches the second attempt off.
     * @param float $firstTextDeadline Seconds the first attempt may take to send reply text before it is given up
     *                                 for the second; 0 or less waits as long as the request's own limits allow.
     *                                 It never applies without a second attempt.
     * @param bool $swapped True when the configured backup is asked first and the configured primary second.
     */
    public function __construct(
        private readonly LLMWrapper $primary,
        private readonly ?Closure $createBackup = null,
        private readonly float $firstTextDeadline = 0.0,
        private readonly bool $swapped = false,
    ) {
    }

    /**
     * Validates the dialogue connector asked first now and prepares an optional, distinct second connector for later.
     *
     * The primary connector is checked exactly as LLMWrapper::forDialogue() checks
     * it. A missing backup, or a backup that is the primary connector itself,
     * leaves the backup off. While the primary's newest requests all failed
     * (ConnectorHealth::isFailing()), a usable backup is asked first and the primary
     * second, so the player does not wait on a connector that is known to be failing.
     *
     * @throws DriverConfigurationException When the primary connector cannot be used.
     */
    public static function forDialogue(
        ?int $connectorId,
        ?int $backupConnectorId,
        ?LlmRequestRecorder $recorder = null,
        float $firstTextDeadline = 0.0
    ): self {
        $hasBackup = $connectorId !== null && $backupConnectorId !== null && $backupConnectorId > 0
            && $backupConnectorId !== $connectorId;
        if ($hasBackup && ConnectorHealth::isFailing($connectorId)) {
            try {
                $first = LLMWrapper::forDialogue($backupConnectorId, $recorder);
                Logger::log(Logger::INFO, 'LLMFailover', ['event' => 'backup_first', 'reason' => 'primary_failing']);

                return new self(
                    $first,
                    static fn (): LLMWrapper => LLMWrapper::forDialogue($connectorId, $recorder),
                    $firstTextDeadline,
                    true
                );
            } catch (DriverConfigurationException) {
                // An unusable backup cannot go first; in the usual order its failure is reported if it is ever needed.
            }
        }
        $primary = LLMWrapper::forDialogue($connectorId, $recorder);

        return new self(
            $primary,
            $hasBackup ? static fn (): LLMWrapper => LLMWrapper::forDialogue($backupConnectorId, $recorder) : null,
            $firstTextDeadline
        );
    }

    /**
     * Returns whether the last run() returned a reply that came from the configured backup connector.
     *
     * A backup attempt that failed or was cancelled does not count. When the backup
     * was asked first, a reply from that first attempt counts.
     */
    public function usedBackup(): bool
    {
        return $this->usedBackup;
    }

    /**
     * Runs the request like LLMWrapper::run(), trying the backup once when the primary provider fails.
     *
     * Before each attempt, $startAttempt is called with the attempt number and a
     * commit function, and returns the update callback for that attempt. It
     * should reset everything the previous attempt's updates built up (received
     * fields, held text, line splitting), because a backup starts its reply from
     * the beginning. The update callback must call the commit function right
     * before its first effect outside the request, such as sending a line to
     * the game; from then on a failure is reported as it is, never retried.
     * Returning false from the update callback cancels the request.
     *
     * The request's totalTimeout is one budget for both attempts, measured with
     * a monotonic clock, and each attempt's time limits are shortened to what is
     * left of it. Cancellation (the request's cancelWhen) and the time left are
     * checked again right before each attempt opens, after its update callback
     * (and the backup connector) were prepared, and the request is checked for
     * cancellation while it runs. No backup is prepared once the budget is spent.
     *
     * The first attempt is given up when it sends no reply text within the
     * first-text deadline, but only when a second attempt exists; it then counts
     * as a provider failure (FirstTextTimeoutException) and the second attempt
     * runs without that deadline. Nothing was committed at that point, because
     * nothing can be committed before text arrives.
     *
     * Log lines written here hold only fixed details (exception type, HTTP status,
     * driver names, reason categories), never exception messages, which may
     * repeat private prompt text echoed by a provider.
     *
     * The optional step callback works as in LLMWrapper::run() for each attempt;
     * like the update callback, it must commit before its first effect outside
     * the request.
     *
     * @param callable(int, Closure(): void): (callable(StreamResult): (bool|null)) $startAttempt
     * @param (callable(): (float|null))|null $onStep
     * @return LLMResponse|null The validated reply, or null when the request was cancelled.
     * @throws DriverException The provider failure that ended the request, or a configuration failure.
     */
    public function run(LLMRequest $request, callable $startAttempt, ?callable $onStep = null): ?LLMResponse
    {
        $deadline = hrtime(true) + (int) round($request->totalTimeout * 1e9);
        $committed = false;
        $commit = static function () use (&$committed): void {
            $committed = true;
        };
        $this->usedBackup = false;

        if (self::isCancelled($request)) {
            return null;
        }
        $onUpdate = $startAttempt(self::PRIMARY_ATTEMPT, $commit);
        // Preparing the attempt may take a moment, so cancellation and the time left are checked right before it opens.
        if (self::isCancelled($request)) {
            return null;
        }
        $secondsLeft = self::secondsLeft($deadline);
        if ($secondsLeft <= 0) {
            throw new DriverTimeoutException('The time limit of the request ran out before it was sent.');
        }
        $firstTextDeadline = $this->createBackup === null ? 0.0 : $this->firstTextDeadline;
        [$response, $failure] = $this->attempt($this->primary, $request->withTimeLimit($secondsLeft), $onUpdate, $onStep, $firstTextDeadline);
        if ($failure === null) {
            $this->usedBackup = $this->swapped && $response !== null;

            return $response;
        }

        // Without a backup, or once the caller has committed, the failure is reported as LLMWrapper::run() reports it.
        if ($this->createBackup === null) {
            throw $failure;
        }
        $details = ['primary' => $this->primary->getDriverName()] + self::describeFailure($failure);
        if ($committed) {
            self::logSkip(Logger::INFO, 'committed', $details);
            throw $failure;
        }
        if (self::isCancelled($request)) {
            self::logSkip(Logger::INFO, 'cancelled', $details);
            return null;
        }
        if (self::secondsLeft($deadline) <= 0) {
            self::logSkip(Logger::INFO, 'time_limit_reached', $details);
            throw $failure;
        }

        try {
            $this->backup ??= ($this->createBackup)();
        } catch (DriverConfigurationException $exception) {
            self::logSkip(Logger::ERROR, 'backup_unusable', $details + ['backup_error' => self::typeOf($exception)]);
            throw $failure;
        }
        $onUpdate = $startAttempt(self::BACKUP_ATTEMPT, $commit);
        // Creating the backup and its update callback may take a moment, so both checks are repeated right before it opens.
        if (self::isCancelled($request)) {
            self::logSkip(Logger::INFO, 'cancelled', $details);
            return null;
        }
        $secondsLeft = self::secondsLeft($deadline);
        if ($secondsLeft <= 0) {
            self::logSkip(Logger::INFO, 'time_limit_reached', $details);
            throw $failure;
        }

        DiagnosticEvents::record(DiagnosticEvents::LLM_FAILOVER, ['request_id' => $request->meta['request_id'] ?? null]);
        Logger::log(Logger::WARN, 'LLMFailover', [
            'event' => 'trying_backup',
            'backup' => $this->backup->getDriverName(),
            'seconds_left' => round($secondsLeft, 3),
        ] + $details);
        [$response, $backupFailure] = $this->attempt($this->backup, $request->withTimeLimit($secondsLeft), $onUpdate, $onStep, 0.0);
        if ($backupFailure !== null) {
            throw $backupFailure;
        }
        $this->usedBackup = !$this->swapped && $response !== null;

        return $response;
    }

    /**
     * Logs why the backup is not tried, with the fixed details of the primary failure.
     *
     * @param array<string, string|int|null> $details
     */
    private static function logSkip(int $level, string $reason, array $details): void
    {
        Logger::log($level, 'LLMFailover', ['event' => 'backup_skipped', 'reason' => $reason] + $details);
    }

    /**
     * Returns loggable details of a provider failure: its type, a reason category and the HTTP status.
     *
     * The message is left out on purpose, because providers may repeat the prompt in their errors.
     *
     * @return array{failure: string, category: string, http_status: int|null}
     */
    private static function describeFailure(DriverException $failure): array
    {
        $status = $failure instanceof DriverRequestException ? $failure->getHttpStatus() : null;

        return [
            'failure' => self::typeOf($failure),
            'category' => match (true) {
                $failure instanceof FirstTextTimeoutException => 'slow_first_text',
                $failure instanceof DriverTimeoutException => 'timeout',
                $failure instanceof ResponseParseException => 'invalid_reply',
                $status !== null && $status >= 400 => 'http_error',
                $failure->getPrevious() instanceof DriverRequestException => 'unreachable',
                default => 'request_failed',
            },
            'http_status' => $status,
        ];
    }

    /**
     * Returns the class name without its namespace.
     */
    private static function typeOf(object $value): string
    {
        return (new ReflectionClass($value))->getShortName();
    }

    /**
     * Opens and processes one attempt, separating provider failures from every other error.
     *
     * A provider failure is returned so the caller can decide about the backup.
     * Everything else, including whatever the update callback throws, is thrown
     * as it is. The connection is always released. With a positive first-text
     * deadline, an attempt that has sent no reply text by then is abandoned and
     * returned as a FirstTextTimeoutException; its connection is closed at once,
     * so none of its later output is read.
     *
     * @param callable(StreamResult): (bool|null) $onUpdate
     * @param (callable(): (float|null))|null $onStep
     * @return array{0: LLMResponse|null, 1: DriverException|null} The reply (null when cancelled) or the provider failure.
     */
    private function attempt(LLMWrapper $wrapper, LLMRequest $request, callable $onUpdate, ?callable $onStep, float $firstTextDeadline): array
    {
        try {
            $stream = $wrapper->open($request);
        } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
            // An ambient line that lost its slot must not trigger a second provider.
            return [null, null];
        } catch (DriverRequestException $exception) {
            // Only a failure of the transport itself means the provider could not be reached;
            // a request that cannot even be encoded would fail the same way on any connector.
            if ($exception->getPrevious() instanceof DriverRequestException) {
                return [null, $exception];
            }
            throw $exception;
        }

        $sawUpdate = false;
        try {
            while (!$stream->isComplete()) {
                try {
                    $result = $wrapper->process($stream);
                } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
                    return [null, null];
                } catch (DriverRequestException | ResponseParseException $exception) {
                    // The driver marks the stream failed for provider failures; anything thrown
                    // after a successful step (such as by the request recorder) is not one.
                    if ($stream->getState() === StreamState::Failed) {
                        return [null, $exception];
                    }
                    throw $exception;
                }
                $sawUpdate = $sawUpdate || $result->hasUpdates();
                if ($result->hasUpdates() && $onUpdate($result) === false) {
                    $wrapper->close($stream);
                }
                // A driver that never notes its first text still counts as started once it delivered an update.
                if ($firstTextDeadline > 0 && !$sawUpdate && !$stream->isComplete()
                    && $stream->getSecondsToFirstText() === null && $stream->getSecondsSinceStart() >= $firstTextDeadline) {
                    $reason = new FirstTextTimeoutException(sprintf(
                        'The connector sent no reply text within %.1f seconds.',
                        $firstTextDeadline
                    ));
                    $wrapper->abandon($stream, $reason);
                    Logger::log(Logger::WARN, 'LLMFailover', [
                        'event' => 'first_text_deadline',
                        'driver' => $wrapper->getDriverName(),
                        'deadline_seconds' => round($firstTextDeadline, 3),
                    ]);

                    return [null, $reason];
                }
                if ($onStep !== null && !$stream->isComplete()) {
                    $stream->limitWait($onStep());
                }
            }

            return [$stream->getResponse(), null];
        } finally {
            $wrapper->close($stream);
        }
    }

    /**
     * Returns whether the request's own cancellation check asks to stop.
     */
    private static function isCancelled(LLMRequest $request): bool
    {
        return $request->cancelWhen !== null && ($request->cancelWhen)() === true;
    }

    /**
     * Returns the seconds left before the shared deadline; zero or less once it has passed.
     *
     * Any positive remainder is a valid request limit; the HTTP layer rounds it up to a whole millisecond.
     */
    private static function secondsLeft(int $deadline): float
    {
        return ($deadline - hrtime(true)) / 1e9;
    }
}
