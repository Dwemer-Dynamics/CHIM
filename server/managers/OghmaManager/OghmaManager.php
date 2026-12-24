<?php

/**
 * Finds the Skyrim knowledge (Oghma articles) an NPC knows that fits the current place and the player's line.
 *
 * Every topic the line names, then the optionally forced topics of the
 * location, its hold and the NPC's race, then the current location, are
 * looked at. The location is always considered while Oghma is on. Each topic
 * is given at the level the NPC's knowledge tags allow, with authored
 * additions joined in, and the result is kept to the article and character
 * caps. The NPC's stored race is read only when the race topic is forced.
 * An article bound to one of the NPC's own base records (core_oghma_subject)
 * is never given to that NPC: it is what others know about it. The NPC reads
 * with that article's name tag and reader tags (core_oghma_reader_tags) as
 * well as its stored knowledge tags. Gameplay Dynamic Oghma rows join the
 * dynamic appends while oghma.gameplay.enabled is on and not in shadow mode; a
 * gameplay fact reaches only the NPCs its audience names (OghmaRules), and none
 * at all reach an NPC whose oghma.gameplay.npc.learns is off.
 * Correlated dialogue can record decision metadata. Built-in
 * matching runs first. A decision connector is asked only when the caller marks the line
 * eligible, the line names no topic, the line is an explicit lore question, built-in matching
 * produced a shortlist, and oghma.routing_connector_id names a decision connector. That one choice has
 * 2500 ms, and any failure keeps the native topics (see OghmaTopicRouter). No usable connector
 * means no provider call. A saved chat connector is left as stored and is not asked.
 * When retrieval is enabled and no catalog has been imported yet, this fails
 * explicitly.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\Entities\System\OghmaArticle;
use Chim\Core\Entities\System\OghmaAudit;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\OghmaSubject;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Core\Entities\System\Npc;
use Chim\Managers\ConfigManager\ConfigManager;
use Closure;
use RuntimeException;

final class OghmaManager implements OghmaManagerInterface
{
    // The game race editor IDs whose article may be forced, with the names tried in order (donor HerikaServer 47eaae9).
    private const FORCED_RACES = [
        'argonianrace' => ['argonian'],
        'bretonrace' => ['breton'],
        'darkelfrace' => ['dark elf', 'dunmer'],
        'dremorarace' => ['dremora'],
        'falmerrace' => ['falmer'],
        'highelfrace' => ['high elf', 'altmer'],
        'imperialrace' => ['imperial'],
        'khajiitrace' => ['khajiit'],
        'nordrace' => ['nord'],
        'orcrace' => ['orc', 'orsimer'],
        'redguardrace' => ['redguard'],
        'snowelfrace' => ['snow elf'],
        'woodelfrace' => ['wood elf', 'bosmer'],
    ];

    /** @var Closure(int, int): OghmaTopicRouter */
    private readonly Closure $routerFor;

    /**
     * Takes the function that makes a router for the chosen connector and time limit; tests pass a fake, the default is OghmaTopicRouter::forConnector().
     *
     * @param (Closure(int, int): OghmaTopicRouter)|null $routerFor
     */
    public function __construct(?Closure $routerFor = null)
    {
        $this->routerFor = $routerFor ?? OghmaTopicRouter::forConnector(...);
    }

    /**
     * Returns the articles the NPC knows about the topics of this place and line, best first.
     *
     * The character ID resolves retrieval settings, and the NPC's stored race
     * when the race topic is forced. The supplied knowledge tags determine
     * what an NPC may know.
     *
     * Built-in matching runs first. Only when the caller marks the line
     * eligible, the line names no topic and the line is an explicit lore
     * question may the assigned connector add one topic. The topic is then
     * decided like any other, and any failure keeps the native result. A line
     * that is not eligible, that names a topic, or that is not an explicit
     * lore question reads no connector setting and calls no provider.
     *
     * The hold is the one the caller already knows for the current place
     * (the game's, else the location catalog's); it is used only when
     * oghma.force_location is on.
     *
     * @return list<array{topic: string, source: string, access: string, content: string}>
     * @throws RuntimeException With OghmaCatalogState::NOT_IMPORTED when enabled without an imported catalog.
     */
    public function knowledgeFor(int $characterId, ?string $knowledgeTags, ?string $locationName, ?string $playerText = null, bool $routeEligible = false, ?string $holdName = null, ?string $requestId = null, ?int $gamets = null): array
    {
        $config = new ConfigManager();
        if (!$config->isOn(ConfigManager::OGHMA_ENABLED, $characterId)) {
            OghmaAudit::record($requestId, 'disabled', 'not_attempted', []);
            return [];
        }

        try {
            OghmaCatalogState::requireImported();
        } catch (RuntimeException $error) {
            if (str_starts_with($error->getMessage(), OghmaCatalogState::NOT_IMPORTED)) {
                OghmaAudit::record($requestId, 'catalog_missing', 'not_attempted', []);
            }
            throw $error;
        }

        $about = self::readerOf($characterId, $knowledgeTags);
        $npcTags = $about['tags'];

        $index = OghmaArticle::searchIndex();
        // The current location is always a candidate while Oghma is on. Tags and caps still decide.
        $groups = OghmaRules::topicGroups($index, $locationName, $playerText);
        $lineTopics = $groups['line'];
        $routing = $lineTopics === [] ? 'not_attempted' : 'native';
        // At most one model call: eligible, no built-in topic, and an explicit lore question. Every named topic is kept.
        if ($lineTopics === [] && $routeEligible && $playerText !== null && OghmaRules::asksForLore($playerText)) {
            $router = $this->router($config);
            $routed = $router?->route($index, $playerText);
            $routing = $router === null ? 'no_connector' : ($routed === null ? 'no_match' : 'routed');
            $lineTopics = $routed === null ? [] : [$routed];
        }

        $forced = [];
        if ($config->isOn(ConfigManager::OGHMA_FORCE_LOCATION, $characterId)) {
            $forced[] = self::exactTopic($index, [$locationName]);
            $forced[] = self::exactTopic($index, self::holdNames($holdName));
        }
        if ($config->isOn(ConfigManager::OGHMA_FORCE_RACE, $characterId)) {
            $race = Npc::knowledgeFacts($characterId)['race'];
            $forced[] = self::exactTopic($index, self::FORCED_RACES[strtolower(trim((string) $race))] ?? []);
        }

        $topics = OghmaRules::orderTopics($lineTopics, array_values(array_filter($forced, 'is_string')), $groups['location']);
        if ($topics === []) {
            OghmaAudit::record($requestId, 'no_candidates', $routing, []);
            return [];
        }

        // The speaking NPC's own article (what others know of it) is left out; its profile already speaks for it.
        $own = $about['topics'];
        $candidates = $own === [] ? $topics : array_values(array_diff($topics, $own));
        // Gameplay facts reach only their audience (OghmaRules::selectArticle()); an NPC that does not learn from play hears none.
        $gameplay = OghmaGameplaySettings::reachesPrompts($config);
        $combined = OghmaArticle::combinedFor($candidates, OghmaUpdateRules::appendsReachPrompts($config), $gamets, $gameplay,
            !$gameplay || $config->isOn(ConfigManager::OGHMA_GAMEPLAY_RUMORS_LEGENDARY_LORE));
        if ($gameplay && !$config->isOn(ConfigManager::OGHMA_GAMEPLAY_NPC_LEARNS, $characterId)) {
            $combined = OghmaRules::withoutGameplayFacts($combined);
        }
        $known = OghmaRules::selectKnown($candidates, $combined, $npcTags);
        $bounds = $requestId === null ? null : [];
        $result = OghmaRules::boundArticles(
            $known,
            $config->getForCharacter(ConfigManager::OGHMA_MAX_ARTICLES, $characterId),
            $bounds
        );
        if ($bounds !== null) {
            $knownByTopic = array_column($known, null, 'topic');
            $decisions = [];
            foreach ($topics as $topic) {
                $article = $knownByTopic[$topic] ?? null;
                $origin = match (true) {
                    in_array($topic, $lineTopics, true) => $routing === 'routed' ? 'routed' : 'named',
                    in_array($topic, $forced, true) => 'forced',
                    default => 'location',
                };
                $decisions[] = [
                    'topic' => $topic,
                    'reason' => $origin,
                    'decision' => self::decision($topic, $own, $bounds, $combined),
                    'source' => $article['source'] ?? null,
                    'access' => $article['access'] ?? null,
                ];
            }
            OghmaAudit::record($requestId, $result === [] ? 'excluded' : 'included', $routing, $decisions);
        }

        return $result;
    }

    /**
     * Returns the topics of the NPC's own articles and every tag it reads Oghma with.
     *
     * An NPC with an article of its own also reads with its own name (articles list the people who know them by
     * name) and that article's reader tags (its holds and factions). They join the tags stored on the NPC.
     * A stored "!tag" removes that tag from this NPC (the NPC editor writes it when a catalog tag is removed).
     *
     * @return array{topics: list<string>, tags: list<string>}
     */
    public static function readerOf(int $characterId, ?string $knowledgeTags): array
    {
        $about = OghmaSubject::about($characterId);
        $tags = OghmaRules::npcTags(implode(',', array_filter([(string) $knowledgeTags, ...$about['tags']], static fn (string $tag): bool => trim($tag) !== '')));
        $removed = [];
        foreach (OghmaValues::parseTags($knowledgeTags) as $tag) {
            if (str_starts_with((string) $tag, '!')) {
                $removed[substr($tag, 1)] = true;
            }
        }
        if ($removed !== []) {
            $tags = array_values(array_filter($tags, static fn (string $tag): bool => !isset($removed[$tag])));
        }

        return ['topics' => $about['topics'], 'tags' => $tags];
    }

    /**
     * Returns the audit decision for one considered topic: own_subject for the speaker's own article, else the
     * bound result, no_accessible_text when the article exists but its tags allow nothing, or missing_article.
     *
     * @param list<string> $own
     * @param array<string, string> $bounds
     * @param array<string, mixed> $combined
     */
    private static function decision(string $topic, array $own, array $bounds, array $combined): string
    {
        if (in_array($topic, $own, true)) {
            return 'own_subject';
        }
        if (isset($bounds[$topic])) {
            return $bounds[$topic];
        }

        return isset($combined[$topic]) ? 'no_accessible_text' : 'missing_article';
    }

    /**
     * Returns the router of the assigned connector, else null.
     *
     * The caller has already required an eligible unmatched explicit lore
     * question. An unset role inherits Decisions. Off, missing connectors
     * and saved chat IDs make no provider call. The
     * choice is always allowed 2500 ms; a failure stays in the router.
     */
    private function router(ConfigManager $config): ?OghmaTopicRouter
    {
        $connectorId = $config->decisionConnectorId(ConfigManager::OGHMA_ROUTING_CONNECTOR_ID);
        if ($connectorId === null) {
            return null;
        }

        return ($this->routerFor)($connectorId, OghmaTopicRouter::DEFAULT_TIMEOUT_MS);
    }

    /**
     * Returns the one topic the first of these names names exactly (OghmaTopicRouter::resolve()), or null when none does.
     *
     * A name several topics share names none of them; nothing is matched in part.
     *
     * @param list<array{topic: string, aliases: string, retrieval_phrases: string}> $index
     * @param list<?string> $names
     */
    private static function exactTopic(array $index, array $names): ?string
    {
        foreach ($names as $name) {
            $topic = is_string($name) && trim($name) !== '' ? OghmaTopicRouter::resolve($index, trim($name)) : null;
            if ($topic !== null) {
                return $topic;
            }
        }

        return null;
    }

    /**
     * Returns the hold's reported name and its catalog spelling, when they differ.
     *
     * @return list<string>
     */
    private static function holdNames(?string $holdName): array
    {
        $holdName = trim((string) $holdName);
        if ($holdName === '') {
            return [];
        }
        if (in_array(strtolower($holdName), ['the pale', 'the reach', 'the rift'], true)) {
            return [$holdName, substr($holdName, 4)];
        }
        $short = trim((string) preg_replace('/\s+hold$/iu', '', $holdName));

        return $short === '' || $short === $holdName ? [$holdName] : [$holdName, $short];
    }
}
