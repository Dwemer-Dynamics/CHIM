<?php

/**
 * Writes the text of Oghma NPC articles from the candidate list, with one saved chim LLM connector.
 *
 *   php tools/oghma-npcs/generate.php [--chim=<chim root>] --candidates=<candidates.jsonl> --out=<articles.jsonl> --connector=<id>
 *       [--model=<model id>] [--notes=<notes.json>] [--shard=<i>/<n>] [--limit=<n>] [--only=<topic>[,<topic>...]]
 *
 * Offline build tooling: it is never run by the server. The connector is read from the chim database and called
 * through LLMWrapper, so its key never leaves chim; the reply is redacted like every worker reply. The model sees
 * only the candidate's game facts and the short stock-biography hints, never any outside text. Each finished
 * article is appended to --out as one JSON line, so a run can be stopped and started again: topics already in any
 * articles-*.jsonl beside --out are skipped. A reply that fails the shape checks is retried once, then recorded with "error" for review.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\NullLlmRequestRecorder;

$options = getopt('', ['chim:', 'candidates:', 'out:', 'connector:', 'model:', 'notes:', 'shard:', 'limit:', 'only:']);
foreach (['candidates', 'out', 'connector'] as $required) {
    if (!isset($options[$required])) {
        fwrite(STDERR, "Missing --{$required}.\n");
        exit(1);
    }
}
// By default the chim checkout this script lives in; --chim names another installation (its config and connectors).
require rtrim($options['chim'] ?? __DIR__ . '/../..', '/') . '/vendor/autoload.php';
Database::boot();

const BASIC_MAX = 400;
const ADVANCED_MAX = 900;
const SYSTEM_PROMPT = <<<'TXT'
You write short in-world knowledge entries about people of Skyrim, as they are in 4E 201, before the events of the player's adventure.
They are read by other characters of the setting, so write what people in Skyrim would know, in plain present tense, in your own words.
Use only the facts given and broad, well-established setting knowledge. Never quote or closely paraphrase any existing text (wikis, game books, guides).
"biography_hints" are notes to draw facts from, not text to reuse: never repeat their wording.
The hints sometimes describe what happens later in the story (someone dies, takes a new post, sells a business, a war ends): leave all of that out and describe the person as they are at the start.
Answer with one JSON object: {"basic": "...", "advanced": "..."}.
- "basic": one to three sentences, at most 350 characters. What people of their hold have heard of them: who they are, where they live or work, what they do. For someone who travels ("traveller": true), what people along their route know. No secrets.
- "advanced": at most 700 characters, or "" when there is nothing more to say. What their family, friends, housemates and coworkers know beyond the basic text: their habits, temperament, ties, worries and daily life. Do not repeat the basic text. Leave out any secret that is kept from some of those people (for example a secret shared only by an inner circle), and never the outcome of events still to come: no deaths, betrayals revealed, battles won or quests completed.
Name them by name. Never mention the player, the Dragonborn's deeds, quests, followers, marriage, game mechanics, plugins or editor IDs. Do not invent family members, places or titles that the facts do not support.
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
$limit = isset($options['limit']) ? (int) $options['limit'] : PHP_INT_MAX;
// Reviewed corrections by topic, given to the model as a note (for example: no Thane has been named yet).
$notes = isset($options['notes']) ? json_decode((string) file_get_contents($options['notes']), true, 8, JSON_THROW_ON_ERROR) : [];

$done = [];
// Every articles-*.jsonl beside --out counts, so a run can be resharded or retried without writing a topic twice.
foreach (array_unique(array_merge(glob(dirname($options['out']) . '/articles-*.jsonl') ?: [], is_file($options['out']) ? [$options['out']] : [])) as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $row = json_decode($line, true);
        if (is_array($row) && !isset($row['error'])) {
            $done[$row['topic']] = true;
        }
    }
}
$out = fopen($options['out'], 'ab');
$written = 0;
foreach (file($options['candidates'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $index => $line) {
    $candidate = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
    if ($index % $shards !== $shard || isset($done[$candidate['topic']]) || ($only !== null && !isset($only[$candidate['topic']]))) {
        continue;
    }
    if ($written >= $limit) {
        break;
    }
    $facts = ['name' => $candidate['name'], 'tier' => $candidate['tier'], 'traveller' => (bool) ($candidate['traveller'] ?? false)] + $candidate['facts'];
    if ($candidate['stock_bio'] !== null) {
        $facts['biography_hints'] = $candidate['stock_bio'];
    }
    if (isset($notes[$candidate['topic']])) {
        $facts['review_note'] = $notes[$candidate['topic']];
    }
    if ($candidate['tier'] === 3) {
        $facts['note'] = 'A minor figure: keep "basic" to one sentence and "advanced" short or empty.';
    }
    $result = null;
    $error = null;
    for ($attempt = 1; $attempt <= 2 && $result === null; $attempt++) {
        try {
            $started = microtime(true);
            $response = $wrapper->fastRequest(new LLMRequest(
                messages: [
                    ['role' => 'system', 'content' => SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
                ],
                stream: false,
                jsonMode: true,
                readTimeout: 90.0,
                totalTimeout: 120.0,
                maxResponseBytes: 65536,
                // A reasoning model spends tokens thinking before it answers: keep that short, out of the reply, and leave room.
                options: ['max_tokens' => 6000, 'reasoning' => ['effort' => 'low', 'exclude' => true]],
                meta: ['omit_payload_logs' => true, 'purpose' => 'tooling.oghma-npc-articles'],
            ));
            $text = $wrapper->redactConnectorTestText(str_replace("\0", '', $response->content));
            $error = is_string($text) ? check($text, $candidate) : 'unreadable reply';
            if ($error === null) {
                $decoded = decodeReply($text);
                $result = [
                    'topic' => $candidate['topic'],
                    'basic' => trim($decoded['basic']),
                    'advanced' => trim($decoded['advanced']),
                    'model' => $connector->getModel(),
                    'seconds' => round(microtime(true) - $started, 1),
                    // What the provider reported for this call, when it reports it (OpenRouter does): tokens and cost.
                    'usage' => array_intersect_key((array) ($response->envelope['usage'] ?? []), array_flip(['prompt_tokens', 'completion_tokens', 'cost'])),
                ];
            }
        } catch (Throwable $exception) {
            $error = get_class($exception) . ': ' . substr($exception->getMessage(), 0, 200);
        }
    }
    fwrite($out, json_encode($result ?? ['topic' => $candidate['topic'], 'error' => $error], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    fflush($out);
    $written++;
    fwrite(STDERR, ($result === null ? 'FAIL ' : 'ok   ') . $candidate['topic'] . ($result === null ? " ({$error})" : '') . "\n");
}
fclose($out);

/**
 * Returns the reply as {basic, advanced}, accepting a fenced JSON block.
 *
 * @return array{basic: string, advanced: string}|null
 */
function decodeReply(string $text): ?array
{
    $text = trim($text);
    if (preg_match('/\{.*\}/s', $text, $match) === 1) {
        $text = $match[0];
    }
    $decoded = json_decode($text, true);
    if (!is_array($decoded) || !is_string($decoded['basic'] ?? null) || !is_string($decoded['advanced'] ?? null)) {
        return null;
    }

    return ['basic' => $decoded['basic'], 'advanced' => $decoded['advanced']];
}

/**
 * Returns why a reply cannot be used, or null when it can.
 *
 * @param array<string, mixed> $candidate
 */
function check(string $text, array $candidate): ?string
{
    $reply = decodeReply($text);
    if ($reply === null) {
        return 'not a {basic, advanced} JSON object';
    }
    $basic = trim($reply['basic']);
    $advanced = trim($reply['advanced']);
    if ($basic === '' || mb_strlen($basic) > BASIC_MAX || mb_strlen($advanced) > ADVANCED_MAX) {
        return 'length out of bounds';
    }
    $names = array_merge([$candidate['name']], $candidate['aliases'], [explode(' ', $candidate['name'])[0]]);
    $named = false;
    foreach ($names as $name) {
        $named = $named || mb_stripos($basic, $name) !== false;
    }
    if (!$named) {
        return 'basic text does not name the person';
    }
    // Only out-of-world words: "followers of Talos", "a quest for glory" and "married" are ordinary in-world text.
    if (preg_match('/\b(the player|player character|NPCs?|\w+\.es[mpl]|editor ?ids?|plugins?|radiant quests?|game mechanics?|quest ?markers?)\b/i', $basic . ' ' . $advanced) === 1) {
        return 'mentions game mechanics';
    }

    return null;
}
