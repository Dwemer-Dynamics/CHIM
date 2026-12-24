<?php

/**
 * Knows the name of the player's character and writes it in place of the generic words for the player.
 *
 * The name is the player_name setting of config/config.inc.php when it is set,
 * otherwise the character name the game reported for the save loaded now. While
 * neither is known, texts are left as they are and the player is simply called "Player".
 */
declare(strict_types=1);

namespace Chim\Lib;

use Closure;
use Throwable;

final class PlayerName
{
    public const GENERIC_NAME = 'Player';

    private const CONFIG_FILE = __DIR__ . '/../config/config.inc.php';
    // "The player" is how the DLL names the player in its descriptions. A "lute player" is left alone.
    public const GENERIC_WORDS = '/\b(?:[Tt]he player|Player)\b/u';

    // Long-running processes read the game's name again after this many seconds, so a switch of save reaches them.
    private const GAME_NAME_SECONDS = 30;

    private static ?string $configuredName = null;
    // Set by set(): the tests then never read the game's name.
    private static bool $fixed = false;
    // Reads the character name of the active save; given by the database layer when it boots.
    private static ?Closure $gameNameReader = null;
    private static ?string $gameName = null;
    private static int $gameNameReadAt = 0;

    /**
     * Returns the configured name, else the game's character name of the active save, or an empty string when
     * neither is known. The file is read once; a failed read of the game's name counts as unknown.
     */
    public static function configured(): string
    {
        self::readConfiguredName();
        if (self::$configuredName !== '' || self::$fixed || self::$gameNameReader === null) {
            return self::$configuredName;
        }
        if (self::$gameName === null || time() - self::$gameNameReadAt >= self::GAME_NAME_SECONDS) {
            try {
                $name = (self::$gameNameReader)();
            } catch (Throwable) {
                $name = '';
            }
            self::$gameName = is_string($name) ? trim($name) : '';
            self::$gameNameReadAt = time();
        }

        return self::$gameName;
    }

    /**
     * Returns the name for a given save, as configured() does for the active one: the configured name when it is set,
     * otherwise the character name the game reported for that save (core_playthrough.character_name), or ''.
     */
    public static function forSave(?string $characterName): string
    {
        self::readConfiguredName();

        return self::$configuredName !== '' ? self::$configuredName : trim((string) $characterName);
    }

    /**
     * Reads the player_name setting of config/config.inc.php once.
     */
    private static function readConfiguredName(): void
    {
        if (self::$configuredName === null) {
            $config = is_file(self::CONFIG_FILE) ? require self::CONFIG_FILE : [];
            $name = is_array($config) ? ($config['player_name'] ?? '') : '';
            self::$configuredName = is_string($name) ? trim($name) : '';
        }
    }

    /**
     * Sets the name for this process instead of reading the configuration or the game; the tests use it.
     */
    public static function set(string $name): void
    {
        self::$configuredName = trim($name);
        self::$fixed = true;
    }

    /**
     * Gives the reader of the active save's character name, used while no name is configured.
     */
    public static function readGameNameWith(Closure $reader): void
    {
        self::$gameNameReader = $reader;
        self::$gameName = null;
    }

    /**
     * Returns the name to show for the player: the configured one, or "Player" when none is set.
     */
    public static function forDisplay(): string
    {
        $name = self::configured();

        return $name === '' ? self::GENERIC_NAME : $name;
    }

    /**
     * Returns the text with the generic words for the player replaced by the configured name.
     */
    public static function substitute(string $text): string
    {
        return self::substituteWith($text, self::configured());
    }

    /**
     * Returns the text with the generic words for the player replaced by the given name; '' leaves it as it is.
     */
    public static function substituteWith(string $text, string $name): string
    {
        if ($name === '') {
            return $text;
        }

        // A callback, so that a name with "$" or "\" is written exactly as it is.
        return preg_replace_callback(self::GENERIC_WORDS, static fn (): string => $name, $text) ?? $text;
    }
}
