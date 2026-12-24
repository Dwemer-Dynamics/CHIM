<?php

/**
 * Builds the Oghma map of one NPC: every article it can read in the active playthrough, grouped by what opened it,
 * with what it gained from play marked.
 *
 * The map reads like a prompt does: the NPC's stored tags, its own name and reader tags (OghmaManager::readerOf()),
 * the authored additions and the active appends, decided by OghmaRules::selectArticle(). Quest appends join only
 * while Quest Dynamic Oghma reaches prompts, gameplay rows only while Gameplay Dynamic Oghma does, and gameplay facts
 * not at all when the NPC does not learn from play. The NPC's own article is left out, as in prompts. Unlike a prompt,
 * the whole catalog is read, so this runs only when someone opens the map.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Core\DbManager\Dao\OghmaUpdateDAO;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\OghmaArticle;
use Chim\Core\Entities\System\OghmaSubject;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;

final class NpcOghmaMap
{
    // The NPC editor path segment: /edit/npc/{character_id}/oghma-map.
    public const PATH = 'oghma-map';
    // A gain from play this many game days old or newer is shown as recent.
    public const RECENT_DAYS = 7;

    // Group kinds, in the order the map lists them; common knowledge is last and collapsed.
    private const KIND_ORDER = ['play' => 0, 'name' => 1, 'hold' => 2, 'faction' => 3, 'tag' => 4, 'knowall' => 5, 'common' => 6];

    /**
     * Returns the NPC's map, or null when there is no such NPC. Articles only common knowledge opens are counted;
     * with $withCommon they are listed too.
     *
     * @return array<string, mixed>|null
     */
    public static function build(int $characterId, bool $withCommon): ?array
    {
        $npc = Npc::findByCharacterId($characterId);
        if ($npc === null) {
            return null;
        }
        $config = new ConfigManager();
        $reader = OghmaManager::readerOf($characterId, $npc->getOghmaKnowledgeTags());
        $tags = $reader['tags'];
        $settings = self::settings($config, $characterId);
        $now = OghmaUpdateDAO::latestEventGamets() ?? 0;

        $dynamic = [];
        $topics = OghmaUpdateDAO::activeTopics();
        foreach (OghmaUpdateDAO::activeFor($topics, $settings['quest'], $settings['gameplay'], $now, $settings['legendary']) as $topic => $appends) {
            $dynamic[$topic] = ['dynamic' => $appends];
        }
        if (!$settings['facts']) {
            $dynamic = OghmaRules::withoutGameplayFacts($dynamic);
        }
        $gains = $settings['gameplay'] ? OghmaGameplayDAO::gainsFor($tags, $settings['facts'], $now, $settings['legendary']) : [];
        $nameTags = array_map(OghmaSubject::personTag(...), $reader['topics']);
        $recentSince = $now - self::RECENT_DAYS * WorldManager::GAMETS_PER_DAY;

        $own = array_flip($reader['topics']);
        $items = [];
        $groups = [];
        OghmaArticleDAO::scanCombined(static function (array $row, array $combined) use ($own, $dynamic, $tags, $gains, $nameTags, $recentSince, $withCommon, &$items, &$groups): void {
            $topic = (string) $row['topic'];
            if (isset($own[$topic])) {
                return;
            }
            $combined['dynamic'] = $dynamic[$topic]['dynamic'] ?? [];
            $selected = OghmaRules::selectArticle($topic, $combined, $tags);
            if ($selected === null) {
                return;
            }
            $gain = $gains[$topic] ?? null;
            $group = self::group($combined, $selected['access'], $tags, $nameTags);
            // Something learned in play is never hidden among common knowledge.
            if ($gain !== null && $group['kind'] === 'common') {
                $group = ['key' => 'play', 'kind' => 'play', 'label' => 'Learned in play'];
            }
            $groups[$group['key']] ??= $group + ['count' => 0, 'dynamic' => 0, 'recent' => 0];
            $groups[$group['key']]['count']++;
            $recent = $gain !== null && $gain['gamets'] >= $recentSince;
            if ($gain !== null) {
                $groups[$group['key']]['dynamic']++;
                $groups[$group['key']]['recent'] += $recent ? 1 : 0;
            }
            if ($group['kind'] === 'common' && !$withCommon) {
                return;
            }
            $items[] = [
                'topic' => $topic,
                'category' => (string) ($row['category'] ?? ''),
                'access' => $selected['access'],
                'group' => $group['key'],
                'gain' => $gain === null ? null : $gain + ['recent' => $recent],
            ];
        });
        uasort($groups, static fn (array $a, array $b): int
            => [self::KIND_ORDER[$a['kind']], -$a['count'], $a['label']] <=> [self::KIND_ORDER[$b['kind']], -$b['count'], $b['label']]);

        return [
            'character_id' => $characterId,
            'name' => $npc->getCanonicalName(),
            'own_topics' => $reader['topics'],
            'tags' => $tags,
            'oghma_enabled' => $config->isOn(ConfigManager::OGHMA_ENABLED, $characterId),
            'gameplay' => $settings['gameplay'],
            'learns' => $settings['facts'] || !$settings['gameplay'],
            'recent_days' => self::RECENT_DAYS,
            'groups' => array_values($groups),
            'items' => $items,
            'total' => array_sum(array_column($groups, 'count')),
        ];
    }

    /**
     * Returns what the NPC knows of one topic, worded as a prompt gives it, or null when there is no such NPC or the
     * NPC knows nothing of it.
     *
     * @return array{topic: string, source: string, access: string, content: string, own: bool}|null
     */
    public static function article(int $characterId, string $topic): ?array
    {
        $npc = Npc::findByCharacterId($characterId);
        if ($npc === null) {
            return null;
        }
        $config = new ConfigManager();
        $reader = OghmaManager::readerOf($characterId, $npc->getOghmaKnowledgeTags());
        $settings = self::settings($config, $characterId);
        $combined = OghmaArticle::combinedFor([$topic], $settings['quest'], null, $settings['gameplay'], $settings['legendary']);
        if (!$settings['facts']) {
            $combined = OghmaRules::withoutGameplayFacts($combined);
        }
        $selected = isset($combined[$topic]) ? OghmaRules::selectArticle($topic, $combined[$topic], $reader['tags']) : null;
        if ($selected === null) {
            return null;
        }
        unset($selected['tail']);

        return $selected + ['own' => in_array($topic, $reader['topics'], true)];
    }

    /**
     * Returns which appends reach this NPC's prompts: quest appends, gameplay rows, expired legendary rumors and
     * gameplay facts.
     *
     * @return array{quest: bool, gameplay: bool, legendary: bool, facts: bool}
     */
    private static function settings(ConfigManager $config, int $characterId): array
    {
        $gameplay = OghmaGameplaySettings::reachesPrompts($config);

        return [
            'quest' => OghmaUpdateRules::appendsReachPrompts($config),
            'gameplay' => $gameplay,
            'legendary' => !$gameplay || $config->isOn(ConfigManager::OGHMA_GAMEPLAY_RUMORS_LEGENDARY_LORE),
            'facts' => $gameplay && $config->isOn(ConfigManager::OGHMA_GAMEPLAY_NPC_LEARNS, $characterId),
        ];
    }

    /**
     * Returns the group of a readable article: what opened the level the NPC reads.
     *
     * A tag only a dynamic append added (a knows edge) is play; otherwise the NPC's own name, then a hold, a faction
     * or another of its tags; then knowall; then common, which also covers a level open to everyone. An article the
     * NPC reads only through a gameplay fact is play too.
     *
     * @param array<string, mixed> $combined
     * @param list<string> $tags
     * @param list<string> $nameTags
     * @return array{key: string, kind: string, label: string}
     */
    private static function group(array $combined, string $level, array $tags, array $nameTags): array
    {
        $static = [];
        foreach (['factory', 'custom'] as $part) {
            array_push($static, ...OghmaValues::parseTags($combined[$part][$level . '_tags'] ?? null));
        }
        $added = [];
        foreach ($combined['dynamic'] as $append) {
            array_push($added, ...OghmaValues::parseTags($append[$level . '_tags'] ?? null));
        }
        $staticMatches = array_values(array_intersect($static, $tags));
        if ($staticMatches === [] && array_intersect($added, $tags) !== []) {
            return ['key' => 'play', 'kind' => 'play', 'label' => 'Learned in play'];
        }
        if (array_intersect($staticMatches, $nameTags) !== []) {
            return ['key' => 'name', 'kind' => 'name', 'label' => 'Knows personally'];
        }
        foreach ($staticMatches as $tag) {
            if (in_array($tag, OghmaGameplayRules::HOLD_TAGS, true)) {
                return ['key' => 'hold:' . $tag, 'kind' => 'hold', 'label' => self::label($tag)];
            }
        }
        foreach ($staticMatches as $tag) {
            if (in_array($tag, OghmaGameplayRules::FACTION_TAGS, true)) {
                return ['key' => 'faction:' . $tag, 'kind' => 'faction', 'label' => self::label($tag)];
            }
        }
        if ($staticMatches !== []) {
            return ['key' => 'tag:' . $staticMatches[0], 'kind' => 'tag', 'label' => self::label($staticMatches[0])];
        }
        $positive = array_filter([...$static, ...$added], static fn (string $tag): bool => $tag[0] !== '!');
        if ($positive !== [] && !in_array(OghmaValues::TAG_COMMON, $positive, true)) {
            // Neither a tag nor common opened it: knowall opened the advanced level, or only a gameplay fact is read.
            return $level === OghmaValues::LEVEL_ADVANCED && in_array(OghmaRules::TAG_KNOWALL, $tags, true)
                ? ['key' => 'knowall', 'kind' => 'knowall', 'label' => 'Knows all']
                : ['key' => 'play', 'kind' => 'play', 'label' => 'Learned in play'];
        }

        return ['key' => 'common', 'kind' => 'common', 'label' => 'Common knowledge'];
    }

    /**
     * Returns a tag as a short label: "college_of_winterhold" is "College of winterhold".
     */
    private static function label(string $tag): string
    {
        return ucfirst(str_replace('_', ' ', $tag));
    }
}
