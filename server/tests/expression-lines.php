<?php

/**
 * Makes one NPC say a series of test lines, each with a different mood and strength, to check the face in game.
 *
 * Run from the project directory while Apache, notify-server and the game (with a save loaded and the NPC
 * near the player) are running:
 *
 *   php tests/expression-lines.php <npc> [--only=happy,sarcastic] [--gap=1.5] [--voice] [--dry-run]
 *
 * <npc> is a character_id or an NPC name. The NPC is looked up in the game (actor.inventory.get through
 * notify-server's /rpc), which gives its runtime FormID; an NPC that is not loaded is refused.
 *
 * Each line is sent as an ordinary npc_reply dialogue.result, with speech.mood, speech.emotion_intensity and
 * the speech.expression the server resolves (SpeechExpression), so the plugin shows it as it shows a real
 * reply: game expression at its strength and released when the line ends, or sent to DCMF with DCMF Emotions
 * on. The lines are never stored as dialogue events: no memory, history or relationship sees them, and the
 * plugin's spoken report for them is answered 404.
 *
 *   --only=     comma-separated moods to send, from the list printed by --dry-run
 *   --gap=      seconds of silence between two lines (default 1.5)
 *   --voice     voices each line with the NPC's own TTS voice (lip sync); otherwise text only
 *   --dry-run   prints the lines and their resolved expressions without calling the game
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\CharacterManager\SpeechExpression;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\MessageHandler\Notification\HttpMessageNotifier;
use Chim\Managers\PluginManager\HostTtsService;
use Chim\Managers\ReferenceResolver\RuntimeId;

require __DIR__ . '/../vendor/autoload.php';

// Mood, emotion_intensity and the line. Each line says what the face should do, so it can be judged by eye.
const LINES = [
    ['neutral', 'medium', 'Neutral. My face should be at rest now.'],
    ['happy', 'weak', 'Happy, weak. Only a small smile.'],
    ['happy', 'strong', 'Happy, strong. This should be a broad smile!'],
    ['sad', 'medium', 'Sad, medium. I should look downcast.'],
    ['sad', 'strong', 'Sad, strong. This should look like real grief.'],
    ['angry', 'weak', 'Angry, weak. Just a slight frown.'],
    ['angry', 'strong', 'Angry, strong. I should look furious!'],
    ['fearful', 'strong', 'Afraid, strong. I should look terrified.'],
    ['surprised', 'strong', 'Surprised, strong. My brows should shoot up!'],
    ['puzzled', 'medium', 'Puzzled, medium. I should look confused.'],
    ['disgusted', 'strong', 'Disgusted, strong. That should look revolting.'],
    ['sarcastic', 'strong', 'Sarcastic. Capped to a faint smirk, even though I asked for strong.'],
    ['smug', 'strong', 'Smug. A medium smile at most.'],
    ['worried', 'medium', 'Worried. This should read as fear.'],
    ['slightly annoyed', '', 'Slightly annoyed. A weak anger, taken from the word slightly.'],
    ['content', 'weak', 'Content, weak. A gentle smile.'],
    ['suspicious', '0.8', 'Suspicious, zero point eight. Puzzled, quite strong.'],
    ['CombatShout', '', 'Combat shout. The game expression name passes through.'],
    ['purple', 'strong', 'Purple. An unknown mood, so my face should not change.'],
];
// Rough reading speed for a line without audio, and the shortest time a line is given.
const WORDS_PER_SECOND = 2.5;
const MIN_LINE_SECONDS = 2.5;

// getopt() stops at the first positional argument, so the options are read by hand.
$options = [];
$npcArgument = null;
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $argument, $match) === 1) {
        $options[$match[1]] = $match[2] ?? true;
    } elseif ($npcArgument === null) {
        $npcArgument = $argument;
    }
}
$dryRun = isset($options['dry-run']);
$gap = isset($options['gap']) ? max(0.0, (float) $options['gap']) : 1.5;
$lines = selectLines(is_string($options['only'] ?? null) ? $options['only'] : null);
if (($npcArgument === null && !$dryRun) || $lines === []) {
    fwrite(STDERR, "Usage: php tests/expression-lines.php <character_id|name> [--only=happy,sarcastic] [--gap=1.5] [--voice] [--dry-run]\n");
    exit(2);
}

if ($dryRun) {
    foreach ($lines as [$mood, $intensity, $text]) {
        printLine($mood, $intensity, SpeechExpression::resolve($mood, $intensity), $text);
    }
    exit(0);
}

Database::boot();
$npc = findNpc($npcArgument);
if ($npc === null || $npc->getCharacterId() === null) {
    fwrite(STDERR, "NPC not found: {$npcArgument}\n");
    exit(1);
}
$characterId = (int) $npc->getCharacterId();
$session = Playthrough::findActiveSession();
if ($session === null) {
    fwrite(STDERR, "No game is loaded: load a save first.\n");
    exit(1);
}
try {
    $rid = (string) (Npc::fetchInventoryFromGame($characterId)['actor']['rid'] ?? '');
} catch (GameRpcException|InvalidArgumentException $exception) {
    fwrite(STDERR, 'The game cannot find the NPC (' . get_class($exception) . '): ' . $exception->getMessage() . "\n");
    exit(1);
}
if (RuntimeId::tryParse($rid) === null) {
    fwrite(STDERR, "The game gave no usable FormID for the NPC: '{$rid}'.\n");
    exit(1);
}
echo "NPC #{$characterId} {$npc->getCanonicalName()} ({$rid}), session {$session['session_id']}\n";

$config = require __DIR__ . '/../config/config.inc.php';
$handler = new MessageHandler(HttpMessageNotifier::fromConfig($config));
$tts = isset($options['voice']) ? new HostTtsService('expression-test', static function (): never {
    throw new LogicException('The expression test only voices lines.');
}) : null;

foreach ($lines as $index => [$mood, $intensity, $text]) {
    $expression = SpeechExpression::resolve($mood, $intensity);
    $audio = $tts?->synthesize($characterId, $text);
    $request = $handler->createRequest('expression-test');
    $message = $handler->enqueue($request, 'dialogue');
    $handler->complete($message->id, [
        'type' => 'dialogue.result',
        'origin_request_id' => $request->requestId,
        'chain_id' => uuid(),
        'session_id' => $session['session_id'],
        'result' => [
            'kind' => 'npc_reply',
            'speaker_rid' => $rid,
            'speaker_character_id' => $characterId,
            'segment' => ['index' => 0, 'count' => 1],
            'speech' => [
                'text' => $text,
                'subtitle' => $text,
                'audio_file' => $audio['file'] ?? '',
                'mood' => $mood,
                'emotion_intensity' => $intensity,
                'expression' => $expression,
                'lang' => 'en',
                'gesture' => '',
                'listener_rid' => RuntimeId::PLAYER,
            ],
            'audio' => $audio === null ? null : ['path' => $audio['path'], 'bytes' => $audio['bytes'], 'from_cache' => false],
        ],
    ]);
    printf('%2d/%d ', $index + 1, count($lines));
    printLine($mood, $intensity, $expression, $text);
    // The next line waits until this one is likely over, so each face is seen on its own.
    $seconds = max(MIN_LINE_SECONDS, str_word_count($text) / WORDS_PER_SECOND) + $gap;
    usleep((int) round($seconds * 1_000_000));
}
echo "Done. Check the plugin log for speech_line_ended and the faces in game.\n";

/**
 * Returns the test lines, or only those whose mood is in a comma-separated list.
 *
 * @return list<array{0: string, 1: string, 2: string}>
 */
function selectLines(?string $only): array
{
    if ($only === null) {
        return LINES;
    }
    $wanted = array_map(static fn (string $mood): string => strtolower(trim($mood)), explode(',', $only));

    return array_values(array_filter(LINES, static fn (array $line): bool => in_array(strtolower($line[0]), $wanted, true)));
}

/**
 * Prints one line with the expression the server resolved for it.
 *
 * @param array{name: string, emotion: string, intensity: float, strength: float, clear_on_end: bool}|null $expression
 */
function printLine(string $mood, string $intensity, ?array $expression, string $text): void
{
    $resolved = $expression === null
        ? 'no expression (face unchanged)'
        : sprintf('%s (%s) intensity %.2f strength %.2f%s', $expression['name'], $expression['emotion'], $expression['intensity'],
            $expression['strength'], $expression['clear_on_end'] ? ', released at the end' : '');
    printf("%-18s %-7s -> %s\n      \"%s\"\n", $mood, $intensity === '' ? '-' : $intensity, $resolved, $text);
}

/**
 * Finds an NPC by character_id or, case-insensitively, by name.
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

/**
 * Returns a new random UUID for the line's chain.
 */
function uuid(): string
{
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}
