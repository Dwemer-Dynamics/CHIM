<?php

/**
 * Inspects and replays the requests logged in core_llm_request_log.
 *
 *   php bin/llm-request.php list [--limit=20] [--purpose=dialogue] [--request-id=ID]
 *   php bin/llm-request.php show <id> [--json]
 *   php bin/llm-request.php replay <id> [--connector=N]
 *
 * "replay" sends request <id> again through the connector it used (or the one
 * given), prints the new reply, and logs it as a new entry that points to the
 * original. Run it from the project directory.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmRequestLog;
use Chim\Drivers\Llm\Logging\LlmRequestReplayer;

require __DIR__ . '/../vendor/autoload.php';

$options = [];
$positional = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $argument, $match) === 1) {
        $options[$match[1]] = $match[2] ?? '1';
    } else {
        $positional[] = $argument;
    }
}
$command = $positional[0] ?? '';
$id = isset($positional[1]) && ctype_digit($positional[1]) ? (int) $positional[1] : null;

if (!in_array($command, ['list', 'show', 'replay'], true) || ($command !== 'list' && $id === null)) {
    fwrite(STDERR, "Usage: php bin/llm-request.php list|show <id>|replay <id> [options]\n");
    exit(2);
}

Database::boot();

switch ($command) {
    case 'list':
        listEntries((int) ($options['limit'] ?? 20), $options['purpose'] ?? null, $options['request-id'] ?? null);
        break;
    case 'show':
        $entry = LlmRequestLog::findById((int) $id);
        if ($entry === null) {
            fwrite(STDERR, "LLM request #{$id} does not exist.\n");
            exit(1);
        }
        isset($options['json']) ? printJson(entryToArray($entry)) : showEntry($entry);
        break;
    case 'replay':
        exit(replayEntry((int) $id, isset($options['connector']) ? (int) $options['connector'] : null));
}

/**
 * Prints one line per entry, newest first.
 */
function listEntries(int $limit, ?string $purpose, ?string $requestId): void
{
    foreach (LlmRequestLog::findRecent(max(1, $limit), $purpose, $requestId) as $entry) {
        printf(
            "#%-6d %s  %-9s %-10s %-28s %6s ms  %6s tok  %s%s\n",
            $entry->getId(),
            $entry->getCreatedAt()->format('Y-m-d H:i:s'),
            $entry->getStatus(),
            $entry->getPurpose() ?? '-',
            $entry->getModel(),
            $entry->getDurationMs() ?? '-',
            $entry->getTotalTokens() ?? '-',
            $entry->getCost() === null ? '' : sprintf('$%.6f', $entry->getCost()),
            $entry->getReplayOfId() === null ? '' : "  (replay of #{$entry->getReplayOfId()})"
        );
    }
}

/**
 * Prints everything about one entry in a readable form.
 */
function showEntry(LlmRequestLog $entry): void
{
    echo "LLM request #{$entry->getId()}  [{$entry->getStatus()}]\n";
    echo "created: {$entry->getCreatedAt()->format('Y-m-d H:i:s.u')}   duration: " . ($entry->getDurationMs() ?? '-') . " ms\n";
    echo "purpose: " . ($entry->getPurpose() ?? '-') . "   request_id: " . ($entry->getCorrelationId() ?? '-')
        . "   replay of: " . ($entry->getReplayOfId() ?? '-') . "\n";
    echo "connector: #" . ($entry->getConnectorId() ?? '-') . " ({$entry->getDriver()}, {$entry->getModel()})   http: " . ($entry->getHttpStatus() ?? '-') . "\n\n";

    echo "=== Messages ===\n";
    foreach ($entry->getRequest()['messages'] ?? [] as $message) {
        echo "--- [{$message['role']}] ---\n{$message['content']}\n";
    }

    echo "\n=== Reply ===\n" . ($entry->getResponseContent() ?? '(none)') . "\n";
    if ($entry->getErrorMessage() !== null) {
        echo "\nERROR {$entry->getErrorClass()}: {$entry->getErrorMessage()}\n";
    }

    echo "\n=== Usage ===\n";
    echo "finish: " . ($entry->getFinishReason() ?? '-') . "   prompt: " . ($entry->getPromptTokens() ?? '-')
        . "   completion: " . ($entry->getCompletionTokens() ?? '-') . "   total: " . ($entry->getTotalTokens() ?? '-')
        . "   cost: " . ($entry->getCost() ?? '-') . "\n";
    echo "(use --json for the request body, connector settings and provider details)\n";
}

/**
 * Converts an entry to a plain array, for JSON output.
 *
 * @return array<string, mixed>
 */
function entryToArray(LlmRequestLog $entry): array
{
    return [
        'id' => $entry->getId(),
        'status' => $entry->getStatus(),
        'created_at' => $entry->getCreatedAt()->format(DATE_ATOM),
        'duration_ms' => $entry->getDurationMs(),
        'purpose' => $entry->getPurpose(),
        'request_id' => $entry->getCorrelationId(),
        'replay_of_id' => $entry->getReplayOfId(),
        'connector_id' => $entry->getConnectorId(),
        'connector_settings' => $entry->getConnectorSettings(),
        'request' => $entry->getRequest(),
        'request_body' => $entry->getRequestBody(),
        'http_status' => $entry->getHttpStatus(),
        'response_content' => $entry->getResponseContent(),
        'response_data' => $entry->getResponseData(),
        'response_envelope' => $entry->getResponseEnvelope(),
        'finish_reason' => $entry->getFinishReason(),
        'usage' => $entry->getUsage(),
        'cost' => $entry->getCost(),
        'error_class' => $entry->getErrorClass(),
        'error_message' => $entry->getErrorMessage(),
    ];
}

/**
 * Prints a value as readable JSON.
 */
function printJson(mixed $value): void
{
    echo json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

/**
 * Replays an entry, prints the result, and returns the exit code.
 */
function replayEntry(int $id, ?int $connectorId): int
{
    try {
        $result = (new LlmRequestReplayer())->replay($id, $connectorId);
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");

        return 1;
    }

    foreach ($result['warnings'] as $warning) {
        echo "warning: {$warning}\n";
    }
    if ($result['log'] !== null) {
        echo "Replayed as #{$result['log']->getId()}\n";
        showEntry($result['log']);
    }

    return $result['error'] === null ? 0 : 1;
}
