<?php

/**
 * Vampire feed: a vampire NPC drinks the blood of one helpless person nearby.
 *
 * The game offers it on the original direct player line, beside integer dialogue_actions: 1 and
 * action_receipts: 1, only while the answering NPC is a vampire (the Vampire keyword), awake, out of combat
 * and in its normal form, and only with at least one eligible victim. It sends vampire_feed: 1 and
 * vampire_feed_targets, a frozen list of exact {rid, name, state, distance} rows: never the player or the
 * answering NPC, a humanoid adult within 1024 units, and a state from STATES. Every vampire is offered the
 * action whenever someone is in reach. The model may name any listed person; the game refuses one that is
 * not helpless (bleeding out, restrained, unconscious, asleep or tied up) with target_unavailable.
 *
 * Offered on resolver lines only: the reply names an intent and ActionResolver picks one closed option
 * built from the frozen list. The published dialogue.action carries result.vampire_feed as exactly
 * {target_rid}. The game checks the feeder and the victim again, walks the feeder over, plays the
 * paired vanilla feeding animation and reports a receipt. Nothing is confirmed by the player. The action has
 * an enabled switch in action metadata, on by default. This server changes no game state itself.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\Entities\System\NpcActor;
use Chim\Lib\Logger;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Throwable;

final class VampireFeedAction
{
    /** The action name, the request flag, the health capability and the dialogue.action field. */
    public const ACTION = 'vampire_feed';

    /** Health capability. The game sends the flag and the targets only when it is JSON true. */
    public const CAPABILITY = 'vampire_feed';

    /** Frozen victims, held outside the request body before plugins run. */
    public const TARGETS = 'vampire_feed_targets';

    /** Reply field for the victim. The resolver fills it from target. */
    public const TARGET_FIELD = 'action_target';

    /** Private key on the resolver's copy of the row. It is never part of a prompt. */
    public const OFFER_KEY = 'vampire_feed_offer_targets';

    /** Resolver kind: one frozen victim. */
    public const RESOLUTION = 'vampire_feed';

    /** Most rows one line may freeze. A longer list offers nothing. */
    public const MAX_TARGETS = 16;

    /** Candidate radius, in game units, measured from the feeder. */
    public const CANDIDATE_RANGE = 1024;

    /** Victim states the game reports, with the words the prompt uses for each. */
    public const STATES = [
        'bleeding_out' => 'knocked down and bleeding out',
        'sleeping' => 'asleep',
        'restrained' => 'restrained',
        'unconscious' => 'unconscious',
        'tied' => 'tied up in the knees-bound pose',
        'awake' => 'awake and not helpless; the feed is refused',
    ];

    /** Reason codes the game reports on a receipt, shared with the client VampireFeed and its ActionReceipts allowlist. */
    public const RECEIPT_REASONS = [
        'applied' => ['fed'],
        'refused' => ['binding_mismatch', 'actors_unavailable', 'target_unavailable', 'actor_not_eligible', 'busy'],
        'cancelled' => ['superseded', 'load'],
        'failed' => ['helper_unavailable', 'idle_missing', 'out_of_reach', 'engine_refused'],
        'unknown' => ['not_observed', 'actor_lost'],
    ];

    private const ROW = [
        'name' => self::ACTION,
        'summary' => 'As a vampire, feed on one helpless person here, such as someone knocked down, restrained or asleep.',
        'description' => 'You are a vampire. Kneel over one helpless person here, someone knocked down and bleeding out or '
            . 'asleep, and drink their blood. It does not kill them, but it is a dark act that anyone who sees it will '
            . 'remember. Use it only when you truly mean to feed now, such as when you hunger, the player invites you to '
            . 'feed, or you take the blood of a beaten enemy. Name that person with the exact offered name. '
            . 'Never the player, yourself, an item or an amount.',
        'arguments' => [
            'target' => 'The exact name of one offered person. Never the player or yourself.',
        ],
        'fields' => [
            'target' => self::TARGET_FIELD,
        ],
    ];

    /**
     * Returns the prompt row as the action shows it before any offer.
     *
     * @return list<array<string, mixed>>
     */
    public static function actions(): array
    {
        return [self::ROW];
    }

    /**
     * Whether the server has the feeding NPC marked as a vampire: some stored link of its character says so.
     *
     * The game reports this with each npc.add, so the server decides the offer and the client never does.
     * An NPC the server does not know yet is not a vampire here.
     */
    public static function ownerIsVampire(string $ownerRid): bool
    {
        $resolution = RuntimeReferenceResolver::createDefault()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $ownerRid);
        if (!$resolution->isResolved() || $resolution->stableId === null) {
            return false;
        }
        foreach (NpcActor::findByCharacterId((int) $resolution->stableId) as $link) {
            if ($link->isVampire() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Whether the request names the flag or the targets, so the API strips them before plugins run.
     */
    public static function present(object $decoded): bool
    {
        return property_exists($decoded, self::CAPABILITY) || property_exists($decoded, self::TARGETS);
    }

    /**
     * Removes the flag and the targets from an array request.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function strip(array $input): array
    {
        unset($input[self::CAPABILITY], $input[self::TARGETS]);

        return $input;
    }

    /**
     * Returns the victims this line froze, or null when the line made no usable offer.
     *
     * The flag must be integer 1. A row must be exactly {rid, name, state, distance}: a runtime id that is
     * not the player, the answering NPC or 00000000, a clean name, a known state and a finite distance from 0
     * to 1024. A repeated runtime id drops every copy. A list that is not a list, or longer than the bound,
     * offers nothing.
     *
     * @param array<string, mixed> $input
     * @return array{targets: list<array{rid: string, name: string, state: string}>}|null
     */
    public static function offer(array $input, string $ownerRid): ?array
    {
        if (($input[self::CAPABILITY] ?? null) !== 1) {
            return null;
        }
        $rows = $input[self::TARGETS] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_TARGETS) {
            return null;
        }
        $seen = [];
        foreach ($rows as $row) {
            $typed = self::typedRow($row, $ownerRid);
            if ($typed === null) {
                continue;
            }
            if (isset($seen[$typed['rid']])) {
                $seen[$typed['rid']] = null;
                continue;
            }
            $seen[$typed['rid']] = $typed;
        }
        $targets = array_values(array_filter($seen, static fn (?array $target): bool => $target !== null));

        return $targets === [] ? null : ['targets' => $targets];
    }

    /**
     * Reads the enabled flag and model text from metadata, or null when it cannot be applied.
     *
     * A stored row the declaration rejects blocks the action.
     *
     * @return array{enabled: bool, summary: string, description: string}|null
     */
    public static function readPolicy(): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, self::ACTION);
        if ($definition === null) {
            return null;
        }
        try {
            $row = ActionMetadataDAO::readOverride(ActionMetadata::OWNER, self::ACTION);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'VampireFeedAction', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $stored = $row === null ? [] : $row['overrides'];
        if ($row !== null && (!is_array($stored) || ($stored !== [] && array_is_list($stored)))) {
            return null;
        }
        foreach (ActionMetadata::problems($definition, $stored) as $problem) {
            if (in_array($problem['field'] ?? '', ['', 'enabled'], true)) {
                return null;
            }
        }
        $projected = ActionMetadata::project($definition, 0, $stored);
        $enabled = $projected['fields']['enabled']['effective'] ?? null;
        $summary = $projected['fields']['summary']['effective'] ?? null;
        $description = $projected['fields']['description']['effective'] ?? null;
        if (!is_bool($enabled) || !is_string($summary) || $summary === '' || !is_string($description) || $description === '') {
            return null;
        }

        return ['enabled' => $enabled, 'summary' => $summary, 'description' => $description];
    }

    /**
     * Returns the prompt row for an offered and enabled feed, with the frozen victims and their states.
     *
     * @param array{targets: list<array{rid: string, name: string, state: string}>}|null $offer
     * @param array{enabled: bool, summary: string, description: string}|null $policy
     * @return list<array<string, mixed>>
     */
    public static function offeredRows(?array $offer, ?array $policy): array
    {
        if ($offer === null || $offer['targets'] === [] || !is_array($policy) || $policy['enabled'] !== true) {
            return [];
        }
        $row = self::ROW;
        $row['summary'] = $policy['summary'];
        $states = array_map(
            static fn (array $target): string => $target['name'] . ' (' . self::STATES[$target['state']] . ')',
            $offer['targets']
        );
        $row['description'] = rtrim($policy['description']) . ' People here: ' . implode(', ', $states) . '.';
        $row['arguments']['target'] = 'One of these exact names: ' . self::nameList($offer['targets']) . '.';

        return [$row];
    }

    /**
     * Attaches the frozen victims to the resolver's copy of the row. The prompt rows are not changed.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array{rid: string, name: string, state: string}> $targets
     * @return list<array<string, mixed>>
     */
    public static function withResolverTargets(array $rows, array $targets): array
    {
        foreach ($rows as $index => $row) {
            if (is_array($row) && ($row['name'] ?? null) === self::ACTION) {
                $rows[$index][self::OFFER_KEY] = $targets;
            }
        }

        return $rows;
    }

    /**
     * Returns the frozen victims the resolver's row carries.
     *
     * @param array<string, mixed> $row
     * @return list<array{rid: string, name: string}>
     */
    public static function resolverTargets(array $row): array
    {
        $targets = $row[self::OFFER_KEY] ?? null;
        if (!is_array($targets) || !array_is_list($targets)) {
            return [];
        }

        return array_values(array_filter(
            $targets,
            static fn (mixed $target): bool => is_array($target) && is_string($target['rid'] ?? null) && is_string($target['name'] ?? null)
        ));
    }

    /**
     * Resolves one reply against the frozen victims.
     *
     * Exactly one victim and nothing else. The player alias never matches, since no row is the player.
     * An item, a mode or a nonzero amount drops the action.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string}> $targets
     * @return array{target_rid: string}|null
     */
    public static function selection(array $reply, array $targets): ?array
    {
        if (self::filled($reply, 'mode') || self::filled($reply, 'item') || self::filled($reply, 'action_item')) {
            return null;
        }
        $amount = $reply['amount'] ?? null;
        if ($amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0) {
            return null;
        }
        $replyTarget = self::filled($reply, self::TARGET_FIELD);
        $resolverTarget = self::filled($reply, 'target');
        if ($replyTarget === $resolverTarget) {
            return null;
        }
        $target = $replyTarget ? $reply[self::TARGET_FIELD] : $reply['target'];
        if (!is_string($target)) {
            return null;
        }
        $actor = FollowActorAction::match($target, $targets);
        if ($actor === null || $actor['rid'] === RuntimeId::PLAYER) {
            return null;
        }

        return ['target_rid' => $actor['rid']];
    }

    /**
     * Builds the dialogue.action object from a checked selection.
     *
     * @param array{target_rid: string} $selection
     * @return array{vampire_feed: array{target_rid: string}}
     */
    public static function result(array $selection): array
    {
        return [self::ACTION => ['target_rid' => $selection['target_rid']]];
    }

    /**
     * Whether a dialogue.action's fields are exactly one feed result the receipt route may mark.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        if ($action !== self::ACTION || count($fields) !== 1) {
            return false;
        }
        $result = $fields[self::ACTION] ?? null;

        return is_array($result) && array_keys($result) === ['target_rid'] && is_string($result['target_rid'])
            && preg_match('/\A[0-9A-F]{8}\z/', $result['target_rid']) === 1
            && $result['target_rid'] !== '00000000' && $result['target_rid'] !== RuntimeId::PLAYER;
    }

    /**
     * Returns one exact victim row, or null when the row is not one.
     *
     * @return array{rid: string, name: string, state: string}|null
     */
    private static function typedRow(mixed $row, string $ownerRid): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        $keys = array_keys($row);
        sort($keys);
        if ($keys !== ['distance', 'name', 'rid', 'state']) {
            return null;
        }
        $rid = RuntimeId::tryParse(is_string($row['rid']) ? $row['rid'] : null);
        $name = is_string($row['name']) ? trim(preg_replace('/\s+/u', ' ', $row['name']) ?? '') : '';
        $state = $row['state'];
        $distance = $row['distance'];
        if ($rid === null || $rid->isPlayer() || $rid->value === $ownerRid || $rid->value === '00000000'
            || $name === '' || $name !== $row['name'] || strlen($name) > 160 || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $name) !== 0
            || !is_string($state) || !isset(self::STATES[$state])
            || (!is_int($distance) && !is_float($distance)) || !is_finite((float) $distance)
            || (float) $distance < 0 || (float) $distance > self::CANDIDATE_RANGE) {
            return null;
        }

        return ['rid' => $rid->value, 'name' => $name, 'state' => $state];
    }

    /**
     * Tells whether a reply field carries a value this action would have to read. An empty string is unused.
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
     * @param list<array{rid: string, name: string, state: string}> $targets
     */
    private static function nameList(array $targets): string
    {
        return json_encode(
            array_map(static fn (array $target): string => $target['name'], $targets),
            JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE
        );
    }
}
