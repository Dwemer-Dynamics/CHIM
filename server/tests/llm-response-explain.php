<?php

/**
 * Asks a real LLM to explain why a logged request got the reply it got.
 *
 * Reads one entry of core_llm_request_log, sends its exact prompt and reply to
 * an LLM and prints the explanation. Each claim in the explanation points to
 * the part of the prompt behind it, so a strange NPC line can be traced back
 * to its profile, its memories or the fixed instructions.
 *
 * The request is chosen by log id or by dialogue request_id; without either,
 * the latest dialogue is used. The explanation comes from the connector that
 * produced the reply, unless --connector names another one. It is logged with
 * the purpose "llm_response_explanation".
 *
 * Run from the project directory:
 *
 *   php tests/llm-response-explain.php [<log id>|<request_id>] [--connector=N] [--question="Why is it so long?"]
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Managers\ReplyReview\ResponseExplanation;

require __DIR__ . '/../vendor/autoload.php';

const USAGE = "Usage: php tests/llm-response-explain.php [<log id>|<request_id>] [--connector=N] [--question=\"...\"]\n";
[$reference, $options] = readArguments(array_slice($argv, 1));
if (($options['connector'] ?? '1') === '' || !ctype_digit($options['connector'] ?? '1')) {
    fwrite(STDERR, USAGE);
    exit(2);
}

Database::boot();

$entry = findEntry($reference);
if ($entry === null) {
    fwrite(STDERR, $reference === null ? "No dialogue request has been logged yet.\n" : "No logged request matches \"{$reference}\".\n");
    exit(1);
}
if ($entry->getResponseContent() === null || $entry->getResponseContent() === '') {
    fwrite(STDERR, "LLM request #{$entry->getId()} has no reply to explain (status: {$entry->getStatus()}).\n");
    exit(1);
}

$connectorId = isset($options['connector']) ? (int) $options['connector'] : $entry->getConnectorId();
if ($connectorId === null) {
    fwrite(STDERR, "LLM request #{$entry->getId()} has no connector: use --connector=N.\n");
    exit(1);
}

echo "Explaining LLM request #{$entry->getId()} (request_id: " . ($entry->getCorrelationId() ?? '-') . ", model: {$entry->getModel()}).\n\n";
echo "=== Reply ===\n{$entry->getResponseContent()}\n\n";

try {
    $explanation = trim((string) LLMWrapper::fromConnectorId($connectorId)
        ->fastRequest(ResponseExplanation::request($entry, $options['question'] ?? null))->content);
} catch (DriverException $exception) {
    fwrite(STDERR, 'The LLM request failed: ' . $exception->getMessage() . "\n");
    exit(1);
}

echo "=== Explanation ===\n{$explanation}\n";

/**
 * Separates the optional request reference from the --name=value options.
 *
 * @param array<int, string> $arguments
 * @return array{0: string|null, 1: array<string, string>}
 */
function readArguments(array $arguments): array
{
    $reference = null;
    $options = [];
    foreach ($arguments as $argument) {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $argument, $match) === 1) {
            $options[$match[1]] = $match[2] ?? '';
        } else {
            $reference = $argument;
        }
    }

    return [$reference, $options];
}

/**
 * Returns the logged request by log id or request_id, or the latest dialogue when none is given.
 *
 * A dialogue request_id has one logged request; if it has more, the newest is used.
 */
function findEntry(?string $reference): ?LlmRequestLog
{
    if ($reference !== null && ctype_digit($reference)) {
        return LlmRequestLog::findById((int) $reference);
    }
    $entries = $reference === null
        ? LlmRequestLog::findRecent(1, 'dialogue', null)
        : LlmRequestLog::findRecent(1, null, $reference);

    return $entries[0] ?? null;
}
