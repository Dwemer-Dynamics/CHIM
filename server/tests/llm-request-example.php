<?php

/**
 * Sends one real dialogue request through the default LLM connector (#0) and prints the reply.
 *
 * Run from the project directory: php tests/llm-request-example.php
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Response\DialogueResponseParser;
use Chim\Drivers\Llm\StreamResult;

require __DIR__ . '/../vendor/autoload.php';

Database::boot();

$wrapper = LLMWrapper::fromConnectorId(1);

$request = LLMRequest::forDialogue([
    ['role' => 'system', 'content' => 'You are Xana, a Nord warrior in Skyrim. Reply only with a JSON object with the '
        . 'fields character, listener, emotion, emotion_intensity, message, gesture, action and lang.'],
    ['role' => 'user', 'content' => 'Varek: Xana, what do you think of Whiterun?'],
], new DialogueResponseParser());

// Print the message as it arrives, then the complete validated reply.
$response = $wrapper->run($request, static function (StreamResult $result): void {
    echo $result->getFragment('message');
});

echo "\n\n";
print_r($response->data);
