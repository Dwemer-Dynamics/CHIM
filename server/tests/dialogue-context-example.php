<?php

/**
 * Prints the context and the messages a dialogue request would send to the LLM
 * for one NPC, without calling the LLM or writing anything.
 *
 * Run from the project directory:
 *
 *   php tests/dialogue-context-example.php <npc> [--gamets=N] [--gametm=N]
 *       [--location="The Bannered Mare"] [--player=Varek] [--text="Hello"]
 *
 * <npc> is a character_id or an NPC name. The game time defaults to the latest
 * recorded event of the active playthrough.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\PromptManager\PromptManager;

require __DIR__ . '/../vendor/autoload.php';

// getopt() stops at the first positional argument, so the options are read by hand.
$options = [];
$npcArgument = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z]+)=(.*)$/s', $argument, $match) === 1) {
        $options[$match[1]] = $match[2];
    } elseif ($npcArgument === null) {
        $npcArgument = $argument;
    }
}
if ($npcArgument === null) {
    fwrite(STDERR, "Usage: php tests/dialogue-context-example.php <character_id|name> [--gamets=N] [--gametm=N]\n");
    exit(2);
}

Database::boot();

$npc = findNpc($npcArgument);
if ($npc === null || $npc->getCharacterId() === null) {
    fwrite(STDERR, "NPC not found: {$npcArgument}\n");
    exit(1);
}

$playthroughId = Playthrough::findActiveId();
if ($playthroughId === null) {
    fwrite(STDERR, "There is no active playthrough.\n");
    exit(1);
}

$gamets = isset($options['gamets']) ? (int) $options['gamets'] : null;
$gametm = isset($options['gametm']) ? (int) $options['gametm'] : 0;
if ($gamets === null) {
    $latest = ContextEventDAO::findHappened($playthroughId, PHP_INT_MAX, PHP_INT_MAX, null, 1);
    $gamets = $latest === [] ? 0 : $latest[0]->getGamets();
    $gametm = $latest === [] ? 0 : $latest[0]->getGametm();
}

$context = ContextManager::createDefault()->buildContext(new DialogueContextRequest(
    playthroughId: $playthroughId,
    gamets: $gamets,
    gametm: $gametm,
    chainId: 'context-example',
    maxEvents: ConfigManager::getContextMaxEvents(),
    maxTokens: ConfigManager::getContextMaxTokens(),
    npcCharacterId: $npc->getCharacterId(),
    location: ['name' => $options['location'] ?? '', 'passages' => []],
));

$messages = (new PromptManager())->render($context, $npc->getCanonicalName());
if (isset($options['text'])) {
    // The player's pending line goes before the instruction messages, as in the endpoint.
    array_splice($messages, count($messages) - 2, 0, [[
        'role' => 'user',
        'content' => ($options['player'] ?? 'Player') . ': ' . $options['text'] . ' (talking to ' . $npc->getCanonicalName() . ')',
    ]]);
}

echo "NPC: {$npc->getCanonicalName()} (#{$npc->getCharacterId()})  playthrough: {$playthroughId}  gamets: {$gamets}\n\n";
echo "=== Context sections ===\n";
echo json_encode($context->toArray()['sections'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
echo "=== LLM messages ===\n";
foreach ($messages as $message) {
    echo "--- [{$message['role']}] ---\n{$message['content']}\n";
}

/**
 * Finds an NPC by character_id or, otherwise, by case-insensitive name.
 */
function findNpc(string $argument): ?object
{
    if (ctype_digit($argument)) {
        return NpcDAO::find((int) $argument);
    }
    foreach (NpcDAO::findAll() as $candidate) {
        if (strcasecmp($candidate->getCanonicalName(), $argument) === 0) {
            return $candidate;
        }
    }

    return null;
}
