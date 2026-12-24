<?php

/**
 * Tests that Oghma topic routing chooses one shortlisted topic, and otherwise keeps the native order, offline.
 */
declare(strict_types=1);

namespace Chim\Tests\OghmaManager;

use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\OghmaManager\OghmaRules;
use Chim\Managers\OghmaManager\OghmaTopicRouter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OghmaTopicRouterTest extends TestCase
{
    private const INDEX = [
        ['topic' => 'dragonsreach', 'aliases' => '', 'retrieval_phrases' => ''],
        ['topic' => 'dwemer', 'aliases' => 'dwarves,Deep Elves', 'retrieval_phrases' => ''],
        ['topic' => 'jarl_rumour', 'aliases' => 'jarl_health', 'retrieval_phrases' => ''],
        ['topic' => 'jarl_truth', 'aliases' => 'jarl_health', 'retrieval_phrases' => ''],
        ['topic' => 'whiterun', 'aliases' => '', 'retrieval_phrases' => ''],
    ];
    private const SECRET = 'Provider secret 7f3a';
    private const ELVES = 'Tell me about the elves beneath the city.';

    /** @var list<ChoiceQuestion> */
    private array $sent = [];
    private string $logFile;

    /**
     * Sends error_log() output to a file the test reads.
     */
    protected function setUp(): void
    {
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'oghma-router');
        ini_set('error_log', $this->logFile);
    }

    /**
     * Restores error_log() and removes the file.
     */
    protected function tearDown(): void
    {
        ini_restore('error_log');
        @unlink($this->logFile);
    }

    /**
     * A line naming any topic as a whole word is never sent, and keeps exactly the native order.
     */
    public function testANamedTopicBypassesTheRouter(): void
    {
        $router = $this->router('dwemer');
        foreach (['Tell me of the dwarves.', 'Is Whiterun far?', 'What of the jarl health?'] as $line) {
            self::assertSame(
                OghmaRules::rankTopics(self::INDEX, 'Dragonsreach', $line, ['dragonsreach']),
                $router->rankTopics(self::INDEX, 'Dragonsreach', $line, ['dragonsreach'])
            );
        }
        self::assertSame(['dragonsreach'], $router->rankTopics(self::INDEX, 'Dragonsreach', null));
        self::assertSame([], $this->sent);
    }

    /**
     * A model choice from the built-in shortlist takes the named-topic place, once, and the question is only that line.
     */
    public function testAShortlistedChoiceComesFirstAndOnce(): void
    {
        self::assertSame(
            ['dwemer', 'whiterun', 'dragonsreach'],
            $this->router('dwemer')->rankTopics(self::INDEX, 'Dragonsreach', self::ELVES, ['whiterun'])
        );
        self::assertSame(['whiterun'], $this->router('whiterun')->rankTopics(self::INDEX, null, 'Tell me about the rune of Whiterun hold.'));
        // "whiterun" is a whole name, so that line is not asked. The elves line is.
        self::assertCount(1, $this->sent);

        $question = $this->sent[0];
        self::assertSame(['line' => self::ELVES], $question->context);
        self::assertSame('oghma.topic', $question->purpose);
        self::assertSame(2500, $question->timeoutMs);
        self::assertSame(ChoiceQuestion::NONE, $question->fallback);
        self::assertTrue($question->allowNone);
        self::assertSame(['purpose' => 'oghma_topic_route', 'omit_payload_logs' => true], $question->meta);
        self::assertSame(['dwemer'], array_column($question->options, 'id'));
        self::assertStringContainsString('deep elves', $question->options[0]['description']);
        self::assertStringNotContainsString('dragonsreach', strtolower($question->contextJson));
    }

    /**
     * The choice uses the caller's time limit, clamped to 250–3000 ms.
     */
    public function testTheTotalTimeIsConfigured(): void
    {
        foreach ([250, 1500, 3000, 100, 9000] as $timeoutMs) {
            $router = new OghmaTopicRouter(function (ChoiceQuestion $question) use ($timeoutMs): ChoiceResult {
                $this->sent[] = $question;
                self::assertSame(max(250, min(3000, $timeoutMs)), $question->timeoutMs);

                return $this->model('dwemer');
            }, $timeoutMs);
            self::assertSame('dwemer', $router->routedTopic(self::INDEX, self::ELVES));
        }
        self::assertNull($this->router('dwemer')->routedTopic(self::INDEX, 'Tell me of the dwarves.'));
        self::assertNull($this->router('dwemer')->routedTopic(self::INDEX, null));
        self::assertCount(5, $this->sent);
    }

    /**
     * A name is kept only as an exact canonical ID or the exact name of one topic.
     */
    public function testOnlyExactUniqueNamesResolve(): void
    {
        self::assertSame('jarl_rumour', OghmaTopicRouter::resolve(self::INDEX, 'jarl_rumour'));
        self::assertSame('dwemer', OghmaTopicRouter::resolve(self::INDEX, 'Dwarves'));
        self::assertSame('dwemer', OghmaTopicRouter::resolve(self::INDEX, 'deep  elves!'));
        self::assertSame('dwemer', OghmaTopicRouter::resolve(self::INDEX, 'DWEMER'));
        foreach (['jarl_health', 'jarl health', 'dwarf', 'dwemer ruins', 'the dwarves', 'elves', 'whiterun hold', 'Solitude', '', 'dw', "dwemer\n", str_repeat('a', 257)] as $name) {
            self::assertNull(OghmaTopicRouter::resolve(self::INDEX, $name), $name);
        }
        self::assertSame(['jarl_rumour', 'jarl_truth'], OghmaRules::topicsNamed(self::INDEX, 'Jarl Health'));
    }

    /**
     * The shortlist is deterministic: shared words, then the earliest word, then the topic, and at most 12.
     */
    public function testTheShortlistIsDeterministicAndBounded(): void
    {
        $index = self::INDEX;
        for ($i = 0; $i < 14; $i++) {
            $index[] = ['topic' => sprintf('elf_%02d', $i), 'aliases' => 'elves', 'retrieval_phrases' => ''];
        }
        $first = OghmaRules::decisionShortlist($index, self::ELVES);
        $second = OghmaRules::decisionShortlist($index, self::ELVES);
        self::assertSame($first, $second);
        self::assertCount(OghmaRules::SHORTLIST_LIMIT, $first);
        self::assertSame('dwemer', $first[0]['id']);
        // No content word in common: nothing is offered, so nothing is asked.
        self::assertSame([], OghmaRules::decisionShortlist(self::INDEX, 'Erzähl mir von den Zwergen.'));
        self::assertNull($this->router('dwemer')->route(self::INDEX, 'Erzähl mir von den Zwergen.'));
        self::assertSame([], $this->sent);
    }

    /**
     * None, a failure, an ID outside the shortlist and an unsendable line keep the native order.
     */
    public function testEveryFailureKeepsTheNativeOrder(): void
    {
        $native = OghmaRules::rankTopics(self::INDEX, 'Dragonsreach', self::ELVES, ['whiterun']);
        $none = new OghmaTopicRouter(function (ChoiceQuestion $question): ChoiceResult {
            $this->sent[] = $question;

            return new ChoiceResult(
                [['id' => ChoiceQuestion::NONE, 'probability' => 1.0]],
                ChoiceQuestion::NONE,
                ChoiceResult::SOURCE_MODEL,
                null,
                1
            );
        });
        self::assertSame($native, $none->rankTopics(self::INDEX, 'Dragonsreach', self::ELVES, ['whiterun']));
        $failing = new OghmaTopicRouter(static fn (ChoiceQuestion $question): ChoiceResult => throw new RuntimeException(self::SECRET));
        self::assertSame($native, $failing->rankTopics(self::INDEX, 'Dragonsreach', self::ELVES, ['whiterun']));
        self::assertSame($native, $this->router('not-a-topic')->rankTopics(self::INDEX, 'Dragonsreach', self::ELVES, ['whiterun']));

        $sent = count($this->sent);
        $router = $this->router('dwemer');
        foreach ([str_repeat('ä', 513), '   ', "\xC3\x28", '?!...', '😀🔥 ?'] as $unsendable) {
            self::assertNull($router->route(self::INDEX, $unsendable));
        }
        self::assertCount($sent, $this->sent);

        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('Using the native topics.', $log);
        self::assertStringNotContainsString(self::SECRET, $log);
        self::assertStringNotContainsString('elves', $log);
    }

    /**
     * A router for a saved connector reads nothing until a choice is asked, so a named topic costs no lookup.
     */
    public function testAConnectorRouterIsLazy(): void
    {
        $router = OghmaTopicRouter::forConnector(123456);
        self::assertSame(
            OghmaRules::rankTopics(self::INDEX, null, 'Tell me of the dwarves.'),
            $router->rankTopics(self::INDEX, null, 'Tell me of the dwarves.')
        );
    }

    /**
     * Returns a router whose fake choice records the question and answers with $topic when that option was offered.
     */
    private function router(string $topic): OghmaTopicRouter
    {
        return new OghmaTopicRouter(function (ChoiceQuestion $question) use ($topic): ChoiceResult {
            $this->sent[] = $question;

            return $this->model($topic);
        });
    }

    /**
     * Returns a model result for $topic. The router still refuses an ID that was not offered.
     */
    private function model(string $topic): ChoiceResult
    {
        return new ChoiceResult(
            [['id' => $topic, 'probability' => 1.0]],
            $topic,
            ChoiceResult::SOURCE_MODEL,
            null,
            1
        );
    }
}
