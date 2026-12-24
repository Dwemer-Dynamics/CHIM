<?php

/**
 * Travel to: the answering NPC leads the way to one named place, through Background Life.
 *
 * The game attests the destinations, as it does for carriages: integer travel_to: 1 beside dialogue_actions: 1
 * on the original direct line, with travel_to_destinations: at most 25 places the player has discovered on the
 * map the NPC stands on, each exactly {rid, name, distance}. rid is the location's runtime ID. The server decodes
 * each one and keeps only game locations of the location catalog (BglDrive::attestedDestinations()), so the model
 * can choose only a place both sides know. The catalog names form a closed choice frozen for that line.
 *
 * Nothing goes out as a dialogue.action. Like return_back_home, the chosen place becomes a Background Life
 * dialogue drive bound to the reply's closing line (BglDrive::propose() with a dialogue binding), and the game
 * runs it through bgl.drive.for_dialogue once that line has played. The outcome is the drive's history row:
 * a rejection reason (unknown_place, already_there, going_home, too_tired) or the game's code
 * (no_free_slot, has_order, player_teammate, ...). It is offered to any NPC CHIM manages, with or without Background
 * Life, while the action is enabled in Configuration > Actions, and not within a minute of another dialogue drive.
 * Background Life only lends its travel slot: an NPC it does not drive is released at the destination.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\Entities\System\Npc;
use Chim\Managers\BglManager\BglDrive;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class TravelToAction
{
    /** The action name and the request flag. */
    public const ACTION = 'travel_to';

    /** Donor command names. */
    public const DONOR_NAMES = ['TravelTo', 'LeadTheWayTo'];

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'travel_to';

    /** The places the game attested for this line. */
    public const DESTINATIONS = 'travel_to_destinations';

    /** The resolver reply field for the chosen place's label. */
    public const TARGET_FIELD = 'action_target';

    /** The most places one line may attest. A longer list offers nothing. */
    public const MAX_DESTINATIONS = BglDrive::MAX_DESTINATIONS;

    public const SCOPES = ['npc'];

    private const MAX_NAME_BYTES = 160;

    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Lead the way to one named place.',
            'description' => 'Set off now to lead the player to one offered place, walking the whole way. '
                . 'Use it only when you agree to take the player there now. Name the place with the exact offered name.',
            'arguments' => [
                'target' => 'The exact name of one offered place.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
            ],
        ],
    ];

    /** @return list<array<string, mixed>> */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the attested places: each row exactly {rid, name, distance}, an eight-digit runtime ID, a usable name and a finite
     * distance of zero or more. A repeated runtime ID is left out. A list that is not a list, or is too long, offers nothing.
     *
     * @param array<string, mixed> $input
     * @return list<array{rid: string, name: string}>
     */
    public static function candidates(array $input): array
    {
        $rows = $input[self::DESTINATIONS] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_DESTINATIONS) {
            return [];
        }
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $keys = array_keys($row);
            sort($keys);
            if ($keys !== ['distance', 'name', 'rid']) {
                continue;
            }
            $rid = is_string($row['rid']) && preg_match('/\A[0-9A-Fa-f]{8}\z/', $row['rid']) === 1 ? RuntimeId::tryParse($row['rid']) : null;
            $name = is_string($row['name']) ? trim(preg_replace('/\s+/u', ' ', $row['name']) ?? '') : '';
            $distance = $row['distance'];
            if ($rid === null || $rid->isPlayer() || $name === '' || strlen($name) > self::MAX_NAME_BYTES
                || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $name) !== 0
                || (!is_int($distance) && !is_float($distance)) || !is_finite((float) $distance) || (float) $distance < 0) {
                continue;
            }
            $seen[$rid->value] = isset($seen[$rid->value]) ? null : ['rid' => $rid->value, 'name' => $name];
        }

        return array_values(array_filter($seen));
    }

    /**
     * Whether this NPC may be sent somewhere from dialogue now: active in CHIM and not already on its way home.
     * Background Life settings do not count; the action's own switch is checked with the other actions.
     */
    public static function available(
        int $characterId,
        string $playthroughId,
        ConfigManager $config = new ConfigManager(),
        ?BglDrive $drive = null,
    ): bool {
        if ($characterId <= 0 || (Npc::findActivation($characterId)['active'] ?? false) !== true) {
            return false;
        }
        $drive ??= new BglDrive($config);

        return !$drive->isGoingHome($drive->state($playthroughId, $characterId));
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{location_id: int, name: string}> $destinations
     * @return array<string, mixed>
     */
    public static function rowFor(array $row, array $destinations): array
    {
        return ActionChoices::withChoices($row, self::labels($destinations), 'places');
    }

    /**
     * @param list<array{location_id: int, name: string}> $destinations
     * @return list<string>
     */
    public static function labels(array $destinations): array
    {
        return ActionChoices::unique(array_column($destinations, 'name'));
    }

    /**
     * The one frozen destination an accepted reply names, or null. An item or amount names nothing.
     *
     * @param array<string, mixed> $reply
     * @param list<array{location_id: int, name: string}> $destinations
     * @return array{location_id: int, name: string}|null
     */
    public static function selection(array $reply, array $destinations): ?array
    {
        foreach (['action_item', 'item', 'mode'] as $field) {
            $value = $reply[$field] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) !== '')) {
                return null;
            }
        }
        $label = ActionChoices::pick($reply[self::TARGET_FIELD] ?? null, self::labels($destinations));
        if ($label === null) {
            return null;
        }
        foreach ($destinations as $destination) {
            if ($destination['name'] === $label) {
                return $destination;
            }
        }

        return null;
    }
}
