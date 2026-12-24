<?php

/**
 * Provides application-facing reads of the global vanilla gesture catalog (core_gesture_variant).
 *
 * The model answers with a cue, such as "applause"; this class says which cues
 * can currently be played and picks one playable animation for a cue. Nothing
 * here sends anything to the game: the caller decides how to use the result.
 * See core/entities/GESTURE_CATALOG.md for the 36 variants.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\GestureVariantDAO;
use Chim\Core\Entities\Base\AbstractGestureVariant;
use LogicException;
use Random\Randomizer;

class GestureVariant extends AbstractGestureVariant
{
    use CopiesMappedEntity;

    // How the Skyrim.esm IDLE record of the donor event was found: by the offline scan
    // (EditorID, or only its event), by an author proving another record equivalent, or not at all.
    public const MATCH_EDITOR_ID = 'editor_id';
    public const MATCH_EVENT_ONLY = 'event_only';
    public const MATCH_EQUIVALENT = 'equivalent';
    public const MATCH_ABSENT = 'absent';

    // What trying the animation in the running game showed; every variant starts pending.
    public const STATUS_PENDING = 'pending';
    public const STATUS_QUALIFIED = 'qualified';
    public const STATUS_REJECTED = 'rejected';

    // Upper bounds of every read, well above the 29 cues and 36 variants of the catalog.
    public const MAX_CUES = 64;
    public const MAX_VARIANTS_PER_CUE = 16;
    public const MAX_VARIANTS = 128;

    // A cue is a short lowercase name, so anything else is refused without a query.
    private const CUE_KEY_PATTERN = '/^[a-z][a-z0-9_]{0,47}$/D';

    // The author's own Enabled choice, or null when the variant keeps its stock default.
    private ?bool $choice = null;

    /**
     * Returns the cues that have at least one playable variant, in alphabetical order.
     *
     * The list is empty until an author explicitly enables a valid variant. $limit is kept between 1 and MAX_CUES.
     *
     * @return list<string>
     */
    public static function enabledCueKeys(int $limit = self::MAX_CUES): array
    {
        return GestureVariantDAO::enabledCueKeys(max(1, min($limit, self::MAX_CUES)));
    }

    /**
     * Picks one playable variant of a cue at random, or returns null when the cue has none.
     *
     * Only variants that are enabled and have a valid mapped record can be
     * picked. An unknown or malformed cue gives null. A seeded Randomizer makes
     * the pick repeatable in tests.
     */
    public static function pickForCue(string $cueKey, ?Randomizer $randomizer = null, array $customTokens = []): self|string|null
    {
        if (preg_match(self::CUE_KEY_PATTERN, $cueKey) !== 1) {
            return null;
        }
        $variants = GestureVariantDAO::eligibleForCue($cueKey, self::MAX_VARIANTS_PER_CUE);
        // A matching custom clip gets the same probability as one eligible stock idle.
        $variants = array_merge($variants, $customTokens);
        if ($variants === []) {
            return null;
        }
        $index = ($randomizer ?? new Randomizer())->getInt(0, count($variants) - 1);

        return is_string($variants[$index]) ? $variants[$index] : self::withChoice($variants[$index], GestureVariantDAO::choices());
    }

    /**
     * Returns every variant of the catalog in donor order, enabled or not.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        $choices = GestureVariantDAO::choices();

        return array_map(
            static fn (AbstractGestureVariant $variant): self => self::withChoice($variant, $choices),
            GestureVariantDAO::all(self::MAX_VARIANTS)
        );
    }

    /**
     * Returns the variant with this donor name, such as "Applause1", or null when there is none.
     */
    public static function findByDonorIdentity(string $donorIdentity): ?self
    {
        $variant = GestureVariantDAO::findByDonorIdentity($donorIdentity);

        return $variant === null ? null : self::withChoice($variant, GestureVariantDAO::choices());
    }

    /**
     * Copies a loaded variant and applies the author's choice for it, when there is one.
     *
     * @param array<string, bool> $choices
     */
    private static function withChoice(AbstractGestureVariant $variant, array $choices): self
    {
        $copy = self::copyOf($variant);
        $copy->choice = $choices[$copy->donorIdentity] ?? null;

        return $copy;
    }

    /** Returns whether the variant is on: the author's own choice, else the stock default. */
    public function isEnabled(): bool
    {
        return $this->choice ?? $this->enabled;
    }

    /** Returns whether the author set this variant's Enabled switch away from the stock default. */
    public function hasChoice(): bool
    {
        return $this->choice !== null;
    }

    /** Returns whether this mapping can be enabled by an explicit user choice. */
    public function canEnable(): bool
    {
        return self::canEnableMapping($this->toEnableMapping());
    }

    /** Validates stored mappings for both the row view and the locked toggle write. */
    public static function canEnableMapping(array $mapping): bool
    {
        return $mapping['qualification_status'] !== self::STATUS_REJECTED
            && $mapping['record_match'] !== self::MATCH_ABSENT
            && preg_match(self::CUE_KEY_PATTERN, $mapping['cue_key']) === 1
            && preg_match('/\\A[A-Za-z][A-Za-z0-9_]{0,63}\\z/', $mapping['donor_identity']) === 1
            && preg_match('/' . GestureVariantAdmin::EVENT_PATTERN . '/D', $mapping['donor_event']) === 1
            && preg_match('/' . GestureVariantAdmin::EDITOR_ID_PATTERN . '/D', $mapping['record_editor_id'] ?? '') === 1
            && preg_match('/' . GestureVariantAdmin::PLUGIN_PATTERN . '/iD', $mapping['plugin'] ?? '') === 1
            && preg_match('/' . GestureVariantAdmin::FORM_ID_PATTERN . '/D', $mapping['local_form_id'] ?? '') === 1
            && $mapping['local_form_id'] !== '00000000';
    }

    /** Returns the mapping fields also used by the toggle DAO. */
    private function toEnableMapping(): array
    {
        return [
            'qualification_status' => $this->qualificationStatus,
            'record_match' => $this->recordMatch,
            'cue_key' => $this->cueKey,
            'donor_identity' => $this->donorIdentity,
            'donor_event' => $this->donorEvent,
            'record_editor_id' => $this->recordEditorId,
            'plugin' => $this->plugin,
            'local_form_id' => $this->localFormId,
        ];
    }

    public function isPlayable(): bool
    {
        return $this->isEnabled() && $this->canEnable();
    }

    /**
     * Returns what a later step needs to play this variant: the cue, the donor name, the event and the record.
     *
     * The game must still validate the record and actor before playback.
     *
     * @return array{cue: string, variant: string, event: string, plugin: string, form_id: string}
     */
    public function resolvedGesture(): array
    {
        if (!$this->isPlayable()) {
            throw new LogicException("Gesture variant {$this->donorIdentity} is not playable.");
        }

        return [
            'cue' => $this->cueKey,
            'variant' => $this->donorIdentity,
            'event' => $this->donorEvent,
            'plugin' => (string) $this->plugin,
            'form_id' => (string) $this->localFormId,
        ];
    }
}
