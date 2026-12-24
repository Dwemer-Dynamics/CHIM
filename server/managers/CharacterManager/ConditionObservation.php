<?php

/**
 * Checks the health, stamina and magicka the game read when the player spoke, and turns them into short descriptions for the prompt.
 *
 * The DLL reads them once when it sends the player's line (dialogue.request
 * condition_snapshot): the player's health and stamina and the listening
 * NPC's health, stamina and magicka, each as the current amount and the
 * maximum, with the session and game times of that request. A value the game
 * could not read is left out and stays unknown; it is never taken as healthy
 * or empty. The snapshot belongs to that one prompt: it is not stored as the
 * NPC's state and never describes any other actor.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use JsonException;

final class ConditionObservation
{
    // The largest canonical snapshot, in bytes of compact JSON.
    public const MAX_JSON_BYTES = 1024;

    // The values each actor may report; magicka only for the listener, since the player's is not used.
    private const ACTOR_STATS = ['player' => ['health', 'stamina'], 'listener' => ['health', 'stamina', 'magicka']];

    // Words for each value, from at least three quarters down to below one quarter of its maximum.
    private const BANDS = [
        'health' => ['near full', 'wounded', 'badly wounded', 'critically low'],
        'stamina' => ['little exertion', 'winded', 'exhausted', 'spent'],
        'magicka' => ['strong', 'middling', 'low', 'nearly depleted'],
    ];

    /**
     * Returns the snapshot checked and canonical: session_id, gamets, gametm, and player and listener when known.
     *
     * Each actor that is present names its owner_rid; a value it does not
     * hold is unknown. Each value has a finite current amount and a finite maximum
     * above zero. A current amount below zero or above the maximum is kept as
     * the game sent it. Numbers sent as text, true/false or null are refused.
     * Unknown keys are left out of the result, so they are never stored.
     *
     * @param string $field The request field that holds the snapshot, for error messages.
     * @return array{session_id: string, gamets: int, gametm: int, player?: array<string, mixed>, listener?: array<string, mixed>}
     * @throws InvalidArgumentException When the snapshot is not an object, a field is missing or invalid, or it is too large.
     */
    public static function canonical(mixed $snapshot, string $field): array
    {
        if (!self::isObject($snapshot)) {
            throw new InvalidArgumentException("The {$field} field must be an object.");
        }
        $session = is_string($snapshot['session_id'] ?? null) ? strtolower(trim($snapshot['session_id'])) : '';
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $session) !== 1) {
            throw new InvalidArgumentException("The {$field}.session_id field must be a UUID.");
        }
        foreach (['gamets', 'gametm'] as $time) {
            if (!is_int($snapshot[$time] ?? null) || $snapshot[$time] < 0) {
                throw new InvalidArgumentException("The {$field}.{$time} field must be a non-negative integer.");
            }
        }

        $canonical = ['session_id' => $session, 'gamets' => $snapshot['gamets'], 'gametm' => $snapshot['gametm']];
        foreach (self::ACTOR_STATS as $actor => $stats) {
            if (array_key_exists($actor, $snapshot)) {
                $canonical[$actor] = self::actor($snapshot[$actor], $stats, "{$field}.{$actor}");
            }
        }
        try {
            $bytes = strlen(json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("The {$field} field cannot be written as JSON.", 0, $exception);
        }
        if ($bytes > self::MAX_JSON_BYTES) {
            throw new InvalidArgumentException("The {$field} field is larger than " . self::MAX_JSON_BYTES . ' bytes.');
        }

        return $canonical;
    }

    /**
     * Returns the canonical rids a snapshot must name, as player and listener, or null when the line may carry none.
     *
     * Only a line the player speaks to another actor carries a condition snapshot.
     *
     * @return array{player: string, listener: string}|null
     */
    public static function owners(?string $speakerRid, ?string $listenerRid): ?array
    {
        $speaker = RuntimeId::tryParse($speakerRid);
        $listener = RuntimeId::tryParse($listenerRid);
        if ($speaker === null || !$speaker->isPlayer() || $listener === null || $listener->isPlayer()) {
            return null;
        }

        return ['player' => $speaker->value, 'listener' => $listener->value];
    }

    /**
     * Tells whether a canonical snapshot belongs to the request: its actors and its session and game times.
     *
     * @param array<string, mixed> $snapshot A canonical snapshot.
     * @param array{player: string, listener: string}|null $owners owners() of the request.
     */
    public static function fitsRequest(array $snapshot, ?array $owners, string $sessionId, int $gamets, int $gametm): bool
    {
        if ($owners === null || $snapshot['session_id'] !== $sessionId || $snapshot['gamets'] !== $gamets || $snapshot['gametm'] !== $gametm) {
            return false;
        }
        foreach (array_keys(self::ACTOR_STATS) as $actor) {
            if (isset($snapshot[$actor]) && $snapshot[$actor]['owner_rid'] !== $owners[$actor]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the snapshot to keep once plugins have changed the request, or null when it must be dropped.
     *
     * A snapshot is kept only when the game sent one, the line still goes
     * from the player to the same NPC, and the changed snapshot still has the
     * session, game times and actors the game read it for, and still fits the
     * changed request. One a plugin added, moved to another actor, gave an
     * actor the game did not read, or moved to other times is dropped, never
     * relabelled.
     *
     * @param array<string, mixed>|null $sent The canonical snapshot of the request as the game sent it.
     * @param array{player: string, listener: string}|null $ownersBefore owners() of the request as the game sent it.
     * @param array<string, mixed>|null $changed The canonical snapshot of the changed request.
     * @param array{player: string, listener: string}|null $ownersAfter owners() of the changed request.
     * @return array<string, mixed>|null
     */
    public static function afterPlugins(
        ?array $sent,
        ?array $ownersBefore,
        ?array $changed,
        ?array $ownersAfter,
        string $sessionId,
        int $gamets,
        int $gametm
    ): ?array {
        if ($sent === null || $changed === null || $ownersBefore === null || $ownersAfter !== $ownersBefore) {
            return null;
        }
        if (self::provenance($changed) !== self::provenance($sent)) {
            return null;
        }

        return self::fitsRequest($changed, $ownersAfter, $sessionId, $gamets, $gametm) ? $changed : null;
    }

    /**
     * Describes the known values of one actor of a canonical snapshot, such as ['health' => 'wounded']; [] when none is known.
     *
     * The share of the maximum is limited to 0..1 only for the words; the
     * numbers themselves are never written into the prompt.
     *
     * @param mixed $actor The snapshot's player or listener entry, or null when it is absent.
     * @return array<string, string>
     */
    public static function describe(mixed $actor): array
    {
        $descriptions = [];
        if (!is_array($actor)) {
            return $descriptions;
        }
        foreach (self::BANDS as $stat => $words) {
            $value = $actor[$stat] ?? null;
            if (!is_array($value) || !is_float($value['current'] ?? null) || !is_float($value['max'] ?? null) || $value['max'] <= 0.0) {
                continue;
            }
            $share = max(0.0, min(1.0, $value['current'] / $value['max']));
            $band = match (true) {
                $share >= 0.75 => 0,
                $share >= 0.5 => 1,
                $share >= 0.25 => 2,
                default => 3,
            };
            $descriptions[$stat] = $words[$band];
        }

        return $descriptions;
    }

    /**
     * Returns one actor of the snapshot checked and canonical: its owner_rid and the values it may report.
     *
     * @param list<string> $stats The values this actor may report.
     * @return array<string, mixed>
     * @throws InvalidArgumentException When the actor is not an object, has no owner_rid, or a value is invalid.
     */
    private static function actor(mixed $actor, array $stats, string $field): array
    {
        if (!self::isObject($actor)) {
            throw new InvalidArgumentException("The {$field} field must be an object.");
        }
        $owner = RuntimeId::tryParse($actor['owner_rid'] ?? null);
        if ($owner === null) {
            throw new InvalidArgumentException("The {$field}.owner_rid field must be a FormID.");
        }

        $canonical = ['owner_rid' => $owner->value];
        foreach ($stats as $stat) {
            if (!array_key_exists($stat, $actor)) {
                continue;
            }
            $value = $actor[$stat];
            if (!self::isObject($value) || !self::isFinite($value['current'] ?? null) || !self::isFinite($value['max'] ?? null) || $value['max'] <= 0) {
                throw new InvalidArgumentException("The {$field}.{$stat} field must hold a finite current number and a finite max above zero.");
            }
            $canonical[$stat] = ['current' => (float) $value['current'], 'max' => (float) $value['max']];
        }
        return $canonical;
    }

    /**
     * Returns what ties a snapshot to the moment and the actors it was read for.
     *
     * @param array<string, mixed> $snapshot A canonical snapshot.
     * @return list<mixed>
     */
    private static function provenance(array $snapshot): array
    {
        return [
            $snapshot['session_id'],
            $snapshot['gamets'],
            $snapshot['gametm'],
            $snapshot['player']['owner_rid'] ?? null,
            $snapshot['listener']['owner_rid'] ?? null,
        ];
    }

    /**
     * Tells whether a decoded JSON value is an object (an empty or keyed array), not a list.
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * Tells whether a value is a finite JSON number; numbers sent as text are refused.
     */
    private static function isFinite(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }
}
