<?php

/**
 * Holds one runtime FormID sent by the DLL, validated and written in its canonical form.
 *
 * A runtime ID only means something during one game session: its high part
 * points at a plugin through the current load order. This class splits it into
 * that plugin prefix and the plugin's own local FormID, for both normal and
 * light (ESL) plugins. FormIDs stay hexadecimal strings and are never turned
 * into PHP integers.
 */
declare(strict_types=1);

namespace Chim\Managers\ReferenceResolver;

final class RuntimeId
{
    // The first byte that marks a FormID as belonging to a light (ESL) plugin.
    private const LIGHT_MARKER = 'FE';

    // The first byte of forms created while the game runs; no plugin owns them.
    private const RUNTIME_MARKER = 'FF';

    // The player's reference, the same in every game and load order.
    public const PLAYER = '00000014';

    /**
     * Keeps an already validated canonical value; use tryParse() to create one.
     */
    private function __construct(public readonly string $value)
    {
    }

    /**
     * Returns the canonical runtime ID, or null when the value is not a valid FormID.
     *
     * An optional 0x prefix is removed, the digits are uppercased, and short
     * values such as 0x14 are padded to eight digits. Empty, non-hexadecimal,
     * and longer-than-eight-digit values are refused.
     */
    public static function tryParse(mixed $rid): ?self
    {
        if (!is_string($rid)) {
            return null;
        }

        $digits = trim($rid);
        if (stripos($digits, '0x') === 0) {
            $digits = substr($digits, 2);
        }
        if (preg_match('/^[0-9A-Fa-f]{1,8}$/', $digits) !== 1) {
            return null;
        }

        return new self(str_pad(strtoupper($digits), 8, '0', STR_PAD_LEFT));
    }

    /**
     * Tells whether this is the player's reference.
     */
    public function isPlayer(): bool
    {
        return $this->value === self::PLAYER;
    }

    /**
     * Tells whether the form was created while the game runs (FF prefix), such as an actor spawned with PlaceAtMe.
     *
     * Such a FormID has no owning plugin and only means something inside one
     * playthrough, so it is resolved by (playthrough_id, rid) instead.
     */
    public function isRuntime(): bool
    {
        return str_starts_with($this->value, self::RUNTIME_MARKER);
    }

    /**
     * Tells whether the FormID uses the light plugin layout (FE + 12-bit index + 12-bit local ID).
     */
    public function isLight(): bool
    {
        return str_starts_with($this->value, self::LIGHT_MARKER);
    }

    /**
     * Returns the part of the FormID that identifies the plugin in the current load order.
     *
     * Normal plugins use the first two digits (such as 05). Light plugins use FE
     * followed by their three-digit light index (such as FE001).
     */
    public function pluginPrefix(): string
    {
        return $this->isLight() ? substr($this->value, 0, 5) : substr($this->value, 0, 2);
    }

    /**
     * Returns the FormID local to its plugin, with the load-order part set to zero.
     *
     * For example 05001234 becomes 00001234, and FE001ABC becomes 00000ABC.
     * This is the value stored in the stable tables, such as refid for actors.
     */
    public function localFormId(): string
    {
        return $this->isLight()
            ? '00000' . substr($this->value, 5)
            : '00' . substr($this->value, 2);
    }
}
