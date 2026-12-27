<?php

/**
 * Sends one or more closed-choice questions to the configured decision connector and checks the answers.
 *
 * This is not a chat driver: The decision model takes a state, questions keyed by question ID and criteria keyed by
 * option, and answers each question with a choice and a probability per option. Any service with an HTTPS
 * /decisions endpoint in this format works; the request names the connector's model. One bounded POST, no
 * retry. The request log records the body and reply. The key travels only in the authorization
 * header, and no error message quotes the provider body.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Drivers;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\Http\HttpRequest;
use Chim\Drivers\Llm\Http\HttpTransportInterface;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\ModelSlot;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Lib\Logger;
use Closure;
use JsonException;

final class DecisionModelDriver
{
    // The purpose a decision request carries in the LLM request log when its caller names none.
    public const LOG_PURPOSE = 'decision';
    /** The pinned default model; sent when the connector stores no model or the legacy alias. */
    public const MODEL = 'typesafe/jev-1.13';
    /** The seeded OpenRouter alias of the decision model; a connector storing it is a decision connector. */
    public const ROUTER_MODEL = 'typesafe/jev-router';

    /** Starts the message of a request refused before sending because it is over the model's size cap. */
    public const STATE_TOO_LARGE = 'state_too_large';

    /** The ID used by single-question callers; short and stable, the model never copies it. */
    public const QUESTION_ID = 'q1';

    public const DEFAULT_ENDPOINT = 'https://openrouter.ai/api/alpha/decisions';

    /** NanoGPT's documented decisions endpoint; Quickstart points NanoGPT setups here. */
    public const NANOGPT_ENDPOINT = 'https://api.nano-gpt.com/api/v1/decisions';

    /** The longest request body sent to any model; DecisionModelCatalog gives smaller caps for small-context models. */
    public const MAX_REQUEST_BYTES = 16384;

    /** The most a choice's probabilities may sum away from 1, for rounding by the provider. */
    private const SUM_TOLERANCE = 0.01;

    private const TOP_LEVEL_KEYS = ['model', 'answers', 'usage', 'id', 'provider', 'annotations'];
    private const ANSWER_KEYS = ['type', 'choice', 'probabilities', 'confidence'];
    private const SCORE_ANSWER_KEYS = ['type', 'score', 'legend', 'probabilities', 'confidence'];

    private const POLL_SECONDS = 0.05;

    /** The decisions endpoint the request goes to. */
    private readonly string $endpoint;

    /** The model the request names. */
    private readonly string $model;

    /**
     * Creates the driver for a decision connector and rejects any other.
     *
     * @throws DriverConfigurationException When the connector is not a decision connector, has no key or no usable endpoint.
     */
    public function __construct(
        private readonly DriverSettings $settings,
        private readonly HttpTransportInterface $transport,
    ) {
        $url = trim($settings->url);
        $parts = parse_url($url);
        $parts = is_array($parts) ? $parts : [];
        if (!LLMWrapper::isDecisionOnly($settings->model, $parts)) {
            throw new DriverConfigurationException("{$settings->describe()} is not a decision connector.");
        }
        if ($settings->getApiKey() === '') {
            throw new DriverConfigurationException("{$settings->describe()} needs an API key; assign an API badge to the connector.");
        }
        $this->endpoint = self::effectiveEndpoint($url)
            ?? throw new DriverConfigurationException(
                "{$settings->describe()} needs an HTTP or HTTPS decisions endpoint without credentials or a fragment."
            );
        $this->model = self::requestModel($settings->model);
        if (preg_match(DecisionModelCatalog::MODEL_PATTERN, $this->model) !== 1) {
            throw new DriverConfigurationException("{$settings->describe()} needs a model ID without spaces.");
        }
    }

    /**
     * Returns the model a request names: the pinned model for an empty or legacy alias model, else the stored one.
     *
     * Connectors that store the legacy alias keep sending exactly the request they sent before models were open.
     * A known model is sent in its catalogue spelling; an unlisted one exactly as typed.
     */
    public static function requestModel(?string $stored): string
    {
        $model = trim((string) $stored);
        $lower = strtolower($model);
        if ($model === '' || $lower === self::ROUTER_MODEL) {
            return self::MODEL;
        }

        return DecisionModelCatalog::has($model) ? $lower : $model;
    }

    /**
     * Returns the decisions endpoint the requests go to.
     */
    public function getEndpoint(): string
    {
        return $this->endpoint;
    }

    /**
     * Asks one choice question and returns the probability of every criteria key, in the order given.
     *
     * The probabilities are the provider's own numbers, not rounded. Nothing is retried.
     *
     * @param string $stateJson The state as a JSON object or array, already encoded by the caller.
     * @param array<string, string> $criteria One description per option key.
     * @param (Closure(): bool)|null $cancelWhen True abandons the call and releases the connection.
     * @param (Closure(): void)|null $afterSend Optional work while the response is pending. It may never run.
     * @return array<string, float>
     * @throws DriverTimeoutException When the time limit passes.
     * @throws DriverRequestException When the call cannot be made, is cancelled or the provider fails.
     * @throws ResponseParseException When the reply is not a usable answer.
     */
    public function choose(
        string $stateJson,
        string $instructions,
        array $criteria,
        float $limitSeconds,
        int $maxResponseBytes,
        ?Closure $cancelWhen = null,
        ?Closure $afterSend = null,
        bool $record = true,
        string $purpose = 'decision',
    ): array {
        $question = ['instructions' => $instructions, 'criteria' => $criteria];

        return $this->chooseMany($stateJson, [self::QUESTION_ID => $question], $limitSeconds, $maxResponseBytes, $cancelWhen, $afterSend, $record, $purpose)[self::QUESTION_ID];
    }

    /**
     * Asks independent questions about one state. Only a complete, valid set of answers is returned.
     *
     * @param array<string, array{instructions: string, criteria: array<string, string>}> $questions
     * @param (Closure(): void)|null $afterSend Optional work inside the original timeout.
     * @return array<string, array<string, float>>
     */
    public function chooseMany(
        string $stateJson,
        array $questions,
        float $limitSeconds,
        int $maxResponseBytes,
        ?Closure $cancelWhen = null,
        ?Closure $afterSend = null,
        bool $record = true,
        string $purpose = 'decision',
    ): array {
        if ($questions === []) {
            throw new DriverRequestException('A decision needs at least one question.');
        }
        $keys = [];
        $choices = [];
        foreach ($questions as $id => $question) {
            $choices[$id] = ['type' => 'choice', 'instructions' => $question['instructions'], 'criteria' => (object) $question['criteria']];
            $keys[$id] = array_map(strval(...), array_keys($question['criteria']));
        }
        $slot = ModelSlot::enter($this->settings, $purpose, $limitSeconds, $cancelWhen, $this->endpoint, $this->model);
        $body = $this->requestBody($stateJson, $choices);
        $single = count($questions) === 1 ? ($questions[self::QUESTION_ID] ?? null) : null;
        $instructions = $single['instructions'] ?? 'Independent choices';
        $options = $single === null ? array_keys($questions) : $keys[self::QUESTION_ID];
        // Private character decisions must leave neither the request nor the reply in the request log.
        $logId = $record ? $this->logStarted($body, $instructions, $options, $limitSeconds, $purpose) : null;
        $startedAt = hrtime(true);
        $request = new HttpRequest(
            url: $this->endpoint,
            headers: [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->settings->getApiKey(),
            ],
            body: $body,
            connectTimeout: min(5.0, $limitSeconds),
            totalTimeout: $limitSeconds,
            maxResponseBytes: $maxResponseBytes,
        );

        $reply = null;
        try {
            $reply = $this->send($request, $limitSeconds, $cancelWhen, $afterSend, $slot);
            $answer = self::parseAnswers($reply, $keys);
        } catch (\Throwable $exception) {
            $this->logFinished($logId, $startedAt, $reply, $exception);
            throw $exception;
        } finally {
            $slot?->release();
        }
        $this->logFinished($logId, $startedAt, $reply, null);

        return $answer;
    }

    /**
     * Asks a mixed batch of choice and score questions about one state and returns the checked answers.
     *
     * A score question lists its criteria as an ordered legend ("0: ...", "1: ..."); the model answers with a
     * number from 0 to the last index. A choice question keeps the criteria keyed by option, as in chooseMany().
     * The request is logged with $logPurpose, and the provider's usage (with its cost) is stored with the reply.
     * Nothing is retried and nothing is cached here.
     *
     * @param array<string, array{type: 'choice'|'score', instructions: string, criteria: array<int|string, string>}> $questions
     * @return array<string, array{type: string, choice?: string, probabilities?: array<string, float>, score?: float}>
     * @throws DriverTimeoutException When the time limit passes.
     * @throws DriverRequestException When the call cannot be made or the provider fails.
     * @throws ResponseParseException When the reply is not a usable answer.
     */
    public function askMany(
        string $stateJson,
        array $questions,
        float $limitSeconds,
        int $maxResponseBytes,
        string $logPurpose = self::LOG_PURPOSE,
        bool $record = true,
    ): array {
        if ($questions === []) {
            throw new DriverRequestException('A decision needs at least one question.');
        }
        $body = [];
        $expected = [];
        foreach ($questions as $id => $question) {
            $type = $question['type'] ?? 'choice';
            if ($type === 'score') {
                $legend = array_values(array_map(strval(...), $question['criteria']));
                if (count($legend) < 2) {
                    throw new DriverRequestException("Score question {$id} needs at least two legend lines.");
                }
                $body[$id] = ['type' => 'score', 'instructions' => $question['instructions'], 'criteria' => $legend];
                $expected[$id] = ['type' => 'score', 'max' => count($legend) - 1];
                continue;
            }
            if ($type !== 'choice') {
                throw new DriverRequestException("Question {$id} has an unsupported type.");
            }
            $body[$id] = ['type' => 'choice', 'instructions' => $question['instructions'], 'criteria' => (object) $question['criteria']];
            $expected[$id] = ['type' => 'choice', 'keys' => array_map(strval(...), array_keys($question['criteria']))];
        }
        $slot = ModelSlot::enter($this->settings, $logPurpose, $limitSeconds, null, $this->endpoint, $this->model);
        $requestBody = $this->requestBody($stateJson, $body);
        $logId = $record
            ? $this->logStarted($requestBody, 'Independent questions', array_map(strval(...), array_keys($questions)), $limitSeconds, $logPurpose)
            : null;
        $startedAt = hrtime(true);
        $request = new HttpRequest(
            url: $this->endpoint,
            headers: [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . $this->settings->getApiKey(),
            ],
            body: $requestBody,
            connectTimeout: min(5.0, $limitSeconds),
            totalTimeout: $limitSeconds,
            maxResponseBytes: $maxResponseBytes,
        );

        $reply = null;
        try {
            $reply = $this->send($request, $limitSeconds, null, null, $slot);
            $answers = self::parseMixedAnswers($reply, $expected);
        } catch (\Throwable $exception) {
            $this->logFinished($logId, $startedAt, $reply, $exception);
            throw $exception;
        } finally {
            $slot?->release();
        }
        $this->logFinished($logId, $startedAt, $reply, null);

        return $answers;
    }

    /**
     * Returns the request body askMany() would send, so a caller can check its size or derive a cache key first.
     *
     * @param array<string, array{type: 'choice'|'score', instructions: string, criteria: array<int|string, string>}> $questions
     */
    public function previewBody(string $stateJson, array $questions): string
    {
        $body = [];
        foreach ($questions as $id => $question) {
            $body[$id] = ($question['type'] ?? 'choice') === 'score'
                ? ['type' => 'score', 'instructions' => $question['instructions'], 'criteria' => array_values(array_map(strval(...), $question['criteria']))]
                : ['type' => 'choice', 'instructions' => $question['instructions'], 'criteria' => (object) $question['criteria']];
        }

        return $this->requestBody($stateJson, $body);
    }

    /**
     * Returns the model the requests name.
     */
    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * Records a decision request in the LLM request log and returns its ID, or null when it could not be recorded.
     *
     * The log omits prior dialogue and the API key (it travels in a header). A failure to record
     * never stops the decision.
     *
     * @param list<string> $options Option keys for a single choice or question IDs for a batch.
     */
    private function logStarted(string $body, string $instructions, array $options, float $limitSeconds, string $purpose = self::LOG_PURPOSE): ?int
    {
        try {
            $decoded = json_decode($body, true);
            // Keep prior spoken lines out of the request log. The outgoing body is unchanged.
            unset($decoded['state']['recent_dialogue']);

            return LlmRequestLog::start(
                $this->settings->driver,
                $this->settings->model,
                $this->settings->connectorId,
                $this->settings->toSnapshot(),
                ['decision' => true, 'instructions' => $instructions, 'options' => $options,
                    'total_timeout' => $limitSeconds],
                is_array($decoded) ? $decoded : null,
                $purpose,
                null,
                null
            )->getId();
        } catch (\Throwable $exception) {
            Logger::log(Logger::ERROR, 'LlmRequestLog', 'Could not record the decision request: ' . $exception->getMessage());

            return null;
        }
    }

    /**
     * Records how a decision request ended: the reply as received, or the error.
     */
    private function logFinished(?int $logId, int $startedAt, ?string $reply, ?\Throwable $error): void
    {
        if ($logId === null) {
            return;
        }
        try {
            $decoded = $reply === null ? null : json_decode($reply, true);
            LlmRequestLog::finish(
                $logId,
                $error === null ? 'completed' : ($error instanceof \Chim\Drivers\Llm\Exception\ModelDeferred ? 'cancelled' : 'failed'),
                (int) round((hrtime(true) - $startedAt) / 1e6),
                null,
                $reply,
                is_array($decoded) ? $decoded : null,
                null,
                null,
                self::usageOf($decoded),
                $error === null ? null : $error::class,
                $error?->getMessage()
            );
        } catch (\Throwable $exception) {
            Logger::log(Logger::ERROR, 'LlmRequestLog', "Could not record the result of decision request #{$logId}: " . $exception->getMessage());
        }
    }

    /**
     * Returns the provider's usage object with the chat token names added, so the request log keeps its cost and tokens.
     *
     * The decisions API reports input_tokens and output_tokens; the log reads prompt_tokens, completion_tokens and
     * total_tokens, and cost as given. Null when the reply carries no usage.
     *
     * @return array<string, mixed>|null
     */
    private static function usageOf(mixed $decoded): ?array
    {
        $usage = is_array($decoded) ? ($decoded['usage'] ?? null) : null;
        if (!is_array($usage) || array_is_list($usage)) {
            return null;
        }
        $input = $usage['input_tokens'] ?? null;
        $output = $usage['output_tokens'] ?? null;
        if (is_int($input) && !isset($usage['prompt_tokens'])) {
            $usage['prompt_tokens'] = $input;
        }
        if (is_int($output) && !isset($usage['completion_tokens'])) {
            $usage['completion_tokens'] = $output;
        }
        if (is_int($input) && is_int($output) && !isset($usage['total_tokens'])) {
            $usage['total_tokens'] = $input + $output;
        }

        return $usage;
    }

    /**
     * Checks the envelope of a mixed batch and each choice or score answer, in request order.
     *
     * A score answer must be a number from 0 to the question's last legend index; its optional legend,
     * probabilities and confidence are not used. A choice answer is checked as in parseAnswers().
     *
     * @param array<string, array{type: string, max?: int, keys?: list<string>}> $expected
     * @return array<string, array{type: string, choice?: string, probabilities?: array<string, float>, score?: float}>
     */
    private static function parseMixedAnswers(string $body, array $expected): array
    {
        try {
            $reply = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid('The reply is not valid JSON.');
        }
        if (!is_array($reply) || array_is_list($reply)) {
            throw self::invalid('The reply is not a JSON object.');
        }
        if (self::hasDuplicateKey($body)) {
            throw self::invalid('The reply repeats a field.');
        }
        self::refuseUnknownKeys($reply, self::TOP_LEVEL_KEYS, 'reply');
        if (array_key_exists('model', $reply) && (!is_string($reply['model']) || preg_match(DecisionModelCatalog::MODEL_PATTERN, $reply['model']) !== 1)) {
            throw self::invalid('The reply names no valid model.');
        }
        $answers = $reply['answers'] ?? null;
        if (!is_array($answers) || count($answers) !== count($expected) || array_diff_key($expected, $answers) !== []) {
            throw self::invalid('The reply must answer exactly the requested questions.');
        }
        $result = [];
        foreach ($expected as $id => $question) {
            $answer = $answers[$id];
            if ($question['type'] === 'choice') {
                $probabilities = self::checkedAnswer($answer, $question['keys']);
                $result[$id] = ['type' => 'choice', 'choice' => (string) $answer['choice'], 'probabilities' => $probabilities];
                continue;
            }
            if (!is_array($answer)) {
                throw self::invalid('The answer is not an object.');
            }
            self::refuseUnknownKeys($answer, self::SCORE_ANSWER_KEYS, 'answer');
            $score = $answer['score'] ?? null;
            if (($answer['type'] ?? null) !== 'score' || !(is_int($score) || is_float($score)) || !is_finite((float) $score)
                || $score < 0 || $score > $question['max']) {
                throw self::invalid("The score of \"{$id}\" must be a number from 0 to {$question['max']}.");
            }
            $result[$id] = ['type' => 'score', 'score' => (float) $score];
        }

        return $result;
    }

    /**
     * Checks the envelope once and validates each answer against its own options, in request order.
     *
     * @param array<string, list<string>> $keys
     * @return array<string, array<string, float>>
     */
    private static function parseAnswers(string $body, array $keys): array
    {
        try {
            $reply = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid('The reply is not valid JSON.');
        }
        if (!is_array($reply) || array_is_list($reply)) {
            throw self::invalid('The reply is not a JSON object.');
        }
        // json_decode() keeps the last of two equal keys, so the text itself is checked.
        if (self::hasDuplicateKey($body)) {
            throw self::invalid('The reply repeats a field.');
        }
        self::refuseUnknownKeys($reply, self::TOP_LEVEL_KEYS, 'reply');
        if (array_key_exists('model', $reply)) {
            $model = $reply['model'];
            if (!is_string($model) || preg_match(DecisionModelCatalog::MODEL_PATTERN, $model) !== 1) {
                throw self::invalid('The reply names no valid model.');
            }
        }
        $answers = $reply['answers'] ?? null;
        if (!is_array($answers) || count($answers) !== count($keys) || array_diff_key($keys, $answers) !== []) {
            throw self::invalid('The reply must answer exactly the requested questions.');
        }
        $result = [];
        foreach ($keys as $id => $options) {
            $result[$id] = self::checkedAnswer($answers[$id], $options);
        }

        return $result;
    }

    /**
     * Checks the choice and probabilities for a single question.
     *
     * @param list<string> $keys
     * @return array<string, float>
     */
    private static function checkedAnswer(mixed $answer, array $keys): array
    {
        if (!is_array($answer)) {
            throw self::invalid('The answer is not an object.');
        }
        self::refuseUnknownKeys($answer, self::ANSWER_KEYS, 'answer');
        if (($answer['type'] ?? null) !== 'choice') {
            throw self::invalid('The answer is not a choice.');
        }
        if (array_key_exists('confidence', $answer) && !self::isProbability($answer['confidence'])) {
            throw self::invalid('The confidence must be a number from 0 to 1.');
        }
        $probabilities = self::checkedProbabilities($answer['probabilities'] ?? null, $keys);
        $choice = $answer['choice'] ?? null;
        if (!is_string($choice) || !in_array($choice, $keys, true)) {
            throw self::invalid('The choice is not one of the options.');
        }
        if ($probabilities[$choice] < max($probabilities)) {
            throw self::invalid('The choice is not the most likely option.');
        }

        return $probabilities;
    }

    /**
     * Builds the request body around the caller's state JSON, so the state is sent exactly as it was encoded.
     *
     * @param array<string, array{type: string, instructions: string, criteria: object}> $questions
     * @throws DriverRequestException When the request is over the model's size cap or cannot be encoded.
     */
    private function requestBody(string $stateJson, array $questions): string
    {
        $state = json_decode($stateJson, false);
        if (!$state instanceof \stdClass && !is_array($state)) {
            throw new DriverRequestException('The decision state must be a JSON object or array.');
        }
        try {
            $questions = json_encode(
                (object) $questions,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException) {
            throw new DriverRequestException('The decision question cannot be encoded as JSON.');
        }
        $model = json_encode($this->model, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $body = '{"model":' . $model . ',"state":' . $stateJson . ',"questions":' . $questions . ',"provider":{"allow_fallbacks":false}}';
        // Never trim the state to fit: an oversized request is refused so the caller uses its fallback.
        $cap = DecisionModelCatalog::maxRequestBytes($this->model);
        if (strlen($body) > $cap) {
            throw new DriverRequestException(self::STATE_TOO_LARGE . ': the decision request is ' . strlen($body) . " bytes; {$this->model} takes at most {$cap}.");
        }

        return $body;
    }

    /**
     * Sends the request and reads the whole reply within the time limit, checking the cancel check on every read.
     *
     * The connection is always released. Error messages name the status, never the body.
     */
    private function send(HttpRequest $request, float $limitSeconds, ?Closure $cancelWhen, ?Closure $afterSend, ?ModelSlot $slot): string
    {
        $startedAt = hrtime(true);
        try {
            $connection = $this->transport->open($request);
        } catch (DriverRequestException $exception) {
            throw new DriverRequestException("Could not reach {$this->settings->describe()}.", null, $exception);
        }
        try {
            // The upload has started. Run independent local work once, inside the original timeout.
            if ($afterSend !== null && !$connection->isFinished()) {
                $afterSend();
            }
            $body = '';
            while (true) {
                if ($cancelWhen !== null && $cancelWhen() === true) {
                    throw new DriverRequestException("The decision request to {$this->settings->describe()} was cancelled.");
                }
                $slot?->yieldIfNeeded();
                $body .= $connection->read(self::POLL_SECONDS);
                if (strlen($body) > $request->maxResponseBytes) {
                    throw new DriverRequestException("The reply exceeded the size limit of {$request->maxResponseBytes} bytes.");
                }
                if ($cancelWhen !== null && $cancelWhen() === true) {
                    throw new DriverRequestException("The decision request to {$this->settings->describe()} was cancelled.");
                }
                if (hrtime(true) - $startedAt >= $limitSeconds * 1_000_000_000) {
                    throw new DriverTimeoutException("{$this->settings->describe()} did not answer within {$limitSeconds} seconds.");
                }
                if ($connection->isFinished()) {
                    break;
                }
            }
            $status = $connection->getStatusCode();
            if ($connection->getError() !== null) {
                $status = $status === 0 ? null : $status;
                if ($connection->hasTimedOut()) {
                    throw new DriverTimeoutException("{$this->settings->describe()} did not answer within {$limitSeconds} seconds.", $status);
                }
                throw new DriverRequestException("The decision request to {$this->settings->describe()} failed.", $status);
            }
            if ($status !== 200) {
                throw new DriverRequestException("{$this->settings->describe()} returned HTTP {$status}.", $status === 0 ? null : $status);
            }
        } finally {
            $connection->close();
        }

        return $body;
    }

    /**
     * Returns the decisions endpoint a connector URL sends to, or null when it has none.
     *
     * Key policy binds and resolves linked keys for exactly this URL, so it must stay the URL choose() posts to.
     */
    public static function effectiveEndpoint(string $url): ?string
    {
        $url = trim($url);
        $parts = parse_url($url);

        return self::endpointFor($url, is_array($parts) ? $parts : []);
    }

    /**
     * Returns the endpoint for a connector URL: a decisions path as it is, OpenRouter's chat URL mapped to its
     * decisions endpoint, or null when neither applies.
     *
     * @param array<string, mixed> $parts
     */
    private static function endpointFor(string $url, array $parts): ?string
    {
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $loopbackHttp = $scheme === 'http' && in_array($host, ['127.0.0.1', '[::1]', 'localhost'], true);
        if (($scheme !== 'https' && !$loopbackHttp)
            || $host === '' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        if (preg_match('#/decisions/?$#i', (string) ($parts['path'] ?? '')) === 1) {
            return $url;
        }

        return $host === 'openrouter.ai' && $scheme === 'https'
            ? self::DEFAULT_ENDPOINT
            : null;
    }

    /**
     * Returns the probabilities as floats keyed in the given order, refusing a missing, unknown or invalid one.
     *
     * @param list<string> $keys
     * @return array<string, float>
     */
    private static function checkedProbabilities(mixed $probabilities, array $keys): array
    {
        if (!is_array($probabilities)) {
            throw self::invalid('The answer has no probabilities.');
        }
        self::refuseUnknownKeys($probabilities, $keys, 'probabilities');
        $checked = [];
        foreach ($keys as $key) {
            $value = $probabilities[$key] ?? null;
            if (!self::isProbability($value)) {
                throw self::invalid("The probability of \"{$key}\" must be a number from 0 to 1.");
            }
            $checked[$key] = (float) $value;
        }
        $sum = array_sum($checked);
        if ($sum <= 0.0 || abs($sum - 1.0) > self::SUM_TOLERANCE) {
            throw self::invalid('The probabilities do not sum to 1.');
        }

        return $checked;
    }

    /**
     * True for a finite number from 0 to 1; JSON numbers arrive as int or float.
     */
    private static function isProbability(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 1;
    }

    /**
     * Refuses a field that is not in the allowed list.
     *
     * @param array<int|string, mixed> $object
     * @param list<string> $allowed
     */
    private static function refuseUnknownKeys(array $object, array $allowed, string $where): void
    {
        $unknown = array_diff(array_map(strval(...), array_keys($object)), $allowed);
        if ($unknown !== []) {
            throw self::invalid("The {$where} has an unknown field.");
        }
    }

    /**
     * Detects duplicate keys in validated JSON without exposing provider text.
     *
     * Compare decoded keys so escape sequences cannot hide a duplicate.
     */
    public static function hasDuplicateKey(string $json): bool
    {
        /** @var list<array{object: bool, keys: array<string, true>, expectKey: bool}> $frames */
        $frames = [];
        $length = strlen($json);
        for ($index = 0; $index < $length; $index++) {
            $character = $json[$index];
            if ($character === '{' || $character === '[') {
                $frames[] = ['object' => $character === '{', 'keys' => [], 'expectKey' => $character === '{'];
            } elseif ($character === '}' || $character === ']') {
                array_pop($frames);
            } elseif ($character === ',' && $frames !== [] && $frames[array_key_last($frames)]['object']) {
                $frames[array_key_last($frames)]['expectKey'] = true;
            } elseif ($character === '"') {
                $start = $index;
                for ($index++; $index < $length && $json[$index] !== '"'; $index++) {
                    if ($json[$index] === '\\') {
                        $index++;
                    }
                }
                $top = array_key_last($frames);
                if ($top !== null && $frames[$top]['expectKey']) {
                    $key = (string) json_decode(substr($json, $start, $index - $start + 1));
                    if (isset($frames[$top]['keys'][$key])) {
                        return true;
                    }
                    $frames[$top]['keys'][$key] = true;
                    $frames[$top]['expectKey'] = false;
                }
            }
        }

        return false;
    }

    /**
     * Creates the exception for an unusable reply.
     */
    private static function invalid(string $problem): ResponseParseException
    {
        return new ResponseParseException("The decision reply is invalid: {$problem}", [$problem]);
    }
}
