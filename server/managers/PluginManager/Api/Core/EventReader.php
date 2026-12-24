<?php

/**
 * core()->events(): reads the newest context events of the active playthrough, in the shape of game.event.recorded,
 * and the tags the plugin stored on events; hides an event from the dialogue history or adds a note to it.
 *
 * A hide or a note is kept beside the event, never in it: core's event row never changes and no event is deleted.
 * They count only while the plugin is enabled, and deleting the plugin's data deletes them.
 *
 * delete() removes events for good, as the History page's delete does: it is in the edit audit with the channel
 * "plugin", and undoDelete() or the History page can put the events back for 30 days. Deletes stay when the plugin is
 * uninstalled.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\DbManager\Dao\EditArchiveDAO;
use Chim\Lib\Logger;
use Chim\Managers\ContextManager\ContextEventRemoval;
use LogicException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class EventReader
{
    private const MAX_LIMIT = 100;
    public const MAX_NOTE_LENGTH = 300;

    /**
     * Keeps the core service whose active playthrough every read uses, and the plugin whose tags tags() reads.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core, private readonly string $pluginId)
    {
    }

    /**
     * Returns the newest events up to now, newest first. Pending or cancelled dialogue and expired events are left out.
     *
     * @param list<string> $types Only these event types; [] means every type.
     * @param int|null $characterId Only events this character took part in.
     * @return list<array{eventId: int, playthroughId: string, eventType: string, gamets: int, charactersPresent: array,
     *     locationId: int|null, payload: array}>
     * @throws InvalidArgumentException When $limit is not 1 to 100 or a type is not a text.
     */
    public function recent(array $types = [], int $limit = 20, ?int $characterId = null): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('recent() reads 1 to ' . self::MAX_LIMIT . ' events.');
        }
        foreach ($types as $type) {
            if (!is_string($type) || $type === '') {
                throw new InvalidArgumentException('Each event type is a text.');
            }
        }
        $playthrough = $this->core->playthrough();
        if ($playthrough === null) {
            return [];
        }
        $events = ContextEvent::findHappened(
            $playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, $limit, $types === [] ? null : array_values($types), $characterId
        );

        return array_map(static fn (ContextEvent $event): array => [
            'eventId' => (int) $event->getId(),
            'playthroughId' => $event->getPlaythroughId(),
            'eventType' => $event->getEventType(),
            'gamets' => $event->getGamets(),
            'charactersPresent' => array_values($event->getCharactersPresent()),
            'locationId' => $event->getLocationId(),
            'payload' => $event->getPayload(),
        ], $events);
    }

    /**
     * Returns the tags this plugin stored on an event with core()->tagEvent(), oldest first; [] when it has none.
     *
     * Other plugins' tags are never returned.
     *
     * @return list<string>
     */
    public function tags(int $eventId): array
    {
        if ($eventId < 1) {
            return [];
        }
        Database::boot();

        return PluginDataDAO::eventTags($this->pluginId, $eventId);
    }

    /**
     * Leaves an event out of the dialogue history NPC prompts are written from, and tells whether the event exists.
     *
     * Any event may be hidden, core's own too. The event stays stored, and memories, diaries and readers still see it.
     */
    public function hide(int $eventId): bool
    {
        return $this->mark($eventId, true, false);
    }

    /**
     * Puts an event this plugin hid back in the dialogue history, and tells whether the event exists.
     */
    public function unhide(int $eventId): bool
    {
        return $this->mark($eventId, false, false);
    }

    /**
     * Adds this plugin's note to an event's line in the dialogue history, or removes it with null; tells whether the event exists.
     *
     * The note is shown in brackets after the line's text. Each plugin keeps one note per event; a new one replaces it.
     *
     * @throws InvalidArgumentException When the note is empty, longer than MAX_NOTE_LENGTH characters or holds control characters.
     */
    public function annotate(int $eventId, ?string $note): bool
    {
        if ($note !== null) {
            $note = trim($note);
            if ($note === '' || mb_strlen($note) > self::MAX_NOTE_LENGTH || preg_match('/\p{Cc}/u', $note) !== 0) {
                throw new InvalidArgumentException('A note is one line of 1 to ' . self::MAX_NOTE_LENGTH . ' characters.');
            }
        }

        return $this->mark($eventId, null, $note);
    }

    /**
     * Returns this plugin's hide and note on an event, or null when it has neither.
     *
     * @return array{hidden: bool, note: string|null}|null
     */
    public function marks(int $eventId): ?array
    {
        if ($eventId < 1) {
            return null;
        }
        Database::boot();

        return PluginDataDAO::eventMark($this->pluginId, $eventId);
    }

    /**
     * Stores this plugin's hide flag (null keeps it) and note (false keeps it) on an event.
     */
    private function mark(int $eventId, ?bool $hidden, string|false|null $note): bool
    {
        if ($eventId < 1) {
            return false;
        }
        Database::boot();

        return PluginDataDAO::markEvent($this->pluginId, $eventId, $hidden, $note, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /**
     * Deletes up to 200 events of the active playthrough under the History page's rules and says what happened to each.
     *
     * Events still in progress, or that a diary was written from (unless
     * $includeDiaries) are kept, with a reason. branch names the deletion for undoDelete().
     *
     * @param list<int> $eventIds
     * @return array{outcome: string, deleted?: list<string>, kept?: list<array{id: string, reason: string}>, absent?: list<string>, branch?: array<string, mixed>|null}
     * @throws LogicException When no playthrough is active.
     */
    public function delete(array $eventIds, bool $includeDiaries = false): array
    {
        $answer = ContextEventRemoval::remove($this->core->requirePlaythrough()['id'], $eventIds, $includeDiaries,
            EditArchiveDAO::CHANNEL_PLUGIN, null, 'event.delete.plugin');
        if (($answer['deleted'] ?? []) !== []) {
            Logger::log(Logger::INFO, 'Plugin:' . $this->pluginId, 'Events ' . implode(', ', $answer['deleted']) . ' deleted.');
        }

        return $answer;
    }

    /**
     * Puts back the events of one deletion, by the branch id delete() reported, and returns the answer.
     *
     * @return array<string, mixed>
     * @throws LogicException When no playthrough is active.
     */
    public function undoDelete(string $branchId): array
    {
        return ContextEventRemoval::undo($this->core->requirePlaythrough()['id'], $branchId, EditArchiveDAO::CHANNEL_PLUGIN, null);
    }
}
