<?php

/**
 * Smart Wait: the player describes in the chat what happens while they wait, then waits in the game's Wait menu,
 * and afterwards the selected private narrator tells the player what happened.
 *
 * The game sends the description as smart_wait {"text"} on the finished, uninterrupted, identified time.skip of
 * that wait, and only to a server whose health reports smart_wait. WaitIngress keeps the text in that skip's
 * context metadata, never in its payload, so no NPC history or prompt ever shows it. Once the wait is recorded
 * the game asks the narrator with a checkpoint generate carrying smart_wait {"request_id"} (the skip's own UUID,
 * also the operation_id, so one wait is narrated at most once). admit() then reads everything from the stored
 * skip: the hours, the description and the people the game named nearby. The client sends no words for that turn.
 * The narration enters the narrator's own history and, through tell(), the history of the people who were nearby,
 * so companions remember how the time was spent. The player's description itself never reaches an NPC.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\Diary\WaitDiaries;
use Chim\Managers\Diary\WaitIngress;
use Chim\Managers\Narrator\NarratorAuthoring;
use Chim\Managers\WorldManager\WorldManager;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use InvalidArgumentException;

final class SmartWaitScene
{
    /** The root field of the time.skip the game sends the description in, and of the narrator generate that asks for it. */
    public const FIELD = 'smart_wait';

    /** The context metadata key of the time.skip that keeps the description. */
    public const METADATA = 'smart_wait_text';

    /** The longest description, in UTF-8 bytes, as a Director scene note. */
    public const MAX_TEXT_BYTES = 500;

    /**
     * The default editable wording of the narrator's Smart Wait request (Prompts Manager id smart_wait).
     *
     * The rules that keep the account faithful are fixed in NarratorReply's system message, so an edit cannot drop them.
     */
    public const TURN = 'The player just let wait.duration pass and wrote in wait.player_description what happens meanwhile. '
        . 'Narrate that stretch of time in two to four past-tense sentences in the third person. '
        . 'Turn their description into moments rather than a summary: what they did, what they '
        . 'noticed, how the light, weather or sounds shifted as the time passed. Let anyone in wait.people_nearby appear only in '
        . 'small, believable moments that fit the description. End as the wait ends, with the player back in the present';

    // The people the narrator is told about; others are counted, not named.
    private const MAX_NAMES = 12;

    /**
     * Returns the description as one line of text, or null when it is not text, empty, too long or holds control characters.
     *
     * Line breaks and runs of white space become one space, so the description can never start a new line in the prompt.
     */
    public static function normalizedText(mixed $text): ?string
    {
        if (!is_string($text)) {
            return null;
        }
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($line === '' || strlen($line) > self::MAX_TEXT_BYTES || preg_match('/\p{Cc}/u', $line) !== 0) {
            return null;
        }

        return $line;
    }

    /**
     * Returns the description of a time.skip's smart_wait field, exactly {"text"} with one valid line of text, or null
     * when the field is anything else; the caller drops such a field rather than refusing the skip.
     */
    public static function fromRequest(mixed $field): ?string
    {
        return is_array($field) && !array_is_list($field) && array_keys($field) === ['text']
            ? self::normalizedText($field['text']) : null;
    }

    /**
     * Returns the wait a narrator generate's smart_wait field names, exactly {"request_id"} with the skip's lowercase UUID.
     *
     * @throws InvalidArgumentException When the field is not that object.
     */
    public static function narratorRequest(mixed $field): string
    {
        $id = is_array($field) && !array_is_list($field) && array_keys($field) === ['request_id'] ? $field['request_id'] : null;
        if (!is_string($id) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $id) !== 1) {
            throw new InvalidArgumentException();
        }

        return $id;
    }

    /**
     * Reads the stored wait the narrator is asked about: how long it lasted, the player's description and the people nearby.
     *
     * The skip must be a finished, uninterrupted wait of this playthrough recorded in this exact load, and must keep a
     * description. The people are the wait's party members and the NPCs the game named in diary_nearby, as the server
     * resolved them, by name, party first. The narrator's own legacy NPC record, whose stable internal name is
     * NarratorAuthoring::DEFAULT_NAME, is never one of them. A narrator's configurable display name is not an
     * identity, so a real NPC who shares it is still listed.
     *
     * @return array{duration: string, player_description: string, people_nearby: list<string>, before_wait?: list<string>}
     * @throws DomainException When there is no such wait.
     */
    public static function admit(string $playthroughId, string $sessionId, string $requestId): array
    {
        $event = ContextEvent::findFirstByRequestId($playthroughId, $requestId);
        $payload = $event?->getPayload();
        $metadata = $event?->getContextMetadata();
        if ($event === null || $event->getEventType() !== ContextEventType::TimeSkip->value || !is_array($payload) || !is_array($metadata)) {
            throw new DomainException();
        }
        $hours = $payload['hours'] ?? null;
        $description = self::normalizedText($metadata[self::METADATA] ?? null);
        if (($payload['cause'] ?? null) !== 'wait' || ($payload['interrupted'] ?? null) !== false || (!is_int($hours) && !is_float($hours))
            || $hours <= 0 || $description === null || !is_string($metadata[WaitIngress::SESSION_METADATA] ?? null)
            || !hash_equals($metadata[WaitIngress::SESSION_METADATA], $sessionId)) {
            throw new DomainException();
        }

        $names = array_values(self::people($event, $metadata));
        $shown = array_slice($names, 0, self::MAX_NAMES);
        if (count($names) > count($shown)) {
            $shown[] = (count($names) - count($shown)) . ' more';
        }

        $wait = ['duration' => self::duration((float) $hours), 'player_description' => $description, 'people_nearby' => $shown];
        $history = self::beforeWait($event, (float) $hours);
        if ($history !== []) {
            $wait['before_wait'] = $history;
        }

        return $wait;
    }

    /**
     * Gives the narration of a told wait to the people who were nearby, so their histories hold how the time passed.
     *
     * It is one editor.event at the skip's own game time, with the same people admit() named, at most MAX_NAMES, party
     * first. Called inside the publish of the narrator's line, so the two are kept together; a load from before the wait
     * discards it with the skip.
     */
    public static function tell(string $playthroughId, string $requestId, string $text): void
    {
        $event = ContextEvent::findFirstByRequestId($playthroughId, $requestId);
        $metadata = $event?->getContextMetadata();
        $text = trim($text);
        if ($event === null || !is_array($metadata) || $text === '') {
            return;
        }
        $recipients = [];
        foreach (array_slice(array_keys(self::people($event, $metadata)), 0, self::MAX_NAMES) as $characterId) {
            $recipients[] = ['character_id' => $characterId, 'role' => 'recipient'];
        }
        if ($recipients === []) {
            return;
        }
        ContextEvent::record($playthroughId, ContextEventType::EditorEvent->value, $event->getGamets(), $event->getGametm(), null,
            $recipients, $event->getLocationId(), [], ['text' => $text], ['source' => self::FIELD], null, null,
            new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * The wait's party members and the NPCs the server resolved from its diary_nearby, by character ID, party first.
     * The narrator's own legacy NPC record and nameless rows are left out.
     *
     * @return array<int, string> Canonical names by character ID.
     */
    private static function people(ContextEvent $event, array $metadata): array
    {
        [$party] = WaitDiaries::nativeParty($event->getParty());
        [$nearby] = array_key_exists(WaitIngress::DIARY_NEARBY_METADATA, $metadata)
            ? WaitDiaries::resolvedNearby($metadata[WaitIngress::DIARY_NEARBY_METADATA]) : [[], 0];
        $people = [];
        foreach (array_values(array_unique([...$party, ...$nearby])) as $characterId) {
            $name = Npc::findByCharacterId($characterId)?->getCanonicalName();
            if (!is_string($name) || $name === '' || $name === NarratorAuthoring::DEFAULT_NAME) {
                continue;
            }
            $people[$characterId] = $name;
        }

        return $people;
    }

    /** Keep only the last visible scene lines the player witnessed in the game hour before the wait. */
    private static function beforeWait(ContextEvent $skip, float $hours): array
    {
        // The skip is stamped at its end. The game reports elapsed hours rounded to two decimals.
        $start = $skip->getGamets() - (int) round($hours * WorldManager::GAMETS_PER_DAY / 24);
        if ($start < 0 || $start >= $skip->getGamets()) {
            return [];
        }
        $request = new DialogueContextRequest(
            $skip->getPlaythroughId(), $start, $skip->getGametm(),
            maxEvents: 16, maxTokens: 800, maxAge: WorldManager::GAMETS_PER_HOUR, withoutIdleActions: true
        );
        $lines = ContextManager::createDefault()->recentHistory($request, withoutExpiring: true, playerWitnessed: true);
        $earlier = array_filter($lines, static fn (array $line): bool => $line['event_id'] < $skip->getId());

        return CommentHistory::lines($earlier, 8, $request->maxTokens);
    }

    /**
     * Says how long a wait lasted: minutes under an hour, else hours to one decimal.
     */
    public static function duration(float $hours): string
    {
        if ($hours < 1.0) {
            $minutes = max(1, (int) round($hours * 60));

            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }
        $rounded = round($hours, 1);
        $shown = fmod($rounded, 1.0) === 0.0 ? (string) (int) $rounded : (string) $rounded;

        return $shown === '1' ? '1 hour' : "{$shown} hours";
    }
}
