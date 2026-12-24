<?php

/**
 * core()->world(): reads where the player is, from the newest location event the game sent, and who the
 * game last saw around the player, and who holds each hold.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Core;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\OghmaManager\OghmaWorldState;

final class WorldReader
{
    /**
     * Keeps the core service whose active playthrough every read uses.
     *
     * @internal Built by core(); plugins never create it.
     */
    public function __construct(private readonly CoreService $core)
    {
    }

    // The event types whose characters present tell who was around the player.
    private const SCENE_EVENT_TYPES = ['dialogue', 'ambient_dialogue', 'menu_dialogue', 'location', 'npc.action', 'player.action'];

    /**
     * Returns the player's location, or null before the game reported one in the active playthrough.
     *
     * Fields the game did not send are null. It also gives what chim's location catalog knows about the place:
     * parentName (the location that holds it), town (the city or town it is in, itself included) and holdName (its
     * hold), each null when unknown. hold stays the hold name the game sent.
     *
     * @return array{locationId: int|null, name: string|null, hold: string|null, interior: bool|null, weather: string|null,
     *     parentName: string|null, town: string|null, holdName: string|null}|null
     */
    public function location(): ?array
    {
        $playthrough = $this->core->playthrough();
        $event = $playthrough === null ? null
            : ContextEvent::findHappened($playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, 1, ['location'])[0] ?? null;
        if ($event === null) {
            return null;
        }
        $payload = $event->getPayload();
        $place = $event->getLocationId() === null ? null : Location::placeOf($event->getLocationId());

        return [
            'locationId' => $event->getLocationId(),
            'name' => is_string($payload['name'] ?? null) ? $payload['name'] : null,
            'hold' => is_string($payload['hold'] ?? null) ? $payload['hold'] : null,
            'interior' => is_bool($payload['interior'] ?? null) ? $payload['interior'] : null,
            'weather' => is_string($payload['weather'] ?? null) ? $payload['weather'] : null,
            'parentName' => $place['parent']['name'] ?? null,
            'town' => $place['town']['name'] ?? null,
            'holdName' => $place['hold']['name'] ?? null,
        ];
    }

    /**
     * Returns who the game last saw around the player, outside any request, or null before it sent anything.
     *
     * It reads the newest event the game sent with the scene (a dialogue line, an overheard line, a location change or
     * an action), so it is as old as that event: gamets tells when. actors are the NPCs chim manages that were
     * present, as {characterId, name, rid, role}, the player left out; role is how the event listed them, such as
     * speaker, listener or present. others are the creatures and unmanaged actors a dialogue line saw nearby, as the
     * game listed them: {rid, name, distance?, is_creature, hostile, in_combat, dead, far} and the state flags it set.
     *
     * @return array{eventId: int, gamets: int, actors: list<array{characterId: int, name: string|null, rid: string|null, role: string}>,
     *     others: list<array<string, mixed>>}|null
     */
    public function nearbyActors(): ?array
    {
        $playthrough = $this->core->playthrough();
        $event = $playthrough === null ? null : ContextEvent::findHappened(
            $playthrough['id'], $playthrough['gamets'], $playthrough['gametm'], null, 1, self::SCENE_EVENT_TYPES
        )[0] ?? null;
        if ($event === null) {
            return null;
        }
        $actors = [];
        foreach ($event->getCharactersPresent() as $present) {
            $characterId = is_array($present) ? ($present['character_id'] ?? null) : null;
            if (!is_int($characterId) || isset($actors[$characterId])) {
                continue;
            }
            $actors[$characterId] = [
                'characterId' => $characterId,
                'name' => Npc::findByCharacterId($characterId)?->getCanonicalName(),
                'rid' => is_string($present['rid'] ?? null) ? $present['rid'] : null,
                'role' => is_string($present['role'] ?? null) ? $present['role'] : 'present',
            ];
        }
        $others = $event->getPayload()['nearby'] ?? [];

        return [
            'eventId' => (int) $event->getId(),
            'gamets' => $event->getGamets(),
            'actors' => array_values($actors),
            'others' => is_array($others) && array_is_list($others) ? $others : [],
        ];
    }

    /**
     * Returns each Civil War hold with its side, its Jarl and the player's bounty there, or [] without an active playthrough.
     *
     * It reads what World Oghma records from the game, as the World State panel does: side is "imperial" or "sons"
     * (the side the rules say held it when the war began, until the game reports a change); jarl is the sitting Jarl's
     * name, or null when none was reported or the Jarl is not a known candidate; bounty is the player's last reported
     * bounty there, or null. The game reports these only while World Oghma is on.
     *
     * @return list<array{name: string, side: string, jarl: string|null, bounty: int|null}>
     */
    public function holds(): array
    {
        if ($this->core->playthrough() === null) {
            return [];
        }

        return array_map(static fn (array $hold): array => [
            'name' => (string) $hold['name'],
            'side' => (string) $hold['side'],
            'jarl' => is_string($hold['jarl']['name'] ?? null) ? $hold['jarl']['name'] : null,
            'bounty' => is_int($hold['bounty'] ?? null) ? $hold['bounty'] : null,
        ], OghmaWorldState::describe()['holds']);
    }
}
