<?php

/**
 * Recalculates the sentiments (trial) of NPCs toward the player from the start of a save, like the
 * proof of concept's tests/skyrim_dialogue_sentiment_test.php, but with CHIM's data, player name and decision model.
 *
 * Run from the server directory:
 *   php tests/sentiments-recalculate.php [--from=<NPC name|character_id>] [--to=player|<player name>] [options]
 *
 * --from          The NPC whose feelings are recalculated. Without it: every NPC that talked with the player in the save.
 * --to            Whose feelings toward: only the player for now (Phase 1); "player" or the player's name. Default player.
 * --playthrough   The save (playthrough UUID). Default: the active one.
 * --limit=N       Model evaluations per NPC; 0 for all. Default 50.
 * --enabled-only  Without --from, only NPCs with Sentiments on.
 * --dry-run       Asks no model and uses no cache: every score is neutral (2) and every choice the last one; nothing is logged.
 * --no-cache      Asks the model even when the temporary cache has the answer, and stores nothing in it.
 * --write         Replaces the stored snapshots of each pair with the recalculated one (the game then uses it).
 *                 Refused with --dry-run, and skipped for an NPC the worker is evaluating right now.
 * --html=PATH     Where to write the HTML report. Default: <system temp>/chim-sentiments/sentiment_report_from-X_to-Y.html.
 * --no-html       Writes no report.
 * --show-strength Shows the label strengths.
 *
 * It reads the real database and asks before any real request. Without --dry-run, every answer that is not in the temporary cache is a real request
 * to the decision connector (sentiments.connector_id, else the Decisions connector), logged in
 * core_llm_request_log with its cost like any other decision. Nothing is written without --write, except the
 * request log and the cache.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcSentiment;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Drivers\Llm\DriverSettings;
use Chim\Drivers\Llm\Drivers\DecisionModelDriver;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\SentimentManager\SentimentEngine;
use Chim\Managers\SentimentManager\SentimentParameters;
use Chim\Managers\SentimentManager\SentimentReport;
use Chim\Managers\SentimentManager\SentimentEvaluator;
use Chim\Managers\SentimentManager\SentimentManager;
use Chim\Tests\Sentiments\Support\SentimentTransport;
use Chim\Workers\Sentiments\SentimentWorker;

$options = getopt('', ['from:', 'to:', 'playthrough:', 'limit:', 'enabled-only', 'dry-run', 'no-cache', 'write', 'html:', 'no-html', 'show-strength', 'help']);
if ($options === false || isset($options['help'])) {
    fwrite(STDERR, "Usage: php tests/sentiments-recalculate.php [--from=<NPC name|character_id>] [--to=player] [--playthrough=UUID]\n"
        . "  [--limit=N] [--enabled-only] [--dry-run] [--no-cache] [--write] [--html=PATH | --no-html] [--show-strength]\n");
    exit(isset($options['help']) ? 0 : 2);
}
$dryRun = isset($options['dry-run']);
$write = isset($options['write']);
$showStrength = isset($options['show-strength']);
$limit = isset($options['limit']) ? (int) $options['limit'] : 50;
if ($dryRun && $write) {
    fwrite(STDERR, "--write is refused with --dry-run: neutral answers are not feelings.\n");
    exit(2);
}

require __DIR__ . '/../vendor/autoload.php';

const SCAN = 20000;

try {
    Database::boot();
    $config = new ConfigManager();
    $playthroughId = $options['playthrough'] ?? Playthrough::findActiveId();
    if (!is_string($playthroughId) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $playthroughId) !== 1) {
        fwrite(STDERR, "No active save; pass --playthrough=<UUID>.\n");
        exit(1);
    }
    $names = SentimentManager::playerNamesFor($playthroughId);
    $player = $names['display'];

    $to = mb_strtolower(trim((string) ($options['to'] ?? 'player')));
    if (!in_array($to, ['player', mb_strtolower($player)], true)) {
        fwrite(STDERR, "Only feelings toward the player ({$player}) can be recalculated for now; NPC to NPC is Phase 2.\n");
        exit(2);
    }

    // The NPCs: the one asked for, else everyone who talked with the player in this save.
    if (isset($options['from'])) {
        $from = trim((string) $options['from']);
        $npc = ctype_digit($from) ? Npc::findByCharacterId((int) $from) : null;
        $matches = ctype_digit($from) ? ($npc === null ? [] : [$npc]) : Npc::findByName($from);
        if (count($matches) !== 1) {
            fwrite(STDERR, $matches === [] ? "NPC not found: {$from}\n" : "Several NPCs match; use a character ID:\n");
            foreach ($matches as $match) {
                fwrite(STDERR, "  {$match->getCharacterId()}  {$match->getCanonicalName()}\n");
            }
            exit(1);
        }
        $characterIds = [(int) $matches[0]->getCharacterId()];
    } else {
        $characterIds = array_values(array_unique([
            ...ContextEventDAO::findPlayerConversationPartners($playthroughId, SCAN),
            ...NpcSentiment::sourcesTowardPlayer($playthroughId),
        ]));
        if (isset($options['enabled-only'])) {
            $characterIds = array_values(array_filter($characterIds, static fn (int $id): bool => SentimentManager::enabledFor($config, $id)));
        }
        sort($characterIds);
    }

    // The decision model: CHIM's connector and driver, or a neutral offline stand-in for a dry run.
    if ($dryRun) {
        $driver = new DecisionModelDriver(new DriverSettings(
            driver: 'openrouterjson', url: DecisionModelDriver::DEFAULT_ENDPOINT, model: DecisionModelDriver::MODEL, apiKey: 'dry-run'
        ), new SentimentTransport());
        $model = 'dry run (neutral answers)';
    } else {
        $connectorId = SentimentWorker::connectorId($config);
        if ($connectorId === null) {
            fwrite(STDERR, "No decision connector: set Sentiments Model or the Decisions connector.\n");
            exit(1);
        }
        $driver = LLMWrapper::forDecisionConnectorId($connectorId);
        $model = "connector #{$connectorId}, " . $driver->getModel();
    }
    $evaluator = new SentimentEvaluator($driver, !$dryRun && !isset($options['no-cache']), !$dryRun);
    $connection = Database::getEntityManager()->getConnection();
    $firstLogId = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM core_llm_request_log');

    printf("Save: %s; player: %s%s\n", $playthroughId, $player, $names['match'] === '' ? ' (name unknown: only "the player" counts as a mention)' : '');
    printf("Model: %s; cache: %s; limit: %s evaluations per NPC; write: %s\n", $model,
        $dryRun || isset($options['no-cache']) ? 'off' : 'on', $limit === 0 ? 'none' : (string) $limit, $write ? 'yes' : 'no');
    printf("NPCs: %d. Every NPC's feelings start at 0.\n\n", count($characterIds));
    if (!$dryRun) {
        echo "Every answer not in the cache is a paid request to this connector, outside the hourly budget. Continue? [y/N] ";
        $answer = fgets(STDIN);
        if ($answer === false || !in_array(strtolower(trim($answer)), ['y', 'yes'], true)) {
            fwrite(STDERR, "Not confirmed; nothing was requested.\n");
            exit(1);
        }
        echo "\n";
    }

    $report = [];
    foreach ($characterIds as $characterId) {
        $npcName = Npc::findByCharacterId($characterId)?->getCanonicalName() ?: "NPC #{$characterId}";
        echo "=== {$npcName} (#{$characterId}) -> {$player}" . (SentimentManager::enabledFor($config, $characterId) ? '' : ' [Sentiments off]') . " ===\n";
        $parameters = SentimentParameters::forCharacter($config, $characterId);
        echo 'Settings: ' . implode(', ', array_map(static fn (string $key, mixed $value): string => "{$key} {$value}", array_keys($parameters->summary()), $parameters->summary())) . "\n";
        $entry = SentimentReport::replay($playthroughId, $characterId, $evaluator, $parameters, SentimentEngine::initialState(), $limit > 0 ? $limit : null, null,
            static function (array $row) use ($showStrength): void {
                printf("[%s] %s: %s\n", $row['time'], $row['kind'], $row['text']);
                echo '  ' . ($row['changes'] === [] ? '(no change)' : implode(', ', array_map(
                    static fn (string $key): string => sprintf('%s %d→%d', $key, $row['before'][$key], $row['after'][$key]), array_keys($row['changes'])
                ))) . "\n";
                if ($row['labels_changed']) {
                    echo '  Labels: ' . SentimentReport::labelText($row['labels'], $showStrength) . "\n";
                }
            }, null, ContextEventDAO::findLatestGamets($playthroughId));
        if ($entry['stopped'] === SentimentReport::STOP_LIMIT) {
            echo "(limit of {$limit} evaluations reached; use --limit=0 for all)\n";
        }
        $state = $entry['state'];
        $cursor = $state['cursor'];
        $nonZero = array_filter($entry['vector']);
        arsort($nonZero);
        echo "Final: " . ($nonZero === [] ? 'all 0' : implode(', ', array_map(static fn (string $key, int $value): string => "{$key} {$value}", array_keys($nonZero), $nonZero)))
            . "\nLabels: " . SentimentReport::labelText($entry['labels'], $showStrength) . "\nEvaluations: {$state['interactions']}\n";
        if (($fade = $entry['fade']) !== null && $fade['elapsed_gamets'] > 0) {
            $faded = array_filter($fade['now']['vector']);
            arsort($faded);
            echo "Now, {$fade['elapsed']} after the last interaction ({$fade['faded_percent']}% faded): "
                . ($faded === [] ? 'all 0' : implode(', ', array_map(static fn (string $key, int $value): string => "{$key} {$value}", array_keys($faded), $faded)))
                . "\nLabels now: " . SentimentReport::labelText($fade['now']['labels'], $showStrength) . "\n";
        }

        $written = null;
        if ($write) {
            if ($cursor['event']['id'] === 0 && $cursor['diary']['id'] === 0) {
                $written = 'nothing to store';
            } elseif (!WorkerUnit::tryLock(SentimentWorker::NAME, $characterId)) {
                $written = 'skipped: the worker is evaluating this NPC now';
            } else {
                try {
                    NpcSentiment::replace(SentimentWorker::snapshotOf($playthroughId, $characterId, $state, $parameters));
                    $written = 'stored; earlier snapshots replaced';
                } finally {
                    WorkerUnit::unlock(SentimentWorker::NAME, $characterId);
                }
            }
            echo "Write: {$written}\n";
        }
        echo "\n";
        $report[] = $entry + ['written' => $written];
    }

    $cost = $connection->fetchAssociative(
        'SELECT COUNT(*) AS requests, SUM(cost) AS cost FROM core_llm_request_log WHERE id > :first AND purpose = :purpose',
        ['first' => $firstLogId, 'purpose' => SentimentEvaluator::LOG_PURPOSE]
    );
    $summary = $dryRun
        ? sprintf('Dry run: %d offline answers, no request sent or logged', $evaluator->requests)
        : sprintf('Real requests: %d (logged: %d); cache reads: %d; cost of the requests logged by this run: %s', $evaluator->requests,
            (int) $cost['requests'], $evaluator->cacheHits, (int) $cost['requests'] === 0 ? '$0' : ($cost['cost'] === null ? 'not reported' : sprintf('$%.6f', (float) $cost['cost'])));
    echo $summary . "\n";

    if (!isset($options['no-html'])) {
        $slug = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9_-]+/', '-', mb_strtolower($text)), '-_') ?: 'any';
        $path = $options['html'] ?? sys_get_temp_dir() . '/chim-sentiments/sentiment_report_from-'
            . $slug(isset($options['from']) ? ($report[0]['npc'] ?? 'any') : 'any') . '_to-' . $slug($player) . '.html';
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create the report folder.');
        }
        $html = SentimentReport::html($report, $player, ["Save {$playthroughId}. Model: {$model}. {$summary}."], $showStrength);
        file_put_contents($path, $html);
        echo 'HTML report written to ' . (realpath($path) ?: $path) . "\n";
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . "\n");
    exit(1);
}
