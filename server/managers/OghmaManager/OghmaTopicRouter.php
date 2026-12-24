<?php

/**
 * Asks a decision connector which shortlisted Oghma topic a player's line is about.
 *
 * Built-in matching still runs first. When the line names no topic, the shortlist is the topics
 * that share a content word with the line (OghmaRules::decisionShortlist()). The connector picks
 * one of those, or none. An empty shortlist, a fallback, a failure or an ID outside the shortlist
 * keeps the native order. The line is the only game text sent. Nothing the provider returns is
 * logged, and the decision lane records no request.
 *
 * OghmaManager creates one only after built-in matching, and only for a line its caller marked
 * eligible that names no topic, asks an explicit lore question, and has a usable decision connector in
 * oghma.routing_connector_id. The request is fixed at 2500 ms. A saved chat connector is not asked.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\Entities\System\OghmaValues;
use Chim\Lib\Logger;
use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\ChoiceResult;
use Chim\Managers\DecisionManager\TypedChoice;
use Closure;
use Throwable;

final class OghmaTopicRouter
{
    // A longer line is not routed at all, rather than cut.
    public const MAX_LINE_BYTES = 1024;
    // A longer answer cannot be a topic name.
    private const MAX_TOPIC_BYTES = 256;
    // Dialogue always uses DEFAULT_TIMEOUT_MS. The router also bounds explicit timeouts from direct callers.
    public const MIN_TIMEOUT_MS = 250;
    public const MAX_TIMEOUT_MS = 3000;
    public const DEFAULT_TIMEOUT_MS = 2500;

    // The whole choice, within MIN_TIMEOUT_MS and MAX_TIMEOUT_MS.
    private readonly int $timeoutMs;

    /**
     * Keeps the function that answers one closed choice, and the time that choice may take.
     *
     * @param Closure(ChoiceQuestion): ChoiceResult $choose
     */
    public function __construct(private readonly Closure $choose, int $timeoutMs = self::DEFAULT_TIMEOUT_MS)
    {
        $this->timeoutMs = max(self::MIN_TIMEOUT_MS, min(self::MAX_TIMEOUT_MS, $timeoutMs));
    }

    /**
     * Returns a router for one saved decision connector, loaded only when a shortlist is asked.
     *
     * A connector that is missing or not a decision connector fails that choice, so the native order is kept.
     * The Decisions switch still applies: off, the choice is the fallback and the native topics stay.
     */
    public static function forConnector(int $connectorId, int $timeoutMs = self::DEFAULT_TIMEOUT_MS, ?Closure $afterSend = null): self
    {
        return new self(static function (ChoiceQuestion $question) use ($connectorId, $afterSend): ChoiceResult {
            return TypedChoice::forDecisionConnector($connectorId, afterSend: $afterSend)->choose($question);
        }, $timeoutMs);
    }

    /**
     * Orders the topics as OghmaRules::rankTopics() does, with the routed topic first when the line names none.
     *
     * The routed topic takes the place a topic named in the line would have,
     * before any extra topics and the location. Whatever goes
     * wrong, the native order is returned.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     * @param list<string> $alwaysTopics
     * @return list<string>
     */
    public function rankTopics(array $index, ?string $locationName, ?string $playerText, array $alwaysTopics = []): array
    {
        $native = OghmaRules::rankTopics($index, $locationName, $playerText, $alwaysTopics);
        $routed = $this->routedTopic($index, $playerText);

        return $routed === null ? $native : OghmaRules::orderTopics([$routed], $native);
    }

    /**
     * Returns the one shortlisted topic the model chooses for a line that names no topic itself; null otherwise.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     */
    public function routedTopic(array $index, ?string $playerText): ?string
    {
        if ($playerText === null || OghmaRules::topicGroups($index, null, $playerText)['line'] !== []) {
            return null;
        }

        return $this->route($index, $playerText);
    }

    /**
     * Returns the shortlisted topic the model chooses, or null when there is no shortlist or no model answer.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     */
    public function route(array $index, string $line): ?string
    {
        $line = trim($line);
        if ($line === '' || strlen($line) > self::MAX_LINE_BYTES || !mb_check_encoding($line, 'UTF-8')
            || preg_match('/[\p{L}\p{N}]/u', $line) !== 1) {
            return null;
        }
        $options = OghmaRules::decisionShortlist($index, $line);
        if ($options === []) {
            return null;
        }
        $offered = array_column($options, 'id');

        try {
            $result = ($this->choose)(new ChoiceQuestion(
                purpose: 'oghma.topic',
                instruction: 'Choose the one listed lore topic the line is about. Choose none unless one option is clearly that topic.',
                context: ['line' => $line],
                options: $options,
                fallback: ChoiceQuestion::NONE,
                allowNone: true,
                timeoutMs: $this->timeoutMs,
                meta: ['purpose' => 'oghma_topic_route', 'omit_payload_logs' => true],
            ));
        } catch (Throwable) {
            Logger::log(Logger::INFO, 'OghmaTopicRouter', 'Routing failed. Using the native topics.');

            return null;
        }
        if (!$result instanceof ChoiceResult || !$result->isFromModel() || !in_array($result->chosen, $offered, true)) {
            return null;
        }

        return self::resolve($index, $result->chosen);
    }

    /**
     * Returns the topic a routed name is: an exact canonical ID, else the one topic with that exact normalized name.
     *
     * A name more than one topic has is refused; nothing is matched in part.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     */
    public static function resolve(array $index, string $name): ?string
    {
        if ($name === '' || strlen($name) > self::MAX_TOPIC_BYTES || !mb_check_encoding($name, 'UTF-8')
            || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0) {
            return null;
        }
        foreach ($index as $entry) {
            if ($entry['topic'] === $name && OghmaValues::canonicalTopic($name) === $name) {
                return $name;
            }
        }
        $topics = OghmaRules::topicsNamed($index, $name);

        return count($topics) === 1 ? $topics[0] : null;
    }
}
