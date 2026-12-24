<?php

/**
 * Carries letters between the player and Background Life NPCs: the player writes, a courier collects, the NPC reads and answers.
 *
 * The player writes to a roster NPC from the UI. The bgl-letters worker
 * sends the game's courier for every waiting letter at once; the courier
 * takes them and the fee, and after bgl.courier.delay_hours game hours each
 * NPC receives its letter. If the game has no courier, or the courier never
 * reaches the player, the letters go anyway, without a courier and without
 * the fee. A received letter becomes a memory of its NPC, and the NPC is
 * asked to write back on its next Background Life run. Until the letters are
 * talked through face to face, the NPC's dialogue prompt shows the
 * correspondence. Every step is a receipt with a game time, so loading an
 * earlier save takes back whatever came after it.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglLetter;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\BglTask;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;
use DomainException;
use InvalidArgumentException;

final class BglLetters
{
    // Longest letter the player may write, in characters.
    public const MAX_BODY = 2000;
    // Longest letter title, as the bgl-life worker cuts an NPC's.
    public const MAX_TITLE = 120;
    // Letters from the player shown to an NPC that answers them, and letters shown in a dialogue prompt.
    public const MAX_UNANSWERED = 3;
    public const MAX_CORRESPONDENCE = 6;
    // A letter stays in the dialogue prompt for one game hour after it first came up, so the whole conversation keeps it.
    public const DISCUSSED_WINDOW_GAMETS = WorldManager::GAMETS_PER_HOUR;

    /**
     * Uses the given settings.
     */
    public function __construct(private readonly ConfigManager $config = new ConfigManager())
    {
    }

    /**
     * Stores a letter from the player to a roster NPC; the courier collects it on the worker's next pass.
     *
     * The caller runs this under Playthrough::withActivePlaythrough. Only one letter per NPC may wait for the
     * courier at a time. $inReplyTo, when given, must be a letter that NPC wrote to the player.
     *
     * @return array{letter_id: int, title: string, fee: int, delay_hours: int}
     * @throws InvalidArgumentException When the letter is empty or too long, or $inReplyTo is not that NPC's letter.
     * @throws DomainException not_on_roster, no_game_time, letter_pending or daily_limit.
     */
    public function writeFromPlayer(string $playthroughId, int $characterId, string $body, ?int $inReplyTo = null): array
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", $body));
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new InvalidArgumentException('The letter must be 1 to ' . self::MAX_BODY . ' characters.');
        }
        if (!in_array($characterId, array_column(BglPosition::findRoster(), 'character_id'), true)) {
            throw new DomainException('not_on_roster');
        }
        $moment = BglRun::findNewestMoment($playthroughId);
        if ($moment === null) {
            throw new DomainException('no_game_time');
        }
        if (BglLetter::hasLetterAwaitingCourier($playthroughId, $characterId)) {
            throw new DomainException('letter_pending');
        }
        $limit = (int) $this->config->get(ConfigManager::BGL_COURIER_DAILY_LIMIT);
        $dayStart = $moment['gamets'] - 24 * WorldManager::GAMETS_PER_HOUR;
        if ($limit > 0 && BglLetter::countFromPlayerSince($playthroughId, $dayStart) >= $limit) {
            throw new DomainException('daily_limit');
        }
        if ($inReplyTo !== null) {
            $original = BglLetter::find($playthroughId, $inReplyTo);
            if ($original === null || $original['author_character_id'] !== $characterId || $original['recipient_character_id'] !== null) {
                throw new InvalidArgumentException('in_reply_to must name a letter this NPC wrote to the player.');
            }
        }

        $npcName = Npc::findByCharacterId($characterId)?->getCanonicalName() ?? 'someone';
        $title = $this->uniqueTitle($playthroughId, 'A letter from ' . PlayerName::forDisplay() . " to {$npcName} ("
            . WorldManager::clock($moment['gamets'])['date'] . ')');
        $fee = (int) $this->config->get(ConfigManager::BGL_COURIER_FEE);
        $letterId = BglLetter::insertFromPlayer([
            'playthrough_id' => $playthroughId,
            'gamets' => $moment['gamets'],
            'recipient_character_id' => $characterId,
            'title' => $title,
            'body' => $body,
            'in_reply_to' => $inReplyTo,
            'fee' => $fee,
        ]);

        return ['letter_id' => $letterId, 'title' => $title, 'fee' => $fee, 'delay_hours' => $this->delayHours()];
    }

    /**
     * Lets one collected letter reach its NPC at the time it arrives, and asks the NPC to answer it.
     *
     * The receipt and the request to write back are stored together, only while this load is still active.
     * The NPC is asked to answer only while it is on the roster and its Send Letters setting is on. While the player is
     * close to it (BglDrive::isPlayerClose) it is not asked: a later run answers once the player is away.
     * Returns false when the load changed or the letter had already arrived.
     *
     * @param array{id: int, recipient_character_id: int, due_gamets: int} $letter
     */
    public function deliver(string $playthroughId, string $sessionId, array $letter): bool
    {
        $characterId = $letter['recipient_character_id'];
        $answers = in_array($characterId, array_column(BglPosition::findRoster(), 'character_id'), true)
            && $this->config->getForCharacter(ConfigManager::BGL_LETTERS, $characterId) === true;
        $moment = $answers ? BglRun::findNewestMoment($playthroughId) : null;
        if ($moment !== null) {
            $location = BglPosition::findLatest($playthroughId, [$characterId])[$characterId]['location_id'] ?? null;
            $answers = !(new BglDrive($this->config))->isPlayerClose($playthroughId, (int) $moment['gamets'], (int) $moment['gametm'],
                $location === null ? null : (int) $location);
        }
        $outcome = Playthrough::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $sessionId, $letter, $characterId, $answers): bool {
            if (!BglLetter::addReceipt($playthroughId, $sessionId, $letter['id'], $letter['due_gamets'], BglLetter::RECEIVED)) {
                return false;
            }
            if ($answers) {
                BglTask::addLetterRequest($playthroughId, $characterId, $letter['due_gamets']);
            }

            return true;
        });

        return isset($outcome['result']) && $outcome['result'] === true;
    }

    /**
     * Returns the game hours a letter from the player travels.
     */
    public function delayHours(): int
    {
        return (int) $this->config->get(ConfigManager::BGL_COURIER_DELAY_HOURS);
    }

    /**
     * Writes the letters from the player an NPC received and has not answered, for its Background Life prompt.
     *
     * Each letter is "Letter from <player>, received <date>:" followed by its text. '' when there are none.
     *
     * @param list<array{id: int, title: string, body: string, received_gamets: int}> $letters
     */
    public static function unansweredText(array $letters): string
    {
        $player = PlayerName::forDisplay();
        $parts = array_map(static fn (array $letter): string => "Letter from {$player}, received "
            . WorldManager::clock($letter['received_gamets'])['date'] . ":\n" . trim($letter['body']), $letters);

        return implode("\n\n", $parts);
    }

    /**
     * Returns the correspondence lines of an NPC's dialogue prompt, oldest first, and marks those letters discussed.
     *
     * A letter shows until it has been talked through face to face: the first prompt that shows it marks it
     * discussed, and it stays for one more game hour so the rest of that conversation keeps it. Without a
     * load session nothing is marked, so the letters stay until a game is connected.
     *
     * @return list<string>
     */
    public function correspondenceForDialogue(string $playthroughId, int $characterId, int $gamets, string $npcName): array
    {
        $rows = BglLetter::findCorrespondence($playthroughId, $characterId, $gamets, self::DISCUSSED_WINDOW_GAMETS, self::MAX_CORRESPONDENCE);
        if ($rows === []) {
            return [];
        }
        $session = Playthrough::findActiveSession();
        if (($session['playthrough_id'] ?? null) === $playthroughId) {
            BglLetter::markDiscussed($playthroughId, $session['session_id'], array_column($rows, 'id'), $gamets);
        }

        $player = PlayerName::forDisplay();
        $lines = [];
        foreach (array_reverse($rows) as $row) {
            $date = WorldManager::clock($row['gamets'])['date'];
            $head = match (true) {
                $row['from_player'] => "Letter from {$player} to {$npcName}, received {$date}:",
                $row['status'] === 'read' => "Letter from {$npcName} to {$player}, sent {$date} ({$player} has received and read it):",
                default => "Letter from {$npcName} to {$player}, sent {$date} ({$npcName} does not know yet whether it arrived):",
            };
            $lines[] = $head . "\n" . trim($row['body']);
        }

        return $lines;
    }

    /**
     * Notes that the player read a letter from an NPC, found by the title of the note the game showed.
     *
     * Returns the letter's ID, or null when no unread letter from an NPC has that title or no game is loaded.
     */
    public static function markRead(string $playthroughId, string $title, int $gamets): ?int
    {
        $session = Playthrough::findActiveSession();
        if (($session['playthrough_id'] ?? null) !== $playthroughId || trim($title) === '') {
            return null;
        }

        return BglLetter::markReadByTitle($playthroughId, $session['session_id'], $title, $gamets);
    }

    /**
     * Returns the title, with " 2", " 3"... added when another letter of the playthrough already has it.
     */
    private function uniqueTitle(string $playthroughId, string $base): string
    {
        $base = mb_substr(trim(preg_replace('/\s+/u', ' ', $base) ?? $base), 0, self::MAX_TITLE - 4);
        $title = $base;
        for ($n = 2; BglLetter::titleTaken($playthroughId, $title) && $n < 100; $n++) {
            $title = "{$base} {$n}";
        }

        return $title;
    }
}
