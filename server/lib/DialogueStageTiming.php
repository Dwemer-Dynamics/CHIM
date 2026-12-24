<?php

/**
 * Times the stages of one NPC dialogue turn and writes them as one structured log line.
 *
 * api/v1/dialogue/request.php marks each stage with one call: begin() when the body is read, admitted() once the
 * line is accepted, mark() at each later stage, and emit() when the turn ends. Every stage is the milliseconds since
 * PHP started the HTTP request (REQUEST_TIME_FLOAT), measured with hrtime() after begin(). A stage keeps its first
 * time only, so marking it again (line 2, a backup attempt) changes nothing. Before admitted() nothing is kept,
 * so barks, greetings and comments that never admit an ordinary line write no timing.
 *
 * emit() also reads when the game fetched line 1 (core_message_queue.delivered_at) if it already did. The log line
 * is the per-turn record: `DialogueTiming turn {json} [request_id=...]`. Timing never changes the turn: a failure
 * here is swallowed.
 */
declare(strict_types=1);

namespace Chim\Lib;

use Chim\Core\Entities\System\QueuedMessage;
use Throwable;

final class DialogueStageTiming
{
    public const CLASSIFIER = 'DialogueTiming';

    private static ?int $startNs = null;
    private static float $startWall = 0.0;
    private static float $bootMs = 0.0;
    private static ?string $requestId = null;
    /** @var array<string, float> */
    private static array $stages = [];
    /** @var array<string, mixed> */
    private static array $notes = [];
    private static ?int $lineMessageId = null;

    /**
     * Starts the clock for a new request and forgets any earlier turn of this process.
     */
    public static function begin(): void
    {
        self::$startNs = hrtime(true);
        self::$startWall = microtime(true);
        $requestStart = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        // The time PHP spent before the body was read (bootstrap, routing), when the server API reports its start.
        self::$bootMs = is_float($requestStart) && $requestStart <= self::$startWall
            ? round((self::$startWall - $requestStart) * 1000, 1)
            : 0.0;
        self::$requestId = null;
        self::$stages = ['received' => self::$bootMs];
        self::$notes = [];
        self::$lineMessageId = null;
    }

    /**
     * Keys the turn by its request ID and marks the admitted stage; marks are ignored until this is called.
     */
    public static function admitted(string $requestId): void
    {
        if (self::$startNs === null || self::$requestId !== null) {
            return;
        }
        self::$requestId = $requestId;
        self::mark('admitted');
    }

    /**
     * Records the first time a stage of the admitted turn is reached; with $reached false, nothing is recorded yet.
     */
    public static function mark(string $stage, bool $reached = true): void
    {
        if (!$reached || self::$requestId === null || isset(self::$stages[$stage])) {
            return;
        }
        self::$stages[$stage] = round(self::$bootMs + (hrtime(true) - self::$startNs) / 1_000_000, 1);
    }

    /**
     * Keeps one extra value for the turn's log line, such as MiniMe's own call durations. The first value is kept.
     */
    public static function note(string $key, mixed $value): void
    {
        if (self::$requestId !== null && !array_key_exists($key, self::$notes)) {
            self::$notes[$key] = $value;
        }
    }

    /**
     * Marks line 1 as published and keeps its queue message, so emit() can tell when the game fetched it.
     */
    public static function published(int $messageId): void
    {
        if (self::$requestId === null || self::$lineMessageId !== null) {
            return;
        }
        self::$lineMessageId = $messageId;
        self::mark('line1_published');
    }

    /**
     * Writes the turn's one structured log line and ends the turn. Does nothing for a turn that was never admitted.
     */
    public static function emit(): void
    {
        if (self::$requestId === null) {
            return;
        }
        try {
            self::mark('end');
            $fetched = self::$lineMessageId === null ? null : QueuedMessage::findById(self::$lineMessageId)?->getDeliveredAt();
            if ($fetched !== null) {
                // Wall clock, as the queue stores it; the stages are monotonic. Both count from the same start.
                self::$stages['game_fetched'] = round(self::$bootMs + ((float) $fetched->format('U.u') - self::$startWall) * 1000, 1);
            }
            asort(self::$stages);
            $record = [
                'request_id' => self::$requestId,
                'outcome' => isset(self::$stages['reply_completed']) ? 'completed' : 'not_completed',
                'started_at' => gmdate('Y-m-d\TH:i:s', (int) self::$startWall) . sprintf('.%03dZ', (int) ((self::$startWall - floor(self::$startWall)) * 1000)),
                'line1_message_id' => self::$lineMessageId,
                'stages_ms' => self::$stages,
            ] + self::$notes;
            Logger::log(Logger::INFO, self::CLASSIFIER, 'turn ' . json_encode($record, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        } catch (Throwable $exception) {
            Logger::log(Logger::WARN, self::CLASSIFIER, 'Turn timing not written: ' . $exception::class);
        } finally {
            self::$requestId = null;
        }
    }
}
