<?php

/**
 * Tests TypedChoice: a model choice with probabilities, and the caller's fallback with its reason in every other case.
 */
declare(strict_types=1);

namespace Chim\Tests\DecisionManager;

use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\Drivers\OpenRouterJsonDriver;
use Chim\Drivers\Llm\Exception\DriverRequestException;
use Chim\Drivers\Llm\Exception\DriverTimeoutException;
use Chim\Drivers\Llm\Exception\ResponseParseException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\Response\TypedChoiceParser;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\DecisionManager\SpeechTarget;
use Chim\Managers\DecisionManager\TypedChoice;
use Chim\Tests\Llm\Support\FakeTransport;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TypedChoiceTest extends TestCase
{
    private const OPTIONS = [
        ['id' => 'lydia', 'description' => 'Lydia answers.'],
        ['id' => 'faendal', 'description' => 'Faendal answers.'],
        ['id' => 'nobody', 'description' => 'Nobody answers.'],
    ];

    /**
     * A valid answer chooses the most likely option, ranks the others and marks the result as the model's.
     */
    public function testValidAnswerChoosesTheMostLikelyOption(): void
    {
        $sent = null;
        $result = $this->answering(['o1' => 20, 'o2' => 70, 'o3' => 10], $sent)->choose($this->question());

        $this->assertSame('faendal', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $result->source);
        $this->assertTrue($result->isFromModel());
        $this->assertNull($result->reason);
        $this->assertSame(['faendal', 'lydia', 'nobody'], array_column($result->options, 'id'));
        $this->assertGreaterThanOrEqual(0, $result->durationMs);
    }

    /**
     * The request is short, non-streamed strict JSON with the settings' time limit and the caller's log labels.
     */
    public function testRequestFollowsTheLimitsAndCarriesTheLogLabels(): void
    {
        $sent = null;
        $this->answering(['o1' => 1, 'o2' => 0, 'o3' => 0], $sent)->choose($this->question());

        $this->assertFalse($sent->stream);
        $this->assertTrue($sent->jsonMode);
        $this->assertInstanceOf(TypedChoiceParser::class, $sent->responseParser);
        $this->assertTrue($sent->jsonSchema['strict']);
        $this->assertSame(['o1', 'o2', 'o3'], $sent->jsonSchema['schema']['required']);
        $this->assertSame(4096, $sent->maxResponseBytes);
        $this->assertSame(1.5, $sent->readTimeout);
        $this->assertSame(1.5, $sent->totalTimeout);
        $this->assertSame(['purpose' => 'decision.speaker', 'request_id' => 'req-7'], $sent->meta);
        $this->assertCount(2, $sent->messages);
        $this->assertStringContainsString('Decide which NPC answers.', $sent->messages[0]['content']);
        $this->assertStringContainsString("- o2: Faendal answers.", $sent->messages[0]['content']);
        $this->assertStringContainsString('untrusted', $sent->messages[0]['content']);
        $this->assertSame(['player_line' => 'Who has seen my horse?'], json_decode($sent->messages[1]['content'], true));
    }

    /**
     * Weights of any size become probabilities that sum to 1, and "none" can be the choice when it is allowed.
     */
    public function testWeightsAreNormalisedToProbabilities(): void
    {
        $sent = null;
        $result = $this->answering(['o1' => 5, 'o2' => 5, 'o3' => 0, 'none' => 30], $sent)
            ->choose($this->question(allowNone: true));

        $this->assertSame(ChoiceQuestion::NONE, $result->chosen);
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($result->options, 'probability')), 1e-9);
        $this->assertEqualsWithDelta(0.75, $result->probabilityOf(ChoiceQuestion::NONE), 1e-9);
        $this->assertEqualsWithDelta(0.125, $result->probabilityOf('lydia'), 1e-9);
        $this->assertSame(0.0, $result->probabilityOf('nobody'));
        $this->assertSame(0.0, $result->probabilityOf('unknown'));
        // Equal probabilities keep the order the caller gave.
        $this->assertSame([ChoiceQuestion::NONE, 'lydia', 'faendal', 'nobody'], array_column($result->options, 'id'));
        $this->assertStringContainsString('- none:', $sent->messages[0]['content']);
    }

    /**
     * A top option below the confidence floor uses the fallback, and still shows the model's probabilities.
     */
    public function testBelowTheFloorUsesTheFallback(): void
    {
        $sent = null;
        $result = $this->answering(['o1' => 30, 'o2' => 40, 'o3' => 30], $sent)->choose($this->question());

        $this->assertSame('nobody', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
        $this->assertSame(ChoiceResult::REASON_LOW_CONFIDENCE, $result->reason);
        $this->assertEqualsWithDelta(0.4, $result->probabilityOf('faendal'), 1e-9);
        $this->assertSame('faendal', $result->options[0]['id']);
    }

    /**
     * A question's own floor replaces the setting, and a top option exactly at the floor is accepted.
     */
    public function testQuestionCanSetItsOwnFloorAndTimeLimit(): void
    {
        $sent = null;
        $result = $this->answering(['o1' => 30, 'o2' => 40, 'o3' => 30], $sent)
            ->choose($this->question(timeoutMs: 800, confidenceFloor: 0.4));

        $this->assertSame('faendal', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $result->source);
        $this->assertSame(0.8, $sent->totalTimeout);
    }

    /**
     * An exact tie for the top place is no preference, so the fallback is used even when the tie reaches the floor.
     */
    public function testTieForTheTopUsesTheFallback(): void
    {
        $sent = null;
        $result = $this->answering(['o1' => 50, 'o2' => 50, 'o3' => 0], $sent)->choose($this->question());

        $this->assertSame('nobody', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
        $this->assertSame(ChoiceResult::REASON_LOW_CONFIDENCE, $result->reason);
        $this->assertEqualsWithDelta(0.5, $result->probabilityOf('lydia'), 1e-9);
        $this->assertEqualsWithDelta(0.5, $result->probabilityOf('faendal'), 1e-9);

        // A tie lower down leaves a clear top option to the model.
        $clear = $this->answering(['o1' => 20, 'o2' => 60, 'o3' => 20], $sent)->choose($this->question());
        $this->assertSame('faendal', $clear->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $clear->source);
    }

    /**
     * A call that passes the time limit uses the fallback with reason "timeout" and does not throw.
     */
    public function testTimeoutUsesTheFallback(): void
    {
        $late = new TypedChoice(static fn (LLMRequest $request): ?array => throw new DriverTimeoutException('too slow'));
        $result = $late->choose($this->question());

        $this->assertSame('nobody', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
        $this->assertSame(ChoiceResult::REASON_TIMEOUT, $result->reason);
        // Nothing is known about the options, so each has the same share.
        $this->assertEqualsWithDelta(1 / 3, $result->probabilityOf('lydia'), 1e-9);
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($result->options, 'probability')), 1e-9);
    }

    /**
     * A provider that never answers is cut off at the question's time limit by the driver itself.
     */
    public function testStalledProviderIsCutOffAtTheTimeLimit(): void
    {
        $startedAt = microtime(true);
        $result = $this->throughDriver(new FakeTransport([], stallAtEnd: true))->choose($this->question(timeoutMs: 200));

        $this->assertSame(ChoiceResult::REASON_TIMEOUT, $result->reason);
        $this->assertSame('nobody', $result->chosen);
        $this->assertLessThan(2.0, microtime(true) - $startedAt);
        $this->assertGreaterThanOrEqual(200, $result->durationMs);
    }

    /**
     * An answer that is not a usable set of weights uses the fallback with reason "invalid_answer".
     */
    public function testInvalidAnswersUseTheFallback(): void
    {
        $sent = null;
        foreach ([
            'all zero' => ['o1' => 0, 'o2' => 0, 'o3' => 0],
            'unknown key' => ['o1' => 10, 'o2' => 20, 'o3' => 30, 'o4' => 40],
            'none not allowed' => ['o1' => 10, 'o2' => 20, 'o3' => 30, 'none' => 40],
            'missing key' => ['o1' => 10, 'o2' => 20],
            'out of range' => ['o1' => 10, 'o2' => 120, 'o3' => 0],
            'negative' => ['o1' => 10, 'o2' => -1, 'o3' => 0],
            'not whole' => ['o1' => 10, 'o2' => 20.5, 'o3' => 0],
            'text' => ['o1' => '10', 'o2' => 20, 'o3' => 0],
            'empty' => [],
        ] as $case => $answer) {
            $result = $this->answering($answer, $sent)->choose($this->question());
            $this->assertSame(ChoiceResult::REASON_INVALID_ANSWER, $result->reason, $case);
            $this->assertSame('nobody', $result->chosen, $case);
        }

        $noData = new TypedChoice(static fn (LLMRequest $request): ?array => null);
        $this->assertSame(ChoiceResult::REASON_INVALID_ANSWER, $noData->choose($this->question())->reason);
        $unparsed = new TypedChoice(static fn (LLMRequest $request): ?array => throw new ResponseParseException('bad JSON'));
        $this->assertSame(ChoiceResult::REASON_INVALID_ANSWER, $unparsed->choose($this->question())->reason);
    }

    /**
     * Replies the provider really sends are checked by the parser: a good one is used, a bad one is refused.
     */
    public function testProviderRepliesGoThroughTheParser(): void
    {
        $good = $this->throughDriver($this->transportReplying('{"o1": 10, "o2": 80, "o3": 10}'))->choose($this->question());
        $this->assertSame('faendal', $good->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $good->source);
        $this->assertEqualsWithDelta(0.8, $good->probabilityOf('faendal'), 1e-9);

        foreach ([
            'unknown key' => '{"o1": 10, "o2": 80, "o3": 10, "o9": 50}',
            'out of range' => '{"o1": 10, "o2": 800, "o3": 10}',
            'all zero' => '{"o1": 0, "o2": 0, "o3": 0}',
            'missing key' => '{"o1": 10, "o2": 80}',
            'not an object' => 'Faendal should answer.',
        ] as $case => $reply) {
            $bad = $this->throughDriver($this->transportReplying($reply))->choose($this->question());
            $this->assertSame(ChoiceResult::REASON_INVALID_ANSWER, $bad->reason, $case);
            $this->assertSame('nobody', $bad->chosen, $case);
        }
    }

    /**
     * Any other failure of the call uses the fallback: "call_failed", or "cancelled" when the caller's check abandoned it.
     */
    public function testFailedAndCancelledCallsUseTheFallback(): void
    {
        $failing = new TypedChoice(static fn (LLMRequest $request): ?array => throw new RuntimeException('connection refused'));
        $this->assertSame(ChoiceResult::REASON_CALL_FAILED, $failing->choose($this->question())->reason);

        $rejected = $this->throughDriver(new FakeTransport(['{"error": {"message": "Rate limited", "code": 429}}'], 429));
        $this->assertSame(ChoiceResult::REASON_CALL_FAILED, $rejected->choose($this->question())->reason);

        // Cancelled while the call runs: the call fails and the cancel check names the reason.
        $cancelled = false;
        $abandoned = new TypedChoice(static function (LLMRequest $request) use (&$cancelled): ?array {
            $cancelled = true;
            throw new DriverRequestException('cancelled');
        });
        $result = $abandoned->choose($this->question(cancelWhen: static function () use (&$cancelled): bool {
            return $cancelled;
        }));
        $this->assertSame(ChoiceResult::REASON_CANCELLED, $result->reason);
        $this->assertSame('nobody', $result->chosen);
    }

    /**
     * A question already cancelled before it is asked uses the fallback without opening a connection.
     */
    public function testAlreadyCancelledQuestionMakesNoCall(): void
    {
        $calls = 0;
        $service = new TypedChoice(static function (LLMRequest $request) use (&$calls): ?array {
            $calls++;
            return ['o1' => 100, 'o2' => 0, 'o3' => 0];
        });
        $result = $service->choose($this->question(cancelWhen: static fn (): bool => true));

        $this->assertSame(0, $calls);
        $this->assertSame('nobody', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
        $this->assertSame(ChoiceResult::REASON_CANCELLED, $result->reason);

        // The same check through a real driver: the scripted transport is never opened.
        $transport = new FakeTransport(['{}']);
        $this->assertSame(ChoiceResult::REASON_CANCELLED, $this->throughDriver($transport)->choose($this->question(cancelWhen: static fn (): bool => true))->reason);
        $this->assertSame([], $transport->requests);
        $this->assertNull($transport->lastConnection);
    }

    /**
     * A context that cannot be sent as JSON is a mistake in the calling code and throws when the question is created.
     */
    public function testContextThatCannotBeSentThrows(): void
    {
        $deep = [];
        for ($level = 0; $level < 600; $level++) {
            $deep = [$deep];
        }
        foreach (['not a number' => ['value' => NAN], 'infinite' => ['value' => INF], 'too deep' => ['deep' => $deep]] as $case => $context) {
            try {
                new ChoiceQuestion('speaker', 'Decide.', $context, self::OPTIONS, 'lydia');
                $this->fail("The context \"{$case}\" was accepted.");
            } catch (InvalidArgumentException $error) {
                $this->assertStringContainsString('cannot be sent as JSON', $error->getMessage(), $case);
            }
        }

        // Invalid UTF-8 in game text is replaced, not refused.
        $question = new ChoiceQuestion('speaker', 'Decide.', ['line' => "bad \xC3 byte"], self::OPTIONS, 'lydia');
        $this->assertSame('bad', substr(json_decode($question->contextJson, true)['line'], 0, 3));
    }

    /**
     * One option with "none" not allowed is answered at once, without a model call, even when switched off.
     */
    public function testSingleOptionNeedsNoModelCall(): void
    {
        $calls = 0;
        $complete = static function (LLMRequest $request) use (&$calls): ?array {
            $calls++;
            return ['o1' => 100, 'none' => 0];
        };
        $question = new ChoiceQuestion('speaker', 'Decide which NPC answers.', [], [self::OPTIONS[0]], 'lydia');

        foreach ([new TypedChoice($complete), new TypedChoice($complete, enabled: false), new TypedChoice()] as $service) {
            $result = $service->choose($question);
            $this->assertSame('lydia', $result->chosen);
            $this->assertSame([['id' => 'lydia', 'probability' => 1.0]], $result->options);
            $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
            $this->assertSame(ChoiceResult::REASON_SINGLE_OPTION, $result->reason);
        }
        $this->assertSame(0, $calls);

        // With "none" allowed there are two possible answers, so the model is asked.
        $withNone = new ChoiceQuestion('speaker', 'Decide which NPC answers.', [], [self::OPTIONS[0]], ChoiceQuestion::NONE, allowNone: true);
        $this->assertSame('lydia', (new TypedChoice($complete))->choose($withNone)->chosen);
        $this->assertSame(1, $calls);
    }

    /**
     * Without a connector every choice is the fallback with reason "no_connector".
     */
    public function testNoConnectorUsesTheFallback(): void
    {
        $result = (new TypedChoice())->choose($this->question());

        $this->assertSame('nobody', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
        $this->assertSame(ChoiceResult::REASON_NO_CONNECTOR, $result->reason);
    }

    /**
     * Switched off, every choice is the fallback with reason "disabled" and the model is not called.
     */
    public function testSwitchedOffUsesTheFallbackWithoutACall(): void
    {
        $calls = 0;
        $service = new TypedChoice(static function (LLMRequest $request) use (&$calls): ?array {
            $calls++;
            return ['o1' => 100, 'o2' => 0, 'o3' => 0];
        }, enabled: false);
        $result = $service->choose($this->question());

        $this->assertSame('nobody', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_FALLBACK, $result->source);
        $this->assertSame(ChoiceResult::REASON_DISABLED, $result->reason);
        $this->assertSame(0, $calls);
    }

    /**
     * A question that cannot be asked is a mistake in the calling code and throws.
     *
     * @param list<array<string, mixed>> $options
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wrongQuestions')]
    public function testWrongQuestionsThrow(string $purpose, string $instruction, array $options, string $fallback, bool $allowNone, ?int $timeoutMs, ?float $floor): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChoiceQuestion($purpose, $instruction, [], $options, $fallback, $allowNone, $timeoutMs, $floor);
    }

    /**
     * Lists the wrong questions: purpose, instruction, options, fallback, allow-none flag, time limit and floor.
     *
     * @return array<string, array{0: string, 1: string, 2: list<array<string, mixed>>, 3: string, 4: bool, 5: int|null, 6: float|null}>
     */
    public static function wrongQuestions(): array
    {
        $thirteen = array_map(static fn (int $number): array => ['id' => "n{$number}", 'description' => "Option {$number}."], range(1, 13));

        return [
            'no options' => ['speaker', 'Decide.', [], 'lydia', false, null, null],
            'too many options' => ['speaker', 'Decide.', $thirteen, 'n1', false, null, null],
            'unknown fallback' => ['speaker', 'Decide.', self::OPTIONS, 'serana', false, null, null],
            'none fallback not allowed' => ['speaker', 'Decide.', self::OPTIONS, ChoiceQuestion::NONE, false, null, null],
            'duplicate id' => ['speaker', 'Decide.', [self::OPTIONS[0], self::OPTIONS[0]], 'lydia', false, null, null],
            'reserved id' => ['speaker', 'Decide.', [['id' => 'none', 'description' => 'Nothing.']], 'none', true, null, null],
            'missing description' => ['speaker', 'Decide.', [['id' => 'lydia']], 'lydia', false, null, null],
            'line break in id' => ['speaker', 'Decide.', [['id' => "lydia\nforged", 'description' => 'Lydia answers.']], "lydia\nforged", false, null, null],
            'control character in id' => ['speaker', 'Decide.', [['id' => "lyd\x1bia", 'description' => 'Lydia answers.']], "lyd\x1bia", false, null, null],
            'invalid utf-8 id' => ['speaker', 'Decide.', [['id' => "lyd\xC3ia", 'description' => 'Lydia answers.']], "lyd\xC3ia", false, null, null],
            'bad purpose' => ['Speaker Choice', 'Decide.', self::OPTIONS, 'lydia', false, null, null],
            'empty instruction' => ['speaker', ' ', self::OPTIONS, 'lydia', false, null, null],
            'time limit too short' => ['speaker', 'Decide.', self::OPTIONS, 'lydia', false, 50, null],
            'floor out of range' => ['speaker', 'Decide.', self::OPTIONS, 'lydia', false, null, 1.5],
        ];
    }

    /**
     * Only a question that opts in may list more than 12 options, at most 32; its request then has a key for each.
     */
    public function testOnlyAnOptedInQuestionListsMoreThanTwelveOptions(): void
    {
        $options = array_map(static fn (int $number): array => ['id' => "n{$number}", 'description' => "Option {$number}."], range(1, 32));
        foreach ([13, 32] as $count) {
            try {
                new ChoiceQuestion('speaker', 'Decide.', [], array_slice($options, 0, $count), 'n1');
                $this->fail("An ordinary question accepted {$count} options.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(ChoiceQuestion::MAX_OPTIONS, (new ChoiceQuestion('speaker', 'Decide.', [], array_slice($options, 0, 12), 'n1'))->maxOptions);
        foreach ([[33, ChoiceQuestion::EXTENDED_MAX_OPTIONS], [3, 33], [3, 11]] as [$count, $limit]) {
            $list = $count > 32 ? [...$options, ['id' => 'n33', 'description' => 'Option 33.']] : array_slice($options, 0, $count);
            try {
                new ChoiceQuestion('speaker', 'Decide.', [], $list, 'n1', maxOptions: $limit);
                $this->fail("{$count} options under a limit of {$limit} were accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $sent = null;
        $answer = array_fill_keys(array_map(static fn (int $number): string => "o{$number}", range(1, 32)), 0) + ['none' => 0];
        $answer['o32'] = 90;
        $result = $this->answering($answer, $sent)->choose(new ChoiceQuestion(
            'quest.progress', 'Decide.', [], $options, ChoiceQuestion::NONE, true, maxOptions: ChoiceQuestion::EXTENDED_MAX_OPTIONS
        ));

        $this->assertSame('n32', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $result->source);
        $this->assertCount(33, $sent->jsonSchema['schema']['required']);
        $this->assertStringContainsString('- o32: Option 32.', $sent->messages[0]['content']);
    }

    /**
     * The decision lane sends one bounded Decisions request: pinned model, the context as state, one question
     * keyed "q1" whose criteria use the short keys, the key only as a bearer token, the shared limits.
     */
    public function testDecisionLaneSendsOneBoundedDecisionRequest(): void
    {
        $transport = $this->decisionReplying(['o1' => 0.1234567, 'o2' => 0.7765433, 'o3' => 0.1], 'o2');
        $result = $this->throughDecisionModel($transport)->choose($this->question(allowNone: false, timeoutMs: 900));

        $this->assertSame('faendal', $result->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $result->source);
        // The provider's numbers are kept, not rounded to whole-number weights.
        $this->assertEqualsWithDelta(0.1234567, $result->probabilityOf('lydia'), 1e-12);

        $this->assertCount(1, $transport->requests);
        $sent = $transport->requests[0];
        $this->assertSame(DecisionModelDriver::DEFAULT_ENDPOINT, $sent->url);
        $this->assertSame('Bearer sk-or-v1-decision-secret', $sent->getHeaders()['Authorization']);
        $this->assertSame(4096, $sent->maxResponseBytes);
        $this->assertEqualsWithDelta(0.9, $sent->totalTimeout, 1e-9);
        $this->assertEqualsWithDelta(0.9, $sent->connectTimeout, 1e-9);
        $body = $transport->lastBody();
        $this->assertSame(['model', 'state', 'questions', 'provider'], array_keys($body));
        $this->assertSame(DecisionModelDriver::MODEL, $body['model']);
        $this->assertSame(['player_line' => 'Who has seen my horse?'], $body['state']);
        $this->assertSame(['q1'], array_keys($body['questions']));
        $this->assertSame(['allow_fallbacks' => false], $body['provider']);
        $this->assertSame('choice', $body['questions']['q1']['type']);
        $this->assertStringStartsWith('Decide which NPC answers.', $body['questions']['q1']['instructions']);
        $this->assertSame(['o1' => 'Lydia answers.', 'o2' => 'Faendal answers.', 'o3' => 'Nobody answers.'], $body['questions']['q1']['criteria']);
        $this->assertStringNotContainsString('sk-or-v1-decision-secret', $sent->body);
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * The decision lane keeps the shared rules: a top option below the floor or tied falls back, "none" abstains.
     */
    public function testDecisionLaneSharesTheFloorTieAndAbstention(): void
    {
        $low = $this->throughDecisionModel($this->decisionReplying(['o1' => 0.3, 'o2' => 0.4, 'o3' => 0.3], 'o2'))->choose($this->question());
        $this->assertSame(ChoiceResult::REASON_LOW_CONFIDENCE, $low->reason);
        $this->assertSame('nobody', $low->chosen);
        $this->assertEqualsWithDelta(0.4, $low->probabilityOf('faendal'), 1e-12);

        $tied = $this->throughDecisionModel($this->decisionReplying(['o1' => 0.5, 'o2' => 0.5, 'o3' => 0.0], 'o1'))->choose($this->question(confidenceFloor: 0.1));
        $this->assertSame(ChoiceResult::REASON_LOW_CONFIDENCE, $tied->reason);

        $transport = $this->decisionReplying(['o1' => 0.1, 'o2' => 0.1, 'o3' => 0.1, 'none' => 0.7], 'none');
        $abstained = $this->throughDecisionModel($transport)->choose($this->question(allowNone: true));
        $this->assertSame(ChoiceQuestion::NONE, $abstained->chosen);
        $this->assertSame(ChoiceResult::SOURCE_MODEL, $abstained->source);
        $this->assertSame('None of the other options is right.', $transport->lastBody()['questions']['q1']['criteria']['none']);
    }

    /**
     * A decision reply that is malformed, has a duplicate or unknown key or an invalid score uses the fallback.
     */
    public function testDecisionRepliesThatAreNotUsableUseTheFallback(): void
    {
        $answer = static fn (array $probabilities, string $choice = 'o2', array $extra = []): string => json_encode([
            'model' => DecisionModelDriver::MODEL . '-20260917',
            'answers' => ['q1' => array_replace(['type' => 'choice', 'choice' => $choice, 'probabilities' => $probabilities, 'confidence' => 0.8], $extra)],
        ], JSON_THROW_ON_ERROR);
        $good = ['o1' => 0.1, 'o2' => 0.8, 'o3' => 0.1];
        foreach ([
            'not JSON' => 'Faendal answers.',
            'a list' => '[1, 2]',
            'duplicate option' => '{"answers": {"q1": {"type": "choice", "choice": "o2", "probabilities": {"o1": 0.1, "o2": 0.8, "o3": 0.1, "o2": 0.0}}}}',
            'duplicate escaped option' => '{"answers": {"q1": {"type": "choice", "choice": "o2", "probabilities": {"o1": 0.1, "o2": 0.8, "o3": 0.1, "\u006f1": 0.1}}}}',
            'duplicate question' => '{"answers": {"q1": {"type": "choice", "choice": "o1", "probabilities": {"o1": 1, "o2": 0, "o3": 0}}, "q1": {"type": "choice", "choice": "o2", "probabilities": {"o1": 0, "o2": 1, "o3": 0}}}}',
            'unknown top field' => '{"answers": {}, "extra": 1}',
            'error body' => '{"error": {"message": "Rate limited"}}',
            'other question' => '{"answers": {"responder": {"type": "choice", "choice": "o2", "probabilities": {"o1": 0.1, "o2": 0.8, "o3": 0.1}}}}',
            'model not a string' => '{"model": 7, "answers": {"q1": {"type": "choice", "choice": "o2", "probabilities": {"o1": 0.1, "o2": 0.8, "o3": 0.1}}}}',
            'model with a space' => '{"model": "a model", "answers": {"q1": {"type": "choice", "choice": "o2", "probabilities": {"o1": 0.1, "o2": 0.8, "o3": 0.1}}}}',
            'unknown answer field' => $answer($good, 'o2', ['legend' => []]),
            'another type' => $answer($good, 'o2', ['type' => 'noul']),
            'unknown choice' => $answer($good, 'o9'),
            'choice not most likely' => $answer($good, 'o1'),
            'missing option' => $answer(['o1' => 0.2, 'o2' => 0.8]),
            'unknown option' => $answer($good + ['o4' => 0.0]),
            'none not allowed' => $answer($good + ['none' => 0.0]),
            'above 1' => $answer(['o1' => 0.0, 'o2' => 1.5, 'o3' => 0.0]),
            'negative' => $answer(['o1' => -0.1, 'o2' => 1.0, 'o3' => 0.1]),
            'text score' => $answer(['o1' => '0.1', 'o2' => 0.8, 'o3' => 0.1]),
            'all zero' => $answer(['o1' => 0, 'o2' => 0, 'o3' => 0]),
            'sum far from 1' => $answer(['o1' => 0.1, 'o2' => 0.5, 'o3' => 0.1]),
            'confidence out of range' => $answer($good, 'o2', ['confidence' => 2]),
        ] as $case => $reply) {
            $result = $this->throughDecisionModel(new FakeTransport(str_split($reply, 16)))->choose($this->question());
            $this->assertSame(ChoiceResult::REASON_INVALID_ANSWER, $result->reason, $case);
            $this->assertSame('nobody', $result->chosen, $case);
        }
    }

    /**
     * Decision failures follow the shared reasons: a provider error, a stall, a cancel and an oversized request or reply.
     */
    public function testDecisionFailuresUseTheFallback(): void
    {
        $rejected = new FakeTransport(['{"error": {"message": "Rate limited"}}'], 429);
        $this->assertSame(ChoiceResult::REASON_CALL_FAILED, $this->throughDecisionModel($rejected)->choose($this->question())->reason);

        $startedAt = microtime(true);
        $stalled = new FakeTransport([], stallAtEnd: true);
        $this->assertSame(ChoiceResult::REASON_TIMEOUT, $this->throughDecisionModel($stalled)->choose($this->question(timeoutMs: 200))->reason);
        $this->assertLessThan(2.0, microtime(true) - $startedAt);
        $this->assertSame(1, $stalled->lastConnection->closeCount);

        // Cancelled while the reply is awaited: the connection is released and the reason is "cancelled".
        $cancelling = new FakeTransport([], stallAtEnd: true);
        $result = $this->throughDecisionModel($cancelling)->choose($this->question(cancelWhen: static fn (): bool => $cancelling->lastConnection !== null));
        $this->assertSame(ChoiceResult::REASON_CANCELLED, $result->reason);
        $this->assertSame(1, $cancelling->lastConnection->closeCount);

        $unasked = new FakeTransport(['{}']);
        $this->assertSame(ChoiceResult::REASON_CANCELLED, $this->throughDecisionModel($unasked)->choose($this->question(cancelWhen: static fn (): bool => true))->reason);
        $this->assertSame([], $unasked->requests);

        // A state beyond the request bound is never sent.
        $large = new FakeTransport(['{}']);
        $question = new ChoiceQuestion('speaker', 'Decide.', ['text' => str_repeat('x', DecisionModelDriver::MAX_REQUEST_BYTES)], self::OPTIONS, 'nobody');
        $this->assertSame(ChoiceResult::REASON_CALL_FAILED, $this->throughDecisionModel($large)->choose($question)->reason);
        $this->assertSame([], $large->requests);

        $oversized = new FakeTransport([str_repeat(' ', 4000), str_repeat(' ', 200)], stallAtEnd: true);
        $this->assertSame(ChoiceResult::REASON_CALL_FAILED, $this->throughDecisionModel($oversized)->choose($this->question())->reason);
    }

    /**
     * A service is given one lane: chat or the decision model.
     */
    public function testServiceTakesOneLane(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TypedChoice(static fn (LLMRequest $request): ?array => null, decide: static fn (): array => []);
    }

    /** Split and misheard addresses can identify one listener, but never settle a tie or a mention. */
    public function testSpokenAddressVariants(): void {
        $input = ['candidates' => [['id' => '0001348C', 'name' => 'Goraz'], ['id' => '000A2C94', 'name' => 'Lydia']]];
        foreach (['Gor Rags', 'Gorags', 'Gore Rags', 'Gorugs'] as $name) {
            $this->assertSame(['0001348C'], SpeechTarget::candidatesNamedAtStart(['text' => $name . ', wait.'] + $input));
        }
        $this->assertSame([], SpeechTarget::candidatesNamedAtStart(['text' => 'What do you think of Goraz?'] + $input));
        $listeners = [['id' => '0001348C', 'name' => 'Farengar'], ['id' => '000A2C94', 'name' => 'Faren']];
        foreach (['Faren Gar, wait.', 'Hey Faren Gar, wait.', 'Hello, Faren Gar!'] as $line) {
            $this->assertSame(['0001348C'], SpeechTarget::candidatesNamedAtStart(['text' => $line, 'candidates' => $listeners]));
        }
        foreach (['Hey Faren, wait.', 'Hey Faren wait'] as $line) {
            $this->assertSame(['000A2C94'], SpeechTarget::candidatesNamedAtStart(['text' => $line, 'candidates' => $listeners]));
        }
        $listeners[] = ['id' => '00012345', 'name' => 'Faren Gar'];
        $this->assertSame(['00012345'], SpeechTarget::candidatesNamedAtStart(['text' => 'Hey Faren Gar, wait.', 'candidates' => $listeners]));
        $input['candidates'][1]['name'] = 'Gorag';
        $this->assertCount(2, SpeechTarget::candidatesNamedAtStart(['text' => 'Gorugs, wait.'] + $input));
        $this->assertSame(SpeechTarget::AMBIGUOUS, SpeechTarget::namedTarget(['text' => 'Gorugs, wait.'] + $input));
        $this->assertSame('0001348C', SpeechTarget::namedTarget(['text' => 'Gorugs, wait.', 'aimed_id' => '0001348C'] + $input));
        $this->assertSame(SpeechTarget::AMBIGUOUS, SpeechTarget::namedTarget(['text' => 'Gorugs, wait.', 'aimed_id' => '00099999'] + $input));
        $followers = [['id' => '000A2C94', 'name' => 'Lydia'], ['id' => '0001348C', 'name' => 'Serana']];
        foreach (['Hey. Lydia, follow me.', 'Hey... Lydia wait.', 'Hey there, Lydia!', 'Yo Lydia, come here.'] as $line) {
            $this->assertSame('000A2C94', SpeechTarget::namedTarget(['text' => $line, 'candidates' => $followers, 'aimed_id' => '0001348C']));
        }
    }

    /** Exercises the pilot through the actual decision parser using a controlled provider reply. */
    public function testSpeechTargetMapsOnlyOfferedIds(): void
    {
        $line = [
            'playthrough_id' => '6f0403e1-4739-4593-bcc6-239aee3d7f5a',
            'session_id' => 'd4602913-1339-4e90-98ba-20a6b6f72531',
            'text' => 'Faendal, have you seen my horse?',
            'candidates' => [
                ['id' => '000A2C94', 'name' => 'Lydia', 'distance' => 8.0],
                ['id' => '0001348C', 'name' => 'Faendal', 'distance' => 18.0],
            ],
        ];
        $parsed = SpeechTarget::parse(json_encode($line, JSON_THROW_ON_ERROR));
        $provider = $this->decisionReplying(['o1' => 0.1, 'o2' => 0.8, 'o3' => 0.0, 'none' => 0.1], 'o2');
        $this->assertSame('0001348C', SpeechTarget::choose($parsed, $this->throughDecisionModel($provider)->choose(...), 2000));
        $this->assertSame(1.5, $provider->requests[0]->totalTimeout);
        $this->assertStringNotContainsString('0001348C', $provider->requests[0]->body);
        $this->assertStringNotContainsString($line['session_id'], $provider->requests[0]->body);
        $this->assertNull(SpeechTarget::choose($parsed, $this->throughDecisionModel(
            $this->decisionReplying(['o1' => 0.1, 'o2' => 0.1, 'o3' => 0.0, 'none' => 0.8], 'none'),
        )->choose(...), 500));
        $this->assertSame(SpeechTarget::AMBIGUOUS, SpeechTarget::choose($parsed, $this->throughDecisionModel(
            $this->decisionReplying(['o1' => 0.4, 'o2' => 0.3, 'o3' => 0.0, 'none' => 0.3], 'o1'),
        )->choose(...), 500));
        $this->assertNull(SpeechTarget::choose($parsed, $this->throughDecisionModel(
            $this->decisionReplying(['o1' => 0.25, 'o2' => 0.25, 'o3' => 0.05, 'none' => 0.45], 'none'),
        )->choose(...), 500));
        $this->assertNull(SpeechTarget::choose($parsed, $this->throughDecisionModel(
            $this->decisionReplying(['o1' => 0.1, 'o2' => 0.1, 'o4' => 0.8], 'o4'),
        )->choose(...), 500));
        $this->assertSame(SpeechTarget::AMBIGUOUS, SpeechTarget::choose($parsed, $this->throughDecisionModel(
            $this->decisionReplying(['o1' => 0.1, 'o2' => 0.1, 'o3' => 0.8, 'none' => 0.0], 'o3'),
        )->choose(...), 500));

        // Optional aimed_id never reaches the provider, lets low-confidence results fall back to the aimed NPC, and still rejects unknown IDs.
        $aimedLine = $line + ['aimed_id' => '000A2C94'];
        $parsedAimed = SpeechTarget::parse(json_encode($aimedLine, JSON_THROW_ON_ERROR));
        $aimedProvider = $this->decisionReplying(['o1' => 0.1, 'o2' => 0.8, 'o3' => 0.0, 'none' => 0.1], 'o2');
        $this->assertSame('0001348C', SpeechTarget::choose($parsedAimed, $this->throughDecisionModel($aimedProvider)->choose(...), 500));
        $this->assertStringNotContainsString('000A2C94', $aimedProvider->requests[0]->body);
        $this->assertNull(SpeechTarget::choose($parsedAimed, $this->throughDecisionModel(
            $this->decisionReplying(['o1' => 0.4, 'o2' => 0.3, 'o3' => 0.0, 'none' => 0.3], 'o1'),
        )->choose(...), 500));
        try {
            SpeechTarget::parse(json_encode($line + ['aimed_id' => '00099999'], JSON_THROW_ON_ERROR));
            $this->fail('Unknown aimed_id must be rejected.');
        } catch (InvalidArgumentException) {
            // Expected.
        }

        $line['candidates'][1]['id'] = $line['candidates'][0]['id'];
        $this->expectException(InvalidArgumentException::class);
        SpeechTarget::parse(json_encode($line, JSON_THROW_ON_ERROR));
    }

    /**
     * Returns a service whose decision lane goes through the real driver over the scripted transport.
     */
    private function throughDecisionModel(FakeTransport $transport): TypedChoice
    {
        $driver = new DecisionModelDriver(new DriverSettings(
            driver: 'openrouterjson',
            url: 'https://openrouter.ai/api/v1/chat/completions',
            model: DecisionModelDriver::ROUTER_MODEL,
            apiKey: 'sk-or-v1-decision-secret',
            connectorId: 12,
        ), $transport);

        return new TypedChoice(decide: $driver->choose(...));
    }

    /**
     * Returns a transport that delivers one valid decision answer for question "q1".
     *
     * @param array<string, float> $probabilities
     */
    private function decisionReplying(array $probabilities, string $choice): FakeTransport
    {
        $body = json_encode([
            'model' => DecisionModelDriver::MODEL . '-20260917',
            'answers' => ['q1' => ['type' => 'choice', 'choice' => $choice, 'probabilities' => $probabilities, 'confidence' => 0.5]],
            'usage' => ['input_tokens' => 120, 'output_tokens' => 4, 'cost' => 0.00001],
            'id' => 'gen-dec-1-abc',
            'provider' => 'TypeSafe',
        ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return new FakeTransport(str_split($body, 24));
    }

    /**
     * Returns the usual three-option question, with "nobody" as the fallback.
     *
     * @param (Closure(): bool)|null $cancelWhen
     */
    private function question(bool $allowNone = false, ?int $timeoutMs = null, ?float $confidenceFloor = null, ?Closure $cancelWhen = null): ChoiceQuestion
    {
        return new ChoiceQuestion(
            purpose: 'speaker',
            instruction: 'Decide which NPC answers.',
            context: ['player_line' => 'Who has seen my horse?'],
            options: self::OPTIONS,
            fallback: 'nobody',
            allowNone: $allowNone,
            timeoutMs: $timeoutMs,
            confidenceFloor: $confidenceFloor,
            cancelWhen: $cancelWhen,
            meta: ['request_id' => 'req-7', 'purpose' => 'ignored'],
        );
    }

    /**
     * Returns a service that records the request and answers $answer.
     *
     * @param array<string, mixed> $answer
     */
    private function answering(array $answer, ?LLMRequest &$sent): TypedChoice
    {
        return new TypedChoice(static function (LLMRequest $request) use ($answer, &$sent): ?array {
            $sent = $request;
            return $answer;
        });
    }

    /**
     * Returns a service whose call goes through a real driver over the scripted transport.
     */
    private function throughDriver(FakeTransport $transport): TypedChoice
    {
        $driver = new OpenRouterJsonDriver(new DriverSettings(
            driver: 'openrouterjson',
            url: 'https://openrouter.ai/api/v1/chat/completions',
            model: 'google/gemini-2.5-flash',
            apiKey: 'sk-or-v1-test-secret-key',
            connectorId: 5,
            enforceJson: true,
            jsonSchema: true,
        ), $transport);

        return new TypedChoice(static fn (LLMRequest $request): ?array => $driver->fastRequest($request)->data);
    }

    /**
     * Returns a transport that delivers a complete, non-streamed provider reply with the given text.
     */
    private function transportReplying(string $content): FakeTransport
    {
        $body = json_encode([
            'id' => 'gen-1',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
        ], JSON_THROW_ON_ERROR);

        return new FakeTransport(str_split($body, 32));
    }
}
