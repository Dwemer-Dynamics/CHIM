<?php

/**
 * Provides application-facing reads of the Oghma subject bindings: which topics are articles about an NPC.
 *
 * Bindings are written only by the catalog import (OghmaCatalogState). An NPC's own article describes what
 * others know about that NPC; the NPC itself already has its profile and dynamic biography, so retrieval
 * for that NPC leaves its own article out.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\OghmaSubjectDAO;

final class OghmaSubject
{
    /**
     * Returns the topics of the NPC's own articles and the tags they give it when it reads, both sorted; empty without
     * a binding.
     *
     * The tags are each own article's name tag (personTag()), so the NPC reads every article that names it among the
     * people who know that person, and the article's reader tags (its holds and factions). They join the knowledge
     * tags stored on the NPC.
     *
     * @return array{topics: list<string>, tags: list<string>}
     */
    public static function about(int $characterId): array
    {
        $about = OghmaSubjectDAO::aboutCharacter($characterId);
        $tags = array_merge($about['tags'], array_map(self::personTag(...), $about['topics']));
        $tags = array_values(array_unique(array_filter($tags, static fn (string $tag): bool => $tag !== '')));
        sort($tags, SORT_STRING);

        return ['topics' => $about['topics'], 'tags' => $tags];
    }

    /**
     * Returns the tag that stands for one person: their topic in tag form ("batum_gra-bar" is "batum_gra_bar").
     *
     * It is how NPC articles name the people who know someone; the package build writes the same form.
     */
    public static function personTag(string $topic): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($topic, 'UTF-8')), '_');
    }

    /**
     * Returns the bindings of plugins the game has loaded, with the plugin as the game names it, for the death watch.
     *
     * @return list<array{plugin: string, formid: string, topic: string}>
     */
    public static function loadedBindings(): array
    {
        return OghmaSubjectDAO::loadedBindings();
    }
}
