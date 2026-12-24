<?php

/**
 * Shows how code such as a future settings UI changes a stored record:
 * load TTS connector #4, replace its metadata, and save it.
 *
 * Run from the project directory: php tests/tts-connector-update-example.php
 *
 * This changes the real database. The original metadata of connector #4 is in
 * the baseline seed core/dbmanager/schema/defaults.sql.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\TtsConnector;

require __DIR__ . '/../vendor/autoload.php';

Database::boot();

$connector = TtsConnector::findById(4) ?? throw new RuntimeException('TTS connector #4 does not exist.');
echo 'Before: ' . json_encode($connector->getMetadata()) . "\n";

$connector->setMetadata([
    'extra_parameters' => [],
    'disable_streaming' => false,
    'remove_action_prompt' => false,
    'extra_parameters_enabled' => $connector->getMetadata()['extra_parameters_enabled'] ? false: true,
]);
$connector->save();

// Read it again to show what is now stored.
echo 'After:  ' . json_encode(TtsConnector::findById(4)?->getMetadata()) . "\n";
