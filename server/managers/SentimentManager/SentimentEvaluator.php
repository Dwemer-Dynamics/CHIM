<?php

/**
 * Sends the sentiment decisions through the decision connector, with the decision reply cache in front.
 *
 * The cache key is the SHA-256 of the exact request body (model, state and questions), as the proof of concept
 * keyed its cache files. A hit returns the stored, already checked answers: no request, no request log row and no
 * cost. A miss goes through DecisionModelDriver::askMany(), which records the request in core_llm_request_log with
 * the purpose "decision.worker.sentiments" (background priority) and the provider's usage and cost, then the
 * answers are cached. A state over the model's size cap is shrunk by the caller's callback until it fits.
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use Chim\Core\DbManager\Dao\SentimentDecisionCacheDAO;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Closure;

final class SentimentEvaluator
{
    public const LOG_PURPOSE = 'decision.worker.sentiments';

    // A sentiment request has 18 to 31 questions; the reply is small, but a provider may add annotations.
    private const MAX_RESPONSE_BYTES = 131072;
    private const LIMIT_SECONDS = 45.0;
    // Shrink steps tried before a state is given up as too large.
    private const MAX_SHRINKS = 12;

    public int $requests = 0;
    public int $cacheHits = 0;

    /**
     * Uses the given decision driver; the cache can be switched off (tests of the request log do), and so can the
     * request log (a dry run of tests/sentiments-recalculate.php sends nothing real). A cache-only evaluator (the
     * free report of the editor) never asks: a missing answer throws SentimentNotCached.
     */
    public function __construct(
        private readonly DecisionModelDriver $driver,
        private readonly bool $cache = true,
        private readonly bool $record = true,
        private readonly bool $cacheOnly = false,
    ) {
    }

    /**
     * Returns the checked answers to the questions about a state, from the cache or the model.
     *
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $questions
     * @param (Closure(array<string, mixed>): ?array<string, mixed>)|null $shrink Returns a smaller state, or null.
     * @return array<string, array<string, mixed>>
     * @throws DriverRequestException When the state cannot be made to fit or the request fails.
     */
    public function ask(array $state, array $questions, ?Closure $shrink = null): array
    {
        $stateJson = '';
        $body = '';
        for ($attempt = 0; ; $attempt++) {
            $stateJson = json_encode((object) $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            try {
                $body = $this->driver->previewBody($stateJson, $questions);
                break;
            } catch (DriverRequestException $exception) {
                $smaller = $shrink !== null && $attempt < self::MAX_SHRINKS && str_starts_with($exception->getMessage(), DecisionModelDriver::STATE_TOO_LARGE)
                    ? $shrink($state)
                    : null;
                if ($smaller === null) {
                    throw $exception;
                }
                $state = $smaller;
            }
        }
        $key = hash('sha256', $body);
        if ($this->cache) {
            $cached = SentimentDecisionCacheDAO::find($key);
            if (is_array($cached['answers'] ?? null)) {
                $this->cacheHits++;

                return $cached['answers'];
            }
        }
        if ($this->cacheOnly) {
            throw new SentimentNotCached('The answer is not in the sentiment reply cache.');
        }
        $this->requests++;
        $answers = $this->driver->askMany($stateJson, $questions, self::LIMIT_SECONDS, self::MAX_RESPONSE_BYTES, self::LOG_PURPOSE, $this->record);
        if ($this->cache) {
            SentimentDecisionCacheDAO::store($key, $this->driver->getModel(), ['answers' => $answers]);
        }

        return $answers;
    }
}
