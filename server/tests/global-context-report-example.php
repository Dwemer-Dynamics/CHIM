<?php

/**
 * Checks that game events are being captured, by asking a real LLM to report what happened.
 *
 * It reads the newest events of the active playthrough, for every NPC and with
 * no scoring, because a dialogue context would hide what its selection drops.
 * It prints them with a list of problems found in the data, sends the same
 * timeline to the LLM, and prints the report. The only write is the usual
 * entry in core_llm_request_log; with --no-llm nothing is written or sent.
 *
 * Run from the project directory:
 *
 *   php tests/global-context-report-example.php [--limit=100] [--connector=1] [--no-llm]
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\NarrativeText;

require __DIR__ . '/../vendor/autoload.php';

const DEFAULT_EVENT_LIMIT = 100;
const DEFAULT_CONNECTOR_ID = 1;
// Connectors are tuned for short dialogue lines, far too little for a report.
const REPORT_MAX_TOKENS = 2000;
const READ_TIMEOUT_SECONDS = 120.0;
const TOTAL_TIMEOUT_SECONDS = 300.0;
// gamets is GameDaysPassed times this value (see managers/ContextManager/README.md).
const GAMETS_PER_DAY = 10000000;
const SPOKEN_TYPES = ['dialogue', 'ambient_dialogue', 'menu_dialogue'];
// Shown instead of a name; written so that no real NPC name can start the same way.
const UNRESOLVED_LABEL = 'UNRESOLVED rid ';
const UNKNOWN_LABEL = 'UNKNOWN character_id ';

$options = getopt('', ['limit:', 'connector:', 'no-llm']);
$limit = (int) ($options['limit'] ?? DEFAULT_EVENT_LIMIT);
$connectorId = (int) ($options['connector'] ?? DEFAULT_CONNECTOR_ID);
if ($limit < 1 || $connectorId < 1) {
    fwrite(STDERR, "Usage: php tests/global-context-report-example.php [--limit=100] [--connector=1] [--no-llm]\n");
    exit(2);
}

Database::boot();

$playthroughId = Playthrough::findActiveId();
if ($playthroughId === null) {
    fwrite(STDERR, "There is no active playthrough.\n");
    exit(1);
}

// Recalled memories are written by the server for one NPC; they are not something that happened in the game.
$sceneTypes = array_values(array_map(
    static fn (ContextEventType $type): string => $type->value,
    array_filter(ContextEventType::cases(), static fn (ContextEventType $type): bool => $type !== ContextEventType::MemoryRecall)
));
$events = array_reverse(ContextEvent::findHappened($playthroughId, PHP_INT_MAX, PHP_INT_MAX, null, $limit, $sceneTypes));
if ($events === []) {
    fwrite(STDERR, "The active playthrough has no events yet.\n");
    exit(1);
}

$timeline = array_map('describeEvent', $events);

echo "Playthrough: {$playthroughId}\n";
echo 'Timeline: the newest ' . count($events) . " events (limit {$limit}), oldest first\n\n";

echo "=== Events stored for this playthrough ===\n";
foreach (countStoredEvents($playthroughId) as $row) {
    printf("%-18s %-10s %d\n", $row['event_type'], $row['dialogue_status'] ?? '-', $row['total']);
}

echo "\n=== Timeline ===\n";
echo implode("\n", $timeline) . "\n";

echo "\n=== Problems found in the data ===\n";
$problems = findCaptureProblems($events);
echo $problems === [] ? "None.\n" : implode("\n", $problems) . "\n";

echo "\n=== Characters seen ===\n";
echo implode(', ', charactersSeen($events)) . "\n";

if (isset($options['no-llm'])) {
    exit(0);
}

echo "\n=== LLM report (connector #{$connectorId}) ===\n";
try {
    $response = LLMWrapper::fromConnectorId($connectorId)->fastRequest(new LLMRequest(
        messages: buildReportMessages($timeline),
        stream: false,
        readTimeout: READ_TIMEOUT_SECONDS,
        totalTimeout: TOTAL_TIMEOUT_SECONDS,
        options: ['max_tokens' => REPORT_MAX_TOKENS],
        meta: ['purpose' => 'global_context_report'],
    ));
} catch (DriverException $exception) {
    fwrite(STDERR, 'The LLM request failed: ' . $exception->getMessage() . "\n");
    exit(1);
}

echo $response->content . "\n\n";
echo 'finish: ' . ($response->getFinishReason() ?? '-') . '   tokens: ' . ($response->getUsage()['total_tokens'] ?? '-') . "\n";

/**
 * Returns how many events the playthrough has, by type and dialogue status, including lines the timeline leaves out.
 *
 * @return array<int, array<string, mixed>>
 */
function countStoredEvents(string $playthroughId): array
{
    return Database::getEntityManager()->getConnection()->fetchAllAssociative(
        'SELECT event_type, dialogue_status, COUNT(*) AS total FROM core_context_event '
        . 'WHERE playthrough_id = :playthrough GROUP BY event_type, dialogue_status ORDER BY total DESC',
        ['playthrough' => $playthroughId]
    );
}

/**
 * Writes one event as one line, with the id so that a report can point back to the stored row.
 */
function describeEvent(ContextEvent $event): string
{
    // Sorted by whole days and the rest of the day, which is what a reader can compare.
    $days = intdiv($event->getGamets(), GAMETS_PER_DAY);
    $minutes = (int) floor(($event->getGamets() % GAMETS_PER_DAY) / GAMETS_PER_DAY * 1440);
    $prefix = sprintf('#%d day %d %02d:%02d [%s] ', $event->getId(), $days, intdiv($minutes, 60), $minutes % 60, $event->getEventType());
    $text = eventText($event);
    if ($text === '') {
        $text = '(no text) payload: ' . json_encode($event->getPayload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    if (in_array($event->getEventType(), SPOKEN_TYPES, true)) {
        return $prefix . (roleName($event, 'speaker') ?? '(unknown speaker)')
            . ' -> ' . (roleName($event, 'listener') ?? '(no listener)') . ': ' . $text;
    }

    $present = array_map('characterLabelWithRole', $event->getCharactersPresent());
    $party = array_map('characterLabel', $event->getParty());

    return $prefix . $text
        . ($present === [] ? '' : ' {present: ' . implode(', ', $present) . '}')
        . ($party === [] ? '' : ' {party: ' . implode(', ', $party) . '}');
}

/**
 * Returns the event's narrative text, or an empty string when it has none.
 */
function eventText(ContextEvent $event): string
{
    $text = $event->getPayload()['text'] ?? '';

    return is_string($text) ? trim($text) : '';
}

/**
 * Returns the name of the character with this role in the event, preferring the name the game sent.
 */
function roleName(ContextEvent $event, string $role): ?string
{
    $payloadName = $event->getPayload()[$role . '_name'] ?? null;
    if (is_string($payloadName) && $payloadName !== '') {
        return $payloadName;
    }
    foreach ($event->getCharactersPresent() as $entry) {
        if (($entry['role'] ?? null) === $role) {
            return characterLabel($entry);
        }
    }

    return null;
}

/**
 * Returns a character's name followed by its role in the event.
 *
 * @param array<string, mixed> $entry
 */
function characterLabelWithRole(array $entry): string
{
    return characterLabel($entry) . ' (' . ($entry['role'] ?? 'no role') . ')';
}

/**
 * Returns a character's name, or a marker that shows why the name could not be found.
 *
 * @param array<string, mixed> $entry
 */
function characterLabel(array $entry): string
{
    // The same characters appear in many events, so each name is read once.
    static $names = [];

    if (isset($entry['player'])) {
        return NarrativeText::PLAYER_NAME;
    }
    $characterId = $entry['character_id'] ?? null;
    if (!is_int($characterId)) {
        return UNRESOLVED_LABEL . ($entry['rid'] ?? 'without rid');
    }
    $names[$characterId] ??= Npc::findByCharacterId($characterId)?->getCanonicalName() ?? UNKNOWN_LABEL . $characterId;

    return $names[$characterId];
}

/**
 * Looks for events that were stored incomplete or more than once.
 *
 * Every line names the event ids, so each one can be looked up in core_context_event.
 *
 * @param array<int, ContextEvent> $events
 * @return array<int, string>
 */
function findCaptureProblems(array $events): array
{
    $problems = [];
    $seen = [];
    foreach ($events as $event) {
        $id = $event->getId();
        $type = $event->getEventType();
        if (eventText($event) === '') {
            $problems[] = "#{$id} {$type}: has no payload.text.";
        }
        if (in_array($type, SPOKEN_TYPES, true) && roleName($event, 'speaker') === null) {
            $problems[] = "#{$id} {$type}: has no speaker.";
        }
        if ($type === 'npc.action' && roleName($event, 'actor') === null) {
            $problems[] = "#{$id} {$type}: has no actor.";
        }
        $unresolved = $event->getContextMetadata()['unresolved_references'] ?? [];
        if ($unresolved !== []) {
            $problems[] = "#{$id} {$type}: has unresolved references: " . json_encode($unresolved, JSON_UNESCAPED_SLASHES);
        }
        foreach ([...$event->getCharactersPresent(), ...$event->getParty()] as $entry) {
            $label = characterLabel($entry);
            if (str_starts_with($label, UNRESOLVED_LABEL) || str_starts_with($label, UNKNOWN_LABEL)) {
                $problems[] = "#{$id} {$type}: {$label}.";
            }
        }
        // The game writes the actor's current name in the text, so another name means the reference points elsewhere.
        $actor = $type === 'npc.action' ? roleName($event, 'actor') : null;
        if ($actor !== null && eventText($event) !== '' && !str_contains(eventText($event), $actor)) {
            $problems[] = "#{$id} {$type}: the actor is stored as {$actor} but the text says: " . eventText($event);
        }
        // The same line at the same game moment means the event arrived or was stored twice.
        $key = implode('|', [$type, $event->getGamets(), roleName($event, 'speaker'), eventText($event)]);
        if (isset($seen[$key])) {
            $problems[] = "#{$id} {$type}: repeats #{$seen[$key]} at the same game time.";
        }
        $seen[$key] ??= $id;
    }

    return $problems;
}

/**
 * Returns every character named in the events, most frequent first, with how many events each is in.
 *
 * @param array<int, ContextEvent> $events
 * @return array<int, string>
 */
function charactersSeen(array $events): array
{
    $counts = [];
    foreach ($events as $event) {
        $names = array_map('characterLabel', [...$event->getCharactersPresent(), ...$event->getParty()]);
        foreach (array_unique($names) as $name) {
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
    }
    arsort($counts);

    return array_map(static fn (string $name, int $count): string => "{$name} ({$count})", array_keys($counts), $counts);
}

/**
 * Builds the request asking for a report of the timeline and of anything that looks wrongly captured.
 *
 * @param array<int, string> $timeline
 * @return array<int, array{role: string, content: string}>
 */
function buildReportMessages(array $timeline): array
{
    $instructions = <<<'TEXT'
        You check an event log captured automatically from a game of The Elder Scrolls V: Skyrim.
        Each line is: #event_id, in-game day and time, [event type], then what happened.
        The types are dialogue (AI NPC speech), menu_dialogue (the game's dialogue menu), ambient_dialogue
        (background speech), location, npc.action, player.action and book.read. {present: ...} lists the
        characters involved with their roles, {party: ...} the player's followers.

        Use only the log. Never add events, motives or names it does not contain.
        Write three sections:
        1. What happened: the story in order, grouped by place, citing event ids.
        2. Who: each character and what they did.
        3. Capture problems: events that look missing given the others (for example an arrival, a fight or
           a reply that has no matching event), lines that are duplicated, garbled, out of order or
           contradictory, and unnamed characters. Cite event ids. Say so if you find none.
        TEXT;

    return [
        ['role' => 'system', 'content' => $instructions],
        ['role' => 'user', 'content' => "Event log, oldest first:\n" . implode("\n", $timeline)],
    ];
}
