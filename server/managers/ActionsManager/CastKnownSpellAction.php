<?php

/**
 * Known-spell cast for the NPC the player speaks to directly.
 *
 * The game sends integer cast_spell 1 and one cast_spell_offer on the original line. This server
 * reads the answering NPC from that line, freezes the offer with CastSpellOffer, and never treats
 * a field named eligible as the decision. The model names cast_known_spell. A spell matches an
 * exact form, then one exact name. Two rows with that name match nothing. Direct and two-step
 * both end at the same frozen selection. In the NPC reply, me is not the player: the target
 * is the word player or one exact offered actor. On the player's line, me names the player after
 * on, at, onto, upon, against, toward, or towards. for me does not. The action is listed only
 * when this same line also sends integer cast_spell_executor 1 and bound action receipts.
 * A receipt names that frozen selection again
 * and one closed outcome. A cast is published only when that selection is complete enough to mark.
 * Director and Rechat are not part of this action.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\Logger;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Throwable;

final class CastKnownSpellAction
{
    /** The action name and the dialogue.action field. */
    public const ACTION = 'cast_known_spell';

    /** Donor function name. The request flag uses a different spelling. */
    public const DONOR_NAME = 'CastSpell';

    /** Advertised client flag. Integer 1 only. This is not the action name. */
    public const CAPABILITY = 'cast_spell';

    /**
     * Client execution flag. Integer 1 only, on the same original line as the offer and action receipts.
     * The prompt stays empty until the client sends this. Offer capture does not turn it on.
     */
    public const EXECUTOR = 'cast_spell_executor';

    /**
     * Closed receipt outcomes. A location cast cannot be applied.
     *
     * Applied keeps its witness: cast_witnessed on the caster, effect_witnessed on an actor.
     * Failed stays dispatch_not_run, the helper never ran. Unknown stays dispatch_confirmed,
     * the cast was dispatched and that witness did not prove it. Those three do not share a reason.
     * Cancelled is superseded: the executor dropped the token before Spell.Cast was accepted.
     * Expired is lifetime: the observation window closed without that proof. A load is not a
     * receipt. The executor discards it.
     *
     * @var array<string, list<string>>
     */
    public const RECEIPT_REASONS = [
        'refused' => ['unknown_spell', 'target_unreachable', 'wrong_delivery', 'combat', 'bleedout'],
        'failed' => ['dispatch_not_run'],
        'unknown' => ['dispatch_confirmed'],
        'applied' => ['cast_witnessed', 'effect_witnessed'],
        'cancelled' => ['superseded'],
        'expired' => ['lifetime'],
    ];

    /** Captured offer, held outside the stored request. */
    public const FIELD = CastSpellOffer::FIELD;

    /** Single-step spell field. Two-step mode fills it from item. */
    public const ITEM_FIELD = 'action_item';

    /** Single-step target field. Two-step mode fills it from target. */
    public const TARGET_FIELD = 'action_target';

    /** Result object on dialogue.action. Its shape is CastSpellOffer::selection. */
    public const RESULT_FIELD = self::ACTION;

    /** Most two-step pairs added for one line. More than this is not a guess. */
    public const MAX_RESOLVER_OPTIONS = 8;

    /** Shown when this line froze at least one fire-and-forget spell. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Cast one spell you already know.',
            'description' => 'Cast one fire-and-forget spell from the offered list. '
                . 'Name that spell with its exact offered name. '
                . 'A spell on yourself has no target. '
                . 'A spell on someone else uses that person\'s exact offered name, or player for the player. '
                . 'The word me is not the player. '
                . 'A spell at a place uses self or one offered person as the place. '
                . 'Do not invent a spell, a person, or a place.',
            'arguments' => [
                'item' => 'The exact name of one offered spell.',
                'target' => 'The exact name of one offered person, player, or self. Leave this out when the spell is on yourself.',
            ],
            'fields' => [
                'item' => self::ITEM_FIELD,
                'target' => self::TARGET_FIELD,
            ],
        ],
    ];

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
     * The offer is frozen separately. The actor is the listener on that line.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the server turn for this line, or null when the actor is not that line's listener.
     *
     * $actorRid is the answering NPC the server already resolved. It is not copied from the offer.
     *
     * @param array<string, mixed> $input
     * @return array{actor_rid: string, playthrough_id: string, session_id: string, chain_id: string, gamets: int, gametm: int}|null
     */
    public static function turn(array $input, string $actorRid): ?array
    {
        $origin = self::origin($input);
        if ($origin === null || ($origin['owner_rid'] ?? null) !== $actorRid || $actorRid === '') {
            return null;
        }

        return [
            'actor_rid' => $actorRid,
            'playthrough_id' => $origin['playthrough_id'],
            'session_id' => $origin['session_id'],
            'chain_id' => $origin['chain_id'],
            'gamets' => $origin['gamets'],
            'gametm' => $origin['gametm'],
        ];
    }

    /**
     * Freezes the offer for the server-resolved actor, or null when it cannot be used.
     *
     * The caller has already decided the line advertised integer cast_spell 1. Eligibility is that
     * decision, passed separately from the request. A matching field on the offer or the turn is ignored.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function capture(array $input, string $actorRid): ?array
    {
        $turn = self::turn($input, $actorRid);
        if ($turn === null) {
            return null;
        }

        return CastSpellOffer::freeze($input[self::FIELD] ?? null, $turn, true);
    }

    /**
     * Tells whether the frozen offer still lists a spell the model can name.
     *
     * @param array<string, mixed> $frozen
     */
    public static function hasSpell(array $frozen): bool
    {
        return is_array($frozen['spells'] ?? null) && $frozen['spells'] !== [];
    }

    /**
     * Tells whether this line may list the action.
     *
     * $executorFlag is the raw client value. Only the integer 1 counts. Receipts must still be
     * bound to this same answering NPC after the request is read again. Either miss keeps the
     * action out of the prompt and out of the published message.
     */
    public static function mayAdvertise(mixed $executorFlag, bool $receiptsSameLine): bool
    {
        return $executorFlag === 1 && $receiptsSameLine;
    }

    /**
     * Returns the published selection when it has the exact stored shape, or null.
     *
     * The shape is the one CastSpellOffer::selection returns. No other field is part of the cast.
     *
     * @return array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string}|null
     */
    public static function published(mixed $selection): ?array
    {
        return is_array($selection) ? self::canonicalSelection($selection) : null;
    }

    /**
     * Returns the selection named by a receipt, or null when those fields are not one published cast.
     *
     * Only the four identity fields are read. A self cast has no target. A location at the caster
     * uses anchor self and no target form. An actor location names one target form.
     *
     * @param array<string, mixed> $report
     * @return array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string}|null
     */
    public static function reportSelection(array $report): ?array
    {
        $selection = [];
        foreach (['anchor_kind', 'spell_rid', 'target_kind', 'target_rid'] as $key) {
            if (array_key_exists($key, $report)) {
                $selection[$key] = $report[$key];
            }
        }

        return self::canonicalSelection($selection);
    }

    /**
     * Tells whether two selections are the same cast. Key order does not matter.
     *
     * @param array<string, mixed> $left
     * @param array<string, mixed> $right
     */
    public static function sameSelection(array $left, array $right): bool
    {
        $canon = static function (array $selection): array {
            ksort($selection);

            return $selection;
        };

        return $canon($left) === $canon($right);
    }

    /**
     * Tells whether this outcome and reason are allowed for the published target.
     *
     * Applied is cast_witnessed on the caster and effect_witnessed on an actor.
     * A location cast has no applied report. Failed and unknown keep their own reasons.
     * Cancelled and expired do not reuse those reasons. Any other outcome uses only its own list.
     *
     * @param array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string} $selection
     */
    public static function acceptsReport(array $selection, string $outcome, ?string $reason): bool
    {
        $reasons = self::RECEIPT_REASONS[$outcome] ?? null;
        if ($reasons === null || !is_string($reason) || !in_array($reason, $reasons, true)) {
            return false;
        }
        if ($outcome !== 'applied') {
            return true;
        }
        $kind = $selection['target_kind'] ?? null;
        if ($kind === 'self') {
            return $reason === 'cast_witnessed';
        }
        if ($kind === 'actor') {
            return $reason === 'effect_witnessed';
        }

        return false;
    }

    /**
     * Returns one canonical selection, or null when the keys are not that one shape.
     *
     * @param array<mixed> $selection
     * @return array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string}|null
     */
    private static function canonicalSelection(array $selection): ?array
    {
        if (array_is_list($selection)) {
            return null;
        }
        $keys = array_keys($selection);
        sort($keys);
        $spell = self::receiptForm($selection['spell_rid'] ?? null);
        $kind = $selection['target_kind'] ?? null;
        if ($spell === null || !is_string($kind)) {
            return null;
        }
        if ($keys === ['spell_rid', 'target_kind'] && $kind === 'self') {
            return ['spell_rid' => $spell, 'target_kind' => 'self'];
        }
        $target = self::receiptForm($selection['target_rid'] ?? null);
        if ($keys === ['spell_rid', 'target_kind', 'target_rid'] && $kind === 'actor' && $target !== null) {
            return ['spell_rid' => $spell, 'target_kind' => 'actor', 'target_rid' => $target];
        }
        $anchor = $selection['anchor_kind'] ?? null;
        if ($kind !== 'location' || !is_string($anchor)) {
            return null;
        }
        if ($keys === ['anchor_kind', 'spell_rid', 'target_kind'] && $anchor === 'self') {
            return ['spell_rid' => $spell, 'target_kind' => 'location', 'anchor_kind' => 'self'];
        }
        if ($keys === ['anchor_kind', 'spell_rid', 'target_kind', 'target_rid'] && $anchor === 'actor' && $target !== null) {
            return [
                'spell_rid' => $spell,
                'target_kind' => 'location',
                'anchor_kind' => 'actor',
                'target_rid' => $target,
            ];
        }

        return null;
    }

    /**
     * Returns an eight-digit form, or null. A 0x prefix and 00000000 are not the frozen identity.
     */
    private static function receiptForm(mixed $rid): ?string
    {
        if (!is_string($rid) || strlen($rid) !== 8 || preg_match('/\A[0-9A-Fa-f]{8}\z/', $rid) !== 1) {
            return null;
        }
        $form = strtoupper($rid);

        return $form === '00000000' ? null : $form;
    }

    /**
     * Reads the effective cast_known_spell text policy once.
     *
     * No stored row keeps the action enabled, with the summary and description written above.
     * A database error, or a stored enabled value the declaration rejects, returns null.
     * The caller then does not offer or publish the cast.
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
            Logger::log(Logger::ERROR, 'CastKnownSpell', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $stored = $row === null ? [] : $row['overrides'];
        $present = $row !== null;
        if ($present && (!is_array($stored) || ($stored !== [] && array_is_list($stored)))) {
            return null;
        }
        if (!$present) {
            $stored = [];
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
     * Copies the offered row with the effective summary and description, or leaves the row out.
     *
     * A null policy, or enabled false, removes only this action. Every other row is copied unchanged.
     *
     * @param list<array<string, mixed>> $rows
     * @param array{enabled: bool, summary: string, description: string}|null $policy
     * @return list<array<string, mixed>>
     */
    public static function rowsForOffer(array $rows, ?array $policy): array
    {
        $offered = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['name'] ?? null) !== self::ACTION) {
                $offered[] = $row;
                continue;
            }
            if ($policy === null || $policy['enabled'] !== true) {
                continue;
            }
            $builtin = self::ACTIONS[0];
            if ($policy['summary'] !== $builtin['summary']) {
                $row['summary'] = $policy['summary'];
            }
            if ($policy['description'] !== $builtin['description']) {
                $row['description'] = $policy['description'];
            }
            $offered[] = $row;
        }

        return $offered;
    }

    /**
     * Tells whether the reply used a field this action does not take, or missed its spell.
     *
     * The spell is required, and only one spelling of it. The target may be absent. An amount or a mode drops the action.
     *
     * @param array<string, mixed> $reply
     */
    public static function hasRejectedArgument(array $reply): bool
    {
        if (self::filled($reply, 'mode')) {
            return true;
        }
        $amount = $reply['amount'] ?? null;
        if ($amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0) {
            return true;
        }
        $hasItem = self::filled($reply, self::ITEM_FIELD);
        $hasResolverItem = self::filled($reply, 'item');
        if ($hasItem === $hasResolverItem) {
            return true;
        }
        $hasTarget = self::filled($reply, self::TARGET_FIELD);
        $hasResolverTarget = self::filled($reply, 'target');

        return $hasTarget && $hasResolverTarget;
    }

    /**
     * Resolves one reply against the frozen offer, or null when the pair is not permitted.
     *
     * The offer is frozen again for this turn. An exact form wins. A name shared by two spells
     * or two actors matches nothing. Self has no target. A location at the caster uses self.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $frozen
     * @param array<string, mixed> $turn Server turn identity. actor_rid is the resolved answering NPC.
     * @param bool $eligible Server decision. A turn field of the same name is ignored.
     * @return array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string}|null
     */
    public static function selection(array $reply, array $frozen, array $turn, bool $eligible): ?array
    {
        if (self::hasRejectedArgument($reply)) {
            return null;
        }
        $checked = CastSpellOffer::freeze($frozen, $turn, $eligible);
        if ($checked === null) {
            return null;
        }
        $spellText = self::filled($reply, self::ITEM_FIELD) ? $reply[self::ITEM_FIELD] : ($reply['item'] ?? null);
        $targetText = self::filled($reply, self::TARGET_FIELD) ? $reply[self::TARGET_FIELD] : ($reply['target'] ?? null);
        if (!is_string($spellText)) {
            return null;
        }
        $spell = self::matchSpell($spellText, $checked['spells']);
        if ($spell === null) {
            return null;
        }
        $choice = self::choiceFor($spell, is_string($targetText) ? $targetText : null, $checked['targets']);
        if ($choice === null) {
            return null;
        }

        return CastSpellOffer::selection($checked, $choice, $turn, $eligible);
    }

    /**
     * Builds the dialogue.action object from a selection the frozen offer accepted.
     *
     * @param array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string} $selection
     * @return array{cast_known_spell: array{spell_rid: string, target_kind: string, anchor_kind?: string, target_rid?: string}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => $selection];
    }

    /**
     * Returns the one dialogue.action for a complete cast, or null.
     *
     * An empty selection, an extra field, or any shape a receipt cannot mark is not published.
     * The caller still adds the shared receipt mark. Other actions keep their own return.
     *
     * @param array<string, mixed> $fields
     * @return array{action: string, fields: array<string, mixed>}|null
     */
    public static function publication(array $fields): ?array
    {
        $resolved = ['action' => self::ACTION, 'fields' => $fields];

        return ActionReceipt::covers($resolved) ? $resolved : null;
    }

    /**
     * Clears a choice that is not one permitted pair.
     *
     * The spoken words stay. A reply that did not choose this action is left as it is.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @param array<string, mixed> $frozen
     * @param array<string, mixed> $turn
     * @return array<string, mixed>
     */
    public static function suppressReply(array $reply, array $model, bool $offered, array $frozen, array $turn, bool $eligible): array
    {
        if (!$offered || ($reply['action'] ?? null) !== self::ACTION) {
            return $reply;
        }
        $chosen = self::selection($model, $frozen, $turn, $eligible);
        $kept = self::selection($reply, $frozen, $turn, $eligible);
        if (($model['action'] ?? null) !== self::ACTION || $chosen === null || $chosen !== $kept) {
            $reply['action'] = '';
        }

        return $reply;
    }

    /**
     * Returns the two-step pairs the player's line names, or none when the line is not exact.
     *
     * Spells the line does not name are not guessed. A name that hits two rows, or more pairs
     * than the choice can keep beside the other actions, returns nothing.
     *
     * @param array<string, mixed> $offer
     * @param array<string, mixed> $turn
     * @return list<array{action: string, target: string, item: string, amount: int}>
     */
    public static function expandedAnswers(array $offer, string $playerText, array $turn): array
    {
        $frozen = CastSpellOffer::freeze($offer, $turn, true);
        if ($frozen === null) {
            return [];
        }
        $spells = self::spellsNamed($frozen['spells'], $playerText);
        if ($spells === null || $spells === []) {
            return [];
        }
        $answers = [];
        foreach ($spells as $spell) {
            $pairs = self::pairsFor($spell, $frozen['targets'], $playerText);
            if ($pairs === null) {
                return [];
            }
            foreach ($pairs as $pair) {
                $answers[] = $pair;
            }
            if (count($answers) > self::MAX_RESOLVER_OPTIONS) {
                return [];
            }
        }

        return $answers;
    }

    /**
     * Renders the private selection for the single-step provider call.
     *
     * Names are included. Runtime ids are not. A name shared by two rows is left out.
     *
     * @param array<string, mixed> $frozen
     */
    public static function providerChoices(array $frozen): string
    {
        $choices = [
            'spells' => self::uniqueNames(is_array($frozen['spells'] ?? null) ? $frozen['spells'] : []),
            'targets' => self::uniqueNames(is_array($frozen['targets'] ?? null) ? $frozen['targets'] : []),
        ];

        return '<cast_known_spell_choices>'
            . json_encode($choices, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE)
            . '</cast_known_spell_choices>';
    }

    /**
     * Returns the one offered spell the text names, or null.
     *
     * An exact eight-digit form wins. Otherwise one unique exact name is required.
     *
     * @param list<array<string, mixed>> $spells
     * @return array<string, mixed>|null
     */
    private static function matchSpell(string $text, array $spells): ?array
    {
        $token = self::cleanName($text);
        if ($token === null) {
            return null;
        }
        if (preg_match('/^(.*?)\s*\[RefID:\s*([^\[\]]+)\]$/iu', $token, $parts) === 1) {
            $label = trim($parts[1]);
            $form = self::exactForm(trim($parts[2]));
            if ($form === null) {
                return null;
            }
            $hits = array_values(array_filter(
                $spells,
                static fn (array $spell): bool => ($spell['rid'] ?? null) === $form
                    && ($label === '' || ($spell['name'] ?? null) === $label)
            ));

            return count($hits) === 1 ? $hits[0] : null;
        }
        $form = self::exactForm($token);
        if ($form !== null) {
            $hits = array_values(array_filter(
                $spells,
                static fn (array $spell): bool => ($spell['rid'] ?? null) === $form
            ));

            return count($hits) === 1 ? $hits[0] : null;
        }
        $hits = array_values(array_filter(
            $spells,
            static fn (array $spell): bool => ($spell['name'] ?? null) === $token
        ));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Returns the choice object for one spell and optional target text, or null.
     *
     * @param array<string, mixed> $spell
     * @param list<array<string, mixed>> $targets
     * @return array<string, mixed>|null
     */
    private static function choiceFor(array $spell, ?string $targetText, array $targets): ?array
    {
        $rid = $spell['rid'] ?? null;
        $delivery = $spell['delivery'] ?? null;
        if (!is_string($rid) || !is_string($delivery)) {
            return null;
        }
        if ($delivery === 'self') {
            return $targetText === null ? ['spell_rid' => $rid, 'target_kind' => 'self'] : null;
        }
        if ($targetText === null) {
            return null;
        }
        $token = self::cleanName($targetText);
        if ($token === null) {
            return null;
        }
        if ($delivery === 'target_location' && in_array(strtolower($token), ['self', 'myself'], true)) {
            return ['spell_rid' => $rid, 'target_kind' => 'location', 'anchor_kind' => 'self'];
        }
        if (in_array(strtolower($token), ['self', 'myself'], true)) {
            return null;
        }
        $actor = self::matchActor($token, $targets);
        if ($actor === null) {
            return null;
        }
        if ($delivery === 'target_location') {
            return [
                'spell_rid' => $rid,
                'target_kind' => 'location',
                'anchor_kind' => 'actor',
                'target_rid' => $actor,
            ];
        }
        if (!in_array($delivery, ['touch', 'aimed', 'target_actor'], true)) {
            return null;
        }

        return ['spell_rid' => $rid, 'target_kind' => 'actor', 'target_rid' => $actor];
    }

    /**
     * Returns one listed actor form, or null when the text is not one exact actor.
     *
     * The word player selects the player only when that row is listed. The word me does not.
     * A shared name selects nobody.
     *
     * @param list<array<string, mixed>> $targets
     */
    private static function matchActor(string $token, array $targets): ?string
    {
        if (strtolower($token) === 'player') {
            $token = RuntimeId::PLAYER;
        }
        if (preg_match('/^(.*?)\s*\[RefID:\s*([^\[\]]+)\]$/iu', $token, $parts) === 1) {
            $label = trim($parts[1]);
            $form = self::exactForm(trim($parts[2]));
            if ($form === null) {
                return null;
            }
            $hits = array_values(array_filter(
                $targets,
                static fn (array $actor): bool => ($actor['rid'] ?? null) === $form
                    && ($label === '' || ($actor['name'] ?? null) === $label
                        || ($form === RuntimeId::PLAYER && strtolower($label) === 'player'))
            ));

            return count($hits) === 1 && is_string($hits[0]['rid'] ?? null) ? $hits[0]['rid'] : null;
        }
        $form = self::exactForm($token);
        if ($form !== null) {
            $hits = array_values(array_filter(
                $targets,
                static fn (array $actor): bool => ($actor['rid'] ?? null) === $form
            ));

            return count($hits) === 1 && is_string($hits[0]['rid'] ?? null) ? $hits[0]['rid'] : null;
        }
        $hits = array_values(array_filter(
            $targets,
            static fn (array $actor): bool => ($actor['name'] ?? null) === $token
        ));

        return count($hits) === 1 && is_string($hits[0]['rid'] ?? null) ? $hits[0]['rid'] : null;
    }

    /**
     * Returns the spells the line names, null when one name is ambiguous, or an empty list.
     *
     * @param list<array<string, mixed>> $spells
     * @return list<array<string, mixed>>|null
     */
    private static function spellsNamed(array $spells, string $text): ?array
    {
        $byName = [];
        foreach ($spells as $spell) {
            $name = $spell['name'] ?? null;
            if (is_string($name)) {
                $byName[$name][] = $spell;
            }
        }
        $chosen = [];
        foreach ($byName as $name => $rows) {
            if (!self::mentions($text, (string) $name)) {
                continue;
            }
            if (count($rows) !== 1 || !is_string($rows[0]['rid'] ?? null)) {
                return null;
            }
            $chosen[$rows[0]['rid']] = $rows[0];
        }
        foreach ($spells as $spell) {
            $rid = $spell['rid'] ?? null;
            if (is_string($rid) && self::mentionsForm($text, $rid)) {
                $chosen[$rid] = $spell;
            }
        }

        return array_values($chosen);
    }

    /**
     * Returns the pairs one named spell can take, or null when the line names more than one place.
     *
     * An empty list means this spell was named but no single target was.
     *
     * @param array<string, mixed> $spell
     * @param list<array<string, mixed>> $targets
     * @return list<array{action: string, target: string, item: string, amount: int}>|null
     */
    private static function pairsFor(array $spell, array $targets, string $text): ?array
    {
        $rid = $spell['rid'] ?? null;
        $delivery = $spell['delivery'] ?? null;
        if (!is_string($rid) || !is_string($delivery)) {
            return null;
        }
        $answer = static fn (string $target): array => [
            'action' => self::ACTION,
            'target' => $target,
            'item' => $rid,
            'amount' => 0,
        ];
        $named = self::actorsNamed($targets, $text);
        if ($named === null) {
            return null;
        }
        $selfWord = self::mentionsWord($text, 'self') || self::mentionsWord($text, 'myself');
        if ($delivery === 'self') {
            return $named === [] && !$selfWord ? [$answer('')] : null;
        }
        if ($delivery === 'target_location' && $selfWord) {
            return $named === [] ? [$answer('self')] : null;
        }
        if (count($named) !== 1) {
            return count($named) > 1 ? null : [];
        }

        return [$answer($named[0])];
    }

    /**
     * Returns the actor forms the line names, or null when one name hits two rows.
     *
     * The word player names the player row. "on me" and "at me" do too. "for me" and "tell me" do not.
     *
     * @param list<array<string, mixed>> $targets
     * @return list<string>|null
     */
    private static function actorsNamed(array $targets, string $text): ?array
    {
        $byName = [];
        foreach ($targets as $actor) {
            $name = $actor['name'] ?? null;
            if (is_string($name)) {
                $byName[$name][] = $actor;
            }
        }
        $chosen = [];
        foreach ($byName as $name => $rows) {
            if (!self::mentions($text, (string) $name)) {
                continue;
            }
            if (count($rows) !== 1 || !is_string($rows[0]['rid'] ?? null)) {
                return null;
            }
            $chosen[$rows[0]['rid']] = $rows[0]['rid'];
        }
        foreach ($targets as $actor) {
            $rid = $actor['rid'] ?? null;
            if (is_string($rid) && self::mentionsForm($text, $rid)) {
                $chosen[$rid] = $rid;
            }
        }
        if (self::namesPlayer($text)) {
            foreach ($targets as $actor) {
                if (($actor['rid'] ?? null) === RuntimeId::PLAYER) {
                    $chosen[RuntimeId::PLAYER] = RuntimeId::PLAYER;
                }
            }
        }

        return array_values($chosen);
    }

    /**
     * Returns the names that belong to exactly one row.
     *
     * @param list<mixed> $rows
     * @return list<array{name: string}>
     */
    private static function uniqueNames(array $rows): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        $names = [];
        foreach ($counts as $name => $count) {
            if ($count === 1) {
                $names[] = ['name' => (string) $name];
            }
        }

        return $names;
    }

    /**
     * Returns an eight-digit form, or null when the text is not already one form.
     *
     * A shorter id is not padded. A 0x prefix is accepted only in front of eight digits.
     */
    private static function exactForm(string $token): ?string
    {
        if (preg_match('/\A0x([0-9A-Fa-f]{8})\z/i', $token, $parts) === 1) {
            $token = $parts[1];
        }
        if (preg_match('/\A[0-9A-Fa-f]{8}\z/', $token) !== 1) {
            return null;
        }
        $form = strtoupper($token);

        return $form === '00000000' ? null : $form;
    }

    /**
     * Returns a single-spaced name, or null when the text cannot be compared.
     */
    private static function cleanName(string $name): ?string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '' || strlen($clean) > CastSpellOffer::MAX_NAME_BYTES
            || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $clean) !== 0) {
            return null;
        }

        return $clean;
    }

    /**
     * Tells whether the player's line names the player as the target.
     *
     * The word player does. So does me after on, at, onto, upon, against, toward, or towards.
     * A me that only receives the favor, as in "for me" or "tell me", does not.
     */
    private static function namesPlayer(string $text): bool
    {
        if (self::mentionsWord($text, 'player')) {
            return true;
        }

        return preg_match(
            '/(?<![\p{L}\p{N}])(?:on|at|onto|upon|against|toward|towards)\s+me(?![\p{L}\p{N}])/iu',
            $text
        ) === 1;
    }

    /**
     * Tells whether the line contains this exact name as its own words.
     */
    private static function mentions(string $text, string $name): bool
    {
        if ($name === '') {
            return false;
        }
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u';

        return preg_match($pattern, $text) === 1;
    }

    /**
     * Tells whether the line contains this exact form, with or without a 0x prefix.
     */
    private static function mentionsForm(string $text, string $form): bool
    {
        $pattern = '/(?<![\p{L}\p{N}])(?:0x)?' . preg_quote($form, '/') . '(?![\p{L}\p{N}])/iu';

        return preg_match($pattern, $text) === 1;
    }

    /**
     * Tells whether the line contains this whole word, in any letter case.
     */
    private static function mentionsWord(string $text, string $word): bool
    {
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/iu';

        return preg_match($pattern, $text) === 1;
    }

    /**
     * Tells whether a reply field is a non-empty string.
     *
     * @param array<string, mixed> $reply
     */
    private static function filled(array $reply, string $field): bool
    {
        return is_string($reply[$field] ?? null) && trim($reply[$field]) !== '';
    }
}
