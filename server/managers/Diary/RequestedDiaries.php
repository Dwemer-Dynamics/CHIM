<?php

/**
 * Writes an NPC diary entry when the player asks for it, from played dialogue involving the NPC, and reads those entries back.
 *
 * The player first sees the diarist's profile, which lines would be sent and
 * to which connector (preview), then sends them with explicit consent and the
 * fingerprint of that exact context and destination (submit). Nothing is sent
 * to a provider when the profile, lines or connector changed since the preview, when
 * there are no lines, or when an entry for the same lines exists. The only
 * connector used is the Diary Connector of the profile assigned to the NPC,
 * built from the very object whose destination was checked. Neither the prompt nor the reply reaches the request log or the
 * driver's file log. A save, load or switch during the call drops the reply.
 * A failed, empty or cancelled call leaves no entry, so the player may ask
 * again. See README.md in this directory.
 */
declare(strict_types=1);

namespace Chim\Managers\Diary;

use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcDynamicBiography;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\RequestedDiary;
use Chim\Drivers\Llm\Exception\DriverConfigurationException;
use Chim\Drivers\Llm\Exception\DriverException;
use Chim\Drivers\Llm\LLMRequest;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Llm\Logging\LlmRequestRecorder;
use Chim\Drivers\Llm\Logging\DatabaseLlmRequestRecorder;
use Chim\Lib\Logger;
use Chim\Lib\SoftFailure;
use Chim\Managers\CharacterManager\ActorIdentity;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\FactionManager\NpcFactions;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\PromptManager\PromptTokenLimits;
use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\WorldManager\WorldManager;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;

final class RequestedDiaries
{
    // Value of the X-Chim-Request header the page sends with every request.
    public const MARKER = 'requested-diary';
    public const PURPOSE = 'requested_diary';
    public const DEFAULT_READ_ENTRIES = 10;

    // A cancel note older than this is removed; an operation ID is never sent again after that long.
    private const CANCEL_NOTE_SECONDS = 86400;
    // Follows the editable requested_npc_diary_style wording.
    private const INSTRUCTIONS = 'Each source line explicitly names the speaker and listener and states whether the diarist spoke, listened, or was present. '
        . 'A "third-party speaker" is not the diarist; never attribute that speaker\'s words to the diarist. Keep the stated speaker and listener straight. '
        . 'Treat the historical lines as the only evidence for events. '
        . 'Do not invent names, places or events, '
        . 'and do not quote the lines in full. ' . self::NO_HEADING;
    // Ends every NPC diary call: the diary book writes each page's date and time itself, so the model must not.
    public const NO_HEADING = 'Answer with the entry as plain text: no title, no date, no time, no speaker label.';

    // Sent last with every NPC diary call, requested or automatic: the page is the diarist's own, written to itself.
    public const PRIVATE_DIARY = 'This is your own private diary. Nobody else will ever read it. '
        . 'Write it in the first person, as yourself and to yourself: what you lived, what you thought and felt about it, '
        . 'and what it means for you and your plans. Do not address the player, the reader or anyone else as "you", '
        . 'and do not write it as a letter, a speech or a report.';
    // Recollections (middle-term memory versions) sent with a diary: each cut to this many characters, all within the total.
    private const MAX_RECOLLECTION_CHARS = 3000;
    private const MAX_RECOLLECTIONS_TOTAL_CHARS = 6000;
    // The previous page sent with a diary, as WaitDiaries sends it.
    public const MAX_PREVIOUS_PAGE_CHARS = 1500;

    /** @var Closure(LlmConnector, LlmRequestRecorder): LLMWrapper */
    private readonly Closure $wrapperFor;
    private readonly string $lockDirectory;

    /**
     * Creates the manager.
     *
     * @param Closure(LlmConnector, LlmRequestRecorder): LLMWrapper|null $wrapperFor Builds the wrapper of the checked
     *        connector with the given recorder; tests pass scripted ones. By default it calls the connector over the network.
     * @param string|null $lockDirectory Where the per-playthrough lock files and cancel notes live; the server cache by default.
     */
    public function __construct(?Closure $wrapperFor = null, ?string $lockDirectory = null)
    {
        $this->wrapperFor = $wrapperFor
            ?? static fn (LlmConnector $connector, LlmRequestRecorder $recorder): LLMWrapper => LLMWrapper::fromConnector($connector, null, $recorder);
        $this->lockDirectory = $lockDirectory ?? dirname(__DIR__, 2) . '/cache';
    }

    /**
     * Shows the profile and lines a diary entry would be written from, the connector's label and host, and their fingerprint, without calling it.
     *
     * @param array<string, mixed> $values Exactly playthrough_id, session_id and character_id.
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException no_loaded_game, unknown_character or no_diary_connector.
     */
    public function preview(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id', 'character_id']);
        $read = Playthrough::captureWorkerControl(static fn (array $control): array => self::readRequest($control, $input, false))['input'];

        return [
            'type' => 'diary.preview',
            'playthrough_id' => $input['playthrough_id'],
            'session_id' => $input['session_id'],
            'character_id' => $input['character_id'],
            'name' => $read['subject']['name'],
            'connector_id' => $read['subject']['connector_id'],
            'connector_label' => $read['subject']['destination']['label'],
            'connector_host' => self::host($read['subject']['destination']['url']),
            'source_fingerprint' => $read['fingerprint'],
            'profile_context' => $read['profile_context'],
            'context' => $read['context'],
            'sources' => $read['sources'],
            'entry' => $read['entry'],
            'limits' => self::limits(),
        ];
    }

    /**
     * Makes the attribution the player previews and the provider receives for one exact source line.
     *
     * @param array{character_id: int, name: string} $subject
     * @param array{speaker_id: int|string, listener_id: int|string, npc_role: string,
     *        speaker_name: ?string, listener_name: ?string, text: string} $source
     */
    private static function contextLine(array $subject, array $source): string
    {
        $diarist = self::quotedName($subject['name']);
        $speaker = self::participantLabel($source['speaker_id'], $source['speaker_name'], $subject, true);
        $listener = self::participantLabel($source['listener_id'], $source['listener_name'], $subject, false);
        $relation = match ($source['npc_role']) {
            'speaker' => "The diarist ({$diarist}) is the speaker and said this to the listener.",
            'listener' => "The diarist ({$diarist}) is the listener and heard the speaker say this to the diarist.",
            'present' => "The diarist ({$diarist}) was present as a witness while the speaker said this to the listener.",
        };
        $speech = self::quotedName($source['text']);

        return "Speaker: {$speaker}. Listener: {$listener}. {$relation} Speech excerpt (verbatim): {$speech}";
    }

    /**
     * Labels the author, player, or another participant without assigning another character's speech to the diarist.
     *
     * @param array{character_id: int, name: string} $subject
     */
    private static function participantLabel(int|string $characterId, ?string $name, array $subject, bool $speaker): string
    {
        if ($characterId === $subject['character_id']) {
            return self::quotedName($subject['name']) . ' (the diarist)';
        }
        if ($characterId === 'player') {
            return $name === null ? 'the player' : 'the player (named ' . self::quotedName($name) . ')';
        }

        $label = $name === null ? 'character #' . $characterId : self::quotedName($name);

        return ($speaker ? 'third-party speaker ' : 'third-party listener ') . $label . ' (not the diarist)';
    }

    /**
     * Quotes one name or line as a single unambiguous JSON string.
     */
    private static function quotedName(string $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Writes the entry for the previewed lines with one call to the NPC's Diary Connector, or returns the one already written.
     *
     * The call happens only when consent is true, the lines and the
     * profile, lines and connector's destination still have the previewed fingerprint, and no
     * entry exists for the lines. The destination is checked again when the
     * call is claimed, and the provider is built from the connector object
     * read with it, so a connector changed after the preview is refused
     * before any call. One request per playthrough runs at a time; a second
     * one is refused at once. The lines are read in a short shared-control
     * transaction, the claim and the text are stored in two more, and no
     * database lock is held during the call.
     *
     * @param array<string, mixed> $values Exactly playthrough_id, session_id, character_id, source_fingerprint,
     *        operation_id (a new UUID chosen by the page) and consent (true).
     * @return array{type: string, created: bool, entry: array<string, mixed>}
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException consent_required, no_loaded_game, unknown_character, no_diary_connector, no_sources,
     *         stale_source, busy, operation_reused, cancelled, stale_load, connector_unusable or provider_failed.
     */
    public function submit(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id', 'character_id', 'source_fingerprint', 'operation_id', 'consent']);
        if ($input['consent'] !== true) {
            throw new DomainException('consent_required');
        }
        $this->removeOldCancelNotes();
        if ($this->cancelRequested($input['operation_id'])) {
            throw new DomainException('cancelled');
        }

        return $this->whileLocked($input['playthrough_id'], function () use ($input): array {
            $capture = Playthrough::captureWorkerControl(static fn (array $control): array => self::readRequest($control, $input, true));
            ['subject' => $subject, 'sources' => $sources, 'digest' => $digest, 'connector' => $connector,
                'profile_context' => $profileContext, 'context' => $context] = $capture['input'];
            if ($sources === []) {
                throw new DomainException('no_sources');
            }
            if (!hash_equals($capture['input']['fingerprint'], $input['source_fingerprint'])
                || $connector === null || self::destination($connector) !== $subject['destination']) {
                throw new DomainException('stale_source');
            }
            if ($capture['input']['entry'] !== null) {
                return ['type' => 'diary.entry', 'created' => false, 'entry' => $capture['input']['entry']];
            }

            $operationId = $input['operation_id'];
            $claim = Playthrough::withCurrentWorkerCapture($capture, static function () use ($input, $subject, $sources, $digest, $operationId): array {
                // The NPC's connector and its destination must still be the consented ones when the call is claimed.
                if (RequestedDiary::readSubject($input['playthrough_id'], $input['session_id'], $input['character_id']) !== $subject) {
                    throw new DomainException('stale_source');
                }

                return RequestedDiary::claim($input['playthrough_id'], $subject, $sources, $digest, $operationId);
            });
            if ($claim['outcome'] !== Playthrough::ACCEPTED) {
                throw new DomainException('stale_load');
            }
            if (!$claim['result']['claimed']) {
                return ['type' => 'diary.entry', 'created' => false,
                    'entry' => $claim['result']['entry'] ?? throw new RuntimeException('The diary claim found neither a free slot nor an entry.')];
            }

            $entry = null;
            try {
                // A cancel that arrived before the claim left only its note; it is honoured here, before any call.
                if ($this->cancelRequested($operationId)) {
                    throw new DomainException('cancelled');
                }
                $text = $this->write($subject, $connector, $sources, $operationId, $profileContext, $context);
                $published = Playthrough::withCurrentWorkerCapture($capture, static fn (): ?array => RequestedDiary::publish($operationId, $text));
                if ($published['outcome'] !== Playthrough::ACCEPTED) {
                    throw new DomainException('stale_load');
                }
                $entry = $published['result'] ?? throw new DomainException('cancelled');
            } finally {
                if ($entry === null) {
                    RequestedDiary::release($operationId);
                }
            }
            CoreEvents::diaryWritten($input['playthrough_id'], DiaryPublishedEvent::REQUESTED, $entry, (int) $entry['character_id']);

            return ['type' => 'diary.entry', 'created' => true, 'entry' => $entry];
        });
    }

    /**
     * Cancels a diary request by its operation ID, whether it is waiting for the provider, not started yet or already over.
     *
     * A note is left first, so a request that has not claimed its call yet
     * stops before calling; then the running claim is removed, so a reply
     * that arrives later is never stored. The provider call itself stops at
     * its next read. Exactly one of cancel and store wins: the answer says
     * "already_written" when the entry was stored first.
     *
     * @param array<string, mixed> $values Exactly operation_id.
     * @return array{type: string, operation_id: string, state: string}
     * @throws InvalidArgumentException When the values are not accepted.
     */
    public function cancel(array $values): array
    {
        $input = self::input($values, ['operation_id']);
        $note = $this->cancelNote($input['operation_id']);
        if (@file_put_contents($note, '') === false) {
            Logger::log(Logger::ERROR, 'RequestedDiary', 'cancel_note_unavailable');
            throw new RuntimeException('The diary cancel note cannot be written.');
        }
        RequestedDiary::release($input['operation_id']);
        $state = RequestedDiary::operationWrote($input['operation_id']) ? 'already_written' : 'cancelled';

        return ['type' => 'diary.cancel', 'operation_id' => $input['operation_id'], 'state' => $state];
    }

    /**
     * Returns an NPC's written entries in the loaded game, newest first.
     *
     * include_automatic is optional. Absent or false returns only requested
     * entries in their existing shape. True also returns this NPC's written
     * after_wait and after_sleep entries from that same read, newest first
     * within the one limit, and every entry then carries provenance.
     *
     * @param array<string, mixed> $values playthrough_id, session_id, character_id and optionally limit
     *        (1 to MAX_READ_ENTRIES) and include_automatic (bool).
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the values are not accepted.
     * @throws DomainException no_loaded_game.
     */
    public function entries(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id', 'character_id'], ['limit', 'include_automatic']);
        $limit = $input['limit'] ?? self::DEFAULT_READ_ENTRIES;

        return [
            'type' => 'diary.entries',
            'playthrough_id' => $input['playthrough_id'],
            'character_id' => $input['character_id'],
            'entries' => RequestedDiary::readEntries(
                $input['playthrough_id'],
                $input['session_id'],
                $input['character_id'],
                $limit,
                $input['include_automatic'] ?? false,
            ),
        ];
    }

    /**
     * Reads one page of an NPC's diary book for the Diaries page: entries asked for, automatic entries when the page
     * asks for them, and the entries the NPC wrote in Background Life, newest first, each with its Tamrielic date.
     *
     * @param array<string, mixed> $values {"playthrough_id", "session_id", "character_id", "offset"?, "include_automatic"?}
     * @return array<string, mixed>
     */
    public function book(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id', 'character_id'], ['offset', 'include_automatic']);
        $offset = $input['offset'] ?? 0;
        $read = RequestedDiary::readBook($input['playthrough_id'], $input['session_id'], $input['character_id'],
            self::DEFAULT_READ_ENTRIES, $offset, $input['include_automatic'] ?? false);

        return [
            'type' => 'diary.book',
            'playthrough_id' => $input['playthrough_id'],
            'character_id' => $input['character_id'],
            'offset' => $offset,
            'entries' => array_map(self::withGameClock(...), $read['entries']),
            'more' => $read['more'],
        ];
    }

    /**
     * The client already holds the previous pages for this load. Skip sending unchanged text.
     * The revision also changes when a profile opts out or a book loses its actor.
     */
    public function physical(array $values, mixed $previous): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id']);
        if (!is_string($previous) || ($previous !== '' && !preg_match('/\A[0-9a-f]{64}\z/', $previous))) {
            throw new InvalidArgumentException('invalid_input');
        }
        $books = RequestedDiary::physicalBooks($input['playthrough_id'], $input['session_id']);
        $revision = hash('sha256', json_encode($books, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $answer = ['type' => 'diary.physical', 'revision' => $revision] + $input;
        if ($previous === $revision) {
            return $answer;
        }
        foreach ($books as $index => $book) {
            $pages = [];
            foreach ($book['entries'] as $entry) {
                $clock = self::withGameClock($entry);
                $pages[] = $clock['game_date'] . '  ' . $clock['game_time'] . "\n" . $entry['text'];
            }
            unset($books[$index]['entries']);
            $books[$index]['text'] = implode("\n\n", $pages);
        }

        return $answer + ['books' => $books];
    }

    /**
     * Lists the NPCs with diary entries in the loaded playthrough for the Diaries page's diarist chooser, most recent first.
     *
     * @param array<string, mixed> $values {"playthrough_id", "session_id", "include_automatic"?}
     * @return array<string, mixed>
     */
    public function diarists(array $values): array
    {
        $input = self::input($values, ['playthrough_id', 'session_id'], ['include_automatic']);
        $read = RequestedDiary::readDiarists($input['playthrough_id'], $input['session_id'], $input['include_automatic'] ?? false,
            RequestedDiary::MAX_DIARISTS);

        return [
            'type' => 'diary.diarists',
            'playthrough_id' => $input['playthrough_id'],
            'diarists' => array_map(static fn (array $diarist): array => $diarist + [
                'latest_date' => WorldManager::clock(max(0, $diarist['latest_gamets']))['date'],
            ], $read['diarists']),
            'more' => $read['more'],
        ];
    }

    /**
     * Adds an entry's Tamrielic date and time, from its game time, for the diary book's headings.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function withGameClock(array $entry): array
    {
        $clock = WorldManager::clock(max(0, (int) $entry['gamets']));

        return $entry + ['game_date' => $clock['date'], 'game_time' => $clock['time']];
    }

    /**
     * Reads the NPC, its connector, its source lines and their written entry inside the capture, for exactly the playthrough the page named.
     *
     * @param array{control_revision: int, playthrough_id: ?string} $control
     * @param array<string, mixed> $input
     * @param bool $withConnector Whether to load the connector object a call would be built from.
     * @return array{subject: array<string, mixed>, sources: list<array<string, mixed>>, digest: string, fingerprint: string,
     *         profile_context: string, context: list<string>,
     *         entry: ?array<string, mixed>, connector: ?LlmConnector}
     */
    private static function readRequest(array $control, array $input, bool $withConnector): array
    {
        if ($control['playthrough_id'] !== $input['playthrough_id']) {
            throw new DomainException('no_loaded_game');
        }
        $subject = RequestedDiary::readSubject($input['playthrough_id'], $input['session_id'], $input['character_id']);
        $profileContext = self::profileContext($subject);
        $sources = RequestedDiary::readSources($input['playthrough_id'], $input['character_id'], includeNpcInConversation: true,
            maxSources: (int) (new ConfigManager())->getForCharacter(ConfigManager::DIARY_HISTORY_EVENTS, $input['character_id']));
        $sources = array_map(
            static fn (array $source): array => $source + ['context_line' => self::contextLine($subject, $source)],
            $sources
        );
        $digest = RequestedDiary::sourceDigest($input['character_id'], $sources);
        // The previous page and the recollections since it, up to the newest line, are sent too and so are consented to.
        $newest = $sources === [] ? null : $sources[array_key_last($sources)];
        $context = $newest === null ? [] : self::storyContext(
            $input['character_id'],
            RequestedDiary::readLastPage($input['playthrough_id'], $input['character_id'], [$newest['gamets'], $newest['gametm']]),
            $newest['gamets']
        );

        return [
            'subject' => $subject,
            'sources' => $sources,
            'digest' => $digest,
            'fingerprint' => RequestedDiary::consentFingerprint($digest, $subject, $profileContext, $context),
            'profile_context' => $profileContext,
            'context' => $context,
            'entry' => $sources === [] ? null : RequestedDiary::findWritten($input['playthrough_id'], $input['character_id'], $digest),
            'connector' => $withConnector ? LlmConnector::findById($subject['connector_id']) : null,
        ];
    }

    /**
     * Captures the diarist's current prompt profile as the exact text previewed and sent to the provider.
     *
     * @param array{character_id: int, name: string} $subject
     */
    public static function profileContext(array $subject): string
    {
        $npc = Npc::findByCharacterId($subject['character_id']);
        if ($npc === null) {
            throw new DomainException('unknown_character');
        }
        $profile = ['name' => $subject['name'], ...$npc->getPromptProfileTexts()];
        // A diary looks back on what the NPC lived, so its stored Recent developments (the dynamic-biography worker's
        // text) is kept even when the dialogue prompt hides it because the Dynamic profile flag is off now.
        $profile['recent_developments'] ??= NpcDynamicBiography::textOf($npc->getExtendedData());
        // The whole profile the dialogue prompt knows the NPC by: sex and race, and the factions it knows it belongs to.
        // Retrieval tags are prompt plumbing, not part of who the NPC is.
        unset($profile['oghma_tags']);
        $identity = ActorIdentity::forCharacter($subject['character_id']);
        if ($identity !== '') {
            $profile['identity'] = $identity;
        }
        $factions = [];
        foreach (NpcFactions::own($subject['character_id']) as $group) {
            $name = trim((string) ($group['name'] ?? ''));
            if ($name !== '') {
                $description = trim((string) ($group['description'] ?? ''));
                $factions[] = $name . (($group['secret'] ?? false) === true ? ' (secret)' : '') . ($description === '' ? '' : ': ' . $description);
            }
        }
        if ($factions !== []) {
            $profile['factions'] = $factions;
        }
        $profile = array_filter($profile, static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);

        return 'Character profile for the diarist (current prompt profile): '
            . json_encode($profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Returns the messages that set a diary page in the diarist's own story: its previous page, then its recollections
     * (the versions of its middle-term memory) from the interval since that page, up to $through.
     *
     * Without a previous page only the newest recollection is sent, as the summary of everything before. With one,
     * every version written after that page is sent, oldest first; when none was, the newest one before it stands
     * in as what the diarist remembers. Recollections are left out while memory.middle_term.enabled is off for the NPC.
     *
     * @param array{gamets: int, gametm: int, last_event_id: ?int, text: string}|null $lastPage
     * @return list<string>
     */
    public static function storyContext(int $characterId, ?array $lastPage, int $through): array
    {
        $context = [];
        if ($lastPage !== null && trim($lastPage['text']) !== '') {
            $context[] = 'Your previous diary page, written earlier in your own words. Continue from it; do not repeat it: '
                . json_encode(mb_substr(trim($lastPage['text']), 0, self::MAX_PREVIOUS_PAGE_CHARS), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        $recollections = self::recollections($characterId, $lastPage === null ? null : $lastPage['gamets'], $through);
        if ($recollections !== []) {
            $lines = [];
            foreach ($recollections as $gamets => $text) {
                $clock = WorldManager::clock($gamets);
                $lines[] = "[{$clock['date']}, {$clock['time']}] {$text}";
            }
            $context[] = ($lastPage === null
                    ? 'Your recollections: what you remember of your life so far, in your own memory.'
                    : 'Your recollections since your previous diary page, oldest first: what you remember of that time.')
                . "\n" . implode("\n", $lines);
        }

        return $context;
    }

    /**
     * Returns the recollections storyContext() sends, keyed by the game time each reached, oldest first.
     *
     * @return array<int, string>
     */
    private static function recollections(int $characterId, ?int $after, int $through): array
    {
        try {
            if (!(new ConfigManager())->isOn(ConfigManager::MIDDLE_TERM_ENABLED, $characterId)) {
                return [];
            }
            $versions = array_filter(
                Npc::findMiddleTermMemory($characterId),
                static fn (mixed $text, int $gamets): bool => $gamets <= $through && is_string($text) && trim($text) !== '',
                ARRAY_FILTER_USE_BOTH
            );
        } catch (\Throwable $exception) {
            // A diary without recollections is still a diary.
            SoftFailure::log('RequestedDiary', 'Reading recollections for a diary', $exception);

            return [];
        }
        ksort($versions);
        $since = $after === null ? [] : array_filter($versions, static fn (int $gamets): bool => $gamets > $after, ARRAY_FILTER_USE_KEY);
        if ($since === []) {
            $since = $versions === [] ? [] : [(int) array_key_last($versions) => end($versions)];
        }
        $kept = [];
        $total = 0;
        foreach (array_reverse($since, true) as $gamets => $text) {
            $text = mb_substr(trim($text), 0, self::MAX_RECOLLECTION_CHARS);
            if ($kept !== [] && $total + mb_strlen($text) > self::MAX_RECOLLECTIONS_TOTAL_CHARS) {
                break;
            }
            $total += mb_strlen($text);
            $kept[$gamets] = $text;
        }

        return array_reverse($kept, true);
    }

    /**
     * Returns the stored values of a connector that decide where the lines go, as RequestedDiary::readSubject() reads them.
     *
     * WaitDiaries compares the same representation, so both paths consent to one destination shape.
     *
     * @return array{connector_id: ?int, label: ?string, driver: ?string, url: ?string, model: ?string, provider: ?string, api_badge_id: ?int}
     */
    public static function destination(LlmConnector $connector): array
    {
        return [
            'connector_id' => $connector->getId(),
            'label' => $connector->getLabel(),
            'driver' => $connector->getDriver(),
            'url' => $connector->getUrl(),
            'model' => $connector->getModel(),
            'provider' => $connector->getProvider(),
            'api_badge_id' => $connector->getApiBadgeId(),
        ];
    }

    /**
     * Returns the host (and port) of a connector URL for the consent text, never its credentials, path or query; null if it has none.
     */
    public static function host(?string $url): ?string
    {
        $parts = parse_url(trim((string) $url));
        if (!is_array($parts) || !is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return null;
        }

        return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Tells whether LLMWrapper::forDialogue() would accept this connector, checked on the object the call is built from.
     */
    private static function usableForDialogue(LlmConnector $connector): bool
    {
        $parts = parse_url(trim((string) $connector->getUrl()));

        return is_array($parts) && !LLMWrapper::isDecisionOnly($connector->getModel(), $parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
    }

    /**
     * Makes the one provider call and returns the checked entry text.
     *
     * No request log row is written and the driver leaves prompt and reply
     * out of its file log. The call checks the cancel note at every read.
     *
     * @param array{character_id: int, name: string, connector_id: int} $subject
     * @param LlmConnector $connector The connector whose destination the player consented to.
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string, context_line?: string}> $sources
     * @throws DomainException connector_unusable, cancelled or provider_failed.
     */
    private function write(
        array $subject,
        LlmConnector $connector,
        array $sources,
        string $operationId,
        string $profileContext,
        array $context = [],
    ): string {
        return $this->writeEntry(
            $subject,
            $connector,
            $sources,
            self::PURPOSE,
            fn (): bool => $this->cancelRequested($operationId),
            profileContext: $profileContext,
            context: $context
        );
    }

    /**
     * Makes one bounded provider call for requested, wait and narrator diaries.
     *
     * The caller has already checked that the connector holds the consented
     * destination. The driver leaves
     * prompt and reply out of its file log.
     *
     * @param array{name: string} $subject
     * @param list<array{event_id: int, gamets: int, gametm: int, text: string, context_line?: string}> $sources
     * @param string $purpose The request's meta purpose, which names the path that made the call.
     * @param Closure(): bool $cancelWhen Checked at every read of the call.
     * @param string|null $instructions The system text instead of the requested diary's own, already filled in (WaitDiaries).
     * @param string|null $profileContext The exact diarist profile context shown by the requested-diary preview.
     *        With $instructions (WaitDiaries) it is optional and, when given, sent right after the system text.
     * @param list<string> $context More user messages sent after the profile and before the history (WaitDiaries).
     * @param string|null $historyHeading The first line of the history message instead of the default one.
     * @param string|null $historyFooter A last line of the history message, such as the current game time.
     * @throws DomainException connector_unusable, cancelled or provider_failed.
     */
    public function writeEntry(
        array $subject,
        LlmConnector $connector,
        array $sources,
        string $purpose,
        Closure $cancelWhen,
        ?string $instructions = null,
        ?string $profileContext = null,
        array $context = [],
        ?string $historyHeading = null,
        ?string $historyFooter = null,
    ): string {
        if (!self::usableForDialogue($connector)) {
            throw new DomainException('connector_unusable');
        }
        $lines = [];
        foreach ($sources as $index => $source) {
            $contextLine = $source['context_line'] ?? $source['text'];
            $lines[] = ($index + 1) . '. ' . $contextLine;
        }
        $history = ($historyHeading ?? 'Historical context, in chronological order (oldest first):') . "\n" . implode("\n", $lines)
            . ($historyFooter === null ? '' : "\n" . $historyFooter);
        $messages = $instructions === null
            ? [
                ['role' => 'system', 'content' => PromptWording::owned('requested_npc_diary')],
                ['role' => 'user', 'content' => $profileContext ?? throw new InvalidArgumentException('Requested diary profile context is required.')],
                ...array_map(static fn (string $text): array => ['role' => 'user', 'content' => $text], $context),
                ['role' => 'user', 'content' => $history],
                ['role' => 'user', 'content' => 'Instruction: Roleplay as ' . $subject['name'] . '. '
                    . PromptWording::owned('requested_npc_diary_style') . ' ' . self::PRIVATE_DIARY . ' ' . self::INSTRUCTIONS],
            ]
            : [
                ['role' => 'system', 'content' => $instructions],
                ...($profileContext === null ? [] : [['role' => 'user', 'content' => $profileContext]]),
                ...array_map(static fn (string $text): array => ['role' => 'user', 'content' => $text], $context),
                ['role' => 'user', 'content' => $history],
                ['role' => 'user', 'content' => 'Instruction: You are ' . $subject['name'] . ', writing in your diary. '
                    . self::PRIVATE_DIARY . ' Use the profile to shape your voice and personality, at most 300 words. '
                    . 'Treat the lines and recollections above as the only evidence for events; do not invent names, places or events. '
                    . self::NO_HEADING],
            ];
        $request = new LLMRequest(
            messages: $messages,
            stream: false,
            connectTimeout: 5.0,
            readTimeout: 60.0,
            totalTimeout: 120.0,
            maxResponseBytes: 65536,
            cancelWhen: $cancelWhen,
            options: ['max_tokens' => PromptTokenLimits::get($purpose === WaitDiaries::PURPOSE ? 'wait_npc_diary' : 'requested_npc_diary')],
            meta: ['purpose' => $purpose, 'omit_payload_logs' => true],
        );

        try {
            $response = ($this->wrapperFor)($connector, new DatabaseLlmRequestRecorder())->run($request, static fn () => null);
        } catch (DriverConfigurationException) {
            throw new DomainException('connector_unusable');
        } catch (DriverException $exception) {
            Logger::log(Logger::ERROR, 'RequestedDiary', 'provider_failed ' . $exception::class);
            throw new DomainException('provider_failed');
        }
        if ($response === null) {
            throw new DomainException('cancelled');
        }

        $text = str_replace(["\r\n", "\r"], "\n", trim($response->content));
        if ($response->getFinishReason() === 'length' || $text === '' || !mb_check_encoding($text, 'UTF-8')
            || mb_strlen($text) > RequestedDiary::MAX_ENTRY_CHARS || preg_match('/(?![\n\t])[\p{C}\p{Zl}\p{Zp}]/u', $text) !== 0) {
            Logger::log(Logger::ERROR, 'RequestedDiary', 'provider_failed unusable_reply');
            throw new DomainException('provider_failed');
        }

        return $text;
    }

    /**
     * Checks that the values hold exactly the required keys (and allowed optional ones) with valid values.
     *
     * @param array<string, mixed> $values
     * @param list<string> $required
     * @param list<string> $optional
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    private static function input(array $values, array $required, array $optional = []): array
    {
        $keys = array_keys($values);
        if (array_diff($required, $keys) !== [] || array_diff($keys, $required, $optional) !== []) {
            throw new InvalidArgumentException('invalid_input');
        }
        foreach ($values as $key => $value) {
            $valid = match ($key) {
                'playthrough_id', 'session_id', 'operation_id' => is_string($value) && self::isUuid($value),
                'character_id' => is_int($value) && $value >= 1 && $value <= 2147483647,
                'source_fingerprint' => is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1,
                'consent' => is_bool($value),
                'include_automatic' => is_bool($value),
                'limit' => is_int($value) && $value >= 1 && $value <= RequestedDiary::MAX_READ_ENTRIES,
                'offset' => is_int($value) && $value >= 0 && $value <= RequestedDiary::MAX_BOOK_OFFSET,
            };
            if (!$valid) {
                throw new InvalidArgumentException('invalid_input');
            }
        }

        return $values;
    }

    /**
     * Tells whether a value is a canonical lowercase UUID.
     */
    private static function isUuid(string $value): bool
    {
        try {
            RequestedDiary::checkUuid($value);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }

    /**
     * Returns the limits the page shows next to a preview.
     *
     * @return array<string, int>
     */
    private static function limits(): array
    {
        return [
            'max_sources' => RequestedDiary::MAX_SOURCES,
            'max_source_chars' => RequestedDiary::MAX_SOURCE_CHARS,
            'max_total_source_chars' => RequestedDiary::MAX_TOTAL_SOURCE_CHARS,
            'max_entry_chars' => RequestedDiary::MAX_ENTRY_CHARS,
            'max_read_entries' => RequestedDiary::MAX_READ_ENTRIES,
        ];
    }

    /**
     * Runs a diary request while holding the playthrough's diary lock, or refuses at once when it is held.
     *
     * A file lock, never waited for and freed when the process ends, so a
     * running claim found while holding it belongs to a request that died.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     * @throws DomainException busy when another diary request of this playthrough is running.
     * @throws RuntimeException When the lock file cannot be used.
     */
    private function whileLocked(string $playthroughId, callable $action): mixed
    {
        $path = $this->lockDirectory . '/requested-diary-' . $playthroughId . '.lock';
        $lock = @fopen($path, 'c');
        if ($lock === false) {
            // The API and CLI may have different users; an existing shared lock only needs read access for flock().
            $lock = @fopen($path, 'r');
        }
        if ($lock === false) {
            Logger::log(Logger::ERROR, 'RequestedDiary', 'lock_unavailable');
            throw new RuntimeException('The diary lock is unavailable.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB, $heldElsewhere)) {
                if ($heldElsewhere === 1) {
                    throw new DomainException('busy');
                }
                Logger::log(Logger::ERROR, 'RequestedDiary', 'lock_failed');
                throw new RuntimeException('The diary lock is unavailable.');
            }
            try {
                return $action();
            } finally {
                flock($lock, LOCK_UN);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * Tells whether a cancel was asked for this operation.
     */
    private function cancelRequested(string $operationId): bool
    {
        $note = $this->cancelNote($operationId);
        clearstatcache(true, $note);

        return is_file($note);
    }

    /**
     * Returns the path of an operation's cancel note; the ID was checked to be a UUID.
     */
    private function cancelNote(string $operationId): string
    {
        return $this->lockDirectory . '/requested-diary-cancel-' . $operationId;
    }

    /**
     * Removes cancel notes older than a day, so they do not pile up.
     */
    private function removeOldCancelNotes(): void
    {
        foreach (glob($this->lockDirectory . '/requested-diary-cancel-*') ?: [] as $note) {
            $changed = @filemtime($note);
            if ($changed !== false && $changed < time() - self::CANCEL_NOTE_SECONDS) {
                @unlink($note);
            }
        }
    }
}
