<?php

/**
 * Searches an NPC's long-term memories the way a dialogue line does, and
 * prints every candidate with its scores, to check what an NPC remembers.
 * The thresholds and the weights that order what passed are fixed.
 *
 * It asks MiniMe about the terms like the dialogue (memory trigger, action
 * trigger and embedding), runs MemoryManager's own search, and marks which
 * candidates reach their threshold, so the result is what the prompt would
 * get. Each candidate shows its relevance score, its threshold and how much
 * the memory's age raised it (Fibonacci game-day tiers), the bonuses of the scene
 * (recency, people, place, emotion, importance, each 0 to 1) and the rank
 * that orders it: the score plus each bonus times its weight.
 * It only reads: nothing is written, and no memory.recall event is made.
 * At the end it prints how long each step took, with each MiniMe call apart.
 *
 * Run from the project directory:
 *
 *   php tests/search-memory.php <npc name or character_id> <term or terms...>
 *       [--after-reply] [--no-minime] [--at=<gamets>] [--playthrough=<id>] [--show=10]
 *       [--now=<gamets>] [--location=<location_id>] [--with=<character_id,...>] [--mood=<word>]
 *   php tests/search-memory.php <npc name or character_id> --list [--show=50]
 *
 * --after-reply  uses the fixed post-reply hybrid threshold, 0.65
 * --no-minime    searches without MiniMe, by full-text rank only
 * --at           newest game time a memory may have (default: no limit)
 * --now          game time of the line, for the recency bonus (default: the playthrough's newest event)
 * --location     location_id the line is said at, for the place bonus
 * --with         character_ids of the other NPCs in the scene, for the people bonus
 * --mood         the NPC's current mood, for the emotion bonus
 * --list         prints the NPC's newest memories instead of searching
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\MemoryManager\DialogueIntent;
use Chim\Managers\MemoryManager\MemoryManager;
use Chim\Managers\MemoryManager\MemoryRecallQuery;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClient;

require __DIR__ . '/../vendor/autoload.php';

const USAGE = "Usage: php tests/search-memory.php <npc name or character_id> <term or terms...>"
    . " [--after-reply] [--no-minime] [--at=<gamets>] [--playthrough=<id>] [--show=10]\n"
    . "       [--now=<gamets>] [--location=<location_id>] [--with=<character_id,...>] [--mood=<word>]\n"
    . "       php tests/search-memory.php <npc name or character_id> --list [--show=50]\n";
const TEXT_WIDTH = 160;

// Options may stand anywhere; every other argument is the NPC, then the terms.
$options = [];
$words = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $match) === 1) {
        $options[$match[1]] = $match[2] ?? true;
    } else {
        $words[] = $argument;
    }
}
$npcArgument = array_shift($words);
$terms = trim(implode(' ', $words));
$listing = isset($options['list']);
if ($npcArgument === null || (!$listing && $terms === '')) {
    fwrite(STDERR, USAGE);
    exit(2);
}

/** @var array<string, float> Milliseconds each step took, in the order they ran. */
$timings = [];
/** @var array<string, float> Milliseconds of each MiniMe call; they overlap, so they are shown under that step and not added up. */
$callTimings = [];
register_shutdown_function(static function () use (&$timings, &$callTimings): void {
    if ($timings === []) {
        return;
    }
    echo "\nTiming:\n";
    foreach ($timings as $step => $milliseconds) {
        printf("  %-36s %8.1f ms\n", $step, $milliseconds);
        if (str_starts_with($step, 'MiniMe')) {
            foreach ($callTimings as $call => $callMilliseconds) {
                printf("    %-34s %8.1f ms\n", $call, $callMilliseconds);
            }
        }
    }
    printf("  %-36s %8.1f ms\n", 'total', array_sum($timings));
});

timed($timings, 'database start', static fn () => Database::boot());

$playthroughId = timed($timings, 'active playthrough', static fn (): ?string => is_string($options['playthrough'] ?? null)
    ? $options['playthrough']
    : Playthrough::findActiveId());
if ($playthroughId === null) {
    fwrite(STDERR, "There is no active playthrough; pass --playthrough=<id>.\n");
    exit(1);
}

$npc = timed($timings, 'NPC lookup', static fn (): Npc => resolveNpc($npcArgument));
$characterId = (int) $npc->getCharacterId();
echo "NPC: {$npc->getCanonicalName()} (character_id {$characterId})\n";
echo "Playthrough: {$playthroughId}\n";

if ($listing) {
    $memories = timed($timings, 'read memories', static fn (): array => Memory::findRememberedAfter($playthroughId, $characterId, -1, 100000));
    $show = (int) ($options['show'] ?? 50);
    echo count($memories) . " memories remembered; the newest {$show}:\n\n";
    foreach (array_slice(array_reverse($memories), 0, $show) as $memory) {
        printf(
            "#%d  gamets %d  %s%s  %s, %s, importance %.2f\n    %s\n",
            $memory->getId(),
            $memory->getGamets(),
            $memory->getSourceType(),
            $memory->getOwnerCharacterId() === null ? '' : ' (private)',
            $memory->getMemoryType(),
            $memory->getEmotion() === '' ? 'no emotion' : $memory->getEmotion(),
            $memory->getImportance(),
            shorten($memory->getText())
        );
    }
    exit(0);
}

// The same MiniMe calls a dialogue line makes, with the dialogue's time budget, unless MiniMe is left out.
$noMiniMe = isset($options['no-minime']);
$client = $noMiniMe ? null : MiniMeClient::fromConfig();
$manager = new MemoryManager($client, false);
$intent = $client === null
    ? new DialogueIntent()
    : timed($timings, 'MiniMe (2 calls in parallel)', static fn (): DialogueIntent => $manager->intentFor($terms));
foreach ($client?->lastDurationsMs() ?? [] as $endpoint => $milliseconds) {
    $callTimings['/' . ($endpoint === 'embed' ? 'embed' : "{$endpoint}-trigger")] = $milliseconds;
}
$afterReply = isset($options['after-reply']);
$hybridThreshold = $afterReply ? MemoryManager::POST_HYBRID_THRESHOLD : MemoryManager::HYBRID_THRESHOLD;

$names = [$npc->getCanonicalName(), PlayerName::configured()];
echo "Terms: {$terms}\n";
echo 'Full-text query: ' . (MemoryManager::textQuery($terms, $names) ?: '(no meaningful word left)')
    . '  (left out: ' . implode(', ', array_filter($names)) . ")\n";
echo 'MiniMe: ' . ($noMiniMe ? 'left out' : (ConfigManager::getMiniMeUrl() ?? 'off')
    . ' (budget ' . ($client?->budgetMs() ?? MiniMeClient::DIALOGUE_BUDGET_MS) . ' ms per line)') . "\n";
echo '  memory trigger: ' . triggerLabel($intent->memoryTrigger) . "\n";
echo '  embedding: ' . ($intent->embedding === null ? 'none, so full-text rank only' : count($intent->embedding) . ' numbers') . "\n";
printf(
    "Thresholds: hybrid %.2f (%s), full-text %.2f; the prompt takes the best %d that pass.\n",
    $hybridThreshold,
    $afterReply ? 'after the reply' : 'before the reply',
    MemoryManager::FTS_THRESHOLD,
    ConfigManager::getMemoryRecallLimit()
);
echo "\n";

$newestGamets = isset($options['at']) ? (int) $options['at'] : PHP_INT_MAX;
// The scene the candidates are ordered for, as the dialogue request would give it.
$scene = new MemoryRecallQuery(
    $playthroughId,
    isset($options['now']) ? (int) $options['now'] : (ContextEvent::findLatestGamets($playthroughId) ?? 0),
    0,
    $terms,
    $intent,
    $newestGamets,
    isset($options['location']) ? (int) $options['location'] : null,
    array_values(array_filter(array_map('intval', explode(',', (string) ($options['with'] ?? ''))))),
    is_string($options['mood'] ?? null) ? $options['mood'] : ''
);
$weights = MemoryManager::BONUS_WEIGHTS;
printf(
    "Scene: now gamets %d, location %s, with %s, mood %s.\n",
    $scene->gamets,
    $scene->locationId ?? '-',
    $scene->sceneCharacterIds === [] ? '-' : implode(',', $scene->sceneCharacterIds),
    $scene->currentMood === '' ? '-' : $scene->currentMood
);
echo 'Weights: ' . implode(', ', array_map(
    static fn (string $bonus, float $weight): string => sprintf('%s %.2f', $bonus, $weight),
    array_keys($weights),
    $weights
)) . sprintf("; recency halves every %d game days.\n\n", MemoryManager::RECENCY_HALF_LIFE_DAYS);
$scored = timed($timings, 'search and scoring (SQL)', static fn (): array => $manager->scoreCandidates(
    $playthroughId,
    $characterId,
    $newestGamets,
    $terms,
    $intent->embedding,
    $hybridThreshold,
    [],
    $scene
));
if ($scored === []) {
    echo "No candidates: the NPC remembers no memory that matches.\n";
    exit(0);
}

$show = (int) ($options['show'] ?? 10);
$passing = count(array_filter($scored, static fn (array $memory): bool => $memory['passes']));
echo count($scored) . " candidates, {$passing} pass; the best {$show}:\n\n";
foreach (array_slice($scored, 0, $show) as $rank => $memory) {
    printf(
        "%2d. %s #%d  rank %.3f  score %.3f / %.3f (age +%.3f)  sim %s  fts %.3f  gamets %d\n"
            . "    bonuses: %s  (%s, %s, importance %.2f)\n    %s\n",
        $rank + 1,
        $memory['passes'] ? 'PASS' : '    ',
        $memory['id'],
        $memory['rank'],
        $memory['score'],
        $memory['threshold'],
        $memory['age_penalty'],
        $memory['similarity'] === null ? '  -  ' : sprintf('%.3f', $memory['similarity']),
        $memory['text_rank'],
        $memory['gamets'],
        implode('  ', array_map(
            static fn (string $bonus, float $value): string => sprintf('%s %.2f', $bonus, $value),
            array_keys($memory['bonuses']),
            $memory['bonuses']
        )),
        $memory['memory_type'],
        $memory['emotion'] === '' ? 'no emotion' : $memory['emotion'],
        $memory['importance'],
        shorten($memory['text'])
    );
}

/**
 * Finds the one NPC a name or character_id names, or stops with the choices when it is not one.
 */
function resolveNpc(string $argument): Npc
{
    if (ctype_digit($argument)) {
        $npc = Npc::findByCharacterId((int) $argument);
        if ($npc === null) {
            fwrite(STDERR, "No NPC has character_id {$argument}.\n");
            exit(1);
        }
        return $npc;
    }

    $found = Npc::findByName($argument);
    if (count($found) === 1) {
        return $found[0];
    }
    fwrite(STDERR, $found === [] ? "No NPC is called '{$argument}'.\n" : "'{$argument}' matches several NPCs; use the character_id:\n");
    foreach (array_slice($found, 0, 20) as $npc) {
        fwrite(STDERR, "  {$npc->getCharacterId()}  {$npc->getCanonicalName()}\n");
    }
    exit(1);
}

/**
 * Runs one step and records how long it took, in milliseconds, under its name.
 *
 * @param array<string, float> $timings
 */
function timed(array &$timings, string $step, callable $work): mixed
{
    $start = hrtime(true);
    try {
        return $work();
    } finally {
        $timings[$step] = (hrtime(true) - $start) / 1e6;
    }
}

/**
 * Names a MiniMe trigger answer.
 */
function triggerLabel(?bool $trigger): string
{
    return match ($trigger) {
        true => 'TRIGGER',
        false => 'NO_TRIGGER',
        null => 'no answer',
    };
}

/**
 * Keeps a memory's text to one readable line.
 */
function shorten(string $text): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

    return mb_strlen($text) > TEXT_WIDTH ? mb_substr($text, 0, TEXT_WIDTH) . '...' : $text;
}
