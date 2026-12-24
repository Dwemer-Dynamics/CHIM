<?php

/**
 * Words quest progress as the game worded it, and folds a burst of updates of one quest into one line.
 *
 * One objective change reads 'Quest "Bleak Falls Barrow": new objective "Retrieve the Dragonstone".'
 * The changes of one quest that follow each other in a history or a memory become one line, such as
 * 'Quest "Bleak Falls Barrow": completed "Retrieve the Dragonstone"; new objective "Deliver the
 * Dragonstone to Farengar".' Of an objective that changed more than once in such a run only its last
 * state is written. The quest name and the objective text are the game's own, never rewritten.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class QuestProgressText
{
    // The states the game reports for an objective, with the words a line writes for each.
    public const STATES = ['displayed' => 'new objective', 'completed' => 'completed', 'failed' => 'failed'];
    // The bounds of the plugin's journal reading (QuestJournal): bytes of a quest name and of an objective.
    public const MAX_NAME_BYTES = 256;
    public const MAX_OBJECTIVE_BYTES = 512;
    // The history line key that holds what a quest line is folded from; fold() removes it.
    public const LINE_KEY = 'quest';
    // How many objectives one folded line names; a longer run starts another line.
    private const MAX_FOLDED = 8;

    /**
     * Tells whether a value is game text that may reach a prompt: valid UTF-8 within $maxBytes, with no
     * control or format character, line break or angle bracket, and not only white space.
     */
    public static function isPlain(mixed $value, int $maxBytes): bool
    {
        return is_string($value) && strlen($value) <= $maxBytes && trim($value) !== ''
            && preg_match('/[<>\p{C}\p{Zl}\p{Zp}]/u', $value) === 0;
    }

    /**
     * Returns the line of one stored quest objective event, or null for an event that holds its identity only.
     *
     * @param array<string, mixed> $payload
     */
    public static function eventLine(array $payload): ?string
    {
        $change = self::change($payload);

        return $change === null ? null : self::line($change['name'], [$change]);
    }

    /**
     * Returns what a quest objective payload is folded from, or null for an event that holds its identity only.
     *
     * @param array<string, mixed> $payload
     * @return array{quest: string, objective: string, name: string, state: string, text: string}|null
     */
    public static function change(array $payload): ?array
    {
        $state = $payload['state'] ?? null;
        $text = $payload['objective_text'] ?? null;
        if (!is_string($state) || !isset(self::STATES[$state]) || !is_string($text) || $text === '') {
            return null;
        }

        return [
            'quest' => ($payload['plugin'] ?? '') . '|' . ($payload['baseid'] ?? ''),
            'objective' => ($payload['objective_index'] ?? '') . '|' . ($payload['instance_id'] ?? ''),
            'name' => is_string($payload['quest_name'] ?? null) ? trim($payload['quest_name']) : '',
            'state' => $state,
            'text' => trim($text),
        ];
    }

    /**
     * Folds the quest lines of one quest that follow each other, and removes their LINE_KEY.
     *
     * A folded line keeps the ids and the game time of the first one. Any other line between two
     * updates keeps them apart, so the history stays in the order things happened. A line without
     * text, such as one the history leaves blank, is passed through.
     *
     * @param list<array<string, mixed>> $lines History lines in game-time order; a quest line carries LINE_KEY as change() returns it.
     * @return list<array<string, mixed>>
     */
    public static function fold(array $lines): array
    {
        $folded = [];
        $run = [];
        $quest = null;
        foreach ($lines as $line) {
            $change = $line[self::LINE_KEY] ?? null;
            unset($line[self::LINE_KEY]);
            if (!is_array($change) || ($line['text'] ?? '') === '') {
                $folded[] = $line;
                $run = [];
                $quest = null;
                continue;
            }
            if ($quest === $change['quest'] && (isset($run[$change['objective']]) || count($run) < self::MAX_FOLDED)) {
                // The later state of an objective replaces the earlier one and moves to the end.
                unset($run[$change['objective']]);
                $run[$change['objective']] = $change;
                $folded[count($folded) - 1]['text'] = self::line($change['name'], array_values($run));
                continue;
            }
            $quest = $change['quest'];
            $run = [$change['objective'] => $change];
            $folded[] = $line;
        }

        return $folded;
    }

    /**
     * Writes one line for the changes of one quest, in the order they happened.
     *
     * @param list<array{state: string, text: string}> $changes
     */
    private static function line(string $name, array $changes): string
    {
        $parts = array_map(
            static fn (array $change): string => self::STATES[$change['state']] . ' "' . $change['text'] . '"',
            $changes
        );

        return ($name === '' ? 'Quest update' : "Quest \"{$name}\"") . ': ' . implode('; ', $parts) . '.';
    }
}
