<?php

/**
 * Add bounty: one guard adds one crime's gold in that guard's jurisdiction.
 *
 * Donor name AddBounty at HerikaServer 015c076e, data/core_action_seed.sql line 18. The seed
 * requires target and describes item as the custom gold amount. Native CHIM 3764eea9
 * Commands.cpp 642-676 prices the crime, and 2241-2282 reads the guard's own crime faction.
 * AIAgentAIMind.psc 3219-3266 adds that gold. This server does not pay a bounty or arrest.
 * The faction is the original GuardBountyObservation, never a model field. A known total of
 * zero is eligible. An unknown total is not. The published crime_type is one of the transport
 * literals. Donor deviations are stated on policy() and customAmount().
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\PromptManager\PromptWording;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class AddBountyAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'add_bounty';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'AddBounty';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'add_bounty';

    /** The dialogue.action object. It names the jurisdiction and the one crime being added. */
    public const RESULT_FIELD = 'add_bounty';

    /**
     * The one guard reaction after a first accepted bounty_added receipt.
     * Another guard action is eligible only from a fresh observation on that comment.
     * Nothing in this line claims an item was taken.
     */
    public const FOLLOW_UP = 'Reply with one short in-character reaction to the bounty you just added.';

    // The fixed rules after the editable FOLLOW_UP wording.
    private const FOLLOW_UP_RULES = 'You may use another eligible guard action from the list. Do not say that any item was taken.';

    /** Returns the editable reaction wording followed by the fixed guard rules. */
    public static function followUp(): string
    {
        return PromptWording::owned('bounty_added_reaction') . ' ' . self::FOLLOW_UP_RULES;
    }

    /** Single-step reply field. Two-step mode fills the same field from target. */
    public const TARGET_FIELD = 'action_target';

    /** Single-step reply field. Two-step mode fills the same field from item. */
    public const ITEM_FIELD = 'action_item';

    /** Largest crime-gold total or addition this boundary will publish. */
    public const INT32_MAX = 2147483647;
    private const INT32_MIN = -2147483648;

    /** Donor fallback when Custom is missing or a canonical nonpositive amount. */
    public const CUSTOM_DEFAULT = 40;

    /**
     * Fixed donor prices. Custom is priced separately and is nonviolent.
     *
     * @var array<string, array{int, bool}>
     */
    public const POLICIES = [
        'assault' => [40, true],
        'murder' => [1000, true],
        'theft' => [100, false],
        'pickpocketing' => [25, false],
        'trespassing' => [5, false],
        'jailbreak' => [100, false],
    ];

    /** Transport literal for a model-supplied amount. */
    public const CUSTOM = 'custom';

    /**
     * Reasons the existing receipt field already shares. The native peer reuses these names.
     *
     * The shared codes cover binding, actor eligibility, cancellation, task setup and post-write observations.
     *
     * @var list<string>
     */
    public const SHARED_RECEIPT_REASONS = ['binding_mismatch', 'actors_unavailable', 'actor_not_eligible', 'superseded', 'helper_unavailable', 'not_observed', 'unobservable'];

    /**
     * Reasons the shared names do not describe. The server stores any existing short receipt code.
     *
     * bounty_added: the selected pool increased by the issued amount and the other pool stayed unchanged.
     * bounty_overflow: the selected pool or the combined total would exceed int32, so no write ran.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = ['bounty_added', 'bounty_overflow'];

    /** Shown while this line offered the action. No faction id. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Add a bounty for one exact crime in your jurisdiction.',
            'description' => 'Adds one bounty in your jurisdiction. '
                . 'Put the exact crime in action_target: assault (40 gold, violent), murder (1000 gold, violent), '
                . 'theft (100 gold, nonviolent), pickpocketing (25 gold, nonviolent), trespassing (5 gold, nonviolent), '
                . 'jailbreak (100 gold, nonviolent), or custom (nonviolent). '
                . 'For custom, put a canonical positive whole number of gold in action_item, or leave action_item empty to use 40. '
                . 'Leave action_item empty for every other crime. Name nobody and no faction.',
            'arguments' => [
                'target' => 'The exact crime: assault, murder, theft, pickpocketing, trespassing, jailbreak, or custom.',
                'item' => 'Only for custom: a canonical positive whole number of gold, or empty to use 40. Empty for every other crime.',
            ],
            'fields' => ['target' => self::TARGET_FIELD, 'item' => self::ITEM_FIELD],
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
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the jurisdiction copied from the original observation, or null when it cannot be used.
     *
     * A known total of zero is eligible. An unknown total is not. The runtime id is folded to its
     * exact native form. The plugin string is the observation's original wire text.
     *
     * @param array<string, mixed> $observation
     * @return array{faction_rid: string, faction_plugin: string}|null
     */
    public static function faction(array $observation, ?PluginFormId $decoded): ?array
    {
        $total = $observation['total'] ?? null;
        $rid = RuntimeId::tryParse($observation['faction_rid'] ?? null);
        $plugin = $observation['faction_plugin'] ?? null;
        if (!is_int($total) || $total < 0 || $total > self::INT32_MAX
            || $rid === null || $rid->value === '00000000' || $rid->isRuntime()
            || !is_string($plugin) || $plugin === '' || strlen($plugin) > 255
            || $decoded === null || $decoded->rid->value !== $rid->value
            || strcasecmp($decoded->plugin, $plugin) !== 0) {
            return null;
        }

        return ['faction_rid' => $rid->value, 'faction_plugin' => $plugin];
    }

    /**
     * Reads one crime from the raw reply or the resolver answer.
     *
     * target and action_target are the same crime. item and action_item are the custom amount.
     * A filled mode, a nonzero amount, or another bounty field rejects the reply. The returned
     * action_item is the canonical custom amount, or an empty string when the crime has a fixed price.
     *
     * @param array<string, mixed> $fields
     * @return array{action_target: string, action_item: string, crime_type: string, amount: int, violent: bool}|null
     */
    public static function typedReply(array $fields): ?array
    {
        if (self::hasRejectedField($fields)) {
            return null;
        }
        $crime = self::paired($fields, self::TARGET_FIELD, 'target');
        $item = self::paired($fields, self::ITEM_FIELD, 'item');
        if ($crime === false || $item === false || !is_string($crime)) {
            return null;
        }
        $policy = self::policy($crime, $item);
        if ($policy === null) {
            return null;
        }

        return [
            self::TARGET_FIELD => $policy['crime_type'],
            self::ITEM_FIELD => $policy['crime_type'] === self::CUSTOM ? (string) $policy['amount'] : '',
        ] + $policy;
    }

    /**
     * Prices one exact crime.
     *
     * The donor lowercases the whole target and prices assault, murder, theft, pickpocketing,
     * trespassing and jailbreak. An empty target becomes Assault there, and any other word
     * becomes 40 nonviolent gold. This server refuses both of those instead of publishing them.
     * Explicit assault, without regard to letter case, is 40 violent gold.
     * Custom uses customAmount(). A filled item on a fixed crime is refused.
     *
     * @return array{crime_type: string, amount: int, violent: bool}|null
     */
    public static function policy(string $crime, mixed $custom): ?array
    {
        $type = strtolower(trim($crime));
        if ($type === '' || preg_match('/\A[a-z]+\z/', $type) !== 1) {
            return null;
        }
        if (isset(self::POLICIES[$type])) {
            if (self::present($custom)) {
                return null;
            }
            [$amount, $violent] = self::POLICIES[$type];

            return ['crime_type' => $type, 'amount' => $amount, 'violent' => $violent];
        }
        if ($type !== self::CUSTOM) {
            return null;
        }
        $amount = self::customAmount($custom);
        if ($amount === null) {
            return null;
        }

        return ['crime_type' => self::CUSTOM, 'amount' => $amount, 'violent' => false];
    }

    /**
     * Reads a custom gold amount.
     *
     * Missing, blank, and a canonical nonpositive int32 become 40, which is the donor atoi
     * fallback. A canonical positive decimal integer inside int32 is kept. A partial numeric
     * string, a leading zero, a sign, a fraction, an exponent, or a value outside int32 is
     * refused: the donor's atoi would have kept a leading integer from some of those strings.
     * Null means refuse. 40 means the donor fallback.
     */
    public static function customAmount(mixed $raw): ?int
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return self::CUSTOM_DEFAULT;
        }
        if (is_int($raw)) {
            if ($raw < self::INT32_MIN || $raw > self::INT32_MAX) {
                return null;
            }

            return $raw <= 0 ? self::CUSTOM_DEFAULT : $raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $text = trim($raw);
        if (preg_match('/\A(?:0|-[1-9][0-9]{0,9})\z/', $text) === 1) {
            $value = (int) $text;

            return (string) $value === $text && $value >= self::INT32_MIN && $value <= 0 ? self::CUSTOM_DEFAULT : null;
        }
        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $text) !== 1) {
            return null;
        }
        $amount = (int) $text;
        if ((string) $amount !== $text || $amount < 1 || $amount > self::INT32_MAX) {
            return null;
        }

        return $amount;
    }

    /**
     * Builds the dialogue.action object when the observed sum can take the amount.
     *
     * The native peer still preflights the selected pool and the sum on the game thread.
     * This check uses the observed total, which is that sum. A total that cannot take the
     * amount publishes nothing.
     *
     * @param array{faction_rid: string, faction_plugin: string} $faction
     * @param array{crime_type: string, amount: int, violent: bool} $policy
     * @return array{add_bounty: array{faction_rid: string, faction_plugin: string, crime_type: string, amount: int, violent: bool}}|null
     */
    public static function result(array $faction, array $policy, int $total): ?array
    {
        if ($total < 0 || $total > self::INT32_MAX || $policy['amount'] < 1 || $total > self::INT32_MAX - $policy['amount']) {
            return null;
        }

        return [self::RESULT_FIELD => [
            'faction_rid' => $faction['faction_rid'],
            'faction_plugin' => $faction['faction_plugin'],
            'crime_type' => $policy['crime_type'],
            'amount' => $policy['amount'],
            'violent' => $policy['violent'],
        ]];
    }

    /**
     * True when the published object is one of the fixed policies, or custom nonviolent int32 gold.
     */
    public static function matchesPolicy(string $crimeType, int $amount, bool $violent): bool
    {
        if (isset(self::POLICIES[$crimeType])) {
            [$fixed, $fixedViolent] = self::POLICIES[$crimeType];

            return $amount === $fixed && $violent === $fixedViolent;
        }

        return $crimeType === self::CUSTOM && $violent === false && $amount >= 1 && $amount <= self::INT32_MAX;
    }

    /**
     * Clears a single-step or hooked reply whose crime fields are no longer the typed selection.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @return array<string, mixed>
     */
    public static function suppressReply(array $reply, array $model, bool $offered): array
    {
        if (!$offered || ($reply['action'] ?? null) !== self::ACTION) {
            return $reply;
        }
        $typed = self::typedReply($reply);
        if (($model['action'] ?? null) !== self::ACTION || $typed === null
            || ($reply[self::TARGET_FIELD] ?? null) !== ($model[self::TARGET_FIELD] ?? null)
            || ($reply[self::ITEM_FIELD] ?? null) !== ($model[self::ITEM_FIELD] ?? null)) {
            $reply['action'] = '';
        }

        return $reply;
    }

    /**
     * True when the reply uses a field this action does not take.
     *
     * @param array<string, mixed> $fields
     */
    private static function hasRejectedField(array $fields): bool
    {
        foreach (['mode', 'crime_type', 'gold', 'custom_amount', 'violent', 'bounty', 'faction_rid', 'faction_plugin'] as $field) {
            if (!array_key_exists($field, $fields)) {
                continue;
            }
            $value = $fields[$field];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }

            return true;
        }
        if (!array_key_exists('amount', $fields)) {
            return false;
        }
        $amount = $fields['amount'];

        return $amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0 && $amount !== '0';
    }

    /**
     * Returns the one supplied spelling, null when both are blank, or false when they disagree.
     *
     * @param array<string, mixed> $fields
     */
    private static function paired(array $fields, string $primary, string $donor): mixed
    {
        $values = [];
        foreach ([$primary, $donor] as $key) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $value = $fields[$key];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            $values[] = $value;
        }
        if ($values === []) {
            return null;
        }
        if (count($values) === 2 && self::token($values[0]) !== self::token($values[1])) {
            return false;
        }

        return is_string($values[0]) ? trim($values[0]) : $values[0];
    }

    /** Blank means the custom amount was not supplied. */
    private static function present(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        return !is_string($value) || trim($value) !== '';
    }

    private static function token(mixed $value): ?string
    {
        if (is_string($value)) {
            return strtolower(trim($value));
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }
}
