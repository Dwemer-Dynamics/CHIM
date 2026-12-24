<?php

/**
 * Decides which candidate acquaintances really know an NPC personally, with one saved chim LLM connector.
 *
 *   php prune_ties.php [--chim=<chim root>] --candidates=<candidates.jsonl> --out=<ties.jsonl> --connector=<id>
 *       [--model=<model id>] [--shard=<i>/<n>] [--only=<topic>[,<topic>...]]
 *
 * Offline build tooling, never run by the server. For every candidate article whose tie candidates include people who
 * only share a place or a group with the NPC, the model is shown the NPC's facts and those candidates (with why each is
 * listed) and answers {"keep": [tags]}: the people who would know the NPC personally at the start of the game. People
 * tied by the game's relationship records are always kept and are only context. Each answer is appended to --out as
 * one JSON line ({"topic", "keep"}); topics already in any ties-*.jsonl beside --out are skipped, so a run can be
 * stopped, resharded and started again. A reply that is not a subset of the offered tags is retried once, then
 * recorded with "error".
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\NullLlmRequestRecorder;

$options = getopt('', ['chim:', 'candidates:', 'out:', 'connector:', 'model:', 'shard:', 'only:']);
foreach (['candidates', 'out', 'connector'] as $required) {
    if (!isset($options[$required])) {
        fwrite(STDERR, "Missing --{$required}.\n");
        exit(1);
    }
}
// By default the chim checkout this script lives in; --chim names another installation (its config and connectors).
require rtrim($options['chim'] ?? __DIR__ . '/../..', '/') . '/vendor/autoload.php';
Database::boot();

const SYSTEM_PROMPT = <<<'TXT'
You decide who personally knows a person in Skyrim at the start of the game (4E 201), before the player's adventure.
You get the person's facts, the people the game already lists as their family, friends or rivals ("known"), and candidates who only live, work or belong to a group with them, each with why they are listed.
Keep a candidate only if they would know the person personally and well enough to know their habits and character: family, housemates, daily coworkers, a master and their servant, members of the same small household or court.
Drop candidates who are only placed there for an unrelated reason: customers, travellers, guests, prisoners, people who arrive later in a story, or someone who merely shares a large building.
Answer with one JSON object: {"keep": ["tag", ...]} using only the candidates' tags. An empty list is fine.
TXT;

$connector = LlmConnector::findById((int) $options['connector']) ?? throw new RuntimeException('No such connector.');
if (isset($options['model'])) {
    // The same saved connector (endpoint and key) with another model, for this run only; nothing is saved.
    $model = $options['model'];
    (function () use ($model): void {
        $this->model = $model;
    })->call($connector);
}
$wrapper = LLMWrapper::fromConnector($connector, null, new NullLlmRequestRecorder());
[$shard, $shards] = isset($options['shard']) ? array_map('intval', explode('/', $options['shard'])) : [0, 1];
$only = isset($options['only']) ? array_flip(explode(',', $options['only'])) : null;

$done = [];
foreach (glob(dirname($options['out']) . '/ties-*.jsonl') ?: [] as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $row = json_decode($line, true);
        if (is_array($row) && !isset($row['error'])) {
            $done[$row['topic']] = true;
        }
    }
}
$out = fopen($options['out'], 'ab');
foreach (file($options['candidates'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $index => $line) {
    $candidate = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    $offered = array_values(array_filter($candidate['tie_candidates'] ?? [], static fn (array $tie): bool => $tie['why'] !== 'relationship'));
    if ($offered === [] || $index % $shards !== $shard || isset($done[$candidate['topic']])
        || ($only !== null && !isset($only[$candidate['topic']]))) {
        continue;
    }
    $known = array_values(array_map(static fn (array $tie): string => $tie['name'],
        array_filter($candidate['tie_candidates'], static fn (array $tie): bool => $tie['why'] === 'relationship')));
    $input = [
        'person' => ['name' => $candidate['name'], 'race' => $candidate['facts']['race'], 'class' => $candidate['facts']['class'],
            'factions' => $candidate['facts']['factions'], 'places' => $candidate['facts']['places']],
        'known' => $known,
        'candidates' => array_map(static fn (array $tie): array => ['tag' => $tie['tag'], 'name' => $tie['name'], 'why' => $tie['why']], $offered),
    ];
    $allowed = array_flip(array_column($offered, 'tag'));
    $result = null;
    $error = null;
    for ($attempt = 1; $attempt <= 2 && $result === null; $attempt++) {
        try {
            $response = $wrapper->fastRequest(new LLMRequest(
                messages: [
                    ['role' => 'system', 'content' => SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                ],
                stream: false,
                jsonMode: true,
                readTimeout: 90.0,
                totalTimeout: 120.0,
                maxResponseBytes: 65536,
                // Keep reasoning short and out of the reply, so the JSON always has room.
                options: ['max_tokens' => 4000, 'reasoning' => ['effort' => 'low', 'exclude' => true]],
                meta: ['omit_payload_logs' => true, 'purpose' => 'tooling.oghma-npc-ties'],
            ));
            $text = (string) $wrapper->redactConnectorTestText(str_replace("\0", '', $response->content));
            $decoded = preg_match('/\{.*\}/s', $text, $match) === 1 ? json_decode($match[0], true) : null;
            $keep = is_array($decoded) && is_array($decoded['keep'] ?? null) ? $decoded['keep'] : null;
            if ($keep === null || array_filter($keep, static fn (mixed $tag): bool => !is_string($tag) || !isset($allowed[$tag])) !== []) {
                $error = 'not a subset of the offered tags';
                continue;
            }
            $result = ['topic' => $candidate['topic'], 'keep' => array_values(array_unique($keep)), 'offered' => count($offered),
                'usage' => array_intersect_key((array) ($response->envelope['usage'] ?? []), array_flip(['prompt_tokens', 'completion_tokens', 'cost']))];
        } catch (Throwable $exception) {
            $error = get_class($exception) . ': ' . substr($exception->getMessage(), 0, 200);
        }
    }
    fwrite($out, json_encode($result ?? ['topic' => $candidate['topic'], 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    fflush($out);
    fwrite(STDERR, ($result === null ? 'FAIL ' : 'ok   ') . $candidate['topic'] . ($result === null ? " ({$error})" : ' kept ' . count($result['keep']) . '/' . count($offered)) . "\n");
}
fclose($out);
