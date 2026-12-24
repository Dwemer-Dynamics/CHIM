<?php

/**
 * Decides whether a game event gets a comment, and which of the NPCs the game offered says it.
 *
 * The game sends up to MAX_CANDIDATES idle NPCs near the player with their
 * distance and whether each follows the player. The checks run in a fixed
 * order and the first that fails is the reason nothing is said:
 *
 * 1. gap: an unprompted line (post-combat or event comment, bored line) was
 *    admitted within dialogue.unprompted.min_gap_seconds;
 * 2. budget: dialogue.unprompted.max_per_10_minutes lines were admitted in the
 *    last 10 minutes;
 * 3. cooldown: this event was commented on within its own cooldown
 *    (dialogue.event_comments.rules over EventCommentCatalog);
 * 4. disabled: no offered NPC has the event on. dialogue.event_comments.types
 *    lists the events of each NPC; an overheard conversation needs a
 *    dialogue.interjections.chance above 0 instead. A party event takes followers only;
 * 5. npc_cooldown: every NPC left spoke an event comment within
 *    dialogue.event_comments.npc_cooldown_seconds;
 * 6. chance: the one roll for the top-scored NPC missed. The event's chance is
 *    scaled by that NPC's dialogue.event_comments.chance (50 keeps it); an
 *    overheard conversation rolls that NPC's dialogue.interjections.chance as is;
 * 7. decision_none: after the roll hit, the decision model judged that nobody
 *    would naturally remark on it now.
 *
 * A guaranteed event (EventCommentCatalog, a notable kill) skips the budget, the
 * NPC cooldown, the chance roll and the decision model; a rule chance of 0 turns
 * it off (chance). In step 4 a notable kill also takes a follower whose
 * dialogue.companion_comments.chance is above 0, as it replaces that fight's
 * post-combat comment.
 *
 * The NPCs left are scored: a follower +3, the NPC who said the last
 * unprompted line -2, -1 per 1000 units of distance (at most -2), +0.5 when it
 * sees the player; ties go to the nearer, then the lower character ID. Only
 * when the chance hits is the decision model asked, with the ASKED_CANDIDATES
 * best; it answers with one of them or nobody. Without a usable answer (none
 * saved, decisions off, timeout, error or low confidence) the top score speaks.
 *
 * Cooldowns and the budget are read from the stored requests (see
 * DialogueRequest::unpromptedSince), so a line counts only once admitted and a
 * failed or cancelled one stops counting. The caller runs choose() under the
 * playthrough lock that also records the admitted request.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;

final class EventCommentSpeaker
{
    public const MAX_CANDIDATES = 8;
    // Real seconds the budget counts lines over.
    public const BUDGET_WINDOW_SECONDS = 600;
    // Most top-scored NPCs the decision model chooses among.
    public const ASKED_CANDIDATES = 4;

    public const CHOSEN = 'chosen';
    public const GAP = 'gap';
    public const BUDGET = 'budget';
    public const COOLDOWN = 'cooldown';
    public const DISABLED = 'disabled';
    public const NPC_COOLDOWN = 'npc_cooldown';
    public const DECISION_NONE = 'decision_none';
    public const CHANCE = 'chance';

    private readonly Closure $random;

    /**
     * @param Closure(string, int): mixed $npcSetting Reads one setting for one character, as ConfigManager::getForCharacter.
     * @param Closure(string): mixed $globalSetting Reads one global setting, as ConfigManager::get.
     * @param Closure(string): array{chance: int, cooldown_seconds: int} $rule The event's chance and cooldown.
     * @param (Closure(int, int): int)|null $random Draws a whole number between its two bounds, both included.
     * @param Closure(int): ?int|null $npcCooldown An NPC's own comment cooldown in seconds from a comment_cooldown
     *     override, or null for the global setting.
     */
    public function __construct(
        private readonly Closure $npcSetting,
        private readonly Closure $globalSetting,
        private readonly Closure $rule,
        ?Closure $random = null,
        private readonly ?Closure $npcCooldown = null,
    ) {
        $this->random = $random ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    /**
     * Picks the NPC who comments on $event, or none with the reason.
     *
     * @param list<array{rid: string, character_id: int, distance: float, follower: bool, sees_player: bool}> $candidates
     *     Checked candidates (see parseCandidates()).
     * @param list<array{input_mode: string, event: ?string, speaker_character_id: ?int, at: DateTimeImmutable}> $history
     *     The playthrough's admitted unprompted lines, newest first, reaching back at least as far as the longest cooldown.
     * @param (Closure(list<array{rid: string, character_id: int, distance: float, follower: bool, sees_player: bool}>): (int|false|null))|null $ask
     *     Asks the decision model with the top candidates; returns the chosen character ID, false for nobody,
     *     or null when it could not answer.
     * @return array{reason: string, candidate: ?array{rid: string, character_id: int, distance: float, follower: bool, sees_player: bool}, asked: bool}
     */
    public function choose(string $event, array $candidates, array $history, DateTimeImmutable $now, ?Closure $ask = null,
        array $details = []): array
    {
        // Neither speaker of an overheard conversation remarks on it as a listener.
        if ($event === EventCommentCatalog::OVERHEARD && is_array($details['speaker_rids'] ?? null)) {
            $candidates = array_values(array_filter($candidates, static fn (array $candidate): bool
                => !in_array($candidate['rid'], $details['speaker_rids'], true)));
        }
        $row = EventCommentCatalog::row($event);
        $none = static fn (string $reason, bool $asked = false): array => ['reason' => $reason, 'candidate' => null, 'asked' => $asked];
        $since = static fn (int $seconds): DateTimeImmutable => $now->modify('-' . $seconds . ' seconds');

        $gap = (int) ($this->globalSetting)(ConfigManager::UNPROMPTED_MIN_GAP_SECONDS);
        if ($history !== [] && $history[0]['at'] > $since($gap)) {
            return $none(self::GAP);
        }
        $guaranteed = ($row['guaranteed'] ?? false) === true;
        $cap = (int) ($this->globalSetting)(ConfigManager::UNPROMPTED_MAX_PER_10_MINUTES);
        if (!$guaranteed && $cap > 0 && count(array_filter($history, static fn (array $line): bool => $line['at'] > $since(self::BUDGET_WINDOW_SECONDS))) >= $cap) {
            return $none(self::BUDGET);
        }
        $rule = ($this->rule)($event);
        $comments = array_values(array_filter($history, static fn (array $line): bool => $line['input_mode'] === 'event_comment'));
        foreach ($comments as $line) {
            if ($line['event'] === $event && $line['at'] > $since($rule['cooldown_seconds'])) {
                return $none(self::COOLDOWN);
            }
        }

        $enabled = array_values(array_filter($candidates, function (array $candidate) use ($event, $row): bool {
            if ($row['audience'] === EventCommentCatalog::AUDIENCE_PARTY && !$candidate['follower']) {
                return false;
            }
            if ($event === EventCommentCatalog::OVERHEARD) {
                return self::percent(($this->npcSetting)(ConfigManager::INTERJECTIONS_CHANCE, $candidate['character_id'])) > 0;
            }
            // The game gives a notable kill's remark in place of the post-combat comment, so that chance allows it too.
            if ($event === EventCommentCatalog::MIGHTY_KILL
                && self::percent(($this->npcSetting)(ConfigManager::COMPANION_COMMENTS_CHANCE, $candidate['character_id'])) > 0) {
                return true;
            }
            // A stored list may still hold an old name such as word_learned.
            $types = ($this->npcSetting)(ConfigManager::EVENT_COMMENTS_TYPES, $candidate['character_id']);
            return is_array($types) && in_array($event, array_map(EventCommentCatalog::canonical(...), $types), true);
        }));
        if ($enabled === []) {
            return $none(self::DISABLED);
        }
        $npcCooldown = (int) ($this->globalSetting)(ConfigManager::EVENT_COMMENTS_NPC_COOLDOWN_SECONDS);
        $ownCooldown = $this->npcCooldown;
        $rested = array_values(array_filter($enabled, static function (array $candidate) use ($comments, $since, $npcCooldown, $ownCooldown): bool {
            $cooldown = ($ownCooldown === null ? null : $ownCooldown($candidate['character_id'])) ?? $npcCooldown;
            foreach ($comments as $line) {
                if ($line['speaker_character_id'] === $candidate['character_id'] && $line['at'] > $since($cooldown)) {
                    return false;
                }
            }
            return true;
        }));
        if ($guaranteed) {
            $rested = $enabled;
        }
        if ($rested === []) {
            return $none(self::NPC_COOLDOWN);
        }

        $lastSpeaker = $history[0]['speaker_character_id'] ?? null;
        $scored = array_map(static fn (array $candidate): array => $candidate + ['score' => self::score($candidate, $lastSpeaker)], $rested);
        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['distance'], $a['character_id']]
            <=> [$a['score'], $b['distance'], $b['character_id']]);
        $plain = static fn (array $candidate): array => array_diff_key($candidate, ['score' => true]);
        if ($guaranteed) {
            return $rule['chance'] <= 0 ? $none(self::CHANCE) : ['reason' => self::CHOSEN, 'candidate' => $plain($scored[0]), 'asked' => false];
        }
        // The one chance roll comes first, for the top-scored NPC, scaled by its readiness; most events end here.
        // An overheard remark has its own plain percent instead.
        $top = $scored[0];
        if ($event === EventCommentCatalog::OVERHEARD) {
            $chance = self::percent(($this->npcSetting)(ConfigManager::INTERJECTIONS_CHANCE, $top['character_id']));
        } else {
            $scale = ($this->npcSetting)(ConfigManager::EVENT_COMMENTS_CHANCE, $top['character_id']);
            $chance = min(100, intdiv($rule['chance'] * (is_int($scale) ? max(0, min(100, $scale)) : 50), 50));
        }
        if ($chance <= 0 || ($this->random)(1, 100) > $chance) {
            return $none(self::CHANCE);
        }
        // Then the decision model picks who would naturally say it, or nobody. Without a usable answer the top score speaks.
        if ($ask !== null) {
            $answer = $ask(array_map($plain, array_slice($scored, 0, self::ASKED_CANDIDATES)));
            if ($answer === false) {
                return $none(self::DECISION_NONE, true);
            }
            foreach ($scored as $candidate) {
                if (is_int($answer) && $candidate['character_id'] === $answer) {
                    return ['reason' => self::CHOSEN, 'candidate' => $plain($candidate), 'asked' => true];
                }
            }
        }

        return ['reason' => self::CHOSEN, 'candidate' => $plain($top), 'asked' => false];
    }

    /**
     * Checks the candidates the game sent: 1 to MAX_CANDIDATES, each once, with a rid, a positive character ID, a
     * distance of 0 or more and a follower flag; sees_player is optional.
     *
     * @return list<array{rid: string, character_id: int, distance: float, follower: bool, sees_player: bool}>
     * @throws InvalidArgumentException When the list or one entry is malformed.
     */
    public static function parseCandidates(mixed $candidates): array
    {
        if (!is_array($candidates) || !array_is_list($candidates) || $candidates === [] || count($candidates) > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('candidates must be a list of 1 to ' . self::MAX_CANDIDATES . ' NPCs.');
        }
        $parsed = [];
        $seen = [];
        foreach ($candidates as $candidate) {
            $rid = $candidate['rid'] ?? null;
            $id = $candidate['character_id'] ?? null;
            $distance = $candidate['distance'] ?? null;
            $follower = $candidate['follower'] ?? null;
            $sees = $candidate['sees_player'] ?? false;
            $runtime = RuntimeId::tryParse($rid);
            if (!is_array($candidate) || $runtime === null
                || !is_int($id) || $id <= 0 || $id > 2147483647
                || !(is_int($distance) || is_float($distance)) || !is_finite((float) $distance) || $distance < 0
                || !is_bool($follower) || !is_bool($sees)) {
                throw new InvalidArgumentException('Each candidate needs a rid, a character_id, a distance of 0 or more and a follower flag.');
            }
            $key = $runtime->value;
            if (isset($seen[$key]) || isset($seen['#' . $id])) {
                throw new InvalidArgumentException('A candidate is offered twice.');
            }
            $seen[$key] = $seen['#' . $id] = true;
            $parsed[] = ['rid' => $runtime->value, 'character_id' => $id, 'distance' => (float) $distance, 'follower' => $follower, 'sees_player' => $sees];
        }

        return $parsed;
    }

    /** A stored percent setting as 0 to 100; anything else counts as 0. */
    private static function percent(mixed $value): int
    {
        return is_int($value) ? max(0, min(100, $value)) : 0;
    }

    /** The plain score of one candidate; see the class comment. */
    private static function score(array $candidate, ?int $lastSpeaker): float
    {
        return ($candidate['follower'] ? 3.0 : 0.0)
            - ($lastSpeaker !== null && $candidate['character_id'] === $lastSpeaker ? 2.0 : 0.0)
            - min(2.0, $candidate['distance'] / 1000.0)
            + ($candidate['sees_player'] ? 0.5 : 0.0);
    }
}
