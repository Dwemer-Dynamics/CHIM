<?php

/**
 * Skyrim's constants for generic code: the game chim serves by default (GameProfile).
 */
declare(strict_types=1);

namespace Chim\Lib;

final class SkyrimProfile extends GameProfile
{
    // Skyrim months have the days of the real calendar without leap years.
    private const MONTHS = [
        'Morning Star' => 31, "Sun's Dawn" => 28, 'First Seed' => 31, "Rain's Hand" => 30,
        'Second Seed' => 31, 'Midyear' => 30, "Sun's Height" => 31, 'Last Seed' => 31,
        'Hearthfire' => 30, 'Frostfall' => 31, "Sun's Dusk" => 30, 'Evening Star' => 31,
    ];

    public function key(): string
    {
        return 'skyrim';
    }

    public function name(): string
    {
        return 'Skyrim';
    }

    /** The player's reference, Skyrim.esm 0x14. */
    public function playerForm(): array
    {
        return ['plugin' => 'Skyrim.esm', 'id' => '00000014'];
    }

    public function mainGameFile(): string
    {
        return 'Skyrim.esm';
    }

    /** Actor.HasLOS(player) on the NPC. */
    public function seesCall(): array
    {
        return ['script' => 'Actor', 'function' => 'HasLOS'];
    }

    /** Actor.IsInCombat() on the player. */
    public function combatCall(): array
    {
        return ['script' => 'Actor', 'function' => 'IsInCombat'];
    }

    /** Papyrus and console calls that end the game or break the player for good. */
    public function deniedCalls(): array
    {
        return [
            'player' => ['delete', 'disable', 'disablenowait', 'setrace', 'kill'],
            'global' => ['debug.quitgame', 'game.quittomainmenu'],
            'console' => ['qqq', 'quitgame', 'save', 'load'],
            'console_player' => ['disable', 'markfordelete'],
        ];
    }

    /** Every Skyrim child race's editor ID holds "Child". */
    public function isChildRace(?string $race): ?bool
    {
        return $race === null || $race === '' ? null : str_contains($race, 'Child');
    }

    public function calendarMonths(): array
    {
        return self::MONTHS;
    }

    /** "17th of Last Seed, 4E 201". */
    public function dateText(int $dayOfMonth, string $month, int $year): string
    {
        return self::ordinal($dayOfMonth) . " of {$month}, 4E {$year}";
    }
}
