<?php

/**
 * Scores how well NPC memory recall finds the right memory, on a fixed year of play.
 *
 * It builds the dataset (default tests/MemoryEval/year-one.json) in a
 * throwaway schema of the PostgreSQL test database: the subject NPC's anchor
 * memories, look-alike decoys, generated routine filler and other NPCs'
 * private memories. They are stored the way the memory-context worker
 * stores them: source_type context, one window per game day whose memories
 * are its numbered episodes, tags, emotion, importance and type, owned by
 * the NPC who remembers them. The player has the dataset's name, which the
 * full-text query leaves out like in dialogue. It embeds each memory with the worker's text and tags, and each question with
 * MiniMe, then asks each question as a dialogue line on the dataset's last
 * day, through MemoryManager's own search, scoring and thresholds. A question
 * counts as answered when a gold memory is among the memories the prompt
 * would get (the passing ones, best first, up to memory.recall.limit).
 * MiniMe's answers reach MemoryManager::intentFor() as in dialogue, so each
 * code version decides for itself what its memory trigger does: whether a
 * line searches at all, and whether scoreCandidates() takes the trigger.
 *
 * Outcomes of a question with gold memories:
 *   hit      a gold memory is returned (top when it is returned first)
 *   wrong    memories are returned, but none is gold or related
 *   miss     nothing is returned (or MiniMe said the line needs no memory)
 * Outcomes of a question without gold memories (negative, leak):
 *   clean    nothing unrelated is returned
 *   false    an unrelated memory is returned
 *   leak     another NPC's private memory is returned
 * "related" memories are acceptable answers that are not the best one.
 *
 * It uses the test schema's recall limit and NPC language settings and writes
 * only to its own schema, which it drops at the end. Embeddings are cached in
 * a file, so a second run makes no MiniMe calls for unchanged texts.
 *
 * Run from the project directory, with the PostgreSQL test database of tests/README.md:
 *
 *   CHIM_TEST_DATABASE_URL=... php tests/memory-eval.php [--minime=<url>] [--dataset=<file>]
 *       [--cache=<file>] [--json=<file>] [--compare=<file>] [--show=failures|all|none]
 *       [--embed-tags] [--rerank=<url> [--rerank-pass=<p,p,...>]]
 *
 * --minime   MiniMe base URL (default: CHIM_MINIME_URL, else http://127.0.0.1:8092)
 * --cache    embedding cache (default: chim-memory-eval-cache.json in the temp directory)
 * --json     writes this run's results, for a later --compare
 * --compare  prints what changed against the results of an earlier run
 * --show     which questions to print in detail (default: failures)
 * --embed-tags   retained for compatibility. The worker's tag format is now the default.
 * --rerank       a cross-encoder service (POST {query, documents} -> {scores} from 0 to 1) that
 *                re-scores every candidate with the question; prints, for each --rerank-pass
 *                value (default 0.1,0.3,0.5,0.7), the totals when only candidates at or above it
 *                pass ("rerank"), and when the usual passing memories are kept only at or above
 *                it and ordered by it ("filter")
 */
declare(strict_types=1);

use Chim\Core\Entities\System\Memory;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\MemoryManager\DialogueIntent;
use Chim\Managers\MemoryManager\MemoryManager;
use Chim\Managers\MemoryManager\MemoryRecallQuery;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClient;
use Chim\Managers\MemoryManager\MiniMe\MiniMeClientInterface;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Tests\Workers\Support\WorkerDatabase;

require __DIR__ . '/bootstrap.php';

const EVAL_USAGE = "Usage: CHIM_TEST_DATABASE_URL=... php tests/memory-eval.php [--minime=<url>] [--dataset=<file>]"
    . " [--cache=<file>] [--json=<file>] [--compare=<file>] [--show=failures|all|none]"
    . " [--embed-tags] [--rerank=<url> [--rerank-pass=<p,p,...>]]\n";
// Memories and questions happen at midday, so day boundaries never fall between them.
const MIDDAY = 5000000;
const POSITIVE = ['hit', 'wrong', 'miss'];

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $match) !== 1) {
        fwrite(STDERR, EVAL_USAGE);
        exit(2);
    }
    $options[$match[1]] = $match[2] ?? true;
}
$dataset = json_decode((string) file_get_contents($options['dataset'] ?? __DIR__ . '/MemoryEval/year-one.json'), true, 32, JSON_THROW_ON_ERROR);
$minimeUrl = (string) ($options['minime'] ?? (getenv('CHIM_MINIME_URL') ?: 'http://127.0.0.1:8092'));
$cacheFile = (string) ($options['cache'] ?? sys_get_temp_dir() . '/chim-memory-eval-' . hash('sha256', $minimeUrl) . '.json');
$show = (string) ($options['show'] ?? 'failures');

try {
    $database = WorkerDatabase::create();
} catch (Throwable $exception) {
    fwrite(STDERR, "No PostgreSQL test database: {$exception->getMessage()}\n" . EVAL_USAGE);
    exit(1);
}

try {
    PlayerName::set((string) ($dataset['player'] ?? ''));
    $cache = is_file($cacheFile) ? json_decode((string) file_get_contents($cacheFile), true) : [];
    $cache = is_array($cache) ? $cache : [];
    $client = new MiniMeClient($minimeUrl, 10000);
    $now = $dataset['now_day'] * WorldManager::GAMETS_PER_DAY + MIDDAY;

    $npcIds = [];
    foreach ($dataset['npcs'] as $name) {
        $npcIds[$name] = $database->addNpc($name);
    }
    $subject = $npcIds[$dataset['subject']];

    // The subject's memories, grouped into one context window per game day; each is owned by the subject.
    $subjectMemories = [...$dataset['anchors'], ...$dataset['decoys']];
    foreach (fillerMemories($dataset['filler'], $dataset['now_day']) as $index => $memory) {
        $subjectMemories[] = $memory + ['key' => sprintf('f%03d', $index + 1)];
    }
    usort($subjectMemories, static fn (array $a, array $b): int => $a['day'] <=> $b['day']);
    $keys = [];
    $episodes = [];
    foreach ($subjectMemories as $memory) {
        $episode = $episodes[$memory['day']] = ($episodes[$memory['day']] ?? 0) + 1;
        $with = array_map(static fn (string $name): int => $npcIds[$name], $memory['with'] ?? []);
        $keys[storeMemory($database, $memory, $subject, [$subject, ...$with], $episode)] = $memory['key'];
    }
    foreach ($dataset['private'] as $memory) {
        $owner = $npcIds[$memory['owner']];
        $keys[storeMemory($database, $memory + ['with' => []], $owner, [$owner], 1, "private-{$memory['key']}")] = $memory['key'];
    }

    $rows = $database->connection->fetchAllAssociative('SELECT id, text, tags FROM core_memory');
    $texts = array_column($rows, 'text', 'id');
    foreach ($rows as $row) {
        $input = Memory::embeddingInput((string) $row['text'], (string) $row['tags']);
        $vector = cachedEmbedding($cache, $client, $input);
        Memory::saveEmbedding((int) $row['id'], Memory::EMBEDDING_DIMENSIONS, $vector, Memory::EMBEDDING_MODEL);
    }

    $manager = new MemoryManager(null, false);
    $takesTrigger = in_array('triggered', array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getName(),
        (new ReflectionMethod(MemoryManager::class, 'scoreCandidates'))->getParameters()
    ), true);
    $limit = ConfigManager::getMemoryRecallLimit();
    $rerankUrl = is_string($options['rerank'] ?? null) ? $options['rerank'] : null;
    $rerankPasses = array_map('floatval', explode(',', (string) ($options['rerank-pass'] ?? '0.1,0.3,0.5,0.7')));
    $results = [];
    $reranked = [];
    foreach ($dataset['questions'] as $question) {
        $answer = cachedIntent($cache, $client, $question['text']);
        $intent = (new MemoryManager(answeringMiniMe($answer)))->intentFor($question['text']);
        $scored = [];
        if ($intent->searchesMemories()) {
            $scene = new MemoryRecallQuery(WorkerDatabase::PLAYTHROUGH, $now, 0, $question['text'], $intent, $now);
            // Older versions take the memory trigger, which lowers their cutoff; newer ones have no such parameter.
            $trigger = $takesTrigger ? ['triggered' => $intent->memoryTrigger === true] : [];
            $scored = $manager->scoreCandidates(
                WorkerDatabase::PLAYTHROUGH, $subject, $now, $question['text'], $intent->embedding,
                MemoryManager::HYBRID_THRESHOLD, [], ...$trigger, scene: $scene
            );
        }
        $results[$question['id']] = grade($question, $scored, $keys, $limit, $intent);
        if ($rerankUrl !== null) {
            $scores = rerankScores($rerankUrl, $question['text'], array_column($scored, 'text'));
            foreach ($rerankPasses as $pass) {
                foreach (['rerank', 'filter'] as $mode) {
                    $reranked["{$mode} {$pass}"][$question['id']] = grade($question, withRerank($scored, $scores, $pass, $mode), $keys, $limit, $intent);
                }
            }
        }
    }
    file_put_contents($cacheFile, json_encode($cache));

    $summary = summarize($dataset['questions'], $results);
    printReport($dataset, $summary, $results, $show, count($texts), $limit);
    if (is_string($options['json'] ?? null)) {
        file_put_contents($options['json'], json_encode(['summary' => $summary, 'questions' => $results], JSON_PRETTY_PRINT));
        echo "\nResults written to {$options['json']}\n";
    }
    if ($reranked !== []) {
        printf("\nWith the reranker (%s):\n%-13s %-8s %-6s %-6s %-6s %-6s %s\n", $rerankUrl, 'mode pass', 'answered', 'top', 'wrong', 'none', 'clean', 'unrelated  mrr');
        foreach ($reranked as $label => $variant) {
            $all = summarize($dataset['questions'], $variant)['all'];
            printf("%-13s %-8d %-6d %-6d %-6d %-6s %s  %.3f\n", $label, $all['hit'], $all['top'], $all['wrong'], $all['miss'],
                "{$all['clean']}/" . ($all['clean'] + $all['false'] + $all['leak']), ratio($all['unrelated'], $all['returned']),
                $all['ranked'] === 0 ? 0 : $all['reciprocal'] / $all['ranked']);
        }
    }
    if (is_string($options['compare'] ?? null)) {
        printComparison(json_decode((string) file_get_contents($options['compare']), true, 32, JSON_THROW_ON_ERROR), $summary, $results);
    }
} finally {
    $database->drop();
}

/**
 * Stores one memory as the memory-context worker does, at midday of its day, and returns its ID.
 *
 * The window of a day is its source_key; $episode numbers the memories of that window.
 *
 * @param array<string, mixed> $memory
 * @param list<int> $characterIds
 */
function storeMemory(WorkerDatabase $database, array $memory, int $owner, array $characterIds, int $episode, ?string $sourceKey = null): int
{
    $gamets = $memory['day'] * WorldManager::GAMETS_PER_DAY + MIDDAY;
    $database->connection->insert('core_memory', [
        'playthrough_id' => WorkerDatabase::PLAYTHROUGH,
        'gamets' => $gamets,
        'gametm' => $episode,
        'from_gamets' => $gamets - WorldManager::GAMETS_PER_DAY / 10,
        'source_type' => Memory::SOURCE_CONTEXT,
        'source_key' => $sourceKey ?? sprintf('%d-%d', $memory['day'] * 1000 + 1, $memory['day'] * 1000 + 999),
        'episode' => $episode,
        'owner_character_id' => $owner,
        'character_ids' => json_encode($characterIds),
        'text' => $memory['text'],
        'tags' => implode(', ', $memory['tags']),
        'emotion' => $memory['emotion'],
        'importance' => $memory['importance'],
        'memory_type' => $memory['type'],
        'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.uP'),
    ]);

    return (int) $database->connection->lastInsertId();
}

/**
 * Generates the routine filler memories from the templates, the same ones for the same seed.
 *
 * @param array<string, mixed> $filler
 * @return list<array{day: int, text: string, tags: list<string>, emotion: string, importance: float, type: string}>
 */
function fillerMemories(array $filler, int $nowDay): array
{
    mt_srand((int) $filler['seed']);
    $pick = static fn (array $list): mixed => $list[mt_rand(0, count($list) - 1)];
    $emotions = ['', '', '', 'calm', 'amused', 'worried'];
    $memories = [];
    for ($index = 0; $index < (int) $filler['count']; $index++) {
        $place = $pick($filler['places']);
        do {
            $place2 = $pick($filler['places']);
        } while ($place2 === $place);
        $values = [
            '{place}' => $place, '{place2}' => $place2, '{item}' => $pick($filler['items']), '{foe}' => $pick($filler['foes']),
            '{weather}' => $pick($filler['weathers']), '{food}' => $pick($filler['foods']),
        ];
        $template = $pick($filler['templates']);
        $memories[] = [
            'day' => mt_rand(0, $nowDay - 1),
            'text' => strtr($template['text'], $values),
            'tags' => array_map(static fn (string $tag): string => strtr($tag, $values), $template['tags']),
            'emotion' => $pick($emotions),
            'importance' => mt_rand(10, 35) / 100,
            'type' => 'routine',
        ];
    }

    return $memories;
}

/**
 * Returns the MiniMe embedding of a memory's text, from the cache when it is there.
 *
 * @param array<string, mixed> $cache
 * @return array<int, float>
 */
function cachedEmbedding(array &$cache, MiniMeClient $client, string $text): array
{
    $key = 'embed:' . sha1($text);
    if (!isset($cache[$key])) {
        $vector = $client->embed($text);
        if ($vector === null) {
            throw new RuntimeException("MiniMe gave no embedding for: {$text}");
        }
        $cache[$key] = $vector;
    }

    return $cache[$key];
}

/**
 * Returns MiniMe's reading of a question as a dialogue line (memory trigger and embedding), from the cache when it is there.
 *
 * @param array<string, mixed> $cache
 */
function cachedIntent(array &$cache, MiniMeClient $client, string $text): DialogueIntent
{
    $key = 'intent:' . sha1($text);
    if (!isset($cache[$key])) {
        $intent = $client->analyze($text);
        if ($intent->embedding === null) {
            throw new RuntimeException("MiniMe gave no embedding for the question: {$text}");
        }
        $cache[$key] = ['trigger' => $intent->memoryTrigger, 'embedding' => $intent->embedding];
    }

    return new DialogueIntent($cache[$key]['trigger'], null, $cache[$key]['embedding']);
}

/**
 * Asks the rerank service how well each document answers the query, from 0 to 1, in the documents' order.
 *
 * @param list<string> $documents
 * @return list<float>
 */
function rerankScores(string $url, string $query, array $documents): array
{
    if ($documents === []) {
        return [];
    }
    $handle = curl_init(rtrim($url, '/') . '/rerank');
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['query' => $query, 'documents' => $documents]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $answer = json_decode((string) curl_exec($handle), true);
    if (!is_array($answer['scores'] ?? null) || count($answer['scores']) !== count($documents)) {
        throw new RuntimeException('The rerank service gave no scores.');
    }

    return array_map('floatval', $answer['scores']);
}

/**
 * Returns the candidates scored by the reranker, best first.
 *
 * "rerank": a candidate passes when its rerank score reaches $pass, whatever its usual score.
 * "filter": a candidate passes when it passed as usual and its rerank score reaches $pass.
 *
 * @param array<int, array<string, mixed>> $scored
 * @param list<float> $scores Rerank score of each candidate, in $scored's order.
 * @return array<int, array<string, mixed>>
 */
function withRerank(array $scored, array $scores, float $pass, string $mode): array
{
    $reranked = [];
    foreach (array_values($scored) as $position => $memory) {
        $reaches = $scores[$position] >= $pass;
        $reranked[] = ['score' => $scores[$position], 'threshold' => $pass,
            'passes' => $mode === 'rerank' ? $reaches : $memory['passes'] && $reaches] + $memory;
    }
    usort($reranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

    return $reranked;
}

/**
 * Returns a MiniMe client that gives the cached answers of one line, so intentFor() treats them as in dialogue.
 */
function answeringMiniMe(DialogueIntent $answer): MiniMeClientInterface
{
    return new class ($answer) implements MiniMeClientInterface {
        /**
         * Keeps the answers to give.
         */
        public function __construct(private readonly DialogueIntent $answer)
        {
        }

        /**
         * Returns the cached answers.
         */
        public function analyze(string $text): DialogueIntent
        {
            return $this->answer;
        }

        /**
         * Returns the cached embedding of the line.
         */
        public function embed(string $text): ?array
        {
            return $this->answer->embedding;
        }

        /**
         * Names the installed model.
         */
        public function modelName(): string
        {
            return Memory::EMBEDDING_MODEL;
        }
    };
}

/**
 * Grades one question from its scored candidates: what the prompt would get, and where the gold memory ranked.
 *
 * @param array<string, mixed> $question
 * @param array<int, array<string, mixed>> $scored
 * @param array<int, string> $keys Dataset key of each memory ID.
 * @return array<string, mixed>
 */
function grade(array $question, array $scored, array $keys, int $limit, DialogueIntent $intent): array
{
    $gold = $question['gold'];
    $acceptable = [...$gold, ...($question['related'] ?? [])];
    $returned = array_slice(array_values(array_filter($scored, static fn (array $memory): bool => $memory['passes'])), 0, $limit);
    $returnedKeys = array_map(static fn (array $memory): string => $keys[$memory['id']] ?? '?', $returned);
    $unrelated = array_values(array_diff($returnedKeys, $acceptable));
    $leaked = array_values(array_intersect($returnedKeys, $question['forbidden'] ?? []));

    if ($gold === []) {
        $outcome = $leaked !== [] ? 'leak' : ($unrelated !== [] ? 'false' : 'clean');
    } elseif (array_intersect($returnedKeys, $gold) !== []) {
        $outcome = 'hit';
    } else {
        $outcome = $returnedKeys === [] ? 'miss' : 'wrong';
    }

    // Where the best gold memory stood among all candidates, passing or not, to tell ranking from threshold problems.
    $goldRank = null;
    $goldDetail = null;
    foreach (array_values($scored) as $position => $memory) {
        if (in_array($keys[$memory['id']] ?? '', $gold, true)) {
            $goldRank = $position + 1;
            $goldDetail = ['score' => round($memory['score'], 3), 'threshold' => round($memory['threshold'], 3), 'passes' => $memory['passes']];
            break;
        }
    }

    return [
        'outcome' => $outcome,
        'top' => $outcome === 'hit' && in_array($returnedKeys[0], $gold, true),
        'trigger' => $intent->memoryTrigger,
        'searched' => $intent->searchesMemories(),
        'returned' => array_map(static fn (array $memory, string $key): array => [
            'key' => $key, 'score' => round($memory['score'], 3), 'threshold' => round($memory['threshold'], 3),
        ], $returned, $returnedKeys),
        'unrelated' => count($unrelated),
        'gold_rank' => $goldRank,
        'gold' => $goldDetail,
    ];
}

/**
 * Adds up the outcomes overall and by category.
 *
 * @param list<array<string, mixed>> $questions
 * @param array<string, array<string, mixed>> $results
 * @return array<string, array<string, int|float>>
 */
function summarize(array $questions, array $results): array
{
    $groups = [];
    foreach ($questions as $question) {
        $result = $results[$question['id']];
        foreach (['all', $question['category']] as $group) {
            $groups[$group] ??= ['questions' => 0, 'hit' => 0, 'top' => 0, 'wrong' => 0, 'miss' => 0, 'clean' => 0, 'false' => 0, 'leak' => 0,
                'returned' => 0, 'unrelated' => 0, 'reciprocal' => 0.0, 'ranked' => 0];
            $groups[$group]['questions']++;
            $groups[$group][$result['outcome']]++;
            $groups[$group]['top'] += $result['top'] ? 1 : 0;
            $groups[$group]['returned'] += count($result['returned']);
            $groups[$group]['unrelated'] += $result['unrelated'];
            if ($question['gold'] !== []) {
                $groups[$group]['ranked']++;
                $groups[$group]['reciprocal'] += $result['gold_rank'] === null ? 0.0 : 1 / $result['gold_rank'];
            }
        }
    }

    return $groups;
}

/**
 * Prints the totals, the table by category and the questions asked for.
 *
 * @param array<string, mixed> $dataset
 * @param array<string, array<string, int|float>> $summary
 * @param array<string, array<string, mixed>> $results
 */
function printReport(array $dataset, array $summary, array $results, string $show, int $memoryCount, int $limit): void
{
    $all = $summary['all'];
    $positives = $all['hit'] + $all['wrong'] + $all['miss'];
    $negatives = $all['clean'] + $all['false'] + $all['leak'];
    printf("Memory recall on %d memories of %d game days, %d questions, up to %d memories a line.\n\n",
        $memoryCount, $dataset['now_day'], $all['questions'], $limit);
    printf("Answered       %s  (best answer first: %s)\n", ratio($all['hit'], $positives), ratio($all['top'], $positives));
    printf("Wrong memory   %s\n", ratio($all['wrong'], $positives));
    printf("Nothing found  %s\n", ratio($all['miss'], $positives));
    printf("Clean when nothing fits  %s   leaks %d\n", ratio($all['clean'], $negatives), $all['leak']);
    printf("Unrelated share of everything returned  %s\n", ratio($all['unrelated'], $all['returned']));
    printf("Gold ranking (mean reciprocal rank, ignoring thresholds)  %.3f\n\n", $all['ranked'] === 0 ? 0 : $all['reciprocal'] / $all['ranked']);

    printf("%-11s %4s  %-9s %-9s %-9s %-9s  %s\n", 'category', 'n', 'answered', 'top', 'wrong', 'nothing', 'clean/false/leak');
    foreach ($summary as $category => $row) {
        if ($category === 'all') {
            continue;
        }
        $positive = $row['hit'] + $row['wrong'] + $row['miss'];
        printf("%-11s %4d  %-9s %-9s %-9s %-9s  %d/%d/%d\n", $category, $row['questions'],
            percent($row['hit'], $positive), percent($row['top'], $positive), percent($row['wrong'], $positive),
            percent($row['miss'], $positive), $row['clean'], $row['false'], $row['leak']);
    }

    if ($show === 'none') {
        return;
    }
    echo "\n";
    foreach ($dataset['questions'] as $question) {
        $result = $results[$question['id']];
        if ($show !== 'all' && in_array($result['outcome'], ['hit', 'clean'], true)) {
            continue;
        }
        printf("%s %-5s %s  \"%s\"\n", $question['id'], $result['outcome'], $question['category'], $question['text']);
        $returned = array_map(static fn (array $memory): string => sprintf('%s %.3f/%.3f', $memory['key'], $memory['score'], $memory['threshold']), $result['returned']);
        printf("      returned: %s%s\n", $returned === [] ? '-' : implode(', ', $returned), $result['searched'] ? '' : '  (MiniMe: no memory needed)');
        if ($question['gold'] !== []) {
            printf("      gold %s: %s\n", implode(',', $question['gold']), $result['gold'] === null
                ? 'not among the candidates'
                : sprintf('rank %d, score %.3f / %.3f', $result['gold_rank'], $result['gold']['score'], $result['gold']['threshold']));
        }
    }
}

/**
 * Prints the change of each total against an earlier run, and the questions whose outcome changed.
 *
 * @param array<string, mixed> $previous
 * @param array<string, array<string, int|float>> $summary
 * @param array<string, array<string, mixed>> $results
 */
function printComparison(array $previous, array $summary, array $results): void
{
    echo "\nAgainst the earlier run:\n";
    foreach (['hit' => 'answered', 'top' => 'best first', 'wrong' => 'wrong', 'miss' => 'nothing', 'clean' => 'clean', 'false' => 'false', 'leak' => 'leak'] as $field => $label) {
        $before = (int) ($previous['summary']['all'][$field] ?? 0);
        printf("  %-11s %3d -> %3d  (%+d)\n", $label, $before, $summary['all'][$field], $summary['all'][$field] - $before);
    }
    foreach ($results as $id => $result) {
        $before = $previous['questions'][$id]['outcome'] ?? null;
        if ($before !== null && $before !== $result['outcome']) {
            echo "  {$id}: {$before} -> {$result['outcome']}\n";
        }
    }
}

/**
 * Formats a count out of a total as "n/total (p%)".
 */
function ratio(int $count, int $total): string
{
    return sprintf('%d/%d (%s)', $count, $total, percent($count, $total));
}

/**
 * Formats a share as a whole percentage, or "-" when there is nothing to share.
 */
function percent(int $count, int $total): string
{
    return $total === 0 ? '-' : sprintf('%d%%', (int) round(100 * $count / $total));
}
