<?php

/**
 * Previews and requests a manual NPC diary page after checking its Auto Diary settings.
 *
 * Run from the server directory: php tests/diary-request.php <character_id|name>
 * This uses the real database and may call the configured Diary Connector.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\Diary\RequestedDiaries;

if ($argc !== 2 || trim($argv[1]) === '' || str_starts_with($argv[1], '--')) {
    fwrite(STDERR, "Usage: php tests/diary-request.php <character_id|name>\n");
    exit(2);
}

require __DIR__ . '/../vendor/autoload.php';

try {
    Database::boot();
    $argument = trim($argv[1]);
    $npc = ctype_digit($argument) ? Npc::findByCharacterId((int) $argument) : null;
    $matches = ctype_digit($argument) ? ($npc === null ? [] : [$npc]) : Npc::findByName($argument);
    if (count($matches) !== 1) {
        fwrite(STDERR, $matches === [] ? "NPC not found: {$argument}\n" : "Multiple NPCs match; use a character ID:\n");
        foreach ($matches as $match) {
            fwrite(STDERR, "  {$match->getCharacterId()}  {$match->getCanonicalName()}\n");
        }
        exit(1);
    }

    $npc = $matches[0];
    $characterId = $npc->getCharacterId();
    if ($characterId === null) {
        throw new RuntimeException('The NPC has no character ID.');
    }
    printf("NPC #%d: %s\n", $characterId, $npc->getCanonicalName());
    $settings = (new ConfigManager())->valuesForCharacterNow(
        $characterId,
        ConfigManager::DIARY_AUTO_ENABLED,
        ConfigManager::DIARY_AUTO_WAIT,
        ConfigManager::DIARY_AUTO_NEARBY
    );
    foreach ($settings as $key => $value) {
        printf("%s: %s\n", $key, $value === true ? 'on' : 'off');
    }
    if ($settings[ConfigManager::DIARY_AUTO_ENABLED] !== true) {
        fwrite(STDERR, "Auto Diary is off; no diary was requested.\n");
        exit(1);
    }

    $session = Playthrough::findActiveSession();
    if ($session === null) {
        fwrite(STDERR, "No game load is active.\n");
        exit(1);
    }
    $input = $session + ['character_id' => $characterId];
    $diaries = new RequestedDiaries();
    $preview = $diaries->preview($input);
    if ($preview['sources'] === []) {
        fwrite(STDERR, "No eligible spoken dialogue is available for this NPC.\n");
        exit(1);
    }
    if ($preview['entry'] !== null) {
        echo "A diary page already exists for these lines:\n", $preview['entry']['text'], "\n";
        exit(0);
    }

    printf(
        "Manual diary preview for %s; connector: %s (%s)\n",
        $preview['name'],
        $preview['connector_label'] ?? '(unlabeled)',
        $preview['connector_host'] ?? '(unknown host)'
    );
    echo "\nProfile context:\n", $preview['profile_context'], "\n\nDialogue sources:\n";
    foreach ($preview['sources'] as $index => $source) {
        printf("%d. %s\n", $index + 1, $source['context_line']);
    }
    echo "\nSend this profile and dialogue to the connector and write a diary page? [y/N] ";
    $answer = fgets(STDIN);
    if ($answer === false || !in_array(strtolower(trim($answer)), ['y', 'yes'], true)) {
        fwrite(STDERR, "Not confirmed; no diary was requested.\n");
        exit(1);
    }
    if ((new ConfigManager())->valuesForCharacterNow($characterId, ConfigManager::DIARY_AUTO_ENABLED)[ConfigManager::DIARY_AUTO_ENABLED] !== true) {
        fwrite(STDERR, "Auto Diary was turned off; no diary was requested.\n");
        exit(1);
    }

    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    $result = $diaries->submit($input + [
        'source_fingerprint' => $preview['source_fingerprint'],
        'operation_id' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4)),
        'consent' => true,
    ]);
    echo $result['created'] ? "\nDiary page written:\n" : "\nDiary page already existed:\n";
    echo $result['entry']['text'], "\n";
} catch (DomainException $exception) {
    fwrite(STDERR, "Diary request refused: {$exception->getMessage()}\n");
    exit(1);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DiaryRequestScript', 'failed ' . $exception::class);
    fwrite(STDERR, 'Diary request failed (' . $exception::class . "); see server logs.\n");
    exit(1);
}
