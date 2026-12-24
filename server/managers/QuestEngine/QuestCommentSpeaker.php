<?php

/**
 * Decides whether one of the NPCs the game offers may comment on a quest.
 *
 * Each NPC's quest.npc_comments.chance is read on the server through the
 * usual NPC, profile, NPC defaults, Global and default levels. One NPC with a
 * chance above 0 is picked with equal odds, and its chance decides whether it
 * speaks. When no NPC speaks, the result only makes the
 * quest eligible for the narrator's comment, which its own settings still
 * gate; it does not promise that the narrator speaks.
 *
 * The Global quest.npc_comments.cooldown_minutes keeps NPC quest comments
 * apart in real time: while the last spoken one is more recent than that,
 * nothing is drawn and the quest falls to the narrator, as when the chance
 * misses. 0 turns the cooldown off.
 *
 * Callers must authenticate the request and pass only valid, active
 * canonical character IDs they have resolved themselves. This class neither
 * looks IDs up, checks who is present, nor remembers former party members.
 * ConfigManager resolves an ID without an NPC row through the NPC defaults,
 * Global and default levels, so an unchecked ID could be chosen while those
 * leave the chance above 0.
 *
 * A single random draw decides both the NPC and the chance, so a comment is
 * rolled exactly once. Whether a connector exists or generation succeeds is
 * decided later, not here.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Managers\ConfigManager\ConfigManager;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class QuestCommentSpeaker
{
    // Most NPC IDs one choice accepts, duplicates included.
    public const MAX_CANDIDATES = 16;

    // An NPC comments, or the quest falls back to the narrator's separately gated comment.
    public const NPC = 'npc';
    public const NARRATOR = 'narrator';

    // Why that result was reached.
    public const CHOSEN = 'chosen';
    public const NO_ENABLED_NPC = 'no_enabled_npc';
    public const CHANCE_MISSED = 'chance_missed';
    public const NPC_COOLDOWN = 'npc_cooldown';

    /** @var Closure(int, int): int */
    private readonly Closure $random;

    /**
     * Uses the given settings and random draw, or else the application's settings and random_int.
     *
     * @param (Closure(int, int): int)|null $random Draws a whole number between its two bounds, both included.
     */
    public function __construct(
        private readonly ConfigManager $config = new ConfigManager(),
        ?Closure $random = null,
    ) {
        $this->random = $random ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    /**
     * Returns the NPC that comments on a quest, or the narrator fallback when none is enabled or the chance misses.
     *
     * The narrator result is eligibility for the narrator's own gated comment, not a delivered one.
     * Duplicate IDs count once. Without an enabled NPC nothing is drawn. With
     * n enabled NPCs one number from 1 to 100 × n is drawn: its hundred picks
     * the NPC, and its place within that hundred (1 to 100) is compared with
     * the NPC's chance, so 0 never and 100 always lets it speak.
     *
     * $lastNpcComment is asked only when an NPC is enabled and the cooldown is
     * above 0. It returns when the last NPC quest comment was spoken, or null
     * for none; a time within the cooldown refuses before the draw.
     *
     * @param list<int> $characterIds Valid, active canonical character IDs the caller has already authenticated and resolved.
     * @param (Closure(): ?DateTimeImmutable)|null $lastNpcComment When the last NPC quest comment was spoken; null skips the cooldown.
     * @return array{speaker: string, character_id: int|null, reason: string}
     */
    public function choose(array $characterIds, ?Closure $lastNpcComment = null, ?DateTimeImmutable $now = null): array
    {
        if (count($characterIds) > self::MAX_CANDIDATES) {
            throw new InvalidArgumentException('A quest comment accepts at most ' . self::MAX_CANDIDATES . ' NPCs.');
        }
        $unique = [];
        foreach ($characterIds as $characterId) {
            if (!is_int($characterId) || $characterId < 1) {
                throw new InvalidArgumentException('A quest comment NPC must be a positive character ID.');
            }
            $unique[$characterId] = $characterId;
        }
        $enabled = array_values(array_filter(
            $unique,
            fn (int $characterId): bool => $this->config->getForCharacter(ConfigManager::QUEST_NPC_COMMENTS_CHANCE, $characterId) > 0
        ));
        if ($enabled === []) {
            return ['speaker' => self::NARRATOR, 'character_id' => null, 'reason' => self::NO_ENABLED_NPC];
        }
        if ($lastNpcComment !== null && $this->coolingDown($lastNpcComment, $now)) {
            return ['speaker' => self::NARRATOR, 'character_id' => null, 'reason' => self::NPC_COOLDOWN];
        }

        $draw = ($this->random)(1, 100 * count($enabled)) - 1;
        $characterId = $enabled[intdiv($draw, 100)];
        $percent = $draw % 100 + 1;
        if ($percent > $this->config->getForCharacter(ConfigManager::QUEST_NPC_COMMENTS_CHANCE, $characterId)) {
            return ['speaker' => self::NARRATOR, 'character_id' => null, 'reason' => self::CHANCE_MISSED];
        }
        return ['speaker' => self::NPC, 'character_id' => $characterId, 'reason' => self::CHOSEN];
    }

    /**
     * Tells whether the last NPC quest comment is more recent than the Global cooldown.
     *
     * @param Closure(): ?DateTimeImmutable $lastNpcComment
     */
    private function coolingDown(Closure $lastNpcComment, ?DateTimeImmutable $now): bool
    {
        $minutes = $this->config->get(ConfigManager::QUEST_NPC_COMMENTS_COOLDOWN_MINUTES);
        if (!is_int($minutes) || $minutes <= 0) {
            return false;
        }
        $last = $lastNpcComment();
        if ($last === null) {
            return false;
        }
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $last->getTimestamp() + min($minutes, 60) * 60 > $now->getTimestamp();
    }
}
