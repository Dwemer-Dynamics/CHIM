<?php

/**
 * Provides application-facing operations for supplied Oghma articles (core_oghma_article).
 *
 * Articles are read here; only OghmaCatalogState::importCatalog() writes them.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaUpdateDAO;
use Chim\Core\Entities\Base\AbstractOghmaArticle;
use Chim\Lib\PlayerName;
use Chim\Managers\ContextManager\NarrativeText;
use Chim\Managers\OghmaManager\OghmaRules;
use InvalidArgumentException;

class OghmaArticle extends AbstractOghmaArticle
{
    use CopiesMappedEntity;

    // Written in dynamic Oghma text where the player's name belongs, as in prompt templates.
    public const PLAYER_PLACEHOLDER = '{{player}}';

    /**
     * Returns one supplied article, or null when the catalog has no such topic.
     */
    public static function find(string $topic): ?self
    {
        $article = OghmaArticleDAO::find($topic);

        return $article === null ? null : self::copyOf($article);
    }

    /**
     * Returns the names under which every topic can be found, custom-only topics included, without any text.
     *
     * @return list<array{topic: string, aliases: string, retrieval_phrases: string}>
     */
    public static function searchIndex(): array
    {
        return OghmaArticleDAO::searchIndex();
    }

    /**
     * Returns the supplied text and authored additions of the given topics, as one consistent read.
     *
     * With $dynamic, each topic that has them also gets the active
     * playthrough's active dynamic appends under "dynamic", oldest first.
     * Each append's texts start with how long ago in game time it happened,
     * such as "About 3 days ago: ", counted from $nowGamets (the request's game
     * time) or, without one, from the playthrough's newest recorded event. An
     * append whose real time is unknown (its milestone was first found by a
     * load snapshot, for example when dynamic Oghma started mid-game) has no
     * label. Dynamic appends never add a topic the catalog and additions lack.
     * $dynamic takes the Quest Dynamic Oghma appends, $gameplay the Gameplay
     * Dynamic Oghma rows (OghmaUpdateDAO::activeFor()); a gameplay fact keeps
     * its "audience" for OghmaRules::selectArticle(). $legendaryLore keeps an
     * expired legendary rumor as lore (oghma.gameplay.rumors.legendary_lore).
     *
     * @param list<string> $topics
     * @return array<string, array{factory: ?array<string, string>, custom: ?array<string, ?string>, dynamic?: list<array<string, mixed>>}>
     */
    public static function combinedFor(array $topics, bool $dynamic = false, ?int $nowGamets = null, bool $gameplay = false,
        bool $legendaryLore = true): array
    {
        $combined = OghmaArticleDAO::findCombined($topics);
        if ((!$dynamic && !$gameplay) || $combined === []) {
            return $combined;
        }
        $appendsByTopic = OghmaUpdateDAO::activeFor(array_keys($combined), $dynamic, $gameplay, $nowGamets, $legendaryLore);
        if ($appendsByTopic !== [] && $nowGamets === null) {
            $nowGamets = OghmaUpdateDAO::latestEventGamets();
        }
        foreach ($appendsByTopic as $topic => $appends) {
            foreach ($appends as $index => $append) {
                $appends[$index] = self::labelled(self::withPlayerName($append), $nowGamets);
            }
            $combined[$topic]['dynamic'] = $appends;
        }

        return $combined;
    }

    /**
     * Writes the player's name where an append's text says {{player}}, as prompt templates do: the configured name,
     * or "Player" while none is set. Read time, not write time, so a later name change applies to every append.
     *
     * @param array<string, mixed> $append
     * @return array<string, mixed>
     */
    private static function withPlayerName(array $append): array
    {
        foreach (['basic_text', 'advanced_text'] as $key) {
            if (is_string($append[$key] ?? null) && str_contains($append[$key], self::PLAYER_PLACEHOLDER)) {
                $append[$key] = str_replace(self::PLAYER_PLACEHOLDER, PlayerName::forDisplay(), $append[$key]);
            }
        }

        return $append;
    }

    /**
     * Starts a dated append's texts with how long before $nowGamets it happened; a "now" earlier than the append
     * counts as now. An append that is not dated is returned as it is.
     *
     * @param array{basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string, gamets: int, dated?: bool} $append
     * @return array{basic_text: ?string, basic_tags: ?string, advanced_text: ?string, advanced_tags: ?string, gamets: int, dated?: bool}
     */
    private static function labelled(array $append, ?int $nowGamets): array
    {
        if (($append['dated'] ?? true) === false) {
            return $append;
        }
        $now = max($nowGamets ?? $append['gamets'], $append['gamets']);
        $label = ucfirst(NarrativeText::ago($append['gamets'], $now)) . ': ';
        foreach (['basic_text', 'advanced_text'] as $key) {
            if ($append[$key] !== null && trim($append[$key]) !== '') {
                $append[$key] = $label . trim($append[$key]);
            }
        }

        return $append;
    }

    /**
     * Returns the number of supplied articles stored.
     */
    public static function count(): int
    {
        return OghmaArticleDAO::count();
    }

    /**
     * Pages the Oghma library list (OghmaArticleDAO::library()): stock articles and authored entries together, each
     * with its source. Query: q, category, source (empty, stock, custom or manual), order (asc or desc), limit, offset.
     *
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     * @throws InvalidArgumentException When a value is outside its allowed set or bounds.
     */
    public static function library(array $query): array
    {
        if (array_diff(array_keys($query), ['q', 'category', 'source', 'order', 'limit', 'offset']) !== []) {
            throw new InvalidArgumentException('Use only q, category, source, order, limit and offset.');
        }
        $text = static function (string $key, int $max) use ($query): string {
            $value = $query[$key] ?? '';
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max || str_contains($value, "\0")) {
                throw new InvalidArgumentException("{$key} must be UTF-8 text of at most {$max} characters.");
            }

            return trim($value);
        };
        $source = $text('source', 16);
        $order = $text('order', 4) ?: 'asc';
        if (!in_array($source, ['', 'stock', 'custom', 'manual'], true) || !in_array($order, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('source must be empty, stock, custom or manual, and order asc or desc.');
        }
        $limit = filter_var($query['limit'] ?? '50', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        $offset = filter_var($query['offset'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000000]]);
        if ($limit === false || $offset === false) {
            throw new InvalidArgumentException('limit must be 1 to 200 and offset 0 to 1000000.');
        }
        $options = ['q' => $text('q', 256), 'category' => $text('category', 256), 'source' => $source, 'order' => $order,
            'limit' => $limit, 'offset' => $offset];

        return OghmaArticleDAO::library($options) + ['limit' => $limit, 'offset' => $offset];
    }

    /**
     * Previews tag access using runtime rules, without location ranking or prompt truncation.
     */
    public static function accessPreview(array $body): array
    {
        if (array_diff(array_keys($body), ['knowledge_tags', 'q', 'category', 'limit', 'offset']) !== []) {
            throw new InvalidArgumentException('Unknown Oghma preview properties.');
        }
        $tags = $body['knowledge_tags'] ?? null;
        $q = array_key_exists('q', $body) ? $body['q'] : '';
        $category = array_key_exists('category', $body) ? $body['category'] : '';
        foreach (['knowledge_tags' => $tags, 'q' => $q, 'category' => $category] as $key => $value) {
            if ($key === 'knowledge_tags' && $value === null) {
                continue;
            }
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")
                || mb_strlen($value) > ($key === 'knowledge_tags' ? 20000 : 128)) {
                throw new InvalidArgumentException('Oghma preview tags and filters must be bounded UTF-8 text.');
            }
        }
        $limit = array_key_exists('limit', $body) ? $body['limit'] : 25;
        $offset = array_key_exists('offset', $body) ? $body['offset'] : 0;
        if (!is_int($limit) || $limit < 1 || $limit > 50 || !is_int($offset) || $offset < 0 || $offset > 1000000) {
            throw new InvalidArgumentException('Oghma preview needs integer limit 1–50 and offset 0–1000000.');
        }
        $npcTags = OghmaRules::npcTags($tags);
        $items = [];
        $total = 0;
        $categories = [];
        OghmaArticleDAO::scanCombined(static function (array $row, array $combined) use ($npcTags, $q, $category, $limit, $offset, &$items, &$total, &$categories): void {
            if (($row['category'] ?? '') !== '') {
                $categories[$row['category']] = true;
            }
            if ($category !== '' && ($row['category'] ?? '') !== $category) {
                return;
            }
            $selected = OghmaRules::selectArticle($row['topic'], $combined, $npcTags);
            if ($selected === null || ($q !== '' && mb_stripos($selected['topic'] . "\n" . $selected['content'], $q) === false)) {
                return;
            }
            if ($total >= $offset && count($items) < $limit) {
                $items[] = $selected + ['category' => $row['category'], 'catalog_version' => $row['catalog_version']];
            }
            $total++;
        });
        $categories = array_map('strval', array_keys($categories));
        sort($categories, SORT_STRING);
        return ['mode' => 'tag_access_preview', 'retrieval_applied' => false, 'effective_tags' => $npcTags,
            'items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset, 'categories' => $categories];
    }
}
