<?php

/**
 * Finds the Skyrim knowledge (Oghma articles) a named private narrator knows that fits its scene and the player's line.
 *
 * A narrator is no NPC: it has no character ID or stored knowledge tags, so
 * its caller gives the tags and the narrator's profile. Topics, access and
 * bounds are exactly those of OghmaManager, with two differences on purpose:
 * - Tags with no positive tag (null, blank, or only common, esoteric or !tag)
 *   know everything: every level and every append of each topic, whatever its
 *   tags. Positive tags narrow it to exactly what an NPC with them knows.
 * - No model is asked and nothing is forced: no lore-question routing, and no
 *   forced location, hold or race. The current location is still a candidate
 *   while Oghma is on, and every topic the line names is kept.
 * Settings come from the narrator's profile, else the settings fallback
 * profile (as the narrator's dialogue model does), then the NPC defaults
 * profile and Global. Nothing is written.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\Entities\System\OghmaArticle;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\Profile;
use Chim\Managers\ConfigManager\ConfigManager;
use RuntimeException;

final class OghmaNarratorKnowledge
{
    /**
     * Returns the articles the narrator knows about the topics of this place and line, best first.
     *
     * @param string|null $knowledgeTags The narrator's own knowledge tags, as a comma list like oghma_knowledge_tags; none means it knows all.
     * @param int|null $profileId The narrator definition's profile_id; null uses the settings fallback profile, else the NPC defaults profile.
     * @param string|null $locationName The scene's place name, when the request has one.
     * @param string|null $playerText The player's latest line, when the request has one.
     * @return list<array{topic: string, source: string, access: string, content: string}>
     * @throws RuntimeException With OghmaCatalogState::NOT_IMPORTED when enabled without an imported catalog.
     */
    public static function knowledgeFor(?string $knowledgeTags, ?int $profileId, ?string $locationName, ?string $playerText = null): array
    {
        $tags = OghmaRules::npcTags($knowledgeTags);

        $config = new ConfigManager();
        $profileId ??= $config->npcDefaultsProfileId();
        $metadata = match (true) {
            $profileId === null => null,
            $profileId === $config->npcDefaultsProfileId() => Profile::findNpcDefaults()?->getMetadata(),
            default => Profile::findById($profileId)?->getMetadata(),
        };
        $setting = static fn (string $key): mixed => $config->explainProfile($key, $profileId, $metadata)['value'];
        if ($setting(ConfigManager::OGHMA_ENABLED) !== true) {
            return [];
        }

        OghmaCatalogState::requireImported();

        $index = OghmaArticle::searchIndex();
        // The current location is always a candidate while Oghma is on. Every named topic is kept; caps still decide.
        $groups = OghmaRules::topicGroups($index, $locationName, $playerText);
        $lineTopics = $groups['line'];

        $topics = OghmaRules::orderTopics($lineTopics, $groups['location']);
        if ($topics === []) {
            return [];
        }

        $gameplay = OghmaGameplaySettings::reachesPrompts($config);
        $known = OghmaRules::selectKnown($topics, OghmaArticle::combinedFor($topics, OghmaUpdateRules::appendsReachPrompts($config), null, $gameplay,
            !$gameplay || $config->isOn(ConfigManager::OGHMA_GAMEPLAY_RUMORS_LEGENDARY_LORE)), $tags, $tags === []);
        $limit = $setting(ConfigManager::OGHMA_MAX_ARTICLES);

        return OghmaRules::boundArticles($known, is_int($limit) ? $limit : OghmaRules::DEFAULT_ARTICLES);
    }
}
