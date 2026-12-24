<?php

/**
 * Applies the Gameplay Dynamic Oghma rules to one batch of the active playthrough's game record.
 *
 * One batch reads the context events and death milestones after the
 * playthrough's cursors, writes the knows edges, facts and
 * contact days they cause, adds the rumor spread steps that have come due,
 * and moves the cursors. The caller runs it inside one database-only
 * transaction that holds the active playthrough, so a load waits for it and a
 * rewind never meets half a batch.
 *
 * Who takes part: only NPCs with an Oghma article (a subject binding), never
 * the player, and never a private thought (bgl.thought is not read). An NPC
 * gets names and facts only while oghma.gameplay.npc.learns is on for it, and
 * its own article grows only while oghma.gameplay.npc.tracked is on.
 *
 * Triggers:
 * - talk: a spoken line from one NPC to another (dialogue, menu_dialogue) or a
 *   Background Life conversation gives each the other's name on the basic
 *   level; talking on talk_days game days makes it advanced;
 * - party: two NPCs in your party on party_days game days know each other well;
 * - death: killed or died of an NPC with an article writes facts on the
 *   victim's, the killer's and the place's (or hold's) article, read first by
 *   the killer and the NPCs there; a death the game reported only as a
 *   milestone writes "<name> has died." for the victim's hold;
 * - crime: a witnessed crime the game reports (player.action crime) writes a
 *   fact on the victim's article, read first by the witnesses; a murder is a
 *   death with the player as the killer.
 * - lore heard: a line that names a place or lore article gives the hearers
 *   who cannot read it yet its basic level;
 * - book: followers in your party when you read a book learn the basic level
 *   of the topics it names, its title first;
 * - followers: an NPC with an article joining or leaving your party gets a
 *   fact on its article;
 * - place found: your first visit to a place with an article (off by default);
 * - Background Life: a finished fight or a delivered letter between NPCs with
 *   an article counts as meeting, and writes a fight or letter fact.
 *
 * - happenings: a group of deaths at one place within rumors.group.window_hours (any
 *   killer, generic victims too), a dragon or a much stronger foe killed, a
 *   dragon soul absorbed, the player shouting in a city or town, a werewolf or
 *   vampire lord transformation, raising the dead (each with witnesses), and a
 *   hold's new Jarl or side as the game reports it live (never the first load
 *   snapshot) write a rumor on the place's article, or its hold's.
 *
 * Rumors: a death, a crime, a fight, a party change and each happening are rumors. Each scores
 * its happening (RumorSeverity: who was involved, deaths, witnesses, a
 * settlement, a bounty), which gives its severity and lifetime; its witnesses
 * hear it at once. The rumor-judge worker then confirms or changes the
 * severity, and only then does the rumor spread, as far as its severity
 * allows. A repeat of a live rumor (same renew key) renews it instead of
 * writing another.
 */
declare(strict_types=1);

namespace Chim\Workers\GameplayOghma;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Core\DbManager\Dao\OghmaSubjectDAO;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\OghmaArticle;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Managers\OghmaManager\OghmaGameplayRules;
use Chim\Managers\OghmaManager\OghmaGameplaySettings;
use Chim\Managers\OghmaManager\OghmaJarls;
use Chim\Managers\OghmaManager\OghmaRules;
use Chim\Managers\OghmaManager\OghmaTopicRouter;
use Chim\Managers\OghmaManager\OghmaUpdateRules;
use Chim\Managers\OghmaManager\OghmaWorldState;
use Chim\Managers\OghmaManager\RumorSeverity;
use Chim\Managers\WorldManager\WorldManager;

final class GameplayOghmaBatch
{
    // How far back rumor steps are still looked for, in game days; beyond the longest setting.
    private const SPREAD_WINDOW_DAYS = 91;
    private const SPREAD_LIMIT = 500;
    private const KIND_TALK = 'talk';
    private const KIND_PARTY = 'party';
    // A group rumor: this many deaths at one place within this many game hours.
    private const GROUP_MAX_DEATHS = 200;
    // Race names of the transformations people talk about; the way back is not news.
    private const TRANSFORM_RACES = '/werewolf|werebear|vampire lord/i';

    /** @var array<int, array{name: string, topics: list<string>}> */
    private array $npcs = [];

    /** @var array<int, array{name: string, hold: ?string}> */
    private array $places = [];

    /** @var array<int, bool> Whether each location is in a city or town, read once per batch. */
    private array $settlements = [];

    /** @var array<string, array{basic: list<string>, advanced: list<string>}> Static level tags of articles, by topic. */
    private array $articleTags = [];

    /** @var array<string, array{basic: list<string>, advanced: list<string>}> Gameplay name tags already stored, by topic. */
    private array $knownTags = [];

    /** @var array<string, list<int>>|null */
    private ?array $topicCharacters = null;

    /** @var array<string, string>|null */
    private ?array $readerTags = null;

    /** @var list<array{topic: string, aliases: string, retrieval_phrases: string}>|null */
    private ?array $index = null;

    /** @var array<string, string>|null */
    private ?array $personNames = null;

    /** @var array<string, string>|null */
    private ?array $loreNames = null;

    /** @var array<string, int> Rows written by kind, for the report. */
    public array $written = ['events' => 0, 'knows' => 0, 'facts' => 0, 'spread' => 0];

    /**
     * Keeps the playthrough and the settings of this run.
     */
    // The rumor severity table of this run's settings.
    private readonly RumorSeverity $severity;

    public function __construct(private readonly string $playthroughId, private readonly OghmaGameplaySettings $settings)
    {
        $this->severity = $settings->severity;
    }

    /**
     * Runs one batch; returns true when it read anything (more may be waiting).
     */
    public function run(): bool
    {
        $state = OghmaGameplayDAO::lockState($this->playthroughId);
        $events = OghmaGameplayDAO::eventsAfter($this->playthroughId, $state['last_event_id'], $this->settings->batch);
        $this->loadPeople($events);
        foreach ($events as $event) {
            $this->event($event);
            $state['last_party'] = $this->followers($event, $state['last_party']);
            $state['last_event_id'] = $event['id'];
        }
        $milestones = OghmaGameplayDAO::milestonesAfter($this->playthroughId, $state['last_milestone_id'], $this->settings->batch);
        foreach ($milestones as $milestone) {
            if ($milestone['kind'] === 'actor_death' && $milestone['topic'] !== null && $this->settings->deaths) {
                $this->milestoneDeath($milestone);
            } elseif ($milestone['kind'] !== 'actor_death' && $milestone['live']) {
                $this->holdChange($milestone);
            }
            $state['last_milestone_id'] = $milestone['milestone_id'];
        }
        $now = OghmaGameplayDAO::latestGamets($this->playthroughId) ?? 0;
        $fights = OghmaGameplayDAO::fightsAfter($this->playthroughId, $state['last_bgl_encounter_id'], $now, $this->settings->batch);
        $letters = OghmaGameplayDAO::lettersAfter($this->playthroughId, $state['last_bgl_letter_id'], $now, $this->settings->batch);
        $this->loadNpcs([
            ...array_merge([], ...array_map(static fn (array $fight): array => array_column($fight['participants'], 'character_id'), $fights)),
            ...array_filter(array_column($letters, 'author')), ...array_filter(array_column($letters, 'recipient')),
        ]);
        foreach ($fights as $fight) {
            $this->fight($fight);
            $state['last_bgl_encounter_id'] = $fight['id'];
        }
        foreach ($letters as $letter) {
            $this->letter($letter);
            $state['last_bgl_letter_id'] = $letter['id'];
        }
        if ($this->settings->rumors) {
            $this->spread();
        }
        if ($this->severity->retireAfterDays > 0) {
            OghmaGameplayDAO::retireExpired($this->playthroughId, $now, $this->severity->retireAfterDays, $this->settings->batch,
                $this->severity->legendaryLore);
        }
        OghmaGameplayDAO::saveState($this->playthroughId, $state);
        $this->written['events'] = count($events) + count($milestones) + count($fights) + count($letters);

        return $this->written['events'] > 0;
    }

    /**
     * Applies every rule to one context event.
     *
     * @param array<string, mixed> $event
     */
    private function event(array $event): void
    {
        $type = $event['event_type'];
        $spoken = $event['dialogue_status'] === null || $event['dialogue_status'] === 'spoken';
        if ($this->settings->knows) {
            if (in_array($type, ['dialogue', 'menu_dialogue'], true) && $spoken) {
                $speakers = $this->npcsWithRole($event, ['speaker']);
                foreach ($speakers as $speaker) {
                    foreach ($this->npcsWithRole($event, ['listener']) as $listener) {
                        $this->talk($speaker, $listener, $event);
                    }
                }
                $this->loreHeard($event, $speakers);
            } elseif ($type === 'bgl.conversation' && $this->settings->bglCounts) {
                $speakers = $this->npcsWithRole($event, ['speaker']);
                foreach ($speakers as $i => $a) {
                    foreach (array_slice($speakers, $i + 1) as $b) {
                        $this->talk($a, $b, $event);
                    }
                }
            }
            $this->party($event);
        }
        if ($type === 'book.read') {
            $this->bookRead($event);
        } elseif ($type === 'location' && $this->settings->placesDiscovered) {
            $this->placeFound($event);
        }
        if (!in_array($type, ['npc.action', 'player.action'], true)) {
            return;
        }
        $action = $event['payload']['action'] ?? null;
        if (($action === 'killed' || $action === 'died') && $this->settings->deaths) {
            $this->eventDeath($event, $action);
            $this->groupDeaths($event);
            if ($action === 'killed') {
                $this->foeKilled($event);
            }
        } elseif ($action === 'crime' && $type === 'player.action') {
            $this->crime($event);
        } elseif (in_array($action, ['dragon_soul', 'shout', 'transform', 'reanimate'], true)) {
            $this->happening($event, (string) $action);
        }
    }

    /**
     * Writes the group rumor once rumors.group.min_deaths deaths happened at one place within rumors.group.window_hours, whoever
     * died; a later death there renews it while it lives. Nobody there to see it: the rumor waits for the judge.
     *
     * @param array<string, mixed> $event
     */
    private function groupDeaths(array $event): void
    {
        $place = $this->place($event['location_id']);
        if ($event['location_id'] === null || $place['topic'] === null) {
            return;
        }
        $from = max(0, $event['gamets'] - intdiv($this->settings->groupWindowHours * WorldManager::GAMETS_PER_DAY, 24));
        $deaths = OghmaGameplayDAO::deathsAt($this->playthroughId, $event['location_id'], $from, $event['id'], self::GROUP_MAX_DEATHS);
        if (count($deaths) < $this->settings->groupMinDeaths) {
            return;
        }
        $audience = $this->audienceOf($event, ['actor', 'present', 'witness', 'listener'], 0, true);
        $count = count($deaths);
        $rumor = $this->rumor('group_deaths', $this->severity->points('death') + ($count - 1) * $this->severity->points('extra_death')
            + $this->severity->witnessPoints(count($audience)) + $this->settlementPoints($event['location_id']), 'group:' . $event['location_id']);
        // A group rumor the judge or an author suppressed in this window is not written again by the next death.
        if ($this->renewed($rumor, $audience, $event) || OghmaGameplayDAO::hasRumorSince($this->playthroughId, $rumor['renew_key'], $from)) {
            return;
        }
        $byPlayer = array_filter($deaths, static fn (array $death): bool => !$death['by_player']) === [];
        $this->addFact($place['topic'], OghmaGameplayRules::groupDeathsText($count, $byPlayer, (string) $place['name']), $audience, $event, null, [
            'rule' => 'group_deaths',
            'count' => $count,
            'place' => $place['name'],
            'event_key' => 'g:' . $deaths[0]['id'],
            'cap_bypass' => true,
            'spread' => OghmaGameplayRules::spreadPlan($place['hold_tag'], [], true),
        ] + $rumor, $audience === [] ? OghmaGameplayDAO::STATUS_PENDING : OghmaGameplayDAO::STATUS_ACTIVE);
    }

    /**
     * Writes the rumor of a dragon, or a much stronger foe, killed (the game marks such a kill with payload foe).
     *
     * @param array<string, mixed> $event
     */
    private function foeKilled(array $event): void
    {
        $foe = $event['payload']['foe'] ?? null;
        if (!in_array($foe, ['dragon', 'stronger'], true)) {
            return;
        }
        $victim = $this->npcsWithRole($event, ['target'])[0] ?? null;
        $victimName = $victim === null ? OghmaGameplayRules::personName((string) ($event['payload']['target_name'] ?? ''), []) : $this->trackedName($victim);
        $this->happening($event, $foe === 'dragon' ? 'dragon_kill' : 'stronger_kill', $victimName);
    }

    /**
     * Returns how a rumor names an NPC: its name while others may learn about it (npc.tracked), else "someone".
     */
    private function trackedName(int $characterId): string
    {
        return $this->settings->tracked($characterId) ? $this->name($characterId) : 'someone';
    }

    /**
     * Writes a rumor of one witnessed happening on the place's article (or its hold's): a dragon or a stronger foe
     * killed, a dragon soul absorbed, a shout in a city or town, a transformation, the dead raised. Nothing is
     * written without witnesses, outside a known place, for the way back from a transformation, or about an NPC
     * actor others may not learn about (npc.tracked off); such a victim or raised one is "someone".
     *
     * @param array<string, mixed> $event
     */
    private function happening(array $event, string $trigger, ?string $victimName = null): void
    {
        $place = $this->place($event['location_id']);
        $settlement = $this->settlementPoints($event['location_id']);
        $actor = $this->npcsWithRole($event, ['actor'])[0] ?? null;
        $byPlayer = self::playerHasRole($event, 'actor');
        if ($place['topic'] === null || (!$byPlayer && ($actor === null || !$this->settings->tracked($actor)))
            || ($trigger === 'shout' && ($settlement === 0 || !$byPlayer))
            || ($trigger === 'transform' && preg_match(self::TRANSFORM_RACES, (string) ($event['payload']['race'] ?? '')) !== 1)) {
            return;
        }
        // The victim or the raised one (target) is no witness.
        $audience = $this->audienceOf($event, ['present', 'witness', 'listener'], $actor ?? 0, true);
        if ($audience === []) {
            return;
        }
        $actorName = $byPlayer ? OghmaGameplayRules::PLAYER : $this->name((int) $actor);
        $target = $this->npcsWithRole($event, ['target'])[0] ?? null;
        $text = OghmaGameplayRules::happeningText($trigger, $actorName, (string) $place['name'], [
            'victim' => $victimName,
            'shout' => is_string($event['payload']['shout'] ?? null) ? $event['payload']['shout'] : null,
            'race' => is_string($event['payload']['race'] ?? null) ? $event['payload']['race'] : null,
            'raised' => $target === null ? (is_string($event['payload']['target_name'] ?? null) ? OghmaGameplayRules::personName($event['payload']['target_name'], []) : null)
                : $this->trackedName($target),
        ]);
        $who = $byPlayer ? 'player' : (string) $actor;
        $renewKey = match ($trigger) {
            'shout', 'reanimate' => "{$trigger}:{$who}:{$event['location_id']}",
            'transform' => "transform:{$who}",
            default => null,
        };
        $rumor = $this->rumor($trigger, $this->severity->points($trigger) + $this->severity->witnessPoints(count($audience)) + $settlement, $renewKey);
        if ($this->renewed($rumor, $audience, $event)) {
            return;
        }
        $this->addFact($place['topic'], $text, $audience, $event, null, [
            'rule' => $trigger,
            'place' => $place['name'],
            'event_key' => 'e:' . $event['id'],
            'spread' => OghmaGameplayRules::spreadPlan($place['hold_tag'], [], true),
        ] + $rumor);
    }

    /**
     * Writes the rumor of a hold's new Jarl, or of a hold changing sides, on the hold's article for the hold.
     *
     * Only a change is news: a Jarl differs from the hold's previous record (the game also reports a hold it never
     * reported before, which is not a change), a side from the previous record or, with none, the hold's starting side.
     *
     * @param array{milestone_id: int, kind: string, gamets: int, gametm: int, plugin: string, form_id: string, editor_id: ?string,
     *     stage: ?int, aliases: array<string, mixed>, previous: ?array{stage: ?int, aliases: array<string, mixed>}} $milestone
     */
    private function holdChange(array $milestone): void
    {
        $jarls = OghmaJarls::load();
        $hold = $jarls->hold($milestone['plugin'], $milestone['form_id']);
        $holdName = OghmaWorldState::holdName($milestone['editor_id'] ?? $hold['editor_id'] ?? '');
        $holdTag = OghmaGameplayRules::holdTag($holdName);
        $topic = OghmaTopicRouter::resolve($this->index(), $holdName)
            ?? OghmaTopicRouter::resolve($this->index(), (string) preg_replace('/^the\s+|\s+hold$/i', '', $holdName));
        if ($holdTag === null || $topic === null) {
            return;
        }
        if ($milestone['kind'] === 'hold_jarl') {
            $reported = is_array($milestone['aliases']['jarl'] ?? null) ? $milestone['aliases']['jarl'] : null;
            if ($milestone['previous'] === null || ($milestone['previous']['aliases']['jarl'] ?? null) == $reported) {
                return;
            }
            $candidate = $hold === null || $reported === null ? null
                : OghmaJarls::candidate($hold, (string) ($reported['plugin'] ?? ''), (string) ($reported['form_id'] ?? ''));
            // A Jarl the package does not list (another plugin's) is not named "no Jarl".
            if ($reported !== null && $candidate === null) {
                return;
            }
            $text = OghmaGameplayRules::jarlText($holdName, $candidate['name'] ?? null);
            $trigger = 'jarl_change';
        } else {
            $side = array_search($milestone['stage'], OghmaUpdateRules::HOLD_OWNERS, true);
            $before = $milestone['previous'] === null ? self::startingSide($milestone['plugin'], $milestone['form_id'])
                : array_search($milestone['previous']['stage'], OghmaUpdateRules::HOLD_OWNERS, true);
            if ($side === false || $side === $before) {
                return;
            }
            $text = OghmaGameplayRules::holdSideText($holdName, $side);
            $trigger = 'hold_side';
        }
        $event = ['id' => null, 'gamets' => $milestone['gamets'], 'gametm' => $milestone['gametm']];
        $this->addFact($topic, $text, [$holdTag], $event, $milestone['milestone_id'], [
            'rule' => $trigger,
            'place' => $holdName,
            'event_key' => 'm:' . $milestone['milestone_id'],
            'spread' => OghmaGameplayRules::spreadPlan($holdTag, [], true),
        ] + $this->rumor($trigger, $this->severity->points($trigger)));
    }

    /**
     * Returns the side a hold starts the game on, as the World Oghma rules name it, or null when no rule watches it.
     */
    private static function startingSide(string $plugin, string $formId): ?string
    {
        foreach (OghmaUpdateRules::current()->watchSet()['holds'] as $hold) {
            if (strcasecmp($hold['plugin'], $plugin) === 0 && $hold['form_id'] === $formId) {
                return $hold['initial'];
            }
        }

        return null;
    }

    /**
     * Records a talk between two NPCs: the basic level of each other's article at once, advanced after talk_days days.
     *
     * @param array<string, mixed> $event
     */
    private function talk(int $a, int $b, array $event): void
    {
        if ($a === $b || !$this->hasArticle($a) || !$this->hasArticle($b)) {
            return;
        }
        $newDay = OghmaGameplayDAO::addContact($this->playthroughId, $a, $b, self::KIND_TALK, OghmaGameplayRules::gameDay($event['gamets']), $event['id']);
        if (!$newDay) {
            return;
        }
        $days = OghmaGameplayDAO::contactDays($this->playthroughId, $a, $b, self::KIND_TALK);
        $level = $days >= $this->settings->talkDays ? OghmaValues::LEVEL_ADVANCED : OghmaValues::LEVEL_BASIC;
        $this->knowEachOther($a, $b, $level, $event['gamets'], $event['gametm'], $event['id'], ['rule' => 'talk', 'days' => $days]);
    }

    /**
     * Records a day two NPCs spent in your party; after party_days days they know each other well.
     *
     * @param array<string, mixed> $event
     */
    private function party(array $event): void
    {
        $members = [];
        foreach ($event['party'] as $member) {
            $id = self::characterId($member);
            if ($id !== null && $this->hasArticle($id)) {
                $members[$id] = $id;
            }
        }
        $members = array_values($members);
        sort($members);
        $day = OghmaGameplayRules::gameDay($event['gamets']);
        foreach ($members as $i => $a) {
            foreach (array_slice($members, $i + 1) as $b) {
                if (!OghmaGameplayDAO::addContact($this->playthroughId, $a, $b, self::KIND_PARTY, $day, $event['id'])) {
                    continue;
                }
                $days = OghmaGameplayDAO::contactDays($this->playthroughId, $a, $b, self::KIND_PARTY);
                if ($days >= $this->settings->partyDays) {
                    $this->knowEachOther($a, $b, OghmaValues::LEVEL_ADVANCED, $event['gamets'], $event['gametm'], $event['id'],
                        ['rule' => 'party', 'days' => $days]);
                }
            }
        }
    }

    /**
     * Writes the facts of a killed or died event about an NPC with an article.
     *
     * @param array<string, mixed> $event
     */
    private function eventDeath(array $event, string $action): void
    {
        $victimRole = $action === 'killed' ? 'target' : 'actor';
        $victim = $this->npcsWithRole($event, [$victimRole])[0] ?? null;
        if ($victim === null || !$this->hasArticle($victim)) {
            return;
        }
        $killer = null;
        $killerName = null;
        if ($action === 'killed') {
            if (self::playerHasRole($event, 'actor')) {
                $killerName = OghmaGameplayRules::PLAYER;
            } else {
                $killer = $this->npcsWithRole($event, ['actor'])[0] ?? null;
                $killerName = $killer === null ? 'someone' : $this->name($killer);
            }
        }
        $audience = $this->audienceOf($event, ['actor', 'present', 'witness', 'listener'], $victim, true);
        $this->writeDeath($victim, $killer, $killerName, $event, $action, $audience, $this->inParty($event, $victim));
    }

    /**
     * Writes the facts of one death, unless it is already recorded; a plain death line it improves on is suppressed.
     *
     * @param array<string, mixed> $event
     * @param list<string> $audience
     */
    private function writeDeath(int $victim, ?int $killer, ?string $killerName, array $event, string $death, array $audience, bool $follower = false): void
    {
        $victimTopic = $this->npcs[$victim]['topics'][0];
        if (!$this->settings->tracked($victim)) {
            return;
        }
        $existing = OghmaGameplayDAO::deathFacts($this->playthroughId, $victimTopic);
        $plain = array_values(array_filter($existing, static fn (array $fact): bool => $fact['death'] === 'plain'));
        if (count($plain) !== count($existing)) {
            return;
        }
        $place = $this->place($event['location_id']);
        $texts = OghmaGameplayRules::deathTexts($this->name($victim), $killerName, $place['name']);
        $killerTopics = $killer === null ? [] : ($this->npcs[$killer]['topics'] ?? []);
        $score = ($killerName === OghmaGameplayRules::PLAYER ? $this->severity->points('murder') : $this->severity->points('death'))
            + $this->famousPoints($victimTopic) + ($follower ? $this->severity->points('follower') : 0)
            + $this->severity->witnessPoints(count($audience)) + $this->settlementPoints($event['location_id']);
        $provenance = [
            'rule' => 'death',
            'death' => $death,
            'subject_topic' => $victimTopic,
            // The killer is told of the death as a fact, never as a rumor about what it did.
            'killer_topic' => $killerTopics[0] ?? null,
            'event_key' => 'e:' . $event['id'],
            'place' => $place['name'],
            'spread' => OghmaGameplayRules::spreadPlan($place['hold_tag'], $this->subjectReaderTags($victimTopic), true),
        ] + $this->rumor('death', $score);
        $wrote = $this->addFact($victimTopic, $texts['victim'], $audience, $event, null, $provenance);
        if ($texts['killer'] !== null && $killerTopics !== [] && $this->settings->tracked((int) $killer)) {
            $wrote = $this->addFact($killerTopics[0], $texts['killer'], $audience, $event, null, $provenance) || $wrote;
        }
        if ($this->settings->placeArticles && $place['topic'] !== null && $place['topic'] !== $victimTopic) {
            $wrote = $this->addFact($place['topic'], $texts['place'], $audience, $event, null, $provenance) || $wrote;
        }
        if ($wrote) {
            OghmaGameplayDAO::suppress($this->playthroughId, array_column($plain, 'update_id'));
        }
    }

    /**
     * Writes "<name> has died." for a death the game reported only as a milestone, for the victim's hold.
     *
     * @param array{milestone_id: int, gamets: int, gametm: int, topic: ?string} $death
     */
    private function milestoneDeath(array $death): void
    {
        $topic = (string) $death['topic'];
        if (!$this->topicTracked($topic) || OghmaGameplayDAO::deathFacts($this->playthroughId, $topic) !== []
            || OghmaGameplayDAO::hasQuestDeathLine($this->playthroughId, $topic)) {
            return;
        }
        $readerTags = $this->subjectReaderTags($topic);
        $holds = array_values(array_intersect($readerTags, OghmaGameplayRules::HOLD_TAGS));
        $provenance = [
            'rule' => 'death',
            'death' => 'plain',
            'subject_topic' => $topic,
            'event_key' => 'm:' . $death['milestone_id'],
            'spread' => OghmaGameplayRules::spreadPlan(null, $readerTags, true),
        ] + $this->rumor('death', $this->severity->points('death') + $this->famousPoints($topic));
        $event = ['id' => null, 'gamets' => $death['gamets'], 'gametm' => $death['gametm']];
        $this->addFact($topic, OghmaGameplayRules::plainDeathText(OghmaGameplayRules::personName('', [$topic])),
            $holds === [] ? ['common'] : $holds, $event, $death['milestone_id'], $provenance);
    }

    /**
     * Writes the fact of a witnessed crime the game reported; a murder is a death with the player as the killer.
     *
     * @param array<string, mixed> $event
     */
    private function crime(array $event): void
    {
        $kind = $event['payload']['kind'] ?? null;
        if (!is_string($kind) || !($this->settings->crimes[$kind] ?? false)) {
            return;
        }
        $victim = $this->npcsWithRole($event, ['target'])[0] ?? null;
        if ($victim === null || !$this->hasArticle($victim) || !$this->settings->tracked($victim)) {
            return;
        }
        $witnesses = $this->audienceOf($event, ['witness'], $victim, false);
        $victimTopic = $this->npcs[$victim]['topics'][0];
        if ($kind === 'murder') {
            $recorded = array_values(array_filter(
                OghmaGameplayDAO::deathFacts($this->playthroughId, $victimTopic),
                static fn (array $fact): bool => $fact['death'] !== 'plain'
            ));
            if ($recorded === []) {
                $this->writeDeath($victim, null, OghmaGameplayRules::PLAYER, $event, 'murder', $witnesses);
            } elseif ($witnesses !== []) {
                // The death is already recorded; the witnesses now know who did it.
                foreach ($recorded as $fact) {
                    $this->written['spread'] += (int) OghmaGameplayDAO::addSpread($this->playthroughId, $fact['update_id'], $fact['topic'],
                        implode(',', $witnesses), $event['gamets'], $event['id'], null, OghmaGameplayRules::STEP_WITNESS);
                }
            }

            return;
        }
        $place = $this->place($event['location_id']);
        $text = OghmaGameplayRules::crimeText($kind, $this->name($victim), $place['name']);
        if ($text === null) {
            return;
        }
        $bounty = is_int($event['payload']['bounty_delta'] ?? null) ? $event['payload']['bounty_delta'] : null;
        $score = ($kind === 'assault' ? $this->severity->points('assault') : $this->severity->points('crime')) + $this->famousPoints($victimTopic)
            + $this->severity->witnessPoints(count($witnesses)) + $this->severity->bountyPoints($bounty) + $this->settlementPoints($event['location_id']);
        $rumor = $this->rumor('crime', $score, "crime:{$kind}:{$victimTopic}");
        if ($this->renewed($rumor, $witnesses, $event)) {
            return;
        }
        $this->addFact($victimTopic, $text, $witnesses, $event, null, [
            'rule' => 'crime',
            'crime' => $kind,
            'subject_topic' => $victimTopic,
            'event_key' => 'e:' . $event['id'],
            'place' => $place['name'],
            'bounty_delta' => $bounty,
            'spread' => OghmaGameplayRules::spreadPlan($place['hold_tag'], $this->subjectReaderTags($victimTopic), true),
        ] + $rumor);
    }

    /**
     * Adds the rumor steps that have come due: each step of a fact's plan once its game days have passed.
     */
    private function spread(): void
    {
        $now = OghmaGameplayDAO::latestGamets($this->playthroughId);
        if ($now === null) {
            return;
        }
        $since = max(0, $now - self::SPREAD_WINDOW_DAYS * WorldManager::GAMETS_PER_DAY);
        foreach (OghmaGameplayDAO::factsToSpread($this->playthroughId, $since, $now, self::SPREAD_LIMIT) as $fact) {
            $plan = is_array($fact['provenance']['spread'] ?? null) ? $fact['provenance']['spread'] : [];
            $severity = $fact['provenance']['severity'] ?? null;
            // A rumor travels only as far as its (judged) severity allows; a fact from before severities keeps its plan.
            if (RumorSeverity::isSeverity($severity)) {
                $plan = $this->severity->capPlan($plan, $severity);
            }
            foreach ($plan as $step => $tags) {
                $days = OghmaGameplayRules::stepDays((string) $step, $this->settings->rumorDays);
                $tags = is_array($tags) ? array_values(array_filter($tags, static fn (mixed $tag): bool => is_string($tag)
                    && ($tag === 'common' || OghmaGameplayRules::validTag($tag)))) : [];
                if ($days === null || $tags === [] || in_array((string) $step, $fact['steps'], true)) {
                    continue;
                }
                $due = $fact['gamets'] + $days * WorldManager::GAMETS_PER_DAY;
                if ($due <= $now) {
                    $this->written['spread'] += (int) OghmaGameplayDAO::addSpread($this->playthroughId, $fact['update_id'], $fact['topic'],
                        implode(',', $tags), $due, $fact['source_event_id'], $fact['milestone_id'], (string) $step);
                }
            }
        }
    }

    /**
     * Gives the hearers of a line the basic level of each place or lore article it names that they cannot read yet.
     *
     * @param array<string, mixed> $event
     * @param list<int> $speakers
     */
    private function loreHeard(array $event, array $speakers): void
    {
        $text = $event['payload']['text'] ?? null;
        if (!is_string($text) || $this->settings->lorePerLine <= 0) {
            return;
        }
        $topics = OghmaGameplayRules::namedPeople($text, $this->loreNames(), $this->settings->lorePerLine);
        $hearers = array_diff($this->npcsWithRole($event, ['listener', 'present']), $speakers);
        foreach ($topics as $topic) {
            foreach ($hearers as $hearer) {
                $this->learnBasic($hearer, $topic, $event['gamets'], $event['gametm'], $event['id'], ['rule' => 'lore_heard']);
            }
        }
    }

    /**
     * Gives the followers who heard a book read the basic level of the topics it names, its title first.
     *
     * @param array<string, mixed> $event
     */
    private function bookRead(array $event): void
    {
        $bookId = $event['payload']['book_id'] ?? null;
        $max = $this->settings->bookTopics;
        if (!is_int($bookId) || $max <= 0) {
            return;
        }
        $listeners = [];
        foreach ($event['party'] as $member) {
            $id = self::characterId($member);
            if ($id !== null && $this->hasArticle($id)) {
                $listeners[] = $id;
            }
        }
        $book = $listeners === [] ? null : OghmaGameplayDAO::book($bookId);
        if ($book === null) {
            return;
        }
        $names = $this->loreNames() + $this->personNames();
        $topics = OghmaGameplayRules::namedPeople($book['title'], $names, $max);
        foreach (OghmaGameplayRules::namedPeople($book['content'], $names, $max) as $topic) {
            if (count($topics) >= $max) {
                break;
            }
            if (!in_array($topic, $topics, true)) {
                $topics[] = $topic;
            }
        }
        foreach ($topics as $topic) {
            foreach ($listeners as $listener) {
                $this->learnBasic($listener, $topic, $event['gamets'], $event['gametm'], $event['id'], ['rule' => 'book', 'title' => mb_substr($book['title'], 0, 120)]);
            }
        }
    }

    /**
     * Writes a fact when an NPC with an article joins or leaves the party, and returns the party now.
     *
     * Only events the game sends with the player's party are compared; Background Life events are not.
     *
     * @param array<string, mixed> $event
     * @param list<int> $before
     * @return list<int>
     */
    private function followers(array $event, array $before): array
    {
        if (str_starts_with((string) $event['event_type'], 'bgl.')) {
            return $before;
        }
        $now = [];
        foreach ($event['party'] as $member) {
            $id = self::characterId($member);
            if ($id !== null) {
                $now[$id] = $id;
            }
        }
        $now = array_values($now);
        sort($now);
        if (!$this->settings->followers) {
            return $now;
        }
        $this->loadNpcs([...$now, ...$before]);
        $changes = [...array_map(static fn (int $id): array => [$id, true], array_diff($now, $before)),
            ...array_map(static fn (int $id): array => [$id, false], array_diff($before, $now))];
        foreach ($changes as [$id, $joined]) {
            if (!$this->hasArticle($id) || !$this->settings->tracked($id)) {
                continue;
            }
            $topic = $this->npcs[$id]['topics'][0];
            $place = $this->place($event['location_id']);
            $audience = $this->audienceOf(['characters_present' => [], 'party' => array_map(static fn (int $member): array => ['character_id' => $member], [...$now, ...$before])], [], 0, true);
            $rumor = $this->rumor('follower', $this->severity->points('follower') + $this->famousPoints($topic) + $this->severity->witnessPoints(count($audience)),
                'follower:' . $topic . ':' . ($joined ? 'joined' : 'left'));
            if ($this->renewed($rumor, $audience, $event)) {
                continue;
            }
            $this->addFact($topic, OghmaGameplayRules::followerText($this->name($id), $joined), $audience, $event, null, [
                'rule' => 'follower',
                'joined' => $joined,
                'subject_topic' => $topic,
                'event_key' => 'p:' . $event['id'] . ':' . $id,
                'spread' => OghmaGameplayRules::spreadPlan($place['hold_tag'], $this->subjectReaderTags($topic), true),
            ] + $rumor);
        }

        return $now;
    }

    /**
     * Writes "{{player}} found <place>." on a place's own article the first time the player is there in this playthrough.
     *
     * @param array<string, mixed> $event
     */
    private function placeFound(array $event): void
    {
        $locationId = $event['location_id'];
        if (!is_int($locationId) || OghmaGameplayDAO::visitedBefore($this->playthroughId, $locationId, $event['id'])) {
            return;
        }
        $place = $this->place($locationId);
        // Only a place with an article of its own; a hold's article is not "found".
        if ($place['name'] === null || $place['topic'] === null || OghmaTopicRouter::resolve($this->index(), $place['name']) !== $place['topic']) {
            return;
        }
        $this->addFact($place['topic'], OghmaGameplayRules::foundText($place['name']), $this->audienceOf($event, [], 0, true), $event, null, [
            'rule' => 'found',
            'subject_topic' => $place['topic'],
            'event_key' => 'e:' . $event['id'],
            'spread' => $place['hold_tag'] === null ? [] : [OghmaGameplayRules::STEP_HOLD => [$place['hold_tag']]],
        ]);
    }

    /**
     * Applies one finished Background Life fight: the fighters with an article meet, and each gets the fight fact.
     *
     * @param array{id: int, gamets: int, state: string, result: ?string, winning_side: ?string, initiator: int, target: int,
     *     participants: list<array{character_id: int, side: string, outcome: ?string}>} $fight
     */
    private function fight(array $fight): void
    {
        if (!in_array($fight['state'], ['applied', 'loot_pending', 'complete'], true)) {
            return;
        }
        $named = array_values(array_filter(array_column($fight['participants'], 'character_id'), fn (int $id): bool => $this->hasArticle($id)));
        if ($named === []) {
            return;
        }
        if ($this->settings->bgl && $this->settings->knows) {
            foreach ($named as $i => $a) {
                foreach (array_slice($named, $i + 1) as $b) {
                    $this->knowEachOther($a, $b, OghmaValues::LEVEL_BASIC, $fight['gamets'], 0, null, ['rule' => 'fight', 'encounter_id' => $fight['id']]);
                }
            }
        }
        if (!$this->settings->bglFacts) {
            return;
        }
        $harm = [];
        $died = false;
        foreach ($fight['participants'] as $participant) {
            if ($participant['outcome'] === 'dead') {
                $harm[$this->name($participant['character_id'])] = 'killed';
                $died = true;
            } elseif (in_array($participant['outcome'], ['serious_wound', 'incapacitated'], true)) {
                $harm[$this->name($participant['character_id'])] = 'hurt';
            }
        }
        $text = OghmaGameplayRules::fightText($this->name($fight['initiator']), $this->name($fight['target']), $fight['result'], $fight['winning_side'], $harm);
        $audience = $this->audienceOf(['characters_present' => array_map(static fn (int $id): array => ['character_id' => $id, 'role' => 'present'], $named), 'party' => []], ['present'], 0, false);
        $event = ['id' => null, 'gamets' => $fight['gamets'], 'gametm' => 0];
        $tracked = array_values(array_filter($named, fn (int $id): bool => $this->settings->tracked($id)));
        if ($tracked === []) {
            return;
        }
        // A fight that killed someone is news like any death; a scuffle stays with the fighters unless the judge says otherwise.
        $famous = 0;
        foreach ($died ? $tracked : [] as $id) {
            $famous = max($famous, $this->famousPoints($this->npcs[$id]['topics'][0]));
        }
        $pair = [$fight['initiator'], $fight['target']];
        sort($pair);
        $rumor = $this->rumor('fight', $this->severity->points('fight') + ($died ? $this->severity->points('death') : 0) + $famous
            + $this->severity->witnessPoints(count($audience)), 'fight:' . implode(':', $pair) . ':' . ($died ? 'death' : (string) $fight['result']));
        if ($this->renewed($rumor, $audience, $event)) {
            return;
        }
        foreach ($tracked as $id) {
            $topic = $this->npcs[$id]['topics'][0];
            $this->addFact($topic, $text, $audience, $event, null, [
                'rule' => 'fight',
                'subject_topic' => $topic,
                'event_key' => 'b:' . $fight['id'],
                'spread' => OghmaGameplayRules::spreadPlan(null, $this->subjectReaderTags($topic), true),
            ] + $rumor);
        }
    }

    /**
     * Applies one delivered Background Life letter between two NPCs with an article: they meet, and both get the fact.
     *
     * @param array{id: int, gamets: int, author: ?int, recipient: ?int, delivered: bool} $letter
     */
    private function letter(array $letter): void
    {
        [$author, $recipient] = [$letter['author'], $letter['recipient']];
        if (!$letter['delivered'] || $author === null || $recipient === null || !$this->hasArticle($author) || !$this->hasArticle($recipient)) {
            return;
        }
        if ($this->settings->bgl && $this->settings->knows) {
            $this->knowEachOther($author, $recipient, OghmaValues::LEVEL_BASIC, $letter['gamets'], 0, null, ['rule' => 'letter', 'letter_id' => $letter['id']]);
        }
        if (!$this->settings->bglLetters) {
            return;
        }
        $audience = array_values(array_filter([OghmaGameplayRules::nameTag($this->npcs[$author]['topics']), OghmaGameplayRules::nameTag($this->npcs[$recipient]['topics'])]));
        $text = OghmaGameplayRules::letterText($this->name($author), $this->name($recipient));
        foreach ([$author, $recipient] as $id) {
            if ($this->settings->tracked($id)) {
                // A letter is private between the two: no rumor spread.
                $this->addFact($this->npcs[$id]['topics'][0], $text, $audience, ['id' => null, 'gamets' => $letter['gamets'], 'gametm' => 0], null,
                    ['rule' => 'letter', 'subject_topic' => $this->npcs[$id]['topics'][0], 'event_key' => 'l:' . $letter['id']]);
            }
        }
    }

    /**
     * Gives an NPC the basic level of an article it cannot read yet (its name tag), where it learns from play.
     *
     * @param array<string, mixed> $provenance
     */
    private function learnBasic(int $reader, string $topic, int $gamets, int $gametm, ?int $eventId, array $provenance): void
    {
        $topics = $this->npcs[$reader]['topics'] ?? [];
        $tag = OghmaGameplayRules::nameTag($topics);
        if ($tag === null || in_array($topic, $topics, true) || !$this->settings->learns($reader)) {
            return;
        }
        $readerTags = OghmaRules::npcTags(implode(',', [$tag, ...$this->subjectReaderTags($topics[0])]));
        if (OghmaRules::levelAllows($this->articleTags($topic)['basic'], $readerTags, OghmaValues::LEVEL_BASIC)) {
            return;
        }
        $this->addKnows($topic, OghmaValues::LEVEL_BASIC, $tag, $gamets, $gametm, $eventId, $provenance);
    }

    /**
     * Returns the names that name a place or lore article in a line, read once per batch.
     *
     * @return array<string, string>
     */
    private function loreNames(): array
    {
        return $this->loreNames ??= OghmaGameplayRules::loreNames($this->index(), array_fill_keys(array_values(OghmaSubjectDAO::topicsByKey()), true));
    }

    /**
     * Gives each of two NPCs the other's name on one level of the other's article, where each learns and is tracked.
     *
     * @param array<string, mixed> $provenance
     */
    private function knowEachOther(int $a, int $b, string $level, int $gamets, int $gametm, ?int $eventId, array $provenance): void
    {
        foreach ([[$a, $b], [$b, $a]] as [$reader, $subject]) {
            $tag = OghmaGameplayRules::nameTag($this->npcs[$reader]['topics']);
            if ($tag === null || !$this->settings->learns($reader) || !$this->settings->tracked($subject)) {
                continue;
            }
            $this->addKnows($this->npcs[$subject]['topics'][0], $level, $tag, $gamets, $gametm, $eventId, $provenance + ['with' => $reader]);
        }
    }

    /**
     * Adds a name tag to one level of an article, unless the reader can already read that level or the level is full.
     *
     * A level holds at most max_names_per_level gameplay names; past it, only a name moving up from basic to advanced
     * is added.
     *
     * @param array<string, mixed> $provenance
     */
    private function addKnows(string $topic, string $level, string $tag, int $gamets, int $gametm, ?int $eventId, array $provenance): void
    {
        if (!OghmaGameplayRules::validTag($tag)) {
            return;
        }
        $static = $this->articleTags($topic);
        $known = $this->knownTags[$topic] ??= OghmaGameplayDAO::knownTags($this->playthroughId, $topic);
        $levels = $level === OghmaValues::LEVEL_BASIC ? ['basic', 'advanced'] : ['advanced'];
        foreach ($levels as $readable) {
            if (in_array($tag, $static[$readable], true) || in_array($tag, $known[$readable], true)) {
                return;
            }
        }
        $upgrade = $level === OghmaValues::LEVEL_ADVANCED && (in_array($tag, $known['basic'], true) || in_array($tag, $static['basic'], true));
        if (count($known[$level]) >= $this->settings->maxNamesPerLevel && !$upgrade) {
            return;
        }
        if (OghmaGameplayDAO::addKnows($this->playthroughId, $topic, $level, $tag, $gamets, $gametm, $eventId, $provenance)) {
            $this->written['knows']++;
        }
        $this->knownTags[$topic][$level][] = $tag;
    }

    /**
     * Adds a fact to an article unless the article already has max_per_article_day gameplay facts that game day.
     *
     * A rumor (a provenance with a severity) lives as long as its severity allows, until the judge decides.
     *
     * @param array<string, mixed> $event
     * @param list<string> $audience
     * @param array<string, mixed> $provenance
     */
    private function addFact(
        string $topic,
        string $text,
        array $audience,
        array $event,
        ?int $milestoneId,
        array $provenance,
        string $status = OghmaGameplayDAO::STATUS_ACTIVE
    ): bool {
        $dayStart = OghmaGameplayRules::gameDay($event['gamets']) * WorldManager::GAMETS_PER_DAY;
        if (($provenance['cap_bypass'] ?? false) !== true
            && OghmaGameplayDAO::factsBetween($this->playthroughId, $topic, $dayStart, $dayStart + WorldManager::GAMETS_PER_DAY) >= $this->settings->maxFactsPerDay) {
            return false;
        }
        $severity = $provenance['severity'] ?? null;
        OghmaGameplayDAO::addFact($this->playthroughId, $topic, $text, implode(',', $audience), $event['gamets'], $event['gametm'],
            $event['id'], $milestoneId, $provenance, RumorSeverity::isSeverity($severity) ? $this->severity->expires($event['gamets'], $severity) : null, $status);
        $this->written['facts']++;

        return true;
    }

    /**
     * Returns the rumor fields of a happening's provenance: its trigger, score, rule severity and, for a happening that
     * can repeat, its renew key.
     *
     * @return array{trigger: string, score: int, severity: string, renew_key?: string}
     */
    private function rumor(string $trigger, int $score, ?string $renewKey = null): array
    {
        $rumor = ['trigger' => $trigger, 'score' => $score, 'severity' => $this->severity->fromScore($score)];

        return $renewKey === null ? $rumor : $rumor + ['renew_key' => $renewKey];
    }

    /**
     * Renews the live rumor a repeated happening matches, instead of writing it again; true when there is one.
     *
     * Every row of the live rumor gets a renewal (once per game day): it lives its own (judged) severity's lifetime
     * from now, and the repeat's witnesses hear it too. A repeat never overrules the judge's severity.
     *
     * @param array{severity: string, renew_key?: string} $rumor
     * @param list<string> $audience
     * @param array<string, mixed> $event
     */
    private function renewed(array $rumor, array $audience, array $event): bool
    {
        $live = isset($rumor['renew_key']) ? OghmaGameplayDAO::findRenewable($this->playthroughId, $rumor['renew_key'], $event['gamets']) : [];
        foreach ($live as $row) {
            $severity = RumorSeverity::isSeverity($row['severity']) ? $row['severity'] : $rumor['severity'];
            $this->written['spread'] += (int) OghmaGameplayDAO::addRenew($this->playthroughId, $row['update_id'], $row['topic'], $event['gamets'],
                $this->severity->expires($event['gamets'], $severity), implode(',', $audience), $event['id'], ['severity' => $severity]);
        }

        return $live !== [];
    }

    /**
     * Returns the score points of a person's fame: a Jarl, or a great faction's leader or officer.
     */
    private function famousPoints(string $topic): int
    {
        return OghmaGameplayRules::isBigNews($this->articleTags($topic)['basic']) ? $this->severity->points('famous') : 0;
    }

    /**
     * Returns the score point of a happening in a city or town (the place or one of its parents), read once per location.
     */
    private function settlementPoints(?int $locationId): int
    {
        if ($locationId === null) {
            return 0;
        }
        $this->settlements[$locationId] ??= (Location::placeOf($locationId)['town'] ?? null) !== null;

        return $this->settlements[$locationId] ? $this->severity->points('settlement') : 0;
    }

    /**
     * Tells whether an NPC is in the party an event lists.
     *
     * @param array<string, mixed> $event
     */
    private function inParty(array $event, int $characterId): bool
    {
        foreach ($event['party'] as $member) {
            if (self::characterId($member) === $characterId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the name tags of the NPCs with these roles (and the party, when asked) who learn, without the subject.
     *
     * @param array<string, mixed> $event
     * @param list<string> $roles
     * @return list<string>
     */
    private function audienceOf(array $event, array $roles, int $subject, bool $withParty): array
    {
        $ids = $this->npcsWithRole($event, $roles);
        if ($withParty) {
            foreach ($event['party'] as $member) {
                $id = self::characterId($member);
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }
        $tags = [];
        foreach (array_unique($ids) as $id) {
            $tag = $id === $subject ? null : OghmaGameplayRules::nameTag($this->npcs[$id]['topics'] ?? []);
            if ($tag !== null && OghmaGameplayRules::validTag($tag) && $this->settings->learns($id)) {
                $tags[$tag] = $tag;
            }
        }

        return array_values($tags);
    }

    /**
     * Returns the character IDs of the NPCs an event lists with one of these roles, in order.
     *
     * @param array<string, mixed> $event
     * @param list<string> $roles
     * @return list<int>
     */
    private function npcsWithRole(array $event, array $roles): array
    {
        $ids = [];
        foreach ($event['characters_present'] as $character) {
            $id = self::characterId($character);
            if ($id !== null && in_array($character['role'] ?? null, $roles, true) && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Returns the character ID of an event's character entry, or null for the player or an unresolved reference.
     *
     * @param array<string, mixed> $character
     */
    private static function characterId(array $character): ?int
    {
        $id = $character['character_id'] ?? null;

        return is_int($id) && $id > 0 && ($character['player'] ?? false) !== true ? $id : null;
    }

    /**
     * Tells whether the player has this role in an event.
     *
     * @param array<string, mixed> $event
     */
    private static function playerHasRole(array $event, string $role): bool
    {
        foreach ($event['characters_present'] as $character) {
            if (($character['player'] ?? false) === true && ($character['role'] ?? null) === $role) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tells whether an NPC has an article of its own (and so takes part).
     */
    private function hasArticle(int $characterId): bool
    {
        return ($this->npcs[$characterId]['topics'] ?? []) !== [];
    }

    /**
     * Returns how a fact names an NPC.
     */
    private function name(int $characterId): string
    {
        $npc = $this->npcs[$characterId] ?? ['name' => '', 'topics' => []];

        return OghmaGameplayRules::personName($npc['name'], $npc['topics']);
    }

    /**
     * Tells whether others may learn about the person an article is about: every character bound to it is tracked.
     */
    private function topicTracked(string $topic): bool
    {
        $this->topicCharacters ??= [];
        if (!array_key_exists($topic, $this->topicCharacters)) {
            $this->topicCharacters += [$topic => OghmaGameplayDAO::charactersForTopics([$topic])[$topic] ?? []];
        }
        foreach ($this->topicCharacters[$topic] as $characterId) {
            if (!$this->settings->tracked($characterId)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns a place's name, its hold tag and the article facts about it go on: the place's own, else its hold's.
     *
     * @return array{name: ?string, hold_tag: ?string, topic: ?string}
     */
    private function place(?int $locationId): array
    {
        $place = $locationId === null ? null : ($this->places[$locationId] ?? null);
        if ($place === null) {
            return ['name' => null, 'hold_tag' => null, 'topic' => null];
        }
        $index = $this->index();
        $topic = OghmaTopicRouter::resolve($index, $place['name']);
        if ($topic === null && $place['hold'] !== null) {
            // The game names some holds "Whiterun Hold" or "The Rift"; their articles drop those words.
            $topic = OghmaTopicRouter::resolve($index, $place['hold'])
                ?? OghmaTopicRouter::resolve($index, (string) preg_replace('/^the\s+|\s+hold$/i', '', $place['hold']));
        }

        return ['name' => $place['name'], 'hold_tag' => OghmaGameplayRules::holdTag($place['hold']), 'topic' => $topic];
    }

    /**
     * Returns the reader tags (holds and factions) of the person an article is about.
     *
     * @return list<string>
     */
    private function subjectReaderTags(string $topic): array
    {
        $this->readerTags ??= OghmaSubjectDAO::readerTagsByTopic();

        return OghmaValues::parseTags($this->readerTags[$topic] ?? null);
    }

    /**
     * Returns the supplied and authored tags of each level of an article.
     *
     * @return array{basic: list<string>, advanced: list<string>}
     */
    private function articleTags(string $topic): array
    {
        if (!isset($this->articleTags[$topic])) {
            $article = OghmaArticleDAO::findCombined([$topic])[$topic] ?? [];
            $tags = ['basic' => [], 'advanced' => []];
            foreach (['basic', 'advanced'] as $level) {
                foreach (['factory', 'custom'] as $layer) {
                    array_push($tags[$level], ...OghmaValues::parseTags($article[$layer][$level . '_tags'] ?? null));
                }
            }
            $this->articleTags[$topic] = $tags;
        }

        return $this->articleTags[$topic];
    }

    /**
     * Returns every article's names, read once per batch.
     *
     * @return list<array{topic: string, aliases: string, retrieval_phrases: string}>
     */
    private function index(): array
    {
        return $this->index ??= OghmaArticle::searchIndex();
    }

    /**
     * Returns the names that name an NPC with an article in a line, read once per batch.
     *
     * @return array<string, string>
     */
    private function personNames(): array
    {
        if ($this->personNames === null) {
            $people = array_fill_keys(array_values(OghmaSubjectDAO::topicsByKey()), true);
            $this->personNames = OghmaGameplayRules::personNames($this->index(), $people);
        }

        return $this->personNames;
    }

    /**
     * Loads the NPCs and places a batch of events names, in two reads.
     *
     * @param list<array<string, mixed>> $events
     */
    private function loadPeople(array $events): void
    {
        $ids = [];
        $locations = [];
        foreach ($events as $event) {
            foreach ([...$event['characters_present'], ...$event['party']] as $character) {
                $id = self::characterId($character);
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
            if ($event['location_id'] !== null) {
                $locations[] = $event['location_id'];
            }
        }
        $this->loadNpcs($ids);
        $this->places += OghmaGameplayDAO::places($locations);
    }

    /**
     * Loads the NPCs not loaded yet.
     *
     * @param list<int> $ids
     */
    private function loadNpcs(array $ids): void
    {
        $missing = array_values(array_diff(array_unique($ids), array_keys($this->npcs)));
        $this->npcs += OghmaGameplayDAO::npcs($missing);
    }
}
