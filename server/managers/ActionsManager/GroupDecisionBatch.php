<?php

/** Runs closed group questions through the configured decision connectors. */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\DecisionManager\DecisionBatch;
use Closure;

final class GroupDecisionBatch {
    public const BUDGET_MS = 5000;

    /** Compare normalized weights across decision probabilities and chat scores. A tie never authorizes an order. */
    public static function winner(array $scores, float $floor): ?string {
        if (count($scores) < 2) {
            return null;
        }
        arsort($scores, SORT_NUMERIC);
        [$top, $second] = array_values($scores);
        return $top > $second && $top / array_sum($scores) >= $floor ? array_key_first($scores) : null;
    }

    /**
     * Return weights keyed by question and option. Retry a failed decision batch once within the same deadline.
     * $record keeps the request in the LLM request log. Only a question without private profiles may set it.
     */
    public static function ask(
        string $purpose,
        string $json,
        array $questions,
        array $connectors,
        int $deadline,
        Closure $stop,
        Closure $loadActive,
        bool $record = false,
    ): array {
        [$decisionId, $chat] = $connectors;
        $id = $decisionId ?? $chat;
        if ($id === null || $stop() || !$loadActive()) {
            return [];
        }
        $seconds = ($deadline - hrtime(true)) / 1e9;
        if ($seconds < ChoiceQuestion::MIN_TIMEOUT_MS / 1000) {
            return [];
        }
        return DecisionBatch::chooseMany($id, $json, $questions, $seconds, 16384, $stop, $purpose,
            actionBackup: $chat, record: $record, loadActive: $loadActive);
    }
}
