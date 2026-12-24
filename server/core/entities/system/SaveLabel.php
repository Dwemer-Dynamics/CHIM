<?php

/**
 * Builds the one label a save (a playthrough row) shows in the UI; every page uses the label from the server.
 *
 * label is the player's save name when set, else the character name the game reported, else "New game".
 * label_detail joins, with " · ": the character name (only when a save name replaces it in label), the race,
 * "Level N" and "Day D", leaving out what is unknown. D is floor(latest gamets / 10,000,000) + 1, where the latest
 * gamets is the newest context event, save or load of that playthrough. "last played …" is not part of
 * label_detail: the browser appends it from last_played_at, in the viewer's own time, through ui/assets/save-label.js.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\PlaythroughDAO;

final class SaveLabel
{
    public const NEW_GAME = 'New game';
    public const SEPARATOR = ' · ';

    /**
     * Returns label and label_detail for one playthrough row.
     *
     * @param array<string, mixed> $row The playthrough's columns, as the editor lists them.
     * @param int|null $latestGamets The latest game time the playthrough reached, or null when none was recorded.
     * @return array{label: string, label_detail: string}
     */
    public static function build(array $row, ?int $latestGamets): array
    {
        $saveName = self::text($row['save_name'] ?? null);
        $characterName = self::text($row['character_name'] ?? null);
        $race = self::text($row['character_race'] ?? null);
        $level = $row['character_level'] ?? null;

        $label = self::NEW_GAME;
        if ($saveName !== '') {
            $label = $saveName;
        } elseif ($characterName !== '') {
            $label = $characterName;
        }

        $parts = [];
        if ($saveName !== '' && $characterName !== '') {
            $parts[] = $characterName;
        }
        if ($race !== '') {
            $parts[] = $race;
        }
        if (is_int($level) && $level > 0) {
            $parts[] = 'Level ' . $level;
        }
        if ($latestGamets !== null && $latestGamets >= 0) {
            $parts[] = 'Day ' . (intdiv($latestGamets, PlaythroughDAO::GAMETS_PER_DAY) + 1);
        }

        return ['label' => $label, 'label_detail' => implode(self::SEPARATOR, $parts)];
    }

    /**
     * Adds label and label_detail to each listed playthrough row, reading every row's latest game time in one query.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function addTo(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (is_string($item['playthrough_id'] ?? null)) {
                $ids[] = $item['playthrough_id'];
            }
        }
        $latest = PlaythroughDAO::latestGamets($ids);

        return array_map(
            static fn (array $item): array => $item + self::build($item, $latest[(string) ($item['playthrough_id'] ?? '')] ?? null),
            $items
        );
    }

    /**
     * Returns a stored text value trimmed, or '' for anything else.
     */
    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
