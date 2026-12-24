<?php

/**
 * Returns the rumors an NPC has heard: the newest Gameplay Dynamic Oghma facts that have reached it.
 *
 * A fact reaches an NPC when its audience names one of the NPC's knowledge
 * tags (its stored tags, its own name and its article's reader tags), as
 * witnesses and rumor spread steps add them (GameplayOghmaBatch), or names
 * common. Facts about the NPC itself are left out, as are expired facts: a
 * rumor with a lifetime (its severity, or an author's lifetime) is told until
 * it or its latest renewal expires, any other fact for
 * oghma.gameplay.rumors.max_age_days. A rumor still waiting for the rumor
 * judge (pending) is never told. At most oghma.gameplay.rumors.in_prompt are
 * returned, newest first, one per happening. Nothing is returned while
 * Gameplay Dynamic Oghma is off or in shadow mode, or for an NPC that does not
 * learn from play.
 */
declare(strict_types=1);

namespace Chim\Managers\RumorManager;

use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Lib\PlayerName;
use Chim\Lib\SoftFailure;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\NarrativeText;
use Chim\Managers\OghmaManager\OghmaGameplayRules;
use Chim\Managers\OghmaManager\OghmaGameplaySettings;
use Chim\Managers\OghmaManager\OghmaManager;
use Throwable;

final class RumorManager implements RumorManagerInterface
{
    /**
     * Returns the rumors the NPC has heard by this game time, newest first, each as {text, source}.
     *
     * $knowledgeTags are the NPC's stored Oghma knowledge tags, as retrieval reads them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rumorsFor(int $characterId, int $gamets, ?string $knowledgeTags = null): array
    {
        $config = new ConfigManager();
        if (!OghmaGameplaySettings::reachesPrompts($config) || !$config->isOn(ConfigManager::OGHMA_GAMEPLAY_NPC_LEARNS, $characterId)) {
            return [];
        }
        $limit = (int) $config->getForCharacter(ConfigManager::OGHMA_GAMEPLAY_RUMORS_IN_PROMPT, $characterId);
        if ($limit <= 0) {
            return [];
        }
        $about = OghmaManager::readerOf($characterId, $knowledgeTags);
        $tags = $about['tags'];
        $days = (int) $config->getForCharacter(ConfigManager::OGHMA_GAMEPLAY_RUMORS_MAX_AGE_DAYS, $characterId);
        try {
            $facts = OghmaGameplayDAO::readableFacts($tags, $gamets, $days, $about['topics'], $limit);
        } catch (Throwable $exception) {
            // Rumors are optional: the prompt is built without them.
            SoftFailure::log('RumorManager', 'Reading the rumors', $exception);
            return [];
        }
        $rumors = [];
        foreach ($facts as $fact) {
            $text = str_replace(OghmaGameplayRules::PLAYER, PlayerName::forDisplay(), $fact['text']);
            $rumors[] = ['text' => ucfirst(NarrativeText::ago($fact['gamets'], $gamets)) . ': ' . $text, 'source' => 'oghma.gameplay'];
        }

        return $rumors;
    }
}
