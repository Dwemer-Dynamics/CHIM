<?php

/**
 * Simulates conversations between a Background Life NPC and someone near it, or a merchant it traded with.
 *
 * A roster NPC that stays somewhere may talk with one person the game finds
 * near it (bgl.nearby.get): the same interior cell, or within RADIUS outdoors,
 * on the roster or not. A person CHIM does not know yet is registered first
 * (bgl.npc.register, the usual npc.add), so the conversation can reach its
 * memories. A pair talks at most once every PAIR_COOLDOWN_HOURS of game time.
 * A real deal with a merchant gets a short exchange about it as well.
 *
 * One model call writes the lines from both profiles. The conversation is
 * stored in core_bgl_conversation and as a bgl.conversation context event with
 * the people CHIM knows as its characters and no party, so only they remember
 * it. Nothing here locks a row or calls the model by itself: the bgl-life
 * worker decides when, and stores inside its capture.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\Entities\System\BglConversation as BglConversationRow;
use Chim\Core\Entities\System\BglRun;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\WorldManager\WorldManager;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class BglConversation
{
    public const NEARBY_METHOD = 'bgl.nearby.get';
    public const REGISTER_METHOD = 'bgl.npc.register';
    // How far outdoors, in game units, someone counts as near; indoors the whole cell counts.
    public const RADIUS = 4800;
    // People the game lists at most.
    public const NEARBY_LIMIT = 20;
    // Game hours before the same two people talk again.
    public const PAIR_COOLDOWN_HOURS = 4;
    public const STAY = 'stay';
    public const TRADE = 'trade';
    public const PURPOSE = 'worker.bgl-conversation';
    public const MIN_LINES = 2;
    public const MAX_LINES = 8;
    // Goods of a merchant taking part that the scene lists at most.
    public const STOCK_GOODS = 15;
    // The longest stored line, in characters, also after a plugin rewrote it.
    public const MAX_LINE_LENGTH = 400;
    private const MAX_SUMMARY_LENGTH = 400;
    // Longest context event text; the lines that do not fit are left out of it, never out of the row.
    private const MAX_EVENT_TEXT = 2000;
    private const RECENT_THOUGHTS = 2;
    private const GAME_TIMEOUT_MS = 5000;
    // How long, and how often, the registration of a new partner is waited for before talking without its character_id.
    private const REGISTER_WAIT_MS = 3000;
    private const REGISTER_POLL_MS = 250;
    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const PROFILE_LABELS = ['short_description' => 'Who', 'bio' => 'Background', 'personality' => 'Personality',
        'occupation' => 'Occupation', 'home' => 'Home', 'goals' => 'Goals', 'custom' => 'Notes'];

    /**
     * Uses the given game call, reference resolver, wait and random pick, or else the application's.
     *
     * @param (Closure(string, array<string, mixed>, int): array<string, mixed>)|null $callGame
     * @param (Closure(int): void)|null $sleep Waits a number of milliseconds.
     * @param (Closure(int): int)|null $pick Returns an index from 0 to the given count minus one.
     */
    public function __construct(
        private readonly ?Closure $callGame = null,
        private ?RuntimeReferenceResolver $references = null,
        private readonly ?Closure $sleep = null,
        private readonly ?Closure $pick = null,
    ) {
    }

    /**
     * Finds someone near a roster NPC to talk with, registering that person when CHIM does not know it yet; null when nobody fits.
     *
     * The person named $prefer (the one the NPC went to find), when near, comes
     * first; then people on the roster, then people CHIM knows, then the rest;
     * among them one is picked at random. A person the NPC talked with less than
     * PAIR_COOLDOWN_HOURS ago is left out.
     *
     * @param array{plugin: string, refid: string} $actor The NPC's game reference.
     * @param list<int> $rosterIds
     * @return array<string, mixed>|null A person (see person()).
     * @throws \Chim\Managers\GameRpc\GameRpcException when the game cannot be asked.
     */
    public function findPartner(string $playthroughId, int $characterId, array $actor, int $gamets, array $rosterIds, ?string $prefer = null): ?array
    {
        $answer = $this->callGame(self::NEARBY_METHOD, [
            'actor' => $actor['plugin'] === '' ? ['rid' => $actor['refid']] : $actor,
            'radius' => self::RADIUS,
            'limit' => self::NEARBY_LIMIT,
        ]);
        $tiers = [[], [], [], []];
        foreach (is_array($answer['nearby'] ?? null) ? $answer['nearby'] : [] as $entry) {
            $candidate = $this->candidate($entry);
            if ($candidate === null || $candidate['character_id'] === $characterId) {
                continue;
            }
            $last = BglConversationRow::findLastBetween($playthroughId, $characterId, $candidate['character_id'],
                $candidate['plugin'], $candidate['refid']);
            if ($last !== null && $gamets - $last < self::PAIR_COOLDOWN_HOURS * BglPositionResolver::GAMETS_PER_HOUR) {
                continue;
            }
            $tier = match (true) {
                $prefer !== null && mb_strtolower(trim($candidate['name'])) === mb_strtolower(trim($prefer)) => 0,
                $candidate['character_id'] === null => 3,
                in_array($candidate['character_id'], $rosterIds, true) => 1,
                default => 2,
            };
            $tiers[$tier][] = $candidate;
        }
        foreach ($tiers as $tier) {
            if ($tier === []) {
                continue;
            }
            $chosen = $tier[$this->pick(count($tier))];
            if ($chosen['character_id'] === null && $chosen['plugin'] !== null) {
                $chosen['character_id'] = $this->register($chosen);
            }

            return $this->person($chosen['character_id'], $chosen['name'], $chosen['facts'], $chosen['plugin'], $chosen['refid'], $playthroughId);
        }

        return null;
    }

    /**
     * Describes one person for the prompt and the row: its profile and recent thoughts when CHIM knows it, else what the game said.
     *
     * @param array<string, mixed> $facts race, gender, class, guard and merchant, as bgl.nearby.get gives them.
     * @return array{character_id: ?int, name: string, plugin: ?string, refid: ?string, profile: array<string, mixed>, facts: array<string, mixed>,
     *     thoughts: list<array{gamets: int, text: string}>}
     */
    public function person(?int $characterId, string $name, array $facts = [], ?string $plugin = null, ?string $refid = null,
        ?string $playthroughId = null): array
    {
        $npc = $characterId === null ? null : Npc::findByCharacterId($characterId);
        if ($npc !== null && ($plugin === null || $refid === null)) {
            $actor = NpcActor::findByCharacterId($characterId)[0] ?? null;
            $plugin ??= $actor?->getPlugin();
            $refid ??= $actor?->getRefId();
        }

        return [
            'character_id' => $npc === null ? null : $characterId,
            'name' => $npc?->getCanonicalName() ?? $name,
            'plugin' => $plugin,
            'refid' => $refid,
            'profile' => $npc?->getProfileTexts() ?? [],
            'facts' => $facts,
            'thoughts' => $npc === null || $playthroughId === null ? [] : BglRun::findRecentThoughts($playthroughId, $characterId, self::RECENT_THOUGHTS),
        ];
    }

    /**
     * Builds the model request for one conversation.
     *
     * The scene's stock lists, for a merchant among the two, the goods it held when last read with the price of one.
     *
     * @param array<string, mixed> $first The roster NPC, who speaks first.
     * @param array<string, mixed> $second Its partner.
     * @param array{gamets: int, place: ?string, first_doing: ?string, second_doing: ?string, deal: ?string,
     *     stock?: list<array{name: string, lines: list<string>}>} $scene
     * @return list<array{role: string, content: string}>
     */
    public static function prompt(array $first, array $second, array $scene, string $template, string $player, string $language): array
    {
        $values = [
            '{{first}}' => $first['name'],
            '{{second}}' => $second['name'],
            '{{player}}' => $player,
            '{{min_lines}}' => (string) self::MIN_LINES,
            '{{max_lines}}' => (string) self::MAX_LINES,
            '{{language}}' => $language === '' ? '' : "- Write every line in {$language}.",
        ];
        $messages = [['role' => 'system', 'content' => trim(\Chim\Managers\PromptManager\PromptWording::worker('background_life_conversation', $template, $values))]];
        foreach ([$first, $second] as $person) {
            $messages[] = ['role' => 'user', 'content' => "# {$person['name']}\n" . self::describePerson($person)];
        }
        $clock = WorldManager::clock($scene['gamets']);
        $lines = ["It is {$clock['date']}, {$clock['time']} ({$clock['period']}), " . ($scene['place'] === null ? 'somewhere in Skyrim.' : "at {$scene['place']}.")];
        foreach ([[$first['name'], $scene['first_doing']], [$second['name'], $scene['second_doing']]] as [$name, $doing]) {
            if (is_string($doing) && $doing !== '') {
                $lines[] = "{$name} is {$doing}.";
            }
        }
        if (is_string($scene['deal']) && $scene['deal'] !== '') {
            $lines[] = "They have just made a deal: {$scene['deal']} The conversation is about this deal.";
        }
        foreach ($scene['stock'] ?? [] as $stock) {
            $lines[] = "{$stock['name']} has these goods for sale (when last seen, with the price of one):\n"
                . implode("\n", array_slice($stock['lines'], 0, self::STOCK_GOODS));
        }
        $messages[] = ['role' => 'user', 'content' => "# The scene\n" . implode("\n", $lines)];

        return $messages;
    }

    /**
     * Reads the model's answer: MIN_LINES to MAX_LINES lines said by the two people, a summary, and the meetup they agreed on, if any.
     *
     * A line whose speaker is neither person, or that has no text, is left out;
     * extra lines past MAX_LINES are dropped. meet is null unless the answer
     * gives an object with a place name (no pipe, at most 80 characters), a
     * 24-hour time, 1 to 1440 minutes and the day today or tomorrow; an
     * unusable meet never fails the conversation.
     *
     * @return array{lines: list<array{speaker: string, text: string}>, summary: string,
     *     meet: array{place: string, time: string, minutes: int, day: string}|null}
     * @throws InvalidArgumentException when the answer is not that object or has too few usable lines.
     */
    public static function parse(string $answer, string $first, string $second): array
    {
        $start = strpos($answer, '{');
        $end = strrpos($answer, '}');
        $data = $start === false || $end === false ? null : json_decode(substr($answer, $start, $end - $start + 1), true);
        if (!is_array($data) || !is_array($data['lines'] ?? null)) {
            throw new InvalidArgumentException('the answer is not a JSON object with lines');
        }
        $names = [mb_strtolower($first) => $first, mb_strtolower($second) => $second];
        $firstWords = [mb_strtolower(strtok($first, ' ') ?: $first) => $first, mb_strtolower(strtok($second, ' ') ?: $second) => $second];
        $lines = [];
        foreach ($data['lines'] as $line) {
            if (!is_array($line) || !is_string($line['speaker'] ?? null) || !is_string($line['text'] ?? null)) {
                continue;
            }
            $speaker = mb_strtolower(trim($line['speaker']));
            $name = $names[$speaker] ?? $firstWords[$speaker] ?? null;
            $text = trim(preg_replace('/\s+/u', ' ', $line['text']) ?? '');
            if ($name === null || $text === '') {
                continue;
            }
            $lines[] = ['speaker' => $name, 'text' => mb_substr($text, 0, self::MAX_LINE_LENGTH)];
            if (count($lines) === self::MAX_LINES) {
                break;
            }
        }
        if (count($lines) < self::MIN_LINES) {
            throw new InvalidArgumentException('the conversation has fewer than ' . self::MIN_LINES . ' usable lines');
        }
        $summary = is_string($data['summary'] ?? null) ? trim($data['summary']) : '';
        $meet = $data['meet'] ?? null;
        $minutes = $meet['minutes'] ?? null;
        if (is_string($minutes) && preg_match('/\A[1-9]\d{0,3}\z/', $minutes) === 1) {
            $minutes = (int) $minutes;
        }
        $place = is_array($meet) && is_string($meet['place'] ?? null) ? trim($meet['place']) : '';
        $meet = $place !== '' && mb_strlen($place) <= 80 && !str_contains($place, '|') && preg_match('/[\x00-\x1F\x7F]/', $place) !== 1
            && is_string($meet['time'] ?? null) && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $meet['time']) === 1
            && is_int($minutes) && $minutes >= 1 && $minutes <= 1440 && in_array($meet['day'] ?? null, ['today', 'tomorrow'], true)
            ? ['place' => $place, 'time' => $meet['time'], 'minutes' => $minutes, 'day' => $meet['day']] : null;

        return ['lines' => $lines, 'summary' => mb_substr($summary !== '' ? $summary : "{$first} and {$second} talked.", 0, self::MAX_SUMMARY_LENGTH),
            'meet' => $meet];
    }

    /**
     * Stores a conversation as a row and as a bgl.conversation event with the people CHIM knows; returns the row ID.
     *
     * @param array<string, mixed> $first
     * @param array<string, mixed> $second
     * @param array{gamets: int, gametm: int, place: ?string, location_id: ?int} $scene
     * @param array{lines: list<array{speaker: string, text: string}>, summary: string} $result
     */
    public static function store(string $playthroughId, int $characterId, array $first, array $second, array $scene, array $result,
        string $kind, ?int $ledgerId = null): int
    {
        $id = BglConversationRow::insert([
            'playthrough_id' => $playthroughId,
            'gamets' => $scene['gamets'],
            'character_id' => $characterId,
            'partner_character_id' => $second['character_id'],
            'partner_name' => $second['name'],
            'partner_plugin' => $second['plugin'],
            'partner_refid' => $second['refid'],
            'location_id' => $scene['location_id'],
            'kind' => $kind,
            'ledger_id' => $ledgerId,
            'lines' => $result['lines'],
            'summary' => $result['summary'],
        ]);
        $present = [];
        foreach ([$first, $second] as $person) {
            if ($person['character_id'] !== null) {
                $present[] = ['character_id' => $person['character_id'], 'role' => 'speaker'];
            }
        }
        CoreEvents::bglRecorded(ContextEvent::record(
            $playthroughId,
            ContextEventType::BglConversation->value,
            $scene['gamets'],
            $scene['gametm'],
            null,
            $present,
            $scene['location_id'],
            [],
            ['text' => self::eventText($first['name'], $second['name'], $scene['place'], $result), 'summary' => $result['summary'],
                'conversation_id' => $id],
            ['source' => 'bgl-life', 'kind' => $kind],
            null,
            null,
            new DateTimeImmutable('now', new DateTimeZone('UTC'))
        ));

        return $id;
    }

    /**
     * The line a history shows: who talked, where, and their words, cut to MAX_EVENT_TEXT at a line.
     *
     * @param array{lines: list<array{speaker: string, text: string}>, summary: string} $result
     */
    public static function eventText(string $first, string $second, ?string $place, array $result): string
    {
        $text = "{$first} and {$second} talked" . ($place === null ? '' : " at {$place}") . ':';
        foreach ($result['lines'] as $line) {
            $next = " {$line['speaker']}: \"{$line['text']}\"";
            if (mb_strlen($text . $next) > self::MAX_EVENT_TEXT) {
                break;
            }
            $text .= $next;
        }

        return $text;
    }

    /**
     * Writes a person's profile, or the game's facts when no profile is written, and its recent thoughts.
     *
     * @param array<string, mixed> $person
     */
    private static function describePerson(array $person): string
    {
        $parts = [];
        foreach (self::PROFILE_LABELS as $key => $label) {
            $text = $person['profile'][$key] ?? null;
            if (is_string($text) && trim($text) !== '') {
                $parts[] = "## {$label}\n" . trim($text);
            }
        }
        $facts = self::facts($person['name'], $person['facts']);
        if ($facts !== '') {
            $parts[] = $parts === [] ? $facts : "## What the game says\n{$facts}";
        }
        if ($person['thoughts'] !== []) {
            $parts[] = "## Recent thoughts\n" . implode("\n", array_map(static fn (array $thought): string => '- ' . trim($thought['text']),
                array_reverse($person['thoughts'])));
        }

        return $parts === [] ? 'Nothing more is known about this person.' : implode("\n\n", $parts);
    }

    /**
     * One sentence from the game's facts about a person, or an empty string when there are none.
     *
     * @param array<string, mixed> $facts
     */
    private static function facts(string $name, array $facts): string
    {
        $race = is_string($facts['race'] ?? null) ? preg_replace('/Race(Vampire)?$/', '', $facts['race']) : '';
        $words = array_filter([is_string($facts['gender'] ?? null) ? $facts['gender'] : '', $race], static fn (string $word): bool => $word !== '');
        $text = $words === [] ? '' : "{$name} is a " . implode(' ', $words) . (is_string($facts['class'] ?? null) && $facts['class'] !== '' ? " ({$facts['class']})." : '.');
        if (($facts['guard'] ?? false) === true) {
            $text .= ' Works as a guard.';
        }
        if (($facts['merchant'] ?? false) === true) {
            $text .= ' Keeps a shop or a stall.';
        }

        return trim($text);
    }

    /**
     * Turns one bgl.nearby.get entry into a candidate, or null when its reference cannot be read.
     *
     * @return array{character_id: ?int, name: string, plugin: ?string, refid: ?string, facts: array<string, mixed>}|null
     */
    private function candidate(mixed $entry): ?array
    {
        if (!is_array($entry) || !is_string($entry['rid'] ?? null) || !is_string($entry['name'] ?? null) || trim($entry['name']) === '') {
            return null;
        }
        $resolved = $this->references()->resolve(ActorReferenceResolver::REFERENCE_TYPE, $entry['rid']);
        $formId = $this->references()->decode($entry['rid']);
        if (!$resolved->isResolved() && $formId === null) {
            return null;
        }

        return [
            'character_id' => $resolved->isResolved() && is_int($resolved->stableId) ? $resolved->stableId : null,
            'name' => trim($entry['name']),
            'plugin' => $formId?->plugin,
            'refid' => $formId?->baseId,
            'facts' => array_intersect_key($entry, array_flip(['race', 'gender', 'class', 'guard', 'merchant'])),
        ];
    }

    /**
     * Asks the game to register a person and waits a little for its character_id; null when it did not arrive in time.
     *
     * Also used for a merchant of the catalog CHIM does not know yet, so a deal with it has a character_id.
     *
     * @param array{plugin: ?string, refid: ?string} $candidate
     */
    public function register(array $candidate): ?int
    {
        $answer = $this->callGame(self::REGISTER_METHOD, ['actor' => ['plugin' => $candidate['plugin'], 'refid' => $candidate['refid']]]);
        if (($answer['queued'] ?? false) !== true) {
            return null;
        }
        for ($waited = 0; $waited <= self::REGISTER_WAIT_MS; $waited += self::REGISTER_POLL_MS) {
            $actor = NpcActor::find(strtolower((string) $candidate['plugin']), strtoupper((string) $candidate['refid']));
            if ($actor !== null) {
                return $actor->getCharacterId();
            }
            $this->sleep(self::REGISTER_POLL_MS);
        }

        return null;
    }

    /**
     * Calls the game.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callGame(string $method, array $params): array
    {
        if ($this->callGame !== null) {
            return ($this->callGame)($method, $params, self::GAME_TIMEOUT_MS);
        }

        return GameRpcClient::fromConfig(require self::CONFIG_FILE)->call($method, $params, self::GAME_TIMEOUT_MS);
    }

    /**
     * Waits the given milliseconds.
     */
    private function sleep(int $milliseconds): void
    {
        $this->sleep !== null ? ($this->sleep)($milliseconds) : usleep($milliseconds * 1000);
    }

    /**
     * Picks an index from 0 to $count - 1.
     */
    private function pick(int $count): int
    {
        return $this->pick !== null ? max(0, min($count - 1, ($this->pick)($count))) : random_int(0, $count - 1);
    }

    /**
     * Returns the injected reference resolver or the application's.
     */
    private function references(): RuntimeReferenceResolver
    {
        return $this->references ??= RuntimeReferenceResolver::createDefault();
    }
}
