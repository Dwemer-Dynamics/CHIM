<?php

/**
 * Decides whether a quest objective that was displayed, completed or failed gets a comment, and from whom, before any model is asked.
 *
 * One boundary serves both speakers. The caller owns the NPC roster and
 * playback: it passes the NPCs that may comment now as positive canonical
 * character IDs it has itself validated as loaded, nearby and live, followers
 * or not, and leaves out passive witnesses. This class does
 * not check who is present. QuestCommentSpeaker reads each NPC's own quest
 * comment settings and chance with one draw, and an NPC it picks outranks the
 * narrator. Only when it picks none does the narrator roll, and only when its
 * approved definition opts in with quest_comment_enabled;
 * quest_comment_chance is a percent clamped to 0..100 and
 * quest_comment_cooldown minutes clamped to 1..60, with the donor defaults
 * off, 10 and 3 when absent.
 *
 * Admission runs while the caller holds the active playthrough row
 * (Playthrough::withActivePlaythrough with serializeDialogue), so admissions
 * of one playthrough are ordered. The objective is recorded as considered in
 * its state first, so a repeat is a duplicate whether the first was refused,
 * suppressed or failed. Only one comment is in flight per playthrough: while
 * one is generating, every other objective is refused as busy and still
 * recorded, and no speaker is drawn for it.
 *
 * The admitted caller generates outside the transaction and then calls
 * finish() exactly once, before playback, and delivers the text only when
 * finish() returns true. Nonempty text finished while its ticket still holds
 * the lease starts the shared cooldown at once, whatever later happens to
 * playback; a failure, empty text or a missing connector frees the
 * reservation without a cooldown and without falling back to the other
 * speaker. Suppressing stale output after a load or a manual line, and
 * delivering the text, stay with the caller's runtime.
 *
 * Nothing in this class can stop the caller's generation. The game's
 * dialogue.quest_comment request (api/v1/dialogue/request.php) bounds the
 * whole of it, the live quest read and the model call, by DEADLINE_SECONDS
 * from receipt, a tenth of LEASE_SECONDS, and finishes only within that
 * deadline. Should a generation still outlive the lease, this class fails
 * closed: another objective may then be admitted, and the late finish()
 * changes nothing and returns false, so its text is dropped and two comments
 * never overlap.
 */
declare(strict_types=1);

namespace Chim\Managers\Narrator;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\NarratorQuestComment;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\Normalizer\QuestObjectiveEventNormalizer;
use Chim\Managers\MessageHandler\Message\MessageRequest;
use Chim\Managers\QuestEngine\QuestCommentSpeaker;
use DateTimeImmutable;
use InvalidArgumentException;

final class NarratorQuestComments
{
    // The donor defaults of a narrator definition that has no quest comment setting.
    public const ENABLED_DEFAULT = false;
    public const CHANCE_DEFAULT = 10;
    public const COOLDOWN_DEFAULT = 3;
    public const COOLDOWN_MIN = 1;
    public const COOLDOWN_MAX = 60;
    // Longer than the slowest dialogue request should take; a generation that outlives it is dropped in finish().
    public const LEASE_SECONDS = 300;
    // The whole generation of an admitted comment, from the request's receipt to finish(); well within the lease.
    public const DEADLINE_SECONDS = 30;

    // The objective states a comment can be about, as stored with each considered objective.
    public const DISPLAYED = 'displayed';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const STATES = [self::DISPLAYED, self::COMPLETED, self::FAILED];

    // Admitted speakers.
    public const NPC = 'npc';
    public const NARRATOR = 'narrator';
    // Refusals, as admit() reports them under "outcome".
    public const INACTIVE_PLAYTHROUGH = 'inactive_playthrough';
    public const STALE_SESSION = 'stale_session';
    public const UNAVAILABLE = 'unavailable';
    public const DUPLICATE = 'duplicate';
    public const BUSY = 'busy';
    public const COOLDOWN = 'cooldown';
    public const NOT_SELECTED = 'not_selected';

    /**
     * Admits a comment on an objective of the current load, in its own short serialized transaction.
     *
     * @param string $state One of STATES: whether the objective was displayed, completed or failed.
     * @param array<string, mixed> $objective The objective {plugin, baseid, objective_index, instance_id}, as in a quest.objective_displayed payload.
     * @param list<int> $candidates The NPCs that may comment now, which the caller has validated as loaded, nearby and live.
     * @param array<string, mixed>|null $narrator The selected ordinary narrator's approved definition, or null when there is none.
     * @param (callable(): int)|null $roll Returns the narrator's 1..100 roll; random_int(1, 100) when null.
     * @param QuestCommentSpeaker|null $speaker Picks the NPC; one with the application's settings when null.
     * @return array{outcome: string, ticket?: string, character_id?: int}
     * @throws InvalidArgumentException When the state, objective or candidates are malformed.
     */
    public static function admit(
        string $playthrough,
        string $session,
        string $state,
        array $objective,
        array $candidates,
        ?array $narrator,
        ?callable $roll = null,
        ?QuestCommentSpeaker $speaker = null,
    ): array {
        // Malformed input is refused before the transaction starts.
        $objective = self::checked($state, $objective, $candidates);
        $outcome = Playthrough::withActivePlaythrough($playthrough, static function () use (
            $playthrough, $session, $state, $objective, $candidates, $narrator, $roll, $speaker
        ): array {
            if (!Playthrough::companionCommentSessionMatches($playthrough, $session)) {
                return ['outcome' => self::STALE_SESSION];
            }

            return self::admitLocked($playthrough, $state, $objective, $candidates, $narrator, $roll, $speaker);
        }, serializeDialogue: true);

        return $outcome['result'] ?? ['outcome' => self::INACTIVE_PLAYTHROUGH];
    }

    /**
     * Admits a comment inside the caller's transaction, which already holds the playthrough row and checked the load.
     *
     * For a caller, such as a narrator generate, that admits other work in the
     * same transaction. The speaker is drawn once, only after the objective was
     * found new and nothing is in flight or cooling down. $busy is the
     * caller's own live work (player, Director, narrator or book): true, or a
     * callable returning true, refuses as busy right after the objective is
     * recorded, so it stays a duplicate, and before the lease, the cooldown or
     * any draw. An admitted NPC comes back with its character_id.
     *
     * @param list<int> $candidates
     * @param array<string, mixed> $objective
     * @param array<string, mixed>|null $narrator
     * @param (callable(): int)|null $roll
     * @param bool|(callable(): bool) $busy
     * @return array{outcome: string, ticket?: string, character_id?: int}
     * @throws InvalidArgumentException When the state, objective or candidates are malformed.
     */
    public static function admitLocked(
        string $playthrough,
        string $state,
        array $objective,
        array $candidates,
        ?array $narrator,
        ?callable $roll = null,
        ?QuestCommentSpeaker $speaker = null,
        bool|callable $busy = false,
    ): array {
        $objective = self::checked($state, $objective, $candidates);
        $record = NarratorQuestComment::open($playthrough);
        if (!$record->available()) {
            return ['outcome' => self::UNAVAILABLE];
        }
        if (!$record->recordOccurrence($state, $objective)) {
            return ['outcome' => self::DUPLICATE];
        }
        if (is_bool($busy) ? $busy : $busy() === true) {
            return ['outcome' => self::BUSY];
        }
        $cooldown = self::cooldownMinutes($narrator);
        $lock = $record->state($cooldown, self::LEASE_SECONDS);
        if ($lock['busy']) {
            return ['outcome' => self::BUSY];
        }
        if ($lock['cooling']) {
            return ['outcome' => self::COOLDOWN];
        }

        // One draw picks an NPC or leaves the quest to the narrator's own roll; the NPC cooldown counts as a missed chance.
        $choice = ($speaker ?? new QuestCommentSpeaker())->choose(
            $candidates,
            static fn (): ?DateTimeImmutable => DialogueRequest::lastQuestCommentCompletedAt($playthrough)
        );
        if ($choice['speaker'] === QuestCommentSpeaker::NPC && is_int($choice['character_id'])) {
            $admitted = ['outcome' => self::NPC, 'character_id' => $choice['character_id']];
        } elseif (self::narratorRoll($narrator, $roll)) {
            $admitted = ['outcome' => self::NARRATOR];
        } else {
            return ['outcome' => self::NOT_SELECTED];
        }
        $ticket = MessageRequest::generate('narrator', new DateTimeImmutable())->requestId;
        if (!$record->reserve($ticket, $cooldown, self::LEASE_SECONDS)) {
            return ['outcome' => self::BUSY];
        }

        return $admitted + ['ticket' => $ticket];
    }

    /**
     * Ends an admitted comment; true only when its nonempty text started the cooldown, and only then may it be delivered.
     *
     * One atomic statement on its own, so it needs no lock and works after the
     * playthrough stopped being active. Call it once generation returns, before
     * playback, with null when generation failed or no connector was available.
     * False also when the ticket's lease ran out or a newer reservation
     * replaced it.
     *
     * @throws InvalidArgumentException When $ticket is not a lowercase UUID.
     */
    public static function finish(string $playthrough, string $ticket, ?string $text): bool
    {
        $record = NarratorQuestComment::open($playthrough);
        if ($text === null || trim($text) === '') {
            $record->release($ticket);

            return false;
        }

        return $record->commented($ticket, self::LEASE_SECONDS);
    }

    /**
     * The facts a comment may use: the live read's quest holding the objective, as {state, name, objectives}.
     *
     * Null when the read failed or does not list that quest. quests.active.get
     * lists only tracked, unfinished quests, so a quest that is finished (as
     * when its last objective completes or fails) or untracked is unavailable:
     * there is nothing true to say, and the admitted comment fails like any
     * other generation. The objectives are the quest's still-open ones; the
     * read does not identify objective_index, so none of them is known to be
     * the objective that changed.
     *
     * @param array{plugin: string, baseid: string, objective_index: int, instance_id: int} $objective Canonical.
     * @param array<string, mixed> $read An ActiveQuestsRead::read() answer.
     * @return array{state: string, name: string, objectives: list<string>}|null
     */
    public static function questFacts(string $state, array $objective, array $read): ?array
    {
        foreach ($read['quests'] ?? [] as $quest) {
            if (strcasecmp($quest['plugin'], $objective['plugin']) === 0 && $quest['form_id'] === $objective['baseid']) {
                return ['state' => $state, 'name' => $quest['name'], 'objectives' => $quest['objectives']];
            }
        }

        return null;
    }

    /**
     * Returns the canonical objective after checking its state and the candidate list's shape.
     *
     * QuestCommentSpeaker checks the IDs again; checking here first keeps a
     * malformed list from failing halfway through the admission.
     *
     * @param array<string, mixed> $objective
     * @param array<mixed> $candidates
     * @return array{plugin: string, baseid: string, objective_index: int, instance_id: int}
     */
    private static function checked(string $state, array $objective, array $candidates): array
    {
        if (!in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException('A quest comment state is one of ' . implode(', ', self::STATES) . '.');
        }
        if (!array_is_list($candidates) || count($candidates) > QuestCommentSpeaker::MAX_CANDIDATES) {
            throw new InvalidArgumentException('Quest comment candidates are a list of at most ' . QuestCommentSpeaker::MAX_CANDIDATES . ' NPCs.');
        }
        foreach ($candidates as $candidate) {
            if (!is_int($candidate) || $candidate < 1) {
                throw new InvalidArgumentException('A quest comment candidate must be a positive character ID.');
            }
        }

        return QuestObjectiveEventNormalizer::canonicalPayload($objective);
    }

    /**
     * Tells whether the narrator comments: its definition opts in and its chance roll passes.
     *
     * @param array<string, mixed>|null $narrator
     * @param (callable(): int)|null $roll
     */
    private static function narratorRoll(?array $narrator, ?callable $roll): bool
    {
        if ($narrator === null || ($narrator['quest_comment_enabled'] ?? self::ENABLED_DEFAULT) !== true) {
            return false;
        }
        $chance = self::clamped($narrator['quest_comment_chance'] ?? null, self::CHANCE_DEFAULT, 0, 100);
        if ($chance === 0) {
            return false;
        }
        $rolled = $roll === null ? random_int(1, 100) : $roll();

        return $rolled <= $chance;
    }

    /**
     * The shared cooldown in minutes, from the narrator definition when there is one.
     *
     * @param array<string, mixed>|null $narrator
     */
    private static function cooldownMinutes(?array $narrator): int
    {
        return self::clamped($narrator['quest_comment_cooldown'] ?? null, self::COOLDOWN_DEFAULT, self::COOLDOWN_MIN, self::COOLDOWN_MAX);
    }

    /**
     * An integer setting clamped to $min..$max; the default when it is absent or not an integer.
     */
    private static function clamped(mixed $value, int $default, int $min, int $max): int
    {
        if (!is_int($value)) {
            return $default;
        }

        return max($min, min($max, $value));
    }
}
