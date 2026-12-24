<?php

/**
 * The game this chim serves, and the constants of that game that generic code needs.
 *
 * Generic code (NPC scripts and triggers, the plugin API, the calendar, user-facing wording) asks the current
 * profile instead of naming a game. The game is the "game" setting of config/config.inc.php, "skyrim" by default.
 * Only Skyrim has a profile now; a new game adds a subclass here and to profileFor(), plus its own game client
 * (client/docs/plugins/other-games.md).
 */
declare(strict_types=1);

namespace Chim\Lib;

abstract class GameProfile
{
    // Every game key a plugin manifest may list in "games". A key without a profile is known but not served yet.
    public const KNOWN_GAMES = ['skyrim', 'fallout4'];
    public const DEFAULT_GAME = 'skyrim';

    private const CONFIG_FILE = __DIR__ . '/../config/config.inc.php';

    private static ?self $current = null;

    // Why the configured game is not the one served, or null; read once with $current.
    private static ?string $problem = null;

    /**
     * Returns the profile of the configured game, read once per process.
     *
     * A missing, unknown or not yet served "game" setting falls back to Skyrim and logs why once; problem() says why
     * for /api/v1/health/db and Server Plugins.
     */
    public static function current(): self
    {
        if (self::$current === null) {
            $config = is_file(self::CONFIG_FILE) ? require self::CONFIG_FILE : [];
            $game = is_array($config) && is_string($config['game'] ?? null) ? $config['game'] : self::DEFAULT_GAME;
            $profile = self::profileFor($game);
            if ($profile === null) {
                error_log("chim game_profile_fallback game={$game} used=" . self::DEFAULT_GAME);
                $profile = new SkyrimProfile();
                self::$problem = 'config/config.inc.php sets "game" to "' . $game . '", which '
                    . (in_array($game, self::KNOWN_GAMES, true) ? 'this chim cannot serve yet' : 'chim does not know')
                    . '. chim runs as ' . $profile->name() . ' instead, and plugins are checked against ' . $profile->name()
                    . '. Set "game" to "' . self::DEFAULT_GAME . '" or remove it.';
            }
            self::$current = $profile;
        }

        return self::$current;
    }

    /**
     * Returns why the configured game is not the game chim serves, or null when it is.
     */
    public static function problem(): ?string
    {
        self::current();

        return self::$problem;
    }

    /**
     * Returns the profile of a game key, or null when chim cannot serve that game yet.
     */
    public static function profileFor(string $game): ?self
    {
        return match ($game) {
            'skyrim' => new SkyrimProfile(),
            default => null,
        };
    }

    /** The game key, as plugin manifests list it in "games" and the game sends it in a plugin sync. */
    abstract public function key(): string;

    /** The game's name in user-facing text, such as "Load a save in Skyrim". */
    abstract public function name(): string;

    /**
     * The player's reference as {plugin, id}: the game file that defines it and its id within that file.
     *
     * @return array{plugin: string, id: string}
     */
    abstract public function playerForm(): array;

    /** The game's main game file, used in examples of a form written as "<file>:0x<id>". */
    abstract public function mainGameFile(): string;

    /**
     * The game-script call that tells whether an NPC sees the player, as {script, function}; the NPC is self and the
     * player the one argument.
     *
     * @return array{script: string, function: string}
     */
    abstract public function seesCall(): array;

    /**
     * The game-script call that tells whether the player is in combat, as {script, function}; self is the player.
     *
     * @return array{script: string, function: string}
     */
    abstract public function combatCall(): array;

    /**
     * Calls NPC scripts may never make, lowercase: "player" methods refused on the player, "global" script.function
     * calls refused outright, "console" verbs refused outright and "console_player" verbs refused on the player.
     *
     * @return array{player: list<string>, global: list<string>, console: list<string>, console_player: list<string>}
     */
    abstract public function deniedCalls(): array;

    /**
     * Tells whether a race the game sent is a child race: null when the game sent none.
     */
    abstract public function isChildRace(?string $race): ?bool;

    /**
     * The calendar months in order, by name, with their days; a year has the sum of them.
     *
     * @return array<string, int>
     */
    abstract public function calendarMonths(): array;

    /**
     * Writes a calendar date as the prompt shows it, such as "17th of Last Seed, 4E 201".
     */
    abstract public function dateText(int $dayOfMonth, string $month, int $year): string;

    /**
     * Returns a form written as "<main game file>:0x<id>", for examples in messages.
     */
    public function formExample(string $id = '0001A66E'): string
    {
        return $this->mainGameFile() . ':0x' . $id;
    }

    /**
     * Returns the English ordinal of a day of the month, such as 1st, 2nd or 11th.
     */
    protected static function ordinal(int $day): string
    {
        $suffix = in_array($day % 100, [11, 12, 13], true) ? 'th' : match ($day % 10) {
            1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th',
        };

        return $day . $suffix;
    }
}
