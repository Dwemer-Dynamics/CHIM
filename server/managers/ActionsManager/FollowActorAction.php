<?php

/**
 * Targeted follow: the answering NPC follows one other actor near the giver.
 *
 * Donor command Follow, HerikaServer core_action_seed.sql. It requires a target and dispatches
 * plugin_command with cooldown_seconds 60. functions.php describes the target as one NPC, actor
 * or being, preferring an exact name. chimResolveFollowTarget maps the player, the player name,
 * "me" and runtime id 00000014 to FollowPlayer@. AIAgentAIMind.Follow then calls stayAtPlace(npc, 1)
 * for the player and returns. That is the FollowPlayer package. This server already publishes that
 * as companion order follow_player, whose order quest holds the NPC with the player. An explicit player target uses that same native package with a Targeted Follow receipt and cooldown.
 *
 * Another actor uses the donor linked-ref Follow package. The game freezes nearby actors within
 * 1024 units of the giver as follow_actor_targets. This server does not start a package. It offers
 * the action with integer follow_actor: 1 beside dialogue_actions: 1 on the original direct line.
 * The model names one unique exposed actor. The published dialogue.action carries
 * result.follow_actor as exactly {target_rid}. A marked receipt uses the standard outcome report.
 * Rechat, a stale line, a cancel and an ambient turn publish nothing. An item or an amount does too.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;

use Chim\Managers\ReferenceResolver\RuntimeId;

final class FollowActorAction
{
    /** The action name, the request flag, and the dialogue.action field. */
    public const ACTION = 'follow_actor';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'Follow';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'follow_actor';

    /** Native nearby giver-relative snapshot, held outside stored dialogue. */
    public const TARGETS = 'follow_actor_targets';

    /** The dialogue.action object. It names one frozen actor. */
    public const RESULT_FIELD = 'follow_actor';

    /** Single-step reply field for the actor. Two-step mode fills it from target. */
    public const TARGET_FIELD = 'action_target';

    /** Donor nearby search radius, in game units, measured from the giver. */
    public const CANDIDATE_RANGE = 1024;

    /** Explicit player token. It selects the player when the native snapshot includes them. */
    public const PLAYER_TOKEN = 'player';

    /** Most rows one line may freeze. A longer list offers nothing. */
    public const MAX_TARGETS = 32;

    /** Shown while this line froze at least one eligible actor. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Follow one other person who is already here.',
            'description' => 'Follow one other person in this place, within 1024 units. '
                . 'Name that person with the exact offered name. '
                . 'For the player use the offered name or player. That uses the existing player follow package. '
                . 'Do not name yourself, an item, or an amount.',
            'arguments' => [
                'target' => 'The exact name or runtime ID of one offered actor, or player if offered. Never yourself.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
            ],
        ],
    ];

    public const COOLDOWN_SECONDS = 60;

    /** Whether the actor may receive a new targeted order at this game time. */
    public static function available(string $playthrough, int $characterId, int $gamets): bool
    {
        $last = ComeCloserIssuedDAO::latestGamets($playthrough, $characterId, $gamets, self::ACTION);
        if ($last === null) {
            return true;
        }
        $now = ComeCloserAction::inGameSeconds($gamets);
        $then = ComeCloserAction::inGameSeconds($last);

        // The window is the catalog's saved cooldown, else 60. Zero means no hold.
        return $now <= 0 || $then <= 0 || $now - $then >= ActionEligibility::cooldownSeconds(self::ACTION, self::COOLDOWN_SECONDS);
    }

    /** Claims the cooldown inside the same dialogue transaction as publication. */
    public static function claimIssued(string $playthrough, int $characterId, int $gamets): bool
    {
        if (!self::available($playthrough, $characterId, $gamets)) {
            return false;
        }
        ComeCloserIssuedDAO::record($playthrough, $characterId, $gamets, self::ACTION);

        return true;
    }

    /**
     * Returns the action for the prompt.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * The target list is frozen separately.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the other actors this line may follow.
     *
     * A row is kept only when it is exactly rid, name, player and distance. The actor must not be
     * the giver, its player flag must match its runtime id, and distance must be a finite int or
     * float from 0 through $range (1024 unless a caller such as attack allows farther rows). A repeated
     * runtime id is left out. The game sends only nearby actors.
     *
     * @param array<string, mixed> $input
     * @return list<array{rid: string, name: string}>
     */
    public static function candidates(array $input, string $ownerRid, float $range = self::CANDIDATE_RANGE): array
    {
        return self::snapshot($input, $ownerRid, $range);
    }

    /**
     * Returns the one frozen actor the text names, or null.
     *
     * An exact runtime id wins. Otherwise, require one unique exact name. Player aliases resolve by id.
     * The giver and a name shared by two rows do not match.
     *
     * @param list<array{rid: string, name: string}> $actors
     * @return array{rid: string, name: string}|null
     */
    public static function match(string $target, array $actors): ?array
    {
        $token = self::cleanName($target);
        if ($token === null) {
            return null;
        }
        if (in_array(strtolower($token), [self::PLAYER_TOKEN, 'me'], true)) {
            $token = RuntimeId::PLAYER;
        }
        if (preg_match('/^(.*?)\s*\[RefID:\s*([^\[\]]+)\]$/iu', $token, $parts) === 1) {
            $label = trim($parts[1]);
            $explicit = RuntimeId::tryParse(trim($parts[2]));
            if ($explicit === null) {
                return null;
            }
            $hits = array_values(array_filter(
                $actors,
                static fn (array $actor): bool => $actor['rid'] === $explicit->value
                    && ($label === '' || $actor['name'] === $label
                        || ($explicit->isPlayer() && in_array(strtolower($label), [self::PLAYER_TOKEN, 'me'], true)))
            ));

            return count($hits) === 1 ? $hits[0] : null;
        }
        $rid = RuntimeId::tryParse($token);
        if ($rid !== null) {
            $hits = array_values(array_filter(
                $actors,
                static fn (array $actor): bool => $actor['rid'] === $rid->value
            ));

            if ($hits !== [] || strlen($token) >= 8 || str_starts_with(strtolower($token), '0x')) {
                return count($hits) === 1 ? $hits[0] : null;
            }
        }
        $hits = array_values(array_filter(
            $actors,
            static fn (array $actor): bool => $actor['name'] === $token
        ));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Tells whether the reply used a field this action does not take, or missed its one target.
     *
     * Target is required, and only one spelling of it. An item or a nonzero amount drops the action.
     *
     * @param array<string, mixed> $reply
     */
    public static function hasRejectedArgument(array $reply): bool
    {
        if (self::filled($reply, 'mode') || self::filled($reply, 'item') || self::filled($reply, 'action_item')) {
            return true;
        }
        $amount = $reply['amount'] ?? null;
        if ($amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0) {
            return true;
        }
        $hasReplyTarget = self::filled($reply, self::TARGET_FIELD);
        $hasResolverTarget = self::filled($reply, 'target');

        return $hasReplyTarget === $hasResolverTarget;
    }

    /**
     * Resolves one reply against the frozen actors.
     *
     * A missing selection or an unsupported argument prevents publication.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string}> $actors
     * @return array{target_rid: string}|null
     */
    public static function selection(array $reply, array $actors): ?array
    {
        if (self::hasRejectedArgument($reply)) {
            return null;
        }
        $target = self::filled($reply, self::TARGET_FIELD) ? $reply[self::TARGET_FIELD] : ($reply['target'] ?? null);
        if (!is_string($target)) {
            return null;
        }
        $actor = self::match($target, $actors);
        if ($actor === null) {
            return null;
        }

        return ['target_rid' => $actor['rid']];
    }

    /**
     * Builds the dialogue.action object from a selection the frozen line accepted.
     *
     * @param array{target_rid: string} $selection
     * @return array{follow_actor: array{target_rid: string}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => ['target_rid' => $selection['target_rid']]];
    }

    /**
     * Clears a single-step choice that is not one frozen actor.
     *
     * The spoken words stay. A reply that did not choose this action is left as it is.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @param list<array{rid: string, name: string}> $actors
     * @return array<string, mixed>
     */
    public static function suppressReply(array $reply, array $model, bool $offered, array $actors): array
    {
        if (!$offered || ($reply['action'] ?? null) !== self::ACTION) {
            return $reply;
        }
        $chosen = self::selection($model, $actors);
        $kept = self::selection($reply, $actors);
        if (($model['action'] ?? null) !== self::ACTION || $chosen === null || $chosen !== $kept) {
            $reply['action'] = '';
        }

        return $reply;
    }

    /**
     * Writes the frozen names into the row the second call sees.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param list<array{rid: string, name: string}> $actors
     * @return array<string, array<string, mixed>>
     */
    public static function withOfferedTargets(array $rows, array $actors): array
    {
        if ($actors === [] || !isset($rows[self::ACTION])) {
            return $rows;
        }
        $row = $rows[self::ACTION];
        $names = self::nameList($actors);
        $description = rtrim((string) ($row['description'] ?? ''));
        $row['description'] = $description . ' Accepted people: ' . $names . '.';
        $arguments = is_array($row['arguments'] ?? null) ? $row['arguments'] : [];
        $arguments['target'] = 'One of these exact names: ' . $names . '. Player is accepted when present.';
        $row['arguments'] = $arguments;
        $rows[self::ACTION] = $row;

        return $rows;
    }

    /**
     * Renders the private selection for the single-step provider call.
     *
     * Names are included. Runtime ids are not.
     *
     * @param list<array{rid: string, name: string}> $actors
     */
    public static function providerChoices(array $actors): string
    {
        $choices = [
            'targets' => array_map(
                static fn (array $actor): array => ['name' => $actor['name']],
                $actors
            ),
        ];

        return '<follow_actor_choices>'
            . json_encode($choices, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE)
            . '</follow_actor_choices>';
    }

    /**
     * Keeps each uniquely identified eligible actor in the frozen list.
     *
     * A list that is not a list, or that is longer than the bound, offers nothing.
     *
     * @param array<string, mixed> $input
     * @return list<array{rid: string, name: string}>
     */
    private static function snapshot(array $input, string $ownerRid, float $range): array
    {
        $rows = $input[self::TARGETS] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_TARGETS) {
            return [];
        }
        $seen = [];
        foreach ($rows as $row) {
            $typed = self::typedRow($row, $ownerRid, $range);
            if ($typed === null) {
                continue;
            }
            $current = $seen[$typed['rid']] ?? null;
            if ($current === null) {
                $seen[$typed['rid']] = ['actor' => ['rid' => $typed['rid'], 'name' => $typed['name']], 'ambiguous' => false];
                continue;
            }
            $seen[$typed['rid']]['ambiguous'] = true;
        }
        $actors = [];
        foreach ($seen as $entry) {
            if ($entry['ambiguous'] === false) {
                $actors[] = $entry['actor'];
            }
        }

        return $actors;
    }

    /**
     * Returns one exact row, or null when the row is not one.
     *
     * Distance is a finite int or float from 0 through $range. A numeric string, a non-finite value,
     * and a number outside that range are left out even when rounding would bring the number inside.
     *
     * @return array{rid: string, name: string, player: bool}|null
     */
    private static function typedRow(mixed $row, string $ownerRid, float $range): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        $keys = array_keys($row);
        sort($keys);
        if ($keys !== ['distance', 'name', 'player', 'rid'] || !is_bool($row['player'])) {
            return null;
        }
        $rid = RuntimeId::tryParse(is_string($row['rid']) ? $row['rid'] : null);
        $name = self::cleanName($row['name']);
        $distance = $row['distance'];
        if ($rid === null || $name === null || $name !== $row['name']
            || (!is_int($distance) && !is_float($distance)) || !is_finite((float) $distance)
            || (float) $distance < 0 || (float) $distance > $range) {
            return null;
        }
        if ($row['player'] === true) {
            return $rid->isPlayer() ? ['rid' => $rid->value, 'name' => $name, 'player' => true] : null;
        }
        if ($rid->isPlayer() || $rid->value === $ownerRid || $rid->value === '00000000') {
            return null;
        }

        return ['rid' => $rid->value, 'name' => $name, 'player' => false];
    }

    /**
     * Returns a trimmed actor name, or null when it is empty or not usable text.
     */
    private static function cleanName(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '' || strlen($clean) > 160 || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $clean) !== 0) {
            return null;
        }

        return $clean;
    }

    /**
     * Tells whether a reply field carries a value this action would have to read.
     *
     * An empty string is unused.
     *
     * @param array<string, mixed> $reply
     */
    private static function filled(array $reply, string $field): bool
    {
        if (!array_key_exists($field, $reply)) {
            return false;
        }
        $value = $reply[$field];
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }

    /**
     * Renders the offered names as one JSON list the model can copy.
     *
     * @param list<array{rid: string, name: string}> $actors
     */
    private static function nameList(array $actors): string
    {
        $names = array_map(static fn (array $actor): string => $actor['name'], $actors);

        return json_encode($names, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
    }
}
