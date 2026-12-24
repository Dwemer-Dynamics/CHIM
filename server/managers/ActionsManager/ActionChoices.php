<?php

/**
 * A closed choice frozen per line: the action row carries the exact labels the game attested.
 *
 * The resolver expands a row with "choices" into one complete option per label and accepts only an
 * answer whose target is one of those labels (ActionResolver::fieldsFor()). The owning action maps the
 * chosen label back to its frozen candidate before anything is published, so the model can never name
 * a target, place, object or pace the line did not offer. travel_to, go_through, move_to, pick_up_item and set_pace use it.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class ActionChoices
{
    /** The row key holding the frozen labels. Never shown to the dialogue model as a list of its own. */
    public const KEY = 'choices';

    /** The most labels one row may carry. A longer list offers nothing. */
    public const MAX_CHOICES = 32;

    /**
     * Keeps each label that occurs once, trimmed, in order. A label used twice cannot be told apart and is left out.
     *
     * @param list<string> $labels
     * @return list<string>
     */
    public static function unique(array $labels): array
    {
        $counts = [];
        foreach ($labels as $label) {
            $key = mb_strtolower(trim($label));
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $kept = [];
        foreach ($labels as $label) {
            $clean = trim($label);
            if ($clean !== '' && $counts[mb_strtolower($clean)] === 1) {
                $kept[] = $clean;
            }
        }

        return count($kept) > self::MAX_CHOICES ? [] : $kept;
    }

    /**
     * Writes the frozen labels into the row for both calls: the description and target argument name them, and
     * the row key lets the resolver build one complete option per label. No labels leaves the row unchanged.
     *
     * @param array<string, mixed> $row
     * @param list<string> $labels
     * @return array<string, mixed>
     */
    public static function withChoices(array $row, array $labels, string $noun): array
    {
        if ($labels === []) {
            return $row;
        }
        $list = json_encode($labels, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
        $row['description'] = rtrim((string) ($row['description'] ?? '')) . ' Accepted ' . $noun . ': ' . $list . '.';
        $arguments = is_array($row['arguments'] ?? null) ? $row['arguments'] : [];
        $arguments['target'] = 'Exactly one of: ' . $list . '.';
        $row['arguments'] = $arguments;
        $row[self::KEY] = $labels;

        return $row;
    }

    /**
     * Returns the one frozen label the text names, or null. An exact label wins; otherwise one unique
     * case-insensitive match. Anything else, including an empty text, names nothing.
     *
     * @param list<string> $labels
     */
    public static function pick(mixed $target, array $labels): ?string
    {
        if (!is_string($target)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $target) ?? '');
        if ($clean === '') {
            return null;
        }
        if (in_array($clean, $labels, true)) {
            return $clean;
        }
        $hits = array_values(array_filter(
            $labels,
            static fn (string $label): bool => mb_strtolower($label) === mb_strtolower($clean)
        ));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * The resolver's reply fields for an answer to a row that carries choices: the action and its one label as
     * action_target, or no action when the target is not one label. The label is the only argument these actions
     * read, so a stray item or amount next to a valid label is ignored (the decision model sometimes copies a
     * carried item's FormID from another action's row; log 9611 lost a pick_up_item that way).
     *
     * @param array<string, mixed> $answer
     * @param list<string> $labels
     * @return array<string, mixed>
     */
    public static function fields(string $name, array $answer, array $labels): array
    {
        $label = self::pick($answer['target'] ?? null, $labels);

        return $label === null ? ['action' => ''] : ['action' => $name, 'action_target' => $label];
    }

    /**
     * The frozen labels of a row, or null when it carries none.
     *
     * @param array<string, mixed> $row
     * @return list<string>|null
     */
    public static function of(array $row): ?array
    {
        $labels = $row[self::KEY] ?? null;
        if (!is_array($labels) || $labels === [] || !array_is_list($labels)) {
            return null;
        }
        foreach ($labels as $label) {
            if (!is_string($label) || $label === '') {
                return null;
            }
        }

        return $labels;
    }
}
