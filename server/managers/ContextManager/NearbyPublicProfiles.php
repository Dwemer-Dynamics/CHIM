<?php

/**
 * Reads what other NPCs may know about the NPCs standing near the player: their authored public summary and appearance.
 *
 * An author opts an NPC in by filling its public_summary or public_appearance
 * in the NPC editor; nothing else ever writes them, and no private field (core,
 * biography, appearance, recent developments or a vision description) is read
 * here. The texts reach only the answering NPC's ordinary direct answer to the
 * player, beside the exact actors.present row of each NPC, never by name.
 *
 * The rows are bound to the game's original line before any plugin sees it
 * (binding()), like the equipped items sample. A row counts only when its
 * canonical runtime ID is listed once, the actor is not the player, the
 * answering NPC or a runtime (FF) actor, it resolves through the actor resolver
 * of the active load to exactly one NPC that no other row resolves to, and the
 * player has not excluded it in this playthrough. Anything unsure leaves the
 * actor out. Only the first SCAN_MAX rows are read and at most MAX_ACTORS
 * actors are resolved, so a long list costs no more.
 *
 * Nothing is stored or added to the request, the actors data or the history.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\Npc;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;

final class NearbyPublicProfiles
{
    // The existing excluded prompt section keys; the player's own background and appearance use them too.
    public const SUMMARY_SECTION = 'nearby_actors.basic_summary';
    public const APPEARANCE_SECTION = 'nearby_actors.appearance';
    // The column lengths of core_npc; a longer stored text is never shortened, only left out.
    public const SUMMARY_MAX_CHARS = 240;
    public const APPEARANCE_MAX_CHARS = 480;
    // Longest escaped text of each, as written into the prompt; a text that escapes longer is left out in the same way.
    private const SUMMARY_MAX_ESCAPED = 480;
    private const APPEARANCE_MAX_ESCAPED = 960;
    // actors.present rows read, and actors resolved, however long the list is.
    private const SCAN_MAX = 16;
    private const MAX_ACTORS = 8;
    // Characters of escaped public text for the whole section; an actor whose texts no longer fit gets none.
    private const MAX_TOTAL_CHARS = 2400;

    /**
     * Binds the original direct player line and the present actors it may describe, in their listed order, or null.
     *
     * The turn checks are those of the equipped items sample (NearbyEquippedItems::binding()), so both accept the
     * same lines; each actor keeps the displayed name the line gave it, so a request that renames, repeats or
     * drops one no longer matches.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function binding(array $input): ?array
    {
        $binding = NearbyEquippedItems::binding($input);
        $present = $input['actors']['present'] ?? null;
        if ($binding === null || !is_array($present) || !array_is_list($present)) {
            return null;
        }
        $actors = [];
        foreach (array_slice($present, 0, self::SCAN_MAX) as $actor) {
            $rid = is_array($actor) ? ($actor['rid'] ?? null) : null;
            // The scene holds only exact canonical IDs listed once, never the player or the answering NPC.
            if (is_string($rid) && isset($binding['scene'][$rid]) && RuntimeId::tryParse($rid)?->isRuntime() === false) {
                $actors[] = [$rid, $actor['name']];
            }
            if (count($actors) >= self::MAX_ACTORS) {
                break;
            }
        }
        if ($actors === []) {
            return null;
        }
        $binding['actors'] = $actors;

        return $binding;
    }

    /**
     * Returns the public texts of the bound actors that have any, by exact runtime ID, trimmed and on one line, not
     * yet escaped (escapedSummary(), escapedAppearance()).
     *
     * Call it while $playthroughId is the active playthrough (Playthrough::withActivePlaythrough()). Only the
     * texts asked for are returned; an actor with neither written is left out. One query reads both texts of
     * every admitted NPC and nothing else.
     *
     * @param array<string, mixed> $binding A result of binding().
     * @param int $listenerId The answering NPC, which is never described to itself.
     * @return array<string, array{summary: string, appearance: string}>
     */
    public static function read(
        array $binding,
        string $playthroughId,
        int $listenerId,
        bool $withSummary,
        bool $withAppearance,
        ?RuntimeReferenceResolver $resolver = null
    ): array {
        if (!$withSummary && !$withAppearance) {
            return [];
        }
        $resolver ??= RuntimeReferenceResolver::createDefault();
        // Each row's character, and how many rows reached it: two rows that are one NPC are both left out.
        $characters = [];
        $counts = [];
        foreach ($binding['actors'] as [$rid]) {
            $actor = $resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid);
            $characterId = is_int($actor->stableId) ? $actor->stableId : null;
            if (!$actor->isResolved() || $actor->formId === null || $characterId === null || $actor->rid !== $rid
                || $actor->formId->rid->isPlayer() || $actor->formId->rid->isRuntime() || $characterId === $listenerId) {
                continue;
            }
            $characters[$rid] = $characterId;
            $counts[$characterId] = ($counts[$characterId] ?? 0) + 1;
        }
        $characters = array_filter($characters, static fn (int $characterId): bool => $counts[$characterId] === 1);
        $stored = $characters === [] ? [] : Npc::findPublicProfiles(array_values($characters));

        $profiles = [];
        $total = 0;
        foreach ($characters as $rid => $characterId) {
            $summary = $withSummary
                ? self::oneLine($stored[$characterId]['public_summary'] ?? null, self::SUMMARY_MAX_CHARS, self::SUMMARY_MAX_ESCAPED) : '';
            $appearance = $withAppearance ? self::oneLine(
                $stored[$characterId]['public_appearance'] ?? null, self::APPEARANCE_MAX_CHARS, self::APPEARANCE_MAX_ESCAPED
            ) : '';
            $length = mb_strlen(self::escape($summary)) + mb_strlen(self::escape($appearance));
            if ($length === 0 || $total + $length > self::MAX_TOTAL_CHARS) {
                continue;
            }
            $total += $length;
            $profiles[(string) $rid] = ['summary' => $summary, 'appearance' => $appearance];
        }

        return $profiles;
    }

    /**
     * Returns a public summary as the escaped single line written into its nearby_actors row, or '' when unusable.
     *
     * Checked again whatever the caller passes, so the prompt never gets a longer, multi-line or unescaped text.
     */
    public static function escapedSummary(mixed $text): string
    {
        return self::escape(self::oneLine($text, self::SUMMARY_MAX_CHARS, self::SUMMARY_MAX_ESCAPED));
    }

    /**
     * Returns a public appearance as the escaped single line written into its nearby_actors row, or '' when unusable.
     */
    public static function escapedAppearance(mixed $text): string
    {
        return self::escape(self::oneLine($text, self::APPEARANCE_MAX_CHARS, self::APPEARANCE_MAX_ESCAPED));
    }

    /**
     * Returns the text trimmed on one line, not escaped, or '' when it is blank or unusable.
     *
     * Every format character (bidirectional embeddings, overrides and isolates, zero-width marks) is removed, and every
     * run of white space, line or paragraph separators and control characters is one space. A text longer than its
     * column, or longer than $maxEscaped once escaped, or not valid UTF-8, is left out rather than cut, so nothing
     * half-written is shown.
     */
    private static function oneLine(mixed $text, int $maxChars, int $maxEscaped): string
    {
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > $maxChars) {
            return '';
        }
        $line = preg_replace(['/\p{Cf}+/u', '/[\s\p{Z}\p{Cc}]+/u'], ['', ' '], $text);
        $line = is_string($line) ? trim($line) : '';

        return mb_strlen(self::escape($line)) > $maxEscaped ? '' : $line;
    }

    /**
     * Escapes text as PromptManager does, once.
     */
    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
