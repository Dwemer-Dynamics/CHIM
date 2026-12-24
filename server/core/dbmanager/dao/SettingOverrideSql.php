<?php

/**
 * Builds SQL that reads a boolean setting the way ConfigManager reads it, for workers that must select NPCs in one statement.
 *
 * A value is a JSON boolean, the integer 0 or 1, or a boolean word
 * (ConfigManager::TRUE_WORDS and FALSE_WORDS) after PHP's trim() and ASCII
 * lowercasing; it reads as 'true' or 'false', and anything else as NULL so
 * the next level decides, as ConfigManager skips an invalid override. The
 * keys given are code constants, never caller text.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use InvalidArgumentException;

final class SettingOverrideSql
{
    // Setting keys are dotted lowercase names; anything else is refused before it reaches SQL.
    private const KEY_PATTERN = '/\A[a-z0-9_.]+\z/';

    /**
     * Holds static builders only.
     */
    private function __construct()
    {
    }

    /**
     * Returns the SQL of one jsonb value read as a boolean setting: 'true', 'false' or NULL.
     */
    public static function boolValue(string $value): string
    {
        $word = self::normalize("({$value}) #>> '{}'");

        return 'CASE '
            . "WHEN jsonb_typeof({$value}) = 'boolean' THEN ({$value})::text "
            . "WHEN jsonb_typeof({$value}) = 'number' AND ({$value})::text IN ('0', '1') THEN CASE ({$value})::text WHEN '1' THEN 'true' ELSE 'false' END "
            . "WHEN jsonb_typeof({$value}) = 'string' AND {$word} IN ('1', 'true', 'yes', 'on') THEN 'true' "
            . "WHEN jsonb_typeof({$value}) = 'string' AND {$word} IN ('0', 'false', 'no', 'off') THEN 'false' END";
    }

    /**
     * Returns the SQL of a boolean override in a metadata jsonb's "settings" object: 'true', 'false' or NULL.
     *
     * It reads the exact key, else the first other spelling, in stored order,
     * that trims and lowercases (ASCII) to it, as ConfigManager does.
     *
     * @throws InvalidArgumentException When the key is not a plain setting name.
     */
    public static function boolOverride(string $metadata, string $key): string
    {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw new InvalidArgumentException("'{$key}' is not a setting key.");
        }
        $settings = "CASE WHEN jsonb_typeof(({$metadata})->'settings') = 'object' THEN ({$metadata})->'settings' END";

        return '(SELECT ' . self::boolValue('s.value') . ' '
            . "FROM jsonb_each({$settings}) WITH ORDINALITY s(key, value, position) "
            . 'WHERE ' . self::normalize('s.key') . " = '{$key}' "
            . "ORDER BY s.key = '{$key}' DESC, s.position LIMIT 1)";
    }

    /**
     * Returns the SQL that trims and ASCII-lowercases a text like PHP's trim() and strtolower().
     */
    private static function normalize(string $text): string
    {
        return "translate(btrim({$text}, E' \\t\\n\\r\\x0B'), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')";
    }
}
