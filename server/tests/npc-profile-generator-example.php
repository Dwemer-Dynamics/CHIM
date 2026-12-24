<?php

/**
 * Writes an NPC's profile with a real LLM, from its name and a short description, and stores it in the database.
 *
 * The LLM writes the personality, the background and a speech style with
 * catchphrases. The speech style is built around a manner of speaking this
 * script picks at random, because models asked to choose keep choosing the
 * same few. The given description is stored as the short description.
 *
 * An NPC whose name matches, ignoring case, is updated: only those four texts
 * change. With no match a new NPC is created. Such an NPC has no link to an
 * actor in the game, and the game finds NPCs by actor reference and never by
 * name, so an actor registered later gets an NPC of its own. A name several
 * NPCs share needs --character-id, and a locked profile is refused.
 * With --dry-run the profile is printed and the NPC is left as it is.
 *
 * Run from the project directory:
 *
 *   php tests/npc-profile-generator-example.php "<name>" "<short description>" [--connector=1] [--character-id=N] [--speech-general-style=1|2|3] [--speech-terms="<terms>"] [--dry-run]
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMResponse;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Response\FieldDefinition;
use Chim\Drivers\Llm\ResponseParser;
use Doctrine\ORM\EntityManager;

require __DIR__ . '/../vendor/autoload.php';

const USAGE = "Usage: php tests/npc-profile-generator-example.php \"<name>\" \"<short description>\" [--connector=1] [--character-id=N] [--speech-general-style=1|2|3] [--speech-terms=\"<terms>\"] [--dry-run]\n";
const DEFAULT_CONNECTOR_ID = 1;
const DEFAULT_SPEECH_GENERAL_STYLE = 2;
// Connectors are tuned for short dialogue lines, far too little for a whole profile.
const PROFILE_MAX_TOKENS = 3000;
const READ_TIMEOUT_SECONDS = 120.0;
const TOTAL_TIMEOUT_SECONDS = 300.0;
const MIN_CATCHPHRASES = 3;
const MAX_CATCHPHRASES = 5;
const FILLER_WORDS_PER_CHARACTER = 2;
const SPEECH_FILLER_WORDS = [
    'eh...',
    'uhm...',
    'ah...',
    'um...',
    'hmm...',
    'well...',
    'like...',
    'er...',
    'mm...',
    'oh...',
    'so...',
    'you know...',
];
const CATCHPHRASE_CONTEXTS = [
    1 => 'anger',
    2 => 'surprise',
    3 => 'shyness or nervousness',
    4 => 'greeting or friendliness',
    5 => 'frustration or disappointment',
];
const SPEECH_MANNERS = [
    'clipped, soldierly sentences, as if every word cost a septim',
    'long-winded and rambling, forever wandering off into unrelated anecdotes',
    'grandiose and theatrical, speaking as though on a stage',
    'a merchant\'s patter, turning every subject into a bargain',
    'folksy farm proverbs, half of them invented on the spot',
    'dry, deadpan understatement, even about terrible things',
    'nervous and hesitant, full of false starts and second thoughts',
    'mock-scholarly, quoting books that may not exist',
    'cheerfully morbid, finding a joke in every death',
    'pious, invoking a particular god at every turn',
    'conspiratorial, always lowering the voice as if someone were listening',
    'blunt and rude, with insults that are almost affectionate',
    'seafaring slang, comparing everything to ships and weather',
    'gossipy, forever repeating what somebody said about somebody else',
    'superstitious, seeing omens in everything and warning others about them',
    'overly formal and courtly, even with beggars and goats',
    'talks about food constantly, using cooking as a metaphor for everything',
    'refers to themself by name now and then, with total self-assurance',
];


const SPEECH_GENERAL_STYLE = [
    1 => 'Use completely clean language: no profanity, vulgarity, or sexual terms.',
    2 => 'Use adult but generally SFW language. Mild profanity is allowed when natural, but prefer restrained language and avoid explicit vulgarity.',
    3 => 'Use realistic, harsh language appropriate to PEGI 18 and Skyrim lore. Profanity and vulgar slang are allowed when they fit the character and situation. If user-provided terms are supplied, incorporate them only where they fit naturally.',
];

/**
 * Describes and checks the reply. It is a named class, written before it is used, because tests/ is not autoloaded
 * and the request log stores the parser's class name, which an anonymous class cannot give it.
 */
final class NpcProfileResponseParser extends ResponseParser
{
    /**
     * Returns the fields the model must write, all of them required and not empty.
     *
     * @return array<string, FieldDefinition>
     */
    public function getFieldDefinitions(): array
    {
        $fields = [
            'personality' => FieldDefinition::requiredString('How the character thinks, feels and treats others.'),
            'background' => FieldDefinition::requiredString('Where the character comes from and what shaped them.'),
            'speech_style' => FieldDefinition::requiredString('How the character talks, without the catchphrases.'),
        ];
        // One field per catchphrase: a single text field came back with all of them on one line.
        foreach (range(1, MAX_CATCHPHRASES) as $number) {
            $description = 'A short, distinctive catchphrase expressing ' . CATCHPHRASE_CONTEXTS[$number] . '.';
            $fields["catchphrase_{$number}"] = $number <= MIN_CATCHPHRASES
                ? FieldDefinition::requiredString($description)
                : FieldDefinition::optionalString($description . ' Leave empty if no natural phrase fits.');
        }

        return $fields;
    }

    /**
     * Returns the schema name sent to providers.
     */
    public function getSchemaName(): string
    {
        return 'npc_profile';
    }
}

[$name, $description, $options] = readArguments(array_slice($argv, 1));
$connectorId = (int) ($options['connector'] ?? DEFAULT_CONNECTOR_ID);
if ($name === '' || $description === '' || $connectorId < 1) {
    fwrite(STDERR, USAGE);
    exit(2);
}
$speechGeneralStyleOption = $options['speech-general-style'] ?? (string) DEFAULT_SPEECH_GENERAL_STYLE;
if (!in_array($speechGeneralStyleOption, ['1', '2', '3'], true)) {
    fwrite(STDERR, "Invalid --speech-general-style value; choose 1, 2, or 3.\n" . USAGE);
    exit(2);
}
$speechGeneralStyle = (int) $speechGeneralStyleOption;

Database::boot();

// Checked before calling the LLM, so a request that cannot be stored costs nothing.
$characterId = findCharacterToUpdate($name, isset($options['character-id']) ? (int) $options['character-id'] : null);
$manner = SPEECH_MANNERS[array_rand(SPEECH_MANNERS)];
$fillerWords = array_map(
    static fn (int $index): string => SPEECH_FILLER_WORDS[$index],
    array_rand(SPEECH_FILLER_WORDS, FILLER_WORDS_PER_CHARACTER)
);
$generalStyle = SPEECH_GENERAL_STYLE[$speechGeneralStyle];

echo $characterId === null ? "No NPC is called \"{$name}\": a new one will be created.\n" : "Updating NPC #{$characterId} ({$name}).\n";
echo "General speech style ({$speechGeneralStyle}): {$generalStyle}\n";
echo "Speech manner picked at random: {$manner}\n\n";
echo 'Filler words picked at random: ' . implode(', ', $fillerWords) . "\n\n";

try {
    $speechTerms = trim($options['speech-terms'] ?? '');
    $profile = generateProfile($connectorId, $name, $description, $generalStyle, $manner, $fillerWords, $speechTerms);
} catch (DriverException $exception) {
    fwrite(STDERR, 'The LLM request failed: ' . $exception->getMessage() . "\n");
    exit(1);
}

foreach ($profile as $column => $text) {
    echo "=== {$column} ===\n{$text}\n\n";
}

if (isset($options['dry-run'])) {
    echo "Dry run: nothing was stored.\n";
    exit(0);
}

// A reply the request log cannot store closes the database session; the profile itself is still good.
$session = Database::getEntityManager();
if (!$session->isOpen()) {
    Database::bootWith(new EntityManager($session->getConnection(), $session->getConfiguration(), $session->getEventManager()));
}

try {
    $editor = EntityEditor::createDefault();
    $stored = $characterId === null
        ? $editor->create('npc', ['canonical_name' => $name] + $profile)
        : $editor->update('npc', [(string) $characterId], $profile);
} catch (EditError $exception) {
    fwrite(STDERR, 'The profile could not be stored: ' . $exception->getMessage() . "\n");
    exit(1);
}

echo ($characterId === null ? 'Created' : 'Updated') . " NPC #{$stored['character_id']} ({$stored['canonical_name']}).\n";

/**
 * Splits the command line into the name, the description and the options, wherever the options were written.
 *
 * @param list<string> $arguments
 * @return array{0: string, 1: string, 2: array<string, string>}
 */
function readArguments(array $arguments): array
{
    $options = [];
    $positional = [];
    foreach ($arguments as $argument) {
        if (preg_match('/^--(connector|character-id|speech-general-style|speech-terms|dry-run)(?:=(.*))?$/s', $argument, $match) === 1) {
            $options[$match[1]] = $match[2] ?? (in_array($match[1], ['speech-general-style', 'speech-terms'], true) ? '' : '1');
        } else {
            $positional[] = trim($argument);
        }
    }
    if (count($positional) !== 2) {
        fwrite(STDERR, USAGE);
        exit(2);
    }

    return [$positional[0], $positional[1], $options];
}

/**
 * Returns the character_id of the NPC to update, null when none has this name, and ends the script when it cannot be updated.
 *
 * Names do not identify NPCs, so several may share one; the script never guesses between them.
 */
function findCharacterToUpdate(string $name, ?int $requestedCharacterId): ?int
{
    $matches = Database::getEntityManager()->getConnection()->fetchAllAssociative(
        'SELECT n.character_id, n.lock_profile, '
        . '(SELECT COUNT(*) FROM core_npc_actor a WHERE a.character_id = n.character_id) AS actors '
        . 'FROM core_npc n WHERE lower(n.canonical_name) = lower(:name) ORDER BY n.character_id',
        ['name' => $name]
    );
    if ($requestedCharacterId !== null) {
        $matches = array_values(array_filter($matches, static fn (array $row): bool => (int) $row['character_id'] === $requestedCharacterId));
        if ($matches === []) {
            fwrite(STDERR, "NPC #{$requestedCharacterId} is not called \"{$name}\".\n");
            exit(1);
        }
    }
    if ($matches === []) {
        return null;
    }
    if (count($matches) > 1) {
        fwrite(STDERR, "Several NPCs are called \"{$name}\"; choose one with --character-id:\n");
        foreach ($matches as $row) {
            fwrite(STDERR, "  #{$row['character_id']} ({$row['actors']} actor links)\n");
        }
        exit(1);
    }
    if ((int) $matches[0]['lock_profile'] !== 0) {
        fwrite(STDERR, "NPC #{$matches[0]['character_id']} has a locked profile; it was not changed.\n");
        exit(1);
    }

    return (int) $matches[0]['character_id'];
}

/**
 * Asks the LLM for the profile and returns it as the core_npc columns to store.
 *
 * @return array{core: string, personality: string, npc_static_bio: string, speechstyle: string}
 * @throws DriverException When the request fails or the reply is not a usable profile.
 */
function generateProfile(
    int $connectorId,
    string $name,
    string $description,
    string $generalStyle,
    string $manner,
    array $fillerWords,
    string $speechTerms
): array
{
    $parser = new NpcProfileResponseParser();
    $response = LLMWrapper::fromConnectorId($connectorId)->fastRequest(new LLMRequest(
        messages: buildProfileMessages($name, $description, $generalStyle, $manner, $fillerWords, $speechTerms),
        stream: false,
        jsonMode: true,
        jsonSchema: $parser->getJsonSchema(),
        responseParser: $parser,
        readTimeout: READ_TIMEOUT_SECONDS,
        totalTimeout: TOTAL_TIMEOUT_SECONDS,
        options: ['max_tokens' => PROFILE_MAX_TOKENS],
        meta: ['purpose' => 'npc_profile_generator'],
    ));

    return [
        'core' => $description,
        'personality' => cleanGeneratedText($response->getField('personality')),
        'npc_static_bio' => cleanGeneratedText($response->getField('background')),
        'speechstyle' => buildSpeechStyle($response),
    ];
}

/**
 * Returns a reply field ready to store; some models emit NUL characters, which PostgreSQL text cannot hold.
 */
function cleanGeneratedText(mixed $text): string
{
    return trim(str_replace("\0", '', (string) $text));
}

/**
 * Returns the conversation that asks for the profile.
 *
 * @return list<array{role: string, content: string}>
 */
function buildProfileMessages(
    string $name,
    string $description,
    string $generalStyle,
    string $manner,
    array $fillerWords,
    string $speechTerms
): array
{
    $system = 'You write character sheets for NPCs in a Skyrim roleplay game. Keep to The Elder Scrolls lore, and do not '
        . "invent famous deeds or ties to major characters unless the description gives them.\n"
        . "Write in English, and in the third person except for the catchphrases. Reply with a JSON object with these fields:\n"
        . "- personality: 3 to 5 sentences on temperament, values and how the character treats others, with at least one real flaw.\n"
        . "- background: 4 to 6 sentences on origin, trade and the events that shaped the character.\n"
        . "- speech_style: 2 to 4 sentences of concrete instructions on vocabulary, rhythm and verbal habits, built on the manner given. "
        . "It must explicitly name every filler word the character uses, as listed in the user message.\n"
        . '- catchphrase_1 to catchphrase_' . MAX_CATCHPHRASES . ': short, distinctive phrases the character says out loud. '
        . 'Each phrase must match the emotion or situation specified for its field, sound natural for this character, and fit '
        . 'both the general speech style and manner. Avoid generic fantasy lines.';
    $user = "Name: {$name}\nDescription: {$description}\nGeneral speech style: {$generalStyle}\n"
        . "Manner of speaking: {$manner}\nFiller words this character uses: " . implode(', ', array_map(
            static fn (string $word): string => "\"{$word}\"",
            $fillerWords
        )) . ". Work them into the speech style as occasional verbal habits, not into every sentence.";
    if ($speechTerms !== '') {
        $user .= "\nUser-provided speech terms (use only if allowed by the general speech style): {$speechTerms}";
    }

    return [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => $user],
    ];
}

/**
 * Joins the speech style and the catchphrases the reply filled in into the one text the prompt reads.
 */
function buildSpeechStyle(LLMResponse $response): string
{
    $list = [];
    foreach (range(1, MAX_CATCHPHRASES) as $number) {
        $phrase = preg_replace('/^[\s"“”]+|[\s"“”]+$/u', '', cleanGeneratedText($response->getField("catchphrase_{$number}")));
        if ($phrase !== '') {
            $context = ucfirst(CATCHPHRASE_CONTEXTS[$number]);
            $list[] = "- {$context}: \"{$phrase}\"";
        }
    }

    return cleanGeneratedText($response->getField('speech_style'))
        . "\n\nCatchphrases by emotion or situation, used where they fit:\n" . implode("\n", $list);
}
