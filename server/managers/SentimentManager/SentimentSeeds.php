<?php

/**
 * Starts NPC -> NPC sentiments from the NPCs' bio seeds (core_npc.sentiments), in one playthrough.
 *
 * A seed (NpcProfileValues::validateSentimentSeed()) names other NPCs, never the player, so it starts only
 * NPC -> NPC pairs; NPC -> player feelings still start empty and are learned by the worker. Each seed target whose
 * name is the canonical name of exactly one other core_npc (compared without case) becomes one snapshot row with
 * target_kind npc. The mapping is one to one:
 * - vector: the seed's 17 feelings, unchanged (0-100, multiples of 5 in the bundled bios), as the engine anchor;
 * - evidence: the seed's Context or History records, unchanged and without a game time, so they never fade;
 * - labels: SentimentClassifier on that vector and evidence, with the NPC's effective thresholds;
 * - interactions 0, so the first learned evaluation would react at full strength;
 * - the target's name, relation and a digest of the seed target are kept in state.seed.
 * The note, best and worst texts and targets that name no single known NPC stay in the seed only. NPC -> NPC learning
 * is not built yet, so seeded feelings do not fade and change only when the seed does.
 *
 * A snapshot must name a cursor event, so the rows sit on the playthrough's oldest event: loading an older save keeps
 * them, and a playthrough without events gets none yet. Rows are written when an NPC is registered (npc.add), for
 * its own seed and every seed that names it, while sentiments.enabled is on for the seed's NPC. A seed-only row is
 * replaced when its seed target changes and removed when the target leaves the seed.
 */
declare(strict_types=1);

namespace Chim\Managers\SentimentManager;

use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\NpcSentimentDAO;
use Chim\Core\Entities\System\NpcProfileValues;
use Chim\Core\Entities\System\NpcSentiment;
use Chim\Managers\ConfigManager\ConfigManager;
use InvalidArgumentException;

final class SentimentSeeds
{
    /**
     * Writes the seeded start states of an NPC's own seed and of every other seed that names it; returns the rows
     * written or removed.
     */
    public static function seedAround(ConfigManager $config, string $playthroughId, int $characterId): int
    {
        $npc = NpcSentimentDAO::findSeed($characterId);
        if ($npc === null) {
            return 0;
        }
        $changed = 0;
        foreach (array_unique([$characterId, ...NpcSentimentDAO::findSeedSourcesNaming($npc['name'])]) as $sourceId) {
            $changed += self::seed($config, $playthroughId, $sourceId);
        }

        return $changed;
    }

    /**
     * Brings one NPC's seeded NPC -> NPC rows in line with its seed; returns the rows written or removed.
     */
    public static function seed(ConfigManager $config, string $playthroughId, int $sourceId): int
    {
        if (!SentimentManager::enabledFor($config, $sourceId)) {
            return 0;
        }
        try {
            $seed = NpcProfileValues::validateSentimentSeed(NpcSentimentDAO::findSeed($sourceId)['seed'] ?? null);
        } catch (InvalidArgumentException) {
            // A seed the validator refuses starts nothing; the rows it started before are kept.
            return 0;
        }
        $targets = $seed['targets'] ?? [];
        $ids = NpcSentimentDAO::findCharactersNamed(array_map('strval', array_keys($targets)));
        $wanted = [];
        foreach ($targets as $name => $target) {
            $matches = $ids[mb_strtolower((string) $name)] ?? [];
            if (count($matches) === 1 && $matches[0] !== $sourceId) {
                $wanted[$matches[0]] = [(string) $name, $target];
            }
        }
        $existing = [];
        foreach (NpcSentimentDAO::latestTowardNpcs($playthroughId, $sourceId) as $row) {
            $existing[(int) $row['target_character_id']] = $row;
        }
        $changed = 0;
        foreach ($existing as $targetId => $row) {
            // Only rows the seed started go with it; a pair that learned something would be kept.
            if (!isset($wanted[$targetId]) && self::seedOnly($row['state'])) {
                $changed += NpcSentimentDAO::deleteTowardNpc($playthroughId, $sourceId, $targetId) > 0 ? 1 : 0;
            }
        }
        $anchor = $wanted === [] ? null : ContextEventDAO::findEarliestEvent($playthroughId);
        if ($anchor === null) {
            return $changed;
        }
        $parameters = SentimentParameters::forCharacter($config, $sourceId);
        foreach ($wanted as $targetId => [$name, $target]) {
            $row = $existing[$targetId] ?? null;
            $digest = hash('sha256', json_encode($target, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if ($row !== null && (!self::seedOnly($row['state']) || ($row['state']['seed']['digest'] ?? null) === $digest)) {
                continue;
            }
            NpcSentiment::replace(self::snapshotOf($playthroughId, $sourceId, $targetId, $name, $target, $digest, $anchor, $parameters));
            $changed++;
        }

        return $changed;
    }

    /**
     * Returns the start snapshot of one seed target: the engine state of a pair never evaluated, anchored on the
     * seed's vector and evidence.
     *
     * @param array<string, mixed> $target A validated seed target.
     * @param array{id: int, gamets: int, gametm: int} $anchor
     * @return array<string, mixed>
     */
    private static function snapshotOf(string $playthroughId, int $sourceId, int $targetId, string $name, array $target, string $digest, array $anchor, SentimentParameters $parameters): array
    {
        $vector = [];
        foreach (SentimentClassifier::DIMENSIONS as $dimension) {
            $vector[$dimension] = (int) $target['vector'][$dimension];
        }
        $evidence = array_values($target['evidence']);
        $state = SentimentEngine::initialState($anchor);
        $state['anchor'] = ['vector' => $vector, 'gamets' => $anchor['gamets']];
        $state['evidence'] = $evidence;
        $state['seed'] = ['name' => $name, 'relation' => is_string($target['relation'] ?? null) ? $target['relation'] : null, 'digest' => $digest];

        return [
            'playthrough_id' => $playthroughId,
            'source_character_id' => $sourceId,
            'target_character_id' => $targetId,
            'cursor_gamets' => $anchor['gamets'],
            'cursor_gametm' => $anchor['gametm'],
            'cursor_event_id' => $anchor['id'],
            'cursor_diary_id' => null,
            'state' => $state,
            'vector' => $vector,
            'labels' => $parameters->classifier()->classify($vector, $evidence),
            'evaluations' => 0,
        ];
    }

    /**
     * Tells whether a stored state is still only a seed: started from one and never evaluated.
     *
     * @param array<string, mixed> $state
     */
    private static function seedOnly(array $state): bool
    {
        return is_array($state['seed'] ?? null) && (int) ($state['interactions'] ?? 0) === 0;
    }
}
