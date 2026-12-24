<?php

/**
 * Attaches one playable stock or locally installed gesture to a normal direct NPC audio line.
 *
 * The game opts in with supports_resolved_gesture set to boolean true. The
 * cue is selected from the enabled catalog and checked again at delivery. A later step plays plugin and form_id; event is only the
 * donor's name for that record and is not used to choose it. A missing row
 * or a failed read leaves the line as speech alone.
 */
declare(strict_types=1);

namespace Chim\Managers\DialogueManager;

use Chim\Core\Entities\System\GesturePack;
use Chim\Core\Entities\System\GestureVariant;
use Chim\Lib\Logger;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Throwable;

final class ResolvedGesture
{
    /** The request flag. Only boolean true opts in; 1 and "true" do not. */
    public const REQUEST_FIELD = 'supports_resolved_gesture';

    /** The dialogue.result field added when a variant is admitted. */
    public const RESULT_FIELD = 'resolved_gesture';

    /**
     * Reviewed labels for the 29 catalog cues. Delivery still uses the cue key.
     *
     * @var array<string, string>
     */
    private const CATEGORY_LABELS = [
        'agitated' => 'Act agitated',
        'angry_talk' => 'Speak angrily',
        'applause' => 'Applaud',
        'applause_sarcastic' => 'Applaud sarcastically',
        'arms_crossed' => 'Cross arms',
        'cheer' => 'Cheer',
        'clean_sweat' => 'Wipe brow',
        'clean_sword' => 'Clean sword',
        'come_this_way' => 'Beckon',
        'drink_potion' => 'Drink a potion',
        'give_something' => 'Give an item',
        'hand_on_chin' => 'Ponder',
        'hands_behind_back' => 'Hands behind back',
        'hands_up' => 'Raise hands in surrender',
        'happy_talk' => 'Speak warmly',
        'laugh' => 'Laugh',
        'look_far' => 'Look into the distance',
        'negative_response' => 'Disagree',
        'nervous' => 'Fidget nervously',
        'nervous_talk' => 'Speak nervously',
        'note_read' => 'Read a note',
        'point_far' => 'Point into the distance',
        'point_hand' => 'Point nearby',
        'positive_response' => 'Agree',
        'salute' => 'Salute',
        'sarcastic_move' => 'Speak expressively',
        'take_something' => 'Take an item',
        'warm_arms' => 'Warm up',
        'wave_hand' => 'Wave',
    ];

    /** A cue the catalog and delivery already accept. */
    private const CUE_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,47}$/D';

    /**
     * Category label => exact database cue for enabled valid cues this request may offer.
     *
     * The model answers with the label. The caller maps that label back to the cue
     * before delivery. An ineligible request or a failed catalog read offers nothing.
     *
     * @return array<string, string>
     */
    public static function offeredCategories(array $input, ?string $speakerRid): array
    {
        if (!self::isEligible($input, 0, $speakerRid, $speakerRid, true, false, false)) {
            return [];
        }

        try {
            $cues = array_merge(GestureVariant::enabledCueKeys(), array_keys(GesturePack::available($input)));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ResolvedGesture', 'Gesture catalog unavailable (' . $exception::class . ').');

            return [];
        }

        $categories = [];
        foreach ($cues as $cue) {
            if (preg_match(self::CUE_KEY_PATTERN, $cue) !== 1) {
                continue;
            }
            $categories[self::categoryLabel($cue)] = $cue;
        }

        return $categories;
    }

    /** Returns the category name shared by the catalog and dialogue prompt. */
    public static function categoryLabel(string $cue): string
    {
        return self::CATEGORY_LABELS[$cue] ?? ucfirst(str_replace('_', ' ', $cue));
    }

    /**
     * Lists the exact category labels the model may copy, and the empty option.
     *
     * The names are printed unchanged. An empty list allows only an empty gesture.
     */
    public static function instruction(array $categoryNames): string
    {
        $labels = [];
        foreach ($categoryNames as $name) {
            if (is_string($name) && $name !== '') {
                $labels[] = $name;
            }
        }
        if ($labels === []) {
            return 'The gesture field must be an empty string.';
        }

        return 'Choose one of these exact gesture categories only if it fits the conversation, or return an empty string: ' . implode(', ', $labels) . '.';
    }

    /** Actions that already bind the line, so it keeps its speech without a gesture. */
    private const BOUND_ACTIONS = [
        'follow_player', 'wait_here', 'end_order', 'take_seat', 'go_to_sleep',
        'offer_sale', 'inspect', 'toast',
        'read_book', 'resume_reading', 'stop_reading',
    ];

    /**
     * Returns the gesture for this delivered line, or null when the line stays unchanged.
     *
     * Only the first segment of one direct player-to-player-addressed NPC audio
     * line qualifies. Text-only, multipart, Rechat, group, and action-bound
     * lines do not. $pick is the catalog read; the default is
     * GestureVariant::pickForCue() then resolvedGesture().
     *
     * @param callable(string): ?array<string, mixed>|null $pick
     * @return array{cue: string, variant: string, event: string, plugin: string, form_id: string}|array{cue: string, custom_token: string}|null
     */
    public static function forDeliveredLine(
        array $input,
        mixed $cue,
        int $segmentIndex,
        ?string $requestSpeakerRid,
        ?string $lineListenerRid,
        bool $hasAudio,
        bool $multipart,
        bool $actionBound,
        ?callable $pick = null,
    ): ?array {
        if (!self::isEligible($input, $segmentIndex, $requestSpeakerRid, $lineListenerRid, $hasAudio, $multipart, $actionBound)
            || !is_string($cue) || preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $cue) !== 1) {
            return null;
        }
        $pick ??= static function (string $cueKey) use ($input): ?array {
            $tokens = GesturePack::available($input)[$cueKey] ?? [];
            $variant = GestureVariant::pickForCue($cueKey, customTokens: $tokens);
            if (is_string($variant)) {
                return ['cue' => $cueKey, 'custom_token' => $variant];
            }

            return $variant?->resolvedGesture();
        };
        try {
            $resolved = $pick($cue);
        } catch (Throwable $exception) {
            Logger::log(
                Logger::ERROR,
                'ResolvedGesture',
                'Resolved gesture unavailable (' . $exception::class . '); the line keeps its speech.'
            );

            return null;
        }
        if ($resolved === null) {
            return null;
        }
        if (!is_array($resolved)) {
            Logger::log(Logger::ERROR, 'ResolvedGesture', 'Resolved gesture dropped: the catalog record failed validation.');

            return null;
        }
        if (array_keys($resolved) === ['cue', 'custom_token'] && $resolved['cue'] === $cue
            && is_string($resolved['custom_token']) && preg_match('/^[0-9a-f]{32}$/D', $resolved['custom_token'])) {
            return $resolved;
        }
        $admitted = self::admit($resolved, $cue);
        if ($admitted === null) {
            Logger::log(Logger::ERROR, 'ResolvedGesture', 'Resolved gesture dropped: the catalog record failed validation.');
        }

        return $admitted;
    }

    /**
     * Tells whether this reply is bound to a closing, companion, trading, inspect or book action.
     *
     * A two-step intent that is not talk-only counts before it has been resolved to an action name.
     */
    public static function actionBound(mixed $action, bool $companionOrder, bool $tradeOffer, bool $twoStep): bool
    {
        if ($companionOrder || $tradeOffer) {
            return true;
        }
        if (!is_string($action) || $action === '') {
            return false;
        }
        if (in_array($action, self::BOUND_ACTIONS, true)) {
            return true;
        }

        return $twoStep && DialogueActions::intentOf($action) !== '';
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function isEligible(
        array $input,
        int $segmentIndex,
        ?string $requestSpeakerRid,
        ?string $lineListenerRid,
        bool $hasAudio,
        bool $multipart,
        bool $actionBound,
    ): bool {
        if (($input[self::REQUEST_FIELD] ?? null) !== true || $segmentIndex !== 0 || !$hasAudio || $multipart || $actionBound) {
            return false;
        }
        $dialogue = $input['dialogue'] ?? null;
        $routing = $input['routing'] ?? null;
        $mode = is_array($dialogue) ? ($dialogue['input_mode'] ?? null) : null;
        $target = is_array($routing) ? ($routing['target_mode'] ?? null) : null;
        if (($input['type'] ?? null) !== 'dialogue.request'
            || !in_array($mode, ['standard', 'voice'], true)
            || $target !== 'direct') {
            return false;
        }
        foreach (['rechat_mode', 'rechat_root', 'rechat_child_mode', 'rechat_ordinal', 'rechat_audience', 'rechat_player'] as $field) {
            if (array_key_exists($field, $input)) {
                return false;
            }
        }

        return RuntimeId::tryParse($requestSpeakerRid)?->isPlayer() === true
            && RuntimeId::tryParse($lineListenerRid)?->isPlayer() === true;
    }

    /**
     * Checks the record that would be sent. Event is kept as information and is not matched to a playback table.
     *
     * @param array<string, mixed> $resolved
     * @return array{cue: string, variant: string, event: string, plugin: string, form_id: string}|null
     */
    private static function admit(array $resolved, string $cue): ?array
    {
        $keys = array_keys($resolved);
        sort($keys);
        if ($keys !== ['cue', 'event', 'form_id', 'plugin', 'variant']) {
            return null;
        }
        $variant = $resolved['variant'];
        $event = $resolved['event'];
        $plugin = $resolved['plugin'];
        $formId = $resolved['form_id'];
        if ($resolved['cue'] !== $cue
            || !is_string($variant) || preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/', $variant) !== 1
            || !is_string($event) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $event) !== 1
            || !is_string($plugin) || !self::pluginFilename($plugin)
            || !is_string($formId) || preg_match('/\A00[0-9A-F]{6}\z/', $formId) !== 1 || $formId === '00000000') {
            return null;
        }

        return [
            'cue' => $cue,
            'variant' => $variant,
            'event' => $event,
            'plugin' => $plugin,
            'form_id' => $formId,
        ];
    }

    /**
     * A plugin filename only: no directory, and an .esm, .esp or .esl suffix.
     */
    private static function pluginFilename(string $plugin): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,118}\.(?:esm|esp|esl)\z/i', $plugin) === 1;
    }
}
