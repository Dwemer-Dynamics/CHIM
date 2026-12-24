<?php

/**
 * Asks the default LLM connector (#0) to describe an in-game trade as a JSON object and prints it.
 *
 * Run from the project directory: php tests/llm-transaction-example.php
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Response\FieldDefinition;
use Chim\Drivers\Llm\ResponseParser;

require __DIR__ . '/../vendor/autoload.php';

Database::boot();

// The JSON object we expect back: who sells what to whom, how many, and for how much.
$transactionParser = new class extends ResponseParser {
    /**
     * Returns the transaction fields.
     */
    public function getFieldDefinitions(): array
    {
        return [
            'source_character' => FieldDefinition::requiredString('Character who sells the item.'),
            'target_character' => FieldDefinition::requiredString('Character who buys the item.'),
            'item' => FieldDefinition::requiredString('Name of the item being sold.'),
            'qty' => new FieldDefinition('integer', true, 'Number of items sold.'),
            'total_price' => new FieldDefinition('number', true, 'Total price in gold'),
        ];
    }

    /**
     * Returns the schema name sent to the provider.
     */
    public function getSchemaName(): string
    {
        return 'transaction';
    }
};

$request = new LLMRequest(
    messages: [
        ['role' => 'system', 'content' => 'You record trades in Skyrim. Reply only with a JSON object with the fields '
            . 'source_character, target_character, item, qty (integer) and total_price (gold, as a string).'],
        ['role' => 'user', 'content' => 'Ysolda sells 10 iron ingots to Adrianne Avenicci for 7 gold each.'],
    ],
    jsonMode: true,
    jsonSchema: $transactionParser->getJsonSchema(),
    responseParser: $transactionParser,
);

// No streaming needed here: wait for the whole reply, then print the validated object.
$response = LLMWrapper::fromConnectorId(0)->fastRequest($request);

echo json_encode($response->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
