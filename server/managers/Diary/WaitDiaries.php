<?php

/**
 * Writes an automatic diary entry for each consenting NPC after the player finished an uninterrupted wait or sleep.
 *
 * Off by default: an author writes only while its Auto Diary setting
 * (ConfigManager::DIARY_AUTO_ENABLED, resolved for the author: NPC, profile,
 * NPC Defaults, Global) is On together with the setting of the DiaryConsentScope:
 * DIARY_AUTO_WAIT for party_wait, DIARY_AUTO_NEARBY for nearby_wait and
 * nearby_sleep. Turning one Off, or any change of the author's name, profile
 * or Diary Connector destination, stops a call in flight. The skip must be a stored time.skip of
 * the active playthrough with positive hours and "interrupted": false, carrying
 * the game's own UUID (request_id) and the load's session
 * (context_metadata.session_id), the one still current. A wait's authors are
 * the party members the game named by runtime ID and the server already
 * resolved, using party_wait, then NPCs named only in diary_nearby, resolved
 * again and using nearby_wait. A sleep writes no party author; an NPC writes
 * only when diary_nearby names them and nearby_sleep holds. The same character
 * is one author, party first on a wait, and at most four are called.
 * Each author reads its own dialogue history and recollections since its last diary page, with its full profile;
 * the one private call per author is that of RequestedDiaries.
 * See WAIT.md in this directory.
 */
declare(strict_types=1);

namespace Chim\Managers\Diary;

use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\RequestedDiary;
use Chim\Lib\PlayerName;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\CommentHistory;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\ContextManager\Normalizer\TimeSkipEventNormalizer;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\WorldManager\WorldManager;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class WaitDiaries
{
    public const PURPOSE = 'wait_diary';
    // At most this many eligible authors are called after one skip. Party members come first, lowest character ID first.
    public const MAX_AUTHORS = 4;

    // The first item of every consent digest (consentDigest()); unchanged, so a digest names the same destination as before.
    private const CONSENT_VERSION = 'wait-diary.standing.v1';
    // Names the consent_id of an entry the Auto Diary settings allowed (settingConsent()).
    private const SETTING_CONSENT_VERSION = 'wait-diary.setting.v1';
    private const PLAYER_RID = '00000014';
    // The history an author reads: its rough token room, the characters of all its lines and of the previous page.
    // Room for diary.history_events at its top (60) with long lines; the event count is what limits a normal page.
    private const HISTORY_TOKENS = 8000;
    private const MAX_HISTORY_CHARS = 24000;
    // History lines that only set the scene; a history of nothing else gives no entry.
    private const SETTING_ONLY_TYPES = ['location', 'time.skip'];
    // The player's name in the prompt when config.inc.php names none.
    private const UNNAMED_PLAYER = 'the traveller';

    private readonly RequestedDiaries $writer;

    /**
     * Creates the manager.
     *
     * @param Closure(LlmConnector, \Chim\Drivers\Llm\Logging\LlmRequestRecorder): \Chim\Drivers\Llm\LLMWrapper|null $wrapperFor
     *        As for RequestedDiaries; tests pass scripted ones.
     */
    public function __construct(?Closure $wrapperFor = null)
    {
        $this->writer = new RequestedDiaries($wrapperFor);
    }

    /**
     * Writes the diary entries one stored wait allows, one author after the other, and says what happened for each.
     *
     * Nothing is retried: each author has one attempt per wait, kept as a
     * running, written or failed row. No database lock or transaction is
     * held during a call. The answer never holds an entry's text.
     *
     * @return array{type: string, event_id: int, wait_id: ?string, refusal: ?string, authors: array<int, string>, excluded_party: int}
     *         authors maps each considered party member to "written" or the reason it did not write.
     */
    public function afterWait(int $eventId): array
    {
        $capture = Playthrough::captureWorkerControl(static fn (array $control): array => self::readSkip($control, $eventId, 'wait'));

        return $this->settle($eventId, $capture);
    }

    /**
     * Writes the authors that may write and reports the skip.
     *
     * @param array<string, mixed> $capture As Playthrough::captureWorkerControl() returns it for readSkip().
     * @return array{type: string, event_id: int, wait_id: ?string, refusal: ?string, authors: array<int, string>, excluded_party: int}
     */
    private function settle(int $eventId, array $capture): array
    {
        $read = $capture['input'];
        $outcomes = [];
        foreach ($read['authors'] as $characterId => $plan) {
            $outcomes[$characterId] = is_string($plan) ? $plan : $this->writeAfterWait($read['wait'], $plan);
        }

        return [
            'type' => 'diary.after_wait',
            'event_id' => $eventId,
            'wait_id' => $read['wait']['wait_id'] ?? null,
            'refusal' => $read['refusal'],
            'authors' => $outcomes,
            'excluded_party' => $read['excluded'],
        ];
    }

    /**
     * Writes the Player diary for an identified sleep or wait, plus eligible NPC diaries.
     *
     * A wait uses party_wait for the party and nearby_wait for anyone else named in diary_nearby.
     * A sleep leaves the Player diary as it was and writes an NPC only for an explicit nearby
     * observation that has nearby_sleep. A skip with no diary_nearby list stays party-only, and a
     * sleep with no such list writes no NPC.
     *
     * The job stays open only when this throws, so the worker tries it again
     * later; an author whose call was already claimed is not called again.
     *
     * @return array{type: string, event_id: int, wait_id: ?string, refusal: ?string, authors: array<int, string>, excluded_party: int}
     */
    public function runJob(int $eventId): array
    {
        $capture = Playthrough::captureWorkerControl(static fn (): ?array => RequestedDiary::readWaitEvent($eventId));
        $event = $capture['input'];
        $session = $event['metadata'][WaitIngress::SESSION_METADATA] ?? null;
        $requestId = $event['request_id'] ?? null;
        $player = null;
        $playerFailure = null;
        if (is_string($session) && is_string($requestId)) {
            try {
                $player = (new PlayerDiaries())->afterTimeSkip($eventId, $event['playthrough_id'], $session, $requestId);
            } catch (\Chim\Drivers\Llm\Exception\ModelDeferred $busy) {
                throw $busy;
            } catch (Throwable $exception) {
                // Keep NPC waits moving if the Player writer needs the shared job to be retried.
                $playerFailure = $exception;
            }
        }

        // A sleep writes nearby_sleep authors only. A wait keeps the party path and may add nearby_wait.
        $result = ($event['payload']['cause'] ?? null) === 'sleep'
            ? $this->afterSleep($eventId)
            : $this->afterWait($eventId);
        if ($playerFailure !== null) {
            throw new RuntimeException('The Player diary could not be processed.', previous: $playerFailure);
        }
        if (($player['reason'] ?? null) === 'busy') {
            // A concurrent manual write made no automatic claim. Retry through the same worker.
            throw new RuntimeException('Player diary is busy.');
        }
        RequestedDiary::finishWaitJob($eventId, ['refusal' => $result['refusal'], 'authors' => $result['authors'],
            'excluded_party' => $result['excluded_party'], 'player' => $player]);

        return $result;
    }

    /**
     * Writes nearby NPC diaries for one stored sleep. The Player diary has already been handled by runJob().
     *
     * @return array{type: string, event_id: int, wait_id: ?string, refusal: ?string, authors: array<int, string>, excluded_party: int}
     */
    private function afterSleep(int $eventId): array
    {
        $capture = Playthrough::captureWorkerControl(static fn (array $control): array => self::readSkip($control, $eventId, 'sleep'));

        return $this->settle($eventId, $capture);
    }

    /**
     * Returns an author's automatic diary entries in the loaded game, newest first.
     *
     * @param array<string, mixed> $values Exactly playthrough_id, session_id and character_id, and optionally limit.
     * @return array{type: string, character_id: int, entries: list<array<string, mixed>>}
     * @throws DomainException no_loaded_game.
     */
    public function entries(array $values): array
    {
        $limit = $values['limit'] ?? RequestedDiaries::DEFAULT_READ_ENTRIES;
        unset($values['limit']);
        $input = self::input($values, ['playthrough_id', 'session_id', 'character_id']);
        if (!is_int($limit) || $limit < 1 || $limit > RequestedDiary::MAX_READ_ENTRIES) {
            throw new InvalidArgumentException('invalid_input');
        }

        return ['type' => 'diary.wait_entries', 'character_id' => $input['character_id'],
            'entries' => RequestedDiary::readWaitEntries($input['playthrough_id'], $input['session_id'], $input['character_id'], $limit)];
    }

    /**
     * Reads one finished skip and, for each eligible author, its subject, consent, lines and connector, inside the capture.
     *
     * Party members keep their old order and party_wait. Nearby NPCs follow them and need the scope of this skip.
     * A character named in both is the party author on a wait. A sleep with no diary_nearby list has no NPC author.
     *
     * @param array{control_revision: int, playthrough_id: ?string} $control
     * @param string $cause "wait" or "sleep".
     * @return array{refusal: ?string, wait: ?array<string, mixed>, authors: array<int, string|array<string, mixed>>, excluded: int}
     */
    private static function readSkip(array $control, int $eventId, string $cause): array
    {
        $event = RequestedDiary::readWaitEvent($eventId);
        $refusal = self::skipRefusal($event, $control['playthrough_id'], $cause);
        if ($refusal !== null) {
            return ['refusal' => $refusal, 'wait' => null, 'authors' => [], 'excluded' => 0];
        }
        $wait = ['playthrough_id' => $event['playthrough_id'], 'event_id' => $event['id'], 'wait_id' => $event['request_id'],
            'session_id' => $event['session'], 'gamets' => $event['gamets'], 'gametm' => $event['gametm']];
        $metadata = is_array($event['metadata']) ? $event['metadata'] : [];
        $nearbyPresent = array_key_exists(WaitIngress::DIARY_NEARBY_METADATA, $metadata);
        // An older client sends no list. A wait then stays party-only, and a sleep writes no NPC diary.
        if ($cause === 'sleep' && !$nearbyPresent) {
            return ['refusal' => null, 'wait' => $wait, 'authors' => [], 'excluded' => 0];
        }
        [$party, $partyExcluded] = $cause === 'wait' ? self::nativeParty($event['party']) : [[], 0];
        [$nearby, $nearbyExcluded] = $nearbyPresent
            ? self::resolvedNearby($metadata[WaitIngress::DIARY_NEARBY_METADATA])
            : [[], 0];
        $ordered = [];
        foreach ($party as $characterId) {
            $ordered[$characterId] = DiaryConsentScope::PartyWait;
        }
        $nearbyScope = $cause === 'sleep' ? DiaryConsentScope::NearbySleep : DiaryConsentScope::NearbyWait;
        foreach ($nearby as $characterId) {
            if (!isset($ordered[$characterId])) {
                $ordered[$characterId] = $nearbyScope;
            }
        }
        $excluded = $partyExcluded + $nearbyExcluded;
        if ($ordered === []) {
            return ['refusal' => $cause === 'wait' ? 'no_known_party' : null, 'wait' => $wait, 'authors' => [], 'excluded' => $excluded];
        }

        $provenance = $cause === 'sleep' ? RequestedDiary::PROVENANCE_AFTER_SLEEP : RequestedDiary::PROVENANCE_AFTER_WAIT;
        $authors = [];
        $index = 0;
        foreach ($ordered as $characterId => $scope) {
            $authors[$characterId] = $index < self::MAX_AUTHORS
                ? self::readAuthor($wait, $characterId, $scope, $provenance)
                : 'author_limit';
            $index++;
        }

        return ['refusal' => null, 'wait' => $wait, 'authors' => $authors, 'excluded' => $excluded];
    }

    /**
     * Returns why a stored event cannot start diaries for this cause, or null when it is a finished, uninterrupted, natively identified skip of the current load.
     *
     * @param array<string, mixed>|null $event As RequestedDiary::readWaitEvent() returns it.
     */
    private static function skipRefusal(?array $event, ?string $activePlaythroughId, string $cause): ?string
    {
        if ($event === null) {
            return 'unknown_event';
        }
        if ($activePlaythroughId === null || $event['playthrough_id'] !== $activePlaythroughId || $event['session'] === null) {
            return 'inactive_playthrough';
        }
        $payload = $event['payload'];
        if ($event['event_type'] !== ContextEventType::TimeSkip->value || !is_array($payload) || ($payload['cause'] ?? null) !== $cause) {
            return $cause === 'wait' ? 'not_wait' : 'not_sleep';
        }
        $hours = $payload['hours'] ?? null;
        if ((!is_int($hours) && !is_float($hours)) || !is_finite((float) $hours) || $hours <= 0 || $hours > TimeSkipEventNormalizer::MAX_HOURS) {
            return $cause === 'wait' ? 'not_wait' : 'not_sleep';
        }
        // The game may leave "interrupted" out; an unknown ending is refused like an interrupted one.
        if (($payload['interrupted'] ?? null) !== false) {
            return 'interrupted';
        }
        $session = is_array($event['metadata']) ? ($event['metadata']['session_id'] ?? null) : null;
        if (!self::isUuid($event['request_id']) || !self::isUuid($session)) {
            return 'no_native_wait_identity';
        }

        return hash_equals($event['session'], $session) ? null : 'stale_session';
    }

    /**
     * Returns the distinct party members the game named by runtime ID and the server resolved, lowest ID first, and how many others it skipped.
     *
     * Only an entry of exactly character_id and rid counts: an unresolved
     * rid, the player, an entry the sender named by character_id alone or
     * anything malformed is skipped.
     *
     * @return array{0: list<int>, 1: int}
     */
    public static function nativeParty(mixed $party): array
    {
        if (!is_array($party) || !array_is_list($party)) {
            return [[], 0];
        }
        $known = [];
        $excluded = 0;
        foreach ($party as $member) {
            $keys = is_array($member) ? array_keys($member) : [];
            sort($keys);
            if ($keys !== ['character_id', 'rid'] || !is_int($member['character_id']) || $member['character_id'] < 1
                || !is_string($member['rid']) || preg_match('/\A[0-9A-F]{8}\z/', $member['rid']) !== 1 || $member['rid'] === self::PLAYER_RID) {
                $excluded++;
                continue;
            }
            $known[$member['character_id']] = $member['character_id'];
        }
        sort($known);

        return [$known, $excluded];
    }

    /**
     * Returns the distinct NPCs in a diary_nearby list, in that list's order, and how many entries did not name an NPC.
     *
     * The rid is parsed and resolved with the server's runtime ID resolver. The player, an unresolved rid and a
     * second rid for a character already kept do not become another author.
     *
     * @return array{0: list<int>, 1: int}
     */
    public static function resolvedNearby(mixed $nearby): array
    {
        if (!is_array($nearby) || !array_is_list($nearby)) {
            return [[], 0];
        }
        $resolver = RuntimeReferenceResolver::createDefault();
        $ids = [];
        $seen = [];
        $excluded = 0;
        foreach ($nearby as $entry) {
            $rid = is_array($entry) && !array_is_list($entry) ? RuntimeId::tryParse($entry['rid'] ?? null) : null;
            if ($rid === null || $rid->isPlayer()) {
                $excluded++;
                continue;
            }
            $resolution = $resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid->value);
            $characterId = $resolution->isResolved() ? $resolution->stableId : null;
            if (!is_int($characterId) || $characterId < 1) {
                $excluded++;
                continue;
            }
            if (isset($seen[$characterId])) {
                continue;
            }
            $seen[$characterId] = true;
            $ids[] = $characterId;
        }

        return [$ids, $excluded];
    }

    /**
     * Reads one author's subject, the consent its settings give for one scope, lines up to the end of the skip and connector,
     * or returns why it does not write.
     *
     * @param array<string, mixed> $wait
     * @return string|array<string, mixed>
     */
    private static function readAuthor(array $wait, int $characterId, DiaryConsentScope $scope, string $provenance): string|array
    {
        try {
            $subject = RequestedDiary::readSubject($wait['playthrough_id'], $wait['session_id'], $characterId);
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        $consent = self::settingConsent($wait['playthrough_id'], $subject, $scope);
        if ($consent === null) {
            return 'no_consent';
        }
        // The NPC's own history up to the end of the wait, since its last diary page: what it said, heard and saw.
        $config = new ConfigManager();
        $lastPage = RequestedDiary::readLastPage($wait['playthrough_id'], $characterId, [$wait['gamets'], $wait['gametm']]);
        $sources = self::historySources($wait, $characterId, $lastPage,
            (int) $config->getForCharacter(ConfigManager::DIARY_HISTORY_EVENTS, $characterId));
        if ($sources === []) {
            return 'no_sources';
        }
        $connector = LlmConnector::findById($subject['connector_id']);
        if ($connector === null || RequestedDiaries::destination($connector) !== $subject['destination']) {
            return 'stale_source';
        }
        try {
            $profile = RequestedDiaries::profileContext($subject);
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        // The previous page and the recollections the NPC formed since it.
        $previous = RequestedDiaries::storyContext($characterId, $lastPage, (int) $wait['gamets']);
        $clock = WorldManager::clock($wait['gamets']);

        return ['subject' => $subject, 'consent' => $consent, 'digest' => $consent['destination_digest'], 'sources' => $sources,
            'source_digest' => RequestedDiary::sourceDigest($characterId, $sources), 'connector' => $connector,
            'cooldown_seconds' => (int) $config->getForCharacter(ConfigManager::DIARY_COOLDOWN_SECONDS, $characterId),
            'instructions' => self::instructions((string) $config->getForCharacter(ConfigManager::DIARY_PROMPT, $characterId), $subject['name']),
            'profile' => $profile, 'context' => $previous,
            'history_heading' => $lastPage === null
                ? 'What ' . $subject['name'] . ' lived recently, in chronological order (oldest first):'
                : 'What ' . $subject['name'] . ' lived since the previous diary page, in chronological order (oldest first):',
            'history_footer' => "Now: {$clock['date']}, {$clock['time']} ({$clock['period']}), just after the "
                . ($provenance === RequestedDiary::PROVENANCE_AFTER_SLEEP ? 'sleep' : 'wait') . '.',
            'scope' => $scope, 'provenance' => $provenance];
    }

    /**
     * Returns the newest lines of the NPC's own dialogue history at the end of the skip, after its last diary page, oldest first.
     *
     * The history is the one the NPC has in a dialogue (ContextManager::recentHistory(), lasting events only), so
     * it holds what other NPCs said where this one was present, and what happened around it. Lines told before or
     * at the last page are left out. Each line is "[time] Speaker (to Listener): text" for speech and the narrative
     * line for anything else; the date is written when it changes. An empty list, or one holding only places and
     * time skips, means nothing new to write about.
     *
     * @param array<string, mixed> $wait
     * @param array{gamets: int, gametm: int, last_event_id: ?int, text: string}|null $lastPage
     * @return list<array{event_id: int, gamets: int, gametm: int, text: string}>
     */
    private static function historySources(array $wait, int $characterId, ?array $lastPage, int $maxEvents): array
    {
        $lines = ContextManager::createDefault()->recentHistory(new DialogueContextRequest(
            $wait['playthrough_id'],
            $wait['gamets'],
            $wait['gametm'],
            maxEvents: max(1, $maxEvents),
            maxTokens: self::HISTORY_TOKENS,
            npcCharacterId: $characterId,
            withoutIdleActions: true,
        ), withoutExpiring: true, after: $lastPage === null ? null
            : [$lastPage['gamets'], $lastPage['gametm'], $lastPage['last_event_id'] ?? PHP_INT_MAX]);

        $kept = [];
        $total = 0;
        $told = false;
        foreach (array_reverse($lines) as $line) {
            // The setting counts events; place and time lines the history adds beyond that count do not raise it.
            if (count($kept) >= max(1, $maxEvents)) {
                break;
            }
            $type = (string) ($line['event_type'] ?? '');
            $text = is_string($line['text'] ?? null) ? trim($line['text']) : '';
            if (!is_int($line['event_id'] ?? null) || $text === '' || CommentHistory::isNoise($type, $text)) {
                continue;
            }
            if (in_array($type, CommentHistory::SPOKEN_TYPES, true)) {
                $listener = is_string($line['listener'] ?? null) && $line['listener'] !== '' ? " (to {$line['listener']})" : '';
                $text = (is_string($line['speaker'] ?? null) && $line['speaker'] !== '' ? $line['speaker'] : 'Someone') . $listener . ': ' . $text;
            }
            $text = mb_substr($text, 0, RequestedDiary::MAX_SOURCE_CHARS);
            if ($total + mb_strlen($text) > self::MAX_HISTORY_CHARS) {
                break;
            }
            $total += mb_strlen($text);
            $told = $told || !in_array($type, self::SETTING_ONLY_TYPES, true);
            $kept[] = ['event_id' => $line['event_id'], 'gamets' => (int) $line['gamets'], 'gametm' => (int) $line['gametm'], 'text' => $text];
        }
        if (!$told) {
            return [];
        }

        $sources = [];
        $day = null;
        foreach (array_reverse($kept) as $source) {
            $clock = WorldManager::clock($source['gamets']);
            $stamp = $clock['date'] === $day ? $clock['time'] : "{$clock['date']}, {$clock['time']}";
            $day = $clock['date'];
            $source['text'] = "[{$stamp}] {$source['text']}";
            $sources[] = $source;
        }

        return $sources;
    }

    /**
     * Fills in the configured diary prompt with the NPC's and the player's names, as the old server did; a blank one, or a
     * stored copy of the former default (which asked for the date), is the default.
     */
    private static function instructions(string $prompt, string $name): string
    {
        $player = PlayerName::configured() !== '' ? PlayerName::configured() : self::UNNAMED_PLAYER;
        $prompt = trim($prompt) === '' || trim($prompt) === ConfigManager::DIARY_PROMPT_FORMER_DEFAULT
            ? ConfigManager::DIARY_PROMPT_DEFAULT : $prompt;

        return strtr($prompt, ['#HERIKA_NAME#' => $name, '#PLAYER_NAME#' => $player,
            '{$GLOBALS["HERIKA_NAME"]}' => $name, '{$GLOBALS["PLAYER_NAME"]}' => $player]);
    }

    /**
     * Claims, writes and stores one author's entry for the wait, and returns "written" or why not.
     *
     * The claim checks again, in its short transaction, that the author's
     * subject and consent are those read. A failure after the claim leaves
     * the row failed, so the wait is never tried again.
     *
     * @param array<string, mixed> $wait
     * @param array<string, mixed> $plan
     */
    private function writeAfterWait(array $wait, array $plan): string
    {
        // A claimed diary is never retried. Check capacity before making the claim.
        $slot = \Chim\Drivers\Llm\ModelSlot::reserve($plan['connector']);
        $characterId = $plan['subject']['character_id'];
        $claim = Playthrough::withActivePlaythrough($wait['playthrough_id'], static function () use ($wait, $plan, $characterId): array {
            try {
                $subject = RequestedDiary::readSubject($wait['playthrough_id'], $wait['session_id'], $characterId);
            } catch (DomainException) {
                return ['claimed' => false, 'id' => null, 'reason' => 'stale_load'];
            }
            if ($subject !== $plan['subject'] || !self::recipientStillNamed($wait, $plan)
                || self::settingConsent($wait['playthrough_id'], $subject, $plan['scope']) !== $plan['consent']) {
                return ['claimed' => false, 'id' => null, 'reason' => 'consent_changed'];
            }
            $claim = [
                'playthrough_id' => $wait['playthrough_id'], 'character_id' => $characterId, 'wait_id' => $wait['wait_id'],
                'wait_event_id' => $wait['event_id'], 'session_id' => $wait['session_id'], 'consent_id' => $plan['consent']['consent_id'],
                'destination_digest' => $plan['digest'], 'connector_id' => $plan['subject']['connector_id'], 'source_digest' => $plan['source_digest'],
                'cooldown_seconds' => $plan['cooldown_seconds'],
            ];
            // A wait keeps the stored default, after_wait. Only a sleep names after_sleep.
            if ($plan['provenance'] === RequestedDiary::PROVENANCE_AFTER_SLEEP) {
                $claim['provenance'] = RequestedDiary::PROVENANCE_AFTER_SLEEP;
            }

            return RequestedDiary::claimWaitDiary($claim, $plan['sources']);
        });
        if ($claim['outcome'] !== Playthrough::ACCEPTED) {
            return 'stale_load';
        }
        if (!$claim['result']['claimed']) {
            return $claim['result']['reason'];
        }

        $id = $claim['result']['id'];
        $written = false;
        try {
            // Check before sending and during the call. Keep the database checks bounded for streamed replies.
            $nextCheck = 0.0;
            $cancelWhen = static function () use ($wait, $plan, &$nextCheck): bool {
                $now = hrtime(true) / 1_000_000_000;
                if ($now < $nextCheck) {
                    return false;
                }
                $nextCheck = $now + 0.25;

                return !self::consentStillHolds($wait, $plan);
            };
            if ($cancelWhen()) {
                return 'consent_changed';
            }
            $text = $this->writer->writeEntry($plan['subject'], $plan['connector'], $plan['sources'], self::PURPOSE, $cancelWhen, $plan['instructions'],
                $plan['profile'], $plan['context'], $plan['history_heading'], $plan['history_footer']);
            $published = Playthrough::withActivePlaythrough(
                $wait['playthrough_id'],
                static fn (): bool => self::consentStillHolds($wait, $plan) && RequestedDiary::publishWaitDiary($id, $text)
            );
            $written = $published['outcome'] === Playthrough::ACCEPTED && $published['result'];
            if ($written) {
                CoreEvents::diaryWritten($wait['playthrough_id'], DiaryPublishedEvent::WAIT,
                    ['id' => $id, 'gamets' => (int) $wait['gamets'], 'text' => $text], $characterId);
            }

            return $written ? 'written' : 'stale_load';
        } catch (DomainException $failure) {
            return $failure->getMessage();
        } finally {
            if (!$written) {
                RequestedDiary::failWaitDiary($id);
            }
        }
    }

    /**
     * Rechecks the active load, the author still named for this plan, and that scope's consent before the call and before publication.
     */
    private static function consentStillHolds(array $wait, array $plan): bool
    {
        $characterId = $plan['subject']['character_id'];
        try {
            $subject = RequestedDiary::readSubject($wait['playthrough_id'], $wait['session_id'], $characterId);
        } catch (DomainException) {
            return false;
        }

        return $subject === $plan['subject']
            && self::recipientStillNamed($wait, $plan)
            && self::settingConsent($wait['playthrough_id'], $subject, $plan['scope']) === $plan['consent'];
    }

    /**
     * Returns the consent the Auto Diary settings give this author for one scope now, or null unless both resolve to true:
     * Auto Diary itself and Auto Diary Wait (party_wait) or Nearby waits & sleeps (nearby_wait, nearby_sleep).
     *
     * The settings are read fresh (valuesForCharacterNow(), which holds the NPC row when called inside a transaction).
     * It names the author's current destination, so it never goes stale: a later change of name,
     * profile or connector changes its consent_id, and a call or publication planned under the old one stops.
     * The consent_id is derived from the digest, so the stored entry says which destination allowed it.
     *
     * @param array{character_id: int, name: string, connector_id: int, destination: array<string, mixed>} $subject
     * @return array{consent_id: string, connector_id: int, destination_digest: string}|null
     */
    private static function settingConsent(string $playthroughId, array $subject, DiaryConsentScope $scope): ?array
    {
        $when = $scope === DiaryConsentScope::PartyWait ? ConfigManager::DIARY_AUTO_WAIT : ConfigManager::DIARY_AUTO_NEARBY;
        $values = (new ConfigManager())->valuesForCharacterNow($subject['character_id'], ConfigManager::DIARY_AUTO_ENABLED, $when);
        if (($values[ConfigManager::DIARY_AUTO_ENABLED] ?? null) !== true || ($values[$when] ?? null) !== true) {
            return null;
        }
        $digest = self::consentDigest($playthroughId, $subject, $scope);
        $hex = hash('sha256', self::SETTING_CONSENT_VERSION . ':' . $digest);
        // A name-based (version 5 layout) UUID, so the same author, destination and scope always get the same ID.
        $hex[12] = '5';
        $hex[16] = '89ab'[hexdec($hex[16]) & 3];

        return [
            'consent_id' => sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12)),
            'connector_id' => $subject['connector_id'],
            'destination_digest' => $digest,
        ];
    }

    /**
     * Tells whether this author is still the party member or nearby NPC the plan was built for.
     *
     * The load's session was already checked with the subject. A save that removed the skip makes this false.
     *
     * @param array<string, mixed> $wait
     * @param array<string, mixed> $plan
     */
    private static function recipientStillNamed(array $wait, array $plan): bool
    {
        $event = RequestedDiary::readWaitEvent($wait['event_id']);
        if ($event === null || $event['playthrough_id'] !== $wait['playthrough_id'] || $event['session'] !== $wait['session_id']) {
            return false;
        }
        $characterId = $plan['subject']['character_id'];
        if ($plan['scope'] === DiaryConsentScope::PartyWait) {
            [$party] = self::nativeParty($event['party']);

            return in_array($characterId, $party, true);
        }
        $metadata = is_array($event['metadata']) ? $event['metadata'] : [];
        if (!array_key_exists(WaitIngress::DIARY_NEARBY_METADATA, $metadata)) {
            return false;
        }
        [$nearby] = self::resolvedNearby($metadata[WaitIngress::DIARY_NEARBY_METADATA]);

        return in_array($characterId, $nearby, true);
    }

    /**
     * Returns the digest a consent names: the playthrough, the author's ID and name, and the exact destination RequestedDiaries compares.
     *
     * Pass PartyWait and the digest is exactly the legacy input. Pass NearbyWait or NearbySleep and the same input
     * is hashed with that scope's value appended, so each scope has its own digest and consent_id.
     *
     * @param array{character_id: int, name: string, destination: array<string, mixed>} $subject
     */
    private static function consentDigest(string $playthroughId, array $subject, DiaryConsentScope $scope = DiaryConsentScope::PartyWait): string
    {
        $material = [self::CONSENT_VERSION, $playthroughId, $subject['character_id'], $subject['name'], $subject['destination']];
        if ($scope !== DiaryConsentScope::PartyWait) {
            $material[] = $scope->value;
        }

        return hash('sha256', json_encode($material, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Checks that the values hold exactly the required keys with valid values.
     *
     * @param array<string, mixed> $values
     * @param list<string> $required
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    private static function input(array $values, array $required): array
    {
        $keys = array_keys($values);
        if (array_diff($required, $keys) !== [] || array_diff($keys, $required) !== []) {
            throw new InvalidArgumentException('invalid_input');
        }
        foreach ($values as $key => $value) {
            $valid = match ($key) {
                'playthrough_id', 'session_id' => self::isUuid($value),
                'character_id' => is_int($value) && $value >= 1 && $value <= 2147483647,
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
    private static function isUuid(mixed $value): bool
    {
        try {
            RequestedDiary::checkUuid($value);
        } catch (InvalidArgumentException) {
            return false;
        }

        return true;
    }
}
