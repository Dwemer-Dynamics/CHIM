<?php

/**
 * Lets the player judge stored NPC replies: rate them, see which connector scores best, and compare connectors.
 *
 * Rating and comparison are limited to replies in one playthrough. Explanations
 * can also inspect any recorded request from the global request-log view. A
 * comparison sends a recorded request again through LlmRequestReplayer; the
 * answer only becomes a new log entry and is never queued for the game.
 * Actions that cost a provider call are serialized. See README.md in this directory.
 */
declare(strict_types=1);

namespace Chim\Managers\ReplyReview;

use Chim\Managers\PromptManager\PromptWording;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\Entities\System\DialogueResponses;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Core\Entities\System\ReplyRating;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\CapturingLlmRequestRecorder;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Drivers\Llm\Logging\LlmRequestReplayer;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

final class ReplyReview
{
    // Value of the X-Chim-Request header the page sends with every change.
    public const MARKER = 'reply-review';
    public const MAX_REPLAYS = 12;
    public const SUMMARY_PERIODS = [1, 7, 30, 90];
    public const SUMMARY_ROW_LIMIT = 5000;
    public const INSIGHT_PURPOSE = 'reply.rating.insight';
    public const INSIGHT_MIN_RATINGS = 5;
    public const INSIGHT_EXAMPLES = 12;
    public const EXPLANATION_QUESTION_LENGTH = 2000;

    private const INSIGHT_REPLY_LENGTH = 600;
    private const INSIGHT_REMARK_LENGTH = 300;
    private const SHOWN_REPLY_LENGTH = 8000;
    private const INSIGHT_INSTRUCTIONS = 'You review how well the characters of a role-playing game speak. '
        . 'The player scored some of their lines from 1 (bad) to 5 (good), sometimes with tags, a note, or the line they wanted instead. ';

    private const INSIGHT_FORMAT = 'Answer in plain text of at most 200 words: a short list titled "Works well", a short list titled "Works badly", '
        . 'then one sentence of advice. Do not repeat whole lines and do not invent examples.';

    /** @var Closure(int, LlmRequestRecorder): LLMWrapper */
    private readonly Closure $wrapperFor;
    private readonly string $lockDirectory;

    /**
     * Creates the manager.
     *
     * @param Closure(int, LlmRequestRecorder): LLMWrapper|null $wrapperFor Builds the wrapper of a connector with the
     *        given recorder; tests pass scripted ones. By default the connector is loaded and checked as a dialogue connector.
     * @param string|null $lockDirectory Where the per-playthrough lock files live; the server cache by default.
     */
    public function __construct(?Closure $wrapperFor = null, ?string $lockDirectory = null)
    {
        $this->wrapperFor = $wrapperFor
            ?? static fn (int $connectorId, LlmRequestRecorder $recorder): LLMWrapper => LLMWrapper::forDialogue($connectorId, $recorder);
        $this->lockDirectory = $lockDirectory ?? dirname(__DIR__, 2) . '/cache';
    }

    /**
     * Returns the rating of one reply (or null) with the rules of the rating form.
     *
     * @return array{playthrough_id: string, log_id: string, rating: array<string, mixed>|null, rules: array<string, mixed>}
     */
    public function rating(string $playthroughId, string $logId): array
    {
        $this->ownedReply($playthroughId, $logId);

        return $this->ratingAnswer($playthroughId, $logId, ReplyRating::findByLogId((int) $logId));
    }

    /**
     * Saves the player's rating of one reply, replacing an earlier one.
     *
     * @param array<string, mixed> $values rating, and optionally tags, note and expected_reply.
     * @return array{playthrough_id: string, log_id: string, rating: array<string, mixed>|null, rules: array<string, mixed>}
     * @throws InvalidArgumentException When a value is not accepted.
     */
    public function rate(string $playthroughId, string $logId, array $values): array
    {
        $this->ownedReply($playthroughId, $logId);
        $rating = ReplyRating::save((int) $logId, ReplyRating::validate($values));

        return $this->ratingAnswer($playthroughId, $logId, $rating);
    }

    /**
     * Removes the rating of one reply; removing a rating that is not there succeeds too.
     *
     * @return array{playthrough_id: string, log_id: string, rating: null, rules: array<string, mixed>}
     */
    public function removeRating(string $playthroughId, string $logId): array
    {
        $this->ownedReply($playthroughId, $logId);
        ReplyRating::remove((int) $logId);

        return $this->ratingAnswer($playthroughId, $logId, null);
    }

    /**
     * Summarises the ratings of a playthrough per connector, model and purpose.
     *
     * The period counts back from now by the time each reply was recorded.
     * Groups come best average first, then by number of ratings.
     *
     * @param array<string, mixed> $query Only "days": 1, 7, 30 or 90; absent means all time.
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the query holds anything else.
     */
    public function summary(string $playthroughId, array $query, ?DateTimeImmutable $now = null): array
    {
        $days = $query['days'] ?? null;
        if (array_diff(array_keys($query), ['days']) !== []
            || ($days !== null && !in_array($days, array_map('strval', self::SUMMARY_PERIODS), true))) {
            throw new InvalidArgumentException('The rating summary accepts only days: ' . implode(', ', self::SUMMARY_PERIODS) . ', or none for all time.');
        }
        $this->requirePlaythrough($playthroughId);

        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        $from = $days === null ? null : $now->modify('-' . (int) $days . ' days');
        $rows = ReplyRating::ratedReplies($playthroughId, $from, self::SUMMARY_ROW_LIMIT + 1);
        $truncated = count($rows) > self::SUMMARY_ROW_LIMIT;
        $rows = array_slice($rows, 0, self::SUMMARY_ROW_LIMIT);

        return [
            'playthrough_id' => $playthroughId,
            'days' => $days === null ? null : (int) $days,
            'from' => $from?->format('Y-m-d\TH:i:s.u\Z'),
            'total' => count($rows),
            'average' => self::average(array_column($rows, 'rating')),
            'groups' => self::groupRatings($rows),
            'truncated' => $truncated,
        ];
    }

    /**
     * Returns a recorded request with its replays, each with its reply text and rating, for side-by-side reading.
     *
     * Asked for a replay, it answers with the original that replay repeated.
     *
     * @return array<string, mixed>
     */
    public function comparison(string $playthroughId, string $logId): array
    {
        $this->ownedReply($playthroughId, $logId);
        $entry = $this->logEntry((int) $logId);
        if ($entry->getReplayOfId() !== null) {
            $this->ownedReply($playthroughId, (string) $entry->getReplayOfId());
            $entry = $this->logEntry($entry->getReplayOfId());
        }

        // Oldest replay first, so new answers are added at the end of the row.
        $replays = array_reverse(LlmRequestLog::findReplays((int) $entry->getId(), self::MAX_REPLAYS));
        $ratings = ReplyRating::findForLogs(array_map(
            static fn (LlmRequestLog $log): int => (int) $log->getId(),
            [$entry, ...$replays]
        ));

        return [
            'playthrough_id' => $playthroughId,
            'original' => self::describeReply($entry, $ratings),
            'replays' => array_map(static fn (LlmRequestLog $replay): array => self::describeReply($replay, $ratings), $replays),
            'max_replays' => self::MAX_REPLAYS,
            'rules' => ReplyRating::rules(),
        ];
    }

    /**
     * Sends a recorded request to one connector again and returns the new answer.
     *
     * This costs one provider call. The answer is stored as a log entry that
     * points to the original; nothing is queued for the game and no game
     * state is written. The limit check, the call and reading the answer back
     * hold the playthrough's lock, so two pages cannot pass the limit together.
     *
     * @param array<string, mixed> $values Exactly {"connector_id": N}.
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the body is not accepted.
     * @throws EditError When the reply is itself a replay, has no prompt, reached the limit, the connector cannot be
     *         used, or another paid action of this playthrough is running.
     */
    public function replay(string $playthroughId, string $logId, array $values): array
    {
        $connectorId = $values['connector_id'] ?? null;
        if (array_keys($values) !== ['connector_id'] || !is_int($connectorId) || $connectorId < 1) {
            throw new InvalidArgumentException('Supply exactly connector_id as a positive whole number.');
        }
        $this->ownedReply($playthroughId, $logId);
        $entry = $this->logEntry((int) $logId);
        if ($entry->getReplayOfId() !== null) {
            throw EditError::invalid("This reply is itself a replay. Compare from the original reply #{$entry->getReplayOfId()}.");
        }
        if (($entry->getRequest()['messages'] ?? []) === []) {
            throw EditError::conflict('No prompt was recorded for this reply, so it cannot be sent again.');
        }

        $result = $this->whileLocked($playthroughId, function () use ($logId, $connectorId): array {
            if (count(LlmRequestLog::findReplays((int) $logId, self::MAX_REPLAYS)) >= self::MAX_REPLAYS) {
                throw EditError::conflict('This reply already has ' . self::MAX_REPLAYS . ' replays, which is the limit.');
            }
            try {
                return (new LlmRequestReplayer())->replay((int) $logId, $connectorId, null, $this->wrapperFor);
            } catch (DriverConfigurationException $exception) {
                throw EditError::invalid($exception->getMessage());
            }
        });
        $replay = $result['log'] ?? throw new RuntimeException('The replay was sent but could not be recorded.');

        return [
            'playthrough_id' => $playthroughId,
            'original_log_id' => $logId,
            'replay' => self::describeReply($replay, []),
            'body_matches' => $result['body_matches'],
            'warnings' => $result['warnings'],
        ];
    }

    /**
     * Asks one connector to explain this exact recorded reply; the answer is not sent to the game.
     *
     * @param array<string, mixed> $values Exactly question and connector_id.
     * @return array{playthrough_id: string, log_id: string, explanation: string}
     */
    public function explain(string $playthroughId, string $logId, array $values): array
    {
        $this->ownedReply($playthroughId, $logId);
        $entry = $this->logEntry((int) $logId);

        return $this->explainEntry($playthroughId, $logId, $values, $entry);
    }

    /**
     * Explains a recorded request from the global request-log view, without claiming a playthrough association.
     *
     * @param array<string, mixed> $values Exactly question and connector_id.
     * @return array{log_id: string, explanation: string}
     */
    public function explainRequestLog(string $logId, array $values): array
    {
        if (preg_match('/\A[1-9][0-9]{0,18}\z/', $logId) !== 1 || filter_var($logId, FILTER_VALIDATE_INT) === false) {
            throw new InvalidArgumentException('Supply a positive request log ID within the supported integer range.');
        }
        $entry = LlmRequestLog::findById((int) $logId) ?? throw EditError::notFound('Request log entry not found.');

        return $this->explainEntry(null, $logId, $values, $entry);
    }

    /**
     * Validates the explanation input, recorded data and provider response for either request-log view.
     *
     * @param array<string, mixed> $values Exactly question and connector_id.
     * @return array{playthrough_id?: string, log_id: string, explanation: string}
     */
    private function explainEntry(?string $playthroughId, string $logId, array $values, LlmRequestLog $entry): array
    {
        $question = $values['question'] ?? null;
        $connectorId = $values['connector_id'] ?? null;
        if (count($values) !== 2 || !is_string($question) || trim($question) === ''
            || !mb_check_encoding($question, 'UTF-8') || mb_strlen($question) > self::EXPLANATION_QUESTION_LENGTH
            || !is_int($connectorId) || $connectorId < 1) {
            throw new InvalidArgumentException('Supply a question of 1 to 2000 characters and a positive connector_id.');
        }
        if (($entry->getRequest()['messages'] ?? []) === []) {
            throw EditError::conflict('No prompt was recorded for this request, so it cannot be explained.');
        }
        if (trim((string) $entry->getResponseContent()) === '') {
            throw EditError::conflict('No response was recorded for this request, so it cannot be explained.');
        }
        $request = ResponseExplanation::request($entry, $question);
        $text = $this->whileLocked($playthroughId ?? 'global', function () use ($connectorId, $request): string {
            try {
                $response = ($this->wrapperFor)($connectorId, new CapturingLlmRequestRecorder())->fastRequest($request);
            } catch (DriverConfigurationException $exception) {
                throw EditError::invalid($exception->getMessage());
            } catch (DriverException) {
                throw EditError::conflict('The connector could not explain the response. The failed request may be in the request log.');
            }
            $text = trim((string) $response->content);
            if ($text === '' || $response->getFinishReason() === 'length') {
                throw EditError::conflict('The connector returned an empty or incomplete explanation. Check the request log before retrying.');
            }

            return $text;
        });

        return ($playthroughId === null ? [] : ['playthrough_id' => $playthroughId])
            + ['log_id' => $logId, 'explanation' => $text];
    }

    /**
     * Returns the latest stored text about what the player rates well and badly, or null when none was written.
     *
     * @return array{playthrough_id: string, insight: array<string, mixed>|null, min_ratings: int}
     */
    public function insight(string $playthroughId): array
    {
        $this->requirePlaythrough($playthroughId);

        return ['playthrough_id' => $playthroughId, 'insight' => $this->latestInsight($playthroughId), 'min_ratings' => self::INSIGHT_MIN_RATINGS];
    }

    /**
     * Asks a background connector what the best and worst rated replies have in common, and returns its text.
     *
     * This costs one provider call. The text is kept as the reply of that
     * call in the request log; it is shown to the player and never added to a
     * prompt. The prompt holds the player's notes, so it stays out of the
     * file logs, and the call holds the playthrough's lock.
     *
     * @param array<string, mixed> $values Must be empty.
     * @return array{playthrough_id: string, insight: array<string, mixed>|null, min_ratings: int}
     * @throws InvalidArgumentException When the body holds anything.
     * @throws EditError When there are too few ratings, no connector, the connector fails, or another paid action
     *         of this playthrough is running.
     */
    public function writeInsight(string $playthroughId, array $values): array
    {
        if ($values !== []) {
            throw new InvalidArgumentException('The rating summary text accepts no options.');
        }
        $this->requirePlaythrough($playthroughId);
        if (count(ReplyRating::ratedReplies($playthroughId, null, self::INSIGHT_MIN_RATINGS)) < self::INSIGHT_MIN_RATINGS) {
            throw EditError::conflict('Rate at least ' . self::INSIGHT_MIN_RATINGS . ' replies in this playthrough first.');
        }
        $connectorId = $this->insightConnectorId()
            ?? throw EditError::conflict('Choose a Characters & World connector or a default background connector first.');

        $best = ReplyRating::ratedReplies($playthroughId, null, self::INSIGHT_EXAMPLES, 4, null, self::INSIGHT_REPLY_LENGTH);
        $worst = ReplyRating::ratedReplies($playthroughId, null, self::INSIGHT_EXAMPLES, null, 2, self::INSIGHT_REPLY_LENGTH);
        $request = LLMRequest::forText([
            ['role' => 'system', 'content' => self::INSIGHT_INSTRUCTIONS . PromptWording::owned('rated_reply_insights') . ' ' . self::INSIGHT_FORMAT],
            ['role' => 'user', 'content' => self::describeExamples('Lines scored 4 or 5', $best) . "\n\n" . self::describeExamples('Lines scored 1 or 2', $worst)],
        ])->withMeta([
            'purpose' => self::INSIGHT_PURPOSE,
            'request_id' => self::insightCorrelation($playthroughId),
            'omit_payload_logs' => true,
        ]);

        $insight = $this->whileLocked($playthroughId, function () use ($connectorId, $request): ?array {
            $recorder = new CapturingLlmRequestRecorder();
            try {
                ($this->wrapperFor)($connectorId, $recorder)->fastRequest($request);
            } catch (DriverConfigurationException $exception) {
                throw EditError::conflict($exception->getMessage());
            } catch (DriverException) {
                throw EditError::conflict('The connector could not write the summary. The failed request is in the request log.');
            }
            $entry = $recorder->lastLogId() === null ? null : LlmRequestLog::findById($recorder->lastLogId());

            return $entry === null ? null : self::describeInsight($entry);
        });

        return ['playthrough_id' => $playthroughId, 'insight' => $insight, 'min_ratings' => self::INSIGHT_MIN_RATINGS];
    }

    /**
     * Groups rated replies by connector, model and purpose and counts each group.
     *
     * @param list<array<string, mixed>> $rows Rows from ReplyRating::ratedReplies().
     * @return list<array<string, mixed>>
     */
    private static function groupRatings(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = json_encode([$row['connector_id'], $row['model'], $row['purpose']]);
            $groups[$key] ??= [
                'connector_id' => $row['connector_id'],
                'driver' => $row['driver'],
                'model' => $row['model'],
                'purpose' => $row['purpose'],
                'ratings' => [],
                'tags' => array_fill_keys(ReplyRating::TAGS, 0),
            ];
            $groups[$key]['ratings'][] = $row['rating'];
            foreach ($row['tags'] as $tag) {
                if (isset($groups[$key]['tags'][$tag])) {
                    $groups[$key]['tags'][$tag]++;
                }
            }
        }

        $summary = [];
        foreach ($groups as $group) {
            $scores = array_fill(ReplyRating::MIN_RATING, ReplyRating::MAX_RATING - ReplyRating::MIN_RATING + 1, 0);
            foreach ($group['ratings'] as $rating) {
                $scores[$rating]++;
            }
            $summary[] = [
                'connector_id' => $group['connector_id'],
                'driver' => $group['driver'],
                'model' => $group['model'],
                'purpose' => $group['purpose'],
                'count' => count($group['ratings']),
                'average' => self::average($group['ratings']),
                'scores' => $scores,
                'tags' => array_filter($group['tags']),
            ];
        }
        usort($summary, static fn (array $a, array $b): int => [$b['average'], $b['count'], $a['model']] <=> [$a['average'], $a['count'], $b['model']]);

        return $summary;
    }

    /**
     * Returns the average of some scores rounded to two decimals, or null when there are none.
     *
     * @param list<int> $ratings
     */
    private static function average(array $ratings): ?float
    {
        return $ratings === [] ? null : round(array_sum($ratings) / count($ratings), 2);
    }

    /**
     * Describes one log entry for the comparison: who answered, how it went, the reply text and its rating.
     *
     * @param array<int, ReplyRating> $ratings Ratings by log ID.
     * @return array<string, mixed>
     */
    private static function describeReply(LlmRequestLog $entry, array $ratings): array
    {
        $message = $entry->getResponseData()['message'] ?? null;
        $reply = is_string($message) && $message !== '' ? $message : (string) $entry->getResponseContent();
        $label = $entry->getConnectorSettings()['label'] ?? null;

        return [
            'log_id' => (string) $entry->getId(),
            'replay_of_id' => $entry->getReplayOfId() === null ? null : (string) $entry->getReplayOfId(),
            'connector_id' => $entry->getConnectorId(),
            'connector_label' => is_string($label) ? $label : null,
            'driver' => $entry->getDriver(),
            'model' => $entry->getModel(),
            'purpose' => $entry->getPurpose(),
            'status' => $entry->getStatus(),
            'created_at' => $entry->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            'duration_ms' => $entry->getDurationMs(),
            'total_tokens' => $entry->getTotalTokens(),
            'reply' => mb_substr($reply, 0, self::SHOWN_REPLY_LENGTH),
            'http_status' => $entry->getHttpStatus(),
            'error_message' => $entry->getErrorMessage(),
            'rating' => ($ratings[(int) $entry->getId()] ?? null)?->toArray(),
        ];
    }

    /**
     * Writes rated replies as a numbered list for the summary prompt, with the player's remarks cut short.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function describeExamples(string $title, array $rows): string
    {
        $lines = [$title . ':'];
        foreach ($rows as $index => $row) {
            $tags = $row['tags'] === [] ? '' : '; tags: ' . implode(', ', $row['tags']);
            $lines[] = ($index + 1) . ". [score {$row['rating']}{$tags}] " . trim((string) $row['reply']);
            if ($row['note'] !== '') {
                $lines[] = '   Player note: ' . mb_substr((string) $row['note'], 0, self::INSIGHT_REMARK_LENGTH);
            }
            if ($row['expected_reply'] !== '') {
                $lines[] = '   Player wanted: ' . mb_substr((string) $row['expected_reply'], 0, self::INSIGHT_REMARK_LENGTH);
            }
        }
        if ($rows === []) {
            $lines[] = '(none)';
        }

        return implode("\n", $lines);
    }

    /**
     * Returns the newest completed summary text of a playthrough from the request log, or null.
     *
     * @return array{log_id: string, created_at: string, model: string, text: string}|null
     */
    private function latestInsight(string $playthroughId): ?array
    {
        foreach (LlmRequestLog::findRecent(5, self::INSIGHT_PURPOSE, self::insightCorrelation($playthroughId)) as $entry) {
            $insight = self::describeInsight($entry);
            if ($insight !== null) {
                return $insight;
            }
        }

        return null;
    }

    /**
     * Describes a summary text's log entry, or returns null when that call did not complete with text.
     *
     * @return array{log_id: string, created_at: string, model: string, text: string}|null
     */
    private static function describeInsight(LlmRequestLog $entry): ?array
    {
        $text = trim((string) $entry->getResponseContent());
        if ($entry->getStatus() !== LlmRequestLog::STATUS_COMPLETED || $text === '') {
            return null;
        }

        return [
            'log_id' => (string) $entry->getId(),
            'created_at' => $entry->getCreatedAt()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
            'model' => $entry->getModel(),
            'text' => $text,
        ];
    }

    /**
     * Runs an action that costs a provider call while holding its lock, or refuses when it is held.
     *
     * The lock is a file lock that is never waited for, so a second page
     * gets an answer at once instead of a second provider call. It is freed
     * when the action ends, also when it fails or the process stops.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     * @throws EditError 409 when another paid action with this lock key is running.
     * @throws RuntimeException When the lock file cannot be used.
     */
    private function whileLocked(string $lockKey, callable $action): mixed
    {
        $lockFile = $this->lockDirectory . '/reply-review-' . $lockKey . '.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            Logger::log(Logger::ERROR, 'ReplyReview', "The reply review lock file cannot be opened: {$lockFile}");
            throw new RuntimeException('The reply review lock is unavailable.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $heldElsewhere)) {
                if ($heldElsewhere === 1) {
                    throw EditError::conflict('A reply-review provider call is already running. Wait for it to finish, then retry.');
                }
                Logger::log(Logger::ERROR, 'ReplyReview', "The reply review lock file cannot be locked: {$lockFile}");
                throw new RuntimeException('The reply review lock is unavailable.');
            }
            try {
                return $action();
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Returns the label that ties a summary text's log entry to its playthrough.
     */
    private static function insightCorrelation(string $playthroughId): string
    {
        return 'rating-insight:' . $playthroughId;
    }

    /**
     * Returns the Characters & World connector, else the default background connector, else null.
     */
    private function insightConnectorId(): ?int
    {
        $config = new ConfigManager();
        foreach ([ConfigManager::LLM_CHARACTER, ConfigManager::LLM_DEFAULT] as $key) {
            $connectorId = ConfigManager::connectorIdOf($config->get($key));
            if ($connectorId !== null) {
                return $connectorId;
            }
        }

        return ConfigManager::singleModelDefault();
    }

    /**
     * Stops with "not found" unless the playthrough exists, reading only the playthrough row.
     *
     * @throws InvalidArgumentException When the ID is not a playthrough UUID.
     */
    private function requirePlaythrough(string $playthroughId): void
    {
        if (preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $playthroughId) !== 1) {
            throw new InvalidArgumentException('Supply a canonical lowercase playthrough UUID.');
        }
        if (!ReplyRating::playthroughExists($playthroughId)) {
            throw EditError::notFound('Playthrough not found.');
        }
    }

    /**
     * Stops with "not found" unless the log entry is a reply of this playthrough.
     *
     * It uses the check of the AI Responses page, so a rating or a replay can
     * never reach a log entry that page would not show.
     *
     * @throws InvalidArgumentException When the playthrough or log ID is malformed.
     */
    private function ownedReply(string $playthroughId, string $logId): void
    {
        $page = DialogueResponses::page($playthroughId, [], $logId) ?? throw EditError::notFound('Playthrough not found.');
        if ($page['items'] === []) {
            throw EditError::notFound('Response not found in this playthrough.');
        }
    }

    /**
     * Loads a log entry that was just found to belong to the playthrough.
     */
    private function logEntry(int $logId): LlmRequestLog
    {
        return LlmRequestLog::findById($logId) ?? throw EditError::notFound('Response not found in this playthrough.');
    }

    /**
     * Builds the answer of the three rating routes.
     *
     * @return array{playthrough_id: string, log_id: string, rating: array<string, mixed>|null, rules: array<string, mixed>}
     */
    private function ratingAnswer(string $playthroughId, string $logId, ?ReplyRating $rating): array
    {
        return ['playthrough_id' => $playthroughId, 'log_id' => $logId, 'rating' => $rating?->toArray(), 'rules' => ReplyRating::rules()];
    }
}
