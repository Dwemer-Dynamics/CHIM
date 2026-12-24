<?php

/**
 * Reads the Gameplay Dynamic Oghma settings (oghma.gameplay.*) once per worker run, and the per-NPC switches as needed.
 *
 * The rumor severity table (lifetimes, reach, score thresholds and points) is read with them as $severity.
 *
 * The world rules are global settings; whether an NPC learns from play and
 * whether others learn about it can be set per profile or NPC, and are read
 * once per NPC per run.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Managers\ConfigManager\ConfigManager;

final class OghmaGameplaySettings
{
    /** @var array<int, bool> */
    private array $learns = [];

    /** @var array<int, bool> */
    private array $tracked = [];

    /**
     * @param array<string, bool> $crimes Whether each crime kind writes facts.
     * @param array{hold_days: int, faction_days: int, neighbour_days: int, common_days: int} $rumorDays
     */
    private function __construct(
        private readonly ConfigManager $config,
        public readonly bool $enabled,
        public readonly bool $knows,
        public readonly int $talkDays,
        public readonly int $partyDays,
        public readonly bool $bglCounts,
        public readonly int $maxNamesPerLevel,
        public readonly bool $deaths,
        public readonly array $crimes,
        public readonly bool $placeArticles,
        public readonly int $maxFactsPerDay,
        public readonly bool $rumors,
        public readonly array $rumorDays,
        public readonly int $batch,
        public readonly RumorSeverity $severity,
        public readonly bool $bgl = true,
        public readonly bool $bglFacts = true,
        public readonly bool $bglLetters = true,
        public readonly int $lorePerLine = 0,
        public readonly bool $placesDiscovered = false,
        public readonly int $bookTopics = 0,
        public readonly bool $followers = true,
        public readonly int $groupWindowHours = 24,
        public readonly int $groupMinDeaths = 3,
        public readonly bool $scanner = true,
        public readonly int $scanLogChars = 6000,
        public readonly int $scanRumorsPerDay = 3,
    ) {
    }

    /**
     * Reads every global Gameplay Dynamic Oghma setting.
     */
    public static function load(ConfigManager $config = new ConfigManager()): self
    {
        $int = static fn (string $key): int => (int) $config->get($key);

        return new self(
            $config,
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_ENABLED),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_KNOWS_ENABLED),
            $int(ConfigManager::OGHMA_GAMEPLAY_KNOWS_TALK_DAYS),
            $int(ConfigManager::OGHMA_GAMEPLAY_KNOWS_PARTY_DAYS),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_KNOWS_BGL_COUNTS),
            $int(ConfigManager::OGHMA_GAMEPLAY_KNOWS_MAX_NAMES),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_FACTS_DEATHS),
            [
                'murder' => $config->isOn(ConfigManager::OGHMA_GAMEPLAY_FACTS_MURDER),
                'assault' => $config->isOn(ConfigManager::OGHMA_GAMEPLAY_FACTS_ASSAULT),
                'theft' => $config->isOn(ConfigManager::OGHMA_GAMEPLAY_FACTS_THEFT),
                'pickpocket' => $config->isOn(ConfigManager::OGHMA_GAMEPLAY_FACTS_PICKPOCKET),
            ],
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_FACTS_PLACE_ARTICLES),
            $int(ConfigManager::OGHMA_GAMEPLAY_FACTS_MAX_PER_DAY),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_RUMORS_ENABLED),
            [
                'hold_days' => $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_HOLD_DAYS),
                'faction_days' => $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_FACTION_DAYS),
                'neighbour_days' => $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_NEIGHBOUR_DAYS),
                'common_days' => $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_COMMON_DAYS),
            ],
            $int(ConfigManager::OGHMA_GAMEPLAY_WORKER_BATCH),
            RumorSeverity::load($config),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_BGL_ENABLED),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_BGL_FACTS),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_BGL_LETTERS),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_LORE_ENABLED) ? $int(ConfigManager::OGHMA_GAMEPLAY_LORE_PER_LINE) : 0,
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_PLACES_DISCOVERED),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_BOOKS_ENABLED) ? $int(ConfigManager::OGHMA_GAMEPLAY_BOOKS_TOPICS_PER_BOOK) : 0,
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_FOLLOWERS_ENABLED),
            $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_GROUP_WINDOW_HOURS),
            $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_GROUP_MIN_DEATHS),
            $config->isOn(ConfigManager::OGHMA_GAMEPLAY_RUMORS_SCANNER_ENABLED),
            $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_SCANNER_MAX_LOG_CHARS),
            $int(ConfigManager::OGHMA_GAMEPLAY_RUMORS_SCANNER_MAX_PER_DAY),
        );
    }

    /**
     * Tells whether gameplay rows reach prompts: Gameplay Dynamic Oghma is on and not in shadow mode.
     */
    public static function reachesPrompts(ConfigManager $config): bool
    {
        return $config->isOn(ConfigManager::OGHMA_GAMEPLAY_ENABLED) && !$config->isOn(ConfigManager::OGHMA_GAMEPLAY_SHADOW);
    }

    /**
     * Tells whether an NPC learns from play (gets names, hears facts); read once per NPC.
     */
    public function learns(int $characterId): bool
    {
        return $this->learns[$characterId] ??= $this->config->isOn(ConfigManager::OGHMA_GAMEPLAY_NPC_LEARNS, $characterId);
    }

    /**
     * Tells whether others may learn about an NPC from play (edges and facts on its article); read once per NPC.
     */
    public function tracked(int $characterId): bool
    {
        return $this->tracked[$characterId] ??= $this->config->isOn(ConfigManager::OGHMA_GAMEPLAY_NPC_TRACKED, $characterId);
    }
}
