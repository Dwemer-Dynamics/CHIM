<?php

/**
 * Answers the game's quest progress calls: what to watch, and what it reports reached.
 *
 * The watch set comes only from the dynamic Oghma rule package
 * (OghmaUpdateRules): a quest stage or actor no rule names is never watched,
 * so the game never sends background, radiant or system quests. With the
 * watch set the game also gets the milestones the server already holds for
 * the loaded game time, so after a load it sends only what differs, usually
 * nothing.
 *
 * A report is checked against the current watch set: an item that is not
 * watched is dropped and counted, never stored. New milestones and the
 * appends their rules make are written in one database-only transaction
 * (QuestMilestoneDAO::apply()). Shadow mode records them the same way; it
 * only keeps the appends out of prompts.
 *
 * A hold held by its starting side is not news: that hold_owner item is kept
 * only when the playthrough already holds, or the same report adds, another
 * side's hold of it (a recapture). Without that it is dropped, so a game that
 * reports its starting map records nothing.
 *
 * While Gameplay Dynamic Oghma is on (oghma.gameplay.enabled), every NPC with
 * an Oghma article is watched for its death too
 * (OghmaUpdateRules::withSubjectDeaths()), but only for a game that says it
 * accepts that many actors (actor_limit): an older plugin refuses a watch
 * with more than 512 actors, so it gets the rules' own actors alone. The
 * gameplay worker writes the death fact from the stored milestone. With Quest
 * Dynamic Oghma off and Gameplay Dynamic Oghma on, the game watches only those
 * deaths and no rule matches.
 *
 * While World Oghma is on, the watch also lists every hold's Jarl candidates
 * (OghmaJarls) and each hold's crime faction for the player's bounty there. A
 * hold_jarl item is kept only when it names a listed hold and one of its
 * candidates (or no Jarl), a hold_bounty item when it names a listed hold;
 * neither matches any rule. A house_owned item is watched like a quest stage:
 * only a house a rule names (OghmaUpdateRules::KIND_HOUSE_OWNED).
 *
 * A load's snapshot also matches every milestone the playthrough holds
 * against the rules once more (QuestMilestoneDAO::reapply()), so a newer
 * rule package or a new article reaches stages and deaths a save already
 * holds. Existing appends are never changed.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\QuestMilestoneDAO;
use Chim\Core\Entities\System\OghmaSubject;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\OghmaManager\OghmaJarls;
use Chim\Managers\OghmaManager\OghmaUpdateRules;
use Closure;

final class QuestProgress
{
    public const OFF_VERSION = '0000000000000000';

    /**
     * @param Closure(): bool $enabled
     * @param Closure(): OghmaUpdateRules $rules
     * @param Closure(): ?string $activePlaythrough
     * @param Closure(string, int): array{quest_stages: list<array<string, mixed>>, actor_deaths: list<array<string, mixed>>, hold_owners: list<array<string, mixed>>, hold_jarls?: list<array<string, mixed>>, houses_owned?: list<array<string, mixed>>, hold_bounties?: list<array<string, mixed>>} $known
     * @param Closure(QuestProgressRequest, list<array<string, mixed>>, list<array<string, mixed>>, OghmaUpdateRules): array<string, mixed> $apply
     * @param (Closure(OghmaUpdateRules): int)|null $reapply Matches the held milestones again after a snapshot; none when null.
     * @param (Closure(): ?OghmaJarls)|null $world The Jarl list while World Oghma is on, else null; no Jarls when null.
     */
    public function __construct(
        private readonly Closure $enabled,
        private readonly Closure $rules,
        private readonly Closure $activePlaythrough,
        private readonly Closure $known,
        private readonly Closure $apply,
        private readonly ?Closure $reapply = null,
        private readonly ?Closure $world = null,
    ) {
    }

    /**
     * Builds the service on the real settings, rule package and tables.
     */
    public static function createDefault(): self
    {
        return new self(
            static function (): bool {
                $config = new ConfigManager();

                return $config->isOn(ConfigManager::OGHMA_UPDATES_ENABLED) || $config->isOn(ConfigManager::OGHMA_GAMEPLAY_ENABLED);
            },
            static function (): OghmaUpdateRules {
                $config = new ConfigManager();
                $rules = OghmaUpdateRules::current();
                // The death watch belongs to Gameplay Dynamic Oghma, which writes the death facts.
                if ($config->isOn(ConfigManager::OGHMA_GAMEPLAY_ENABLED)) {
                    $rules = $rules->withSubjectDeaths(OghmaSubject::loadedBindings());
                }

                return $config->isOn(ConfigManager::OGHMA_UPDATES_ENABLED) ? $rules : $rules->onlySubjectDeaths();
            },
            static fn (): ?string => PlaythroughDAO::findActiveId(),
            static fn (string $playthrough, int $gamets): array => QuestMilestoneDAO::known($playthrough, $gamets),
            static function (QuestProgressRequest $request, array $add, array $remove, OghmaUpdateRules $rules): array {
                return QuestMilestoneDAO::apply(
                    $request->playthroughId,
                    $request->sessionId,
                    $request->gamets,
                    $request->gametm,
                    $request->type === QuestProgressRequest::TYPE_SNAPSHOT ? 'snapshot' : 'live',
                    $add,
                    $remove,
                    static fn (array $newKeys, array $held): array => $rules->matches($newKeys, $held),
                    $rules->version
                );
            },
            static fn (OghmaUpdateRules $rules): int => QuestMilestoneDAO::reapply(
                static fn (array $newKeys, array $held): array => $rules->matches($newKeys, $held),
                $rules->version
            ),
            // Jarls are World Oghma's, like the quest stages and holds.
            static fn (): ?OghmaJarls => (new ConfigManager())->isOn(ConfigManager::OGHMA_UPDATES_ENABLED) ? OghmaJarls::load() : null,
        );
    }

    /**
     * Returns the watch document for a playthrough at a game time, and its entity tag.
     *
     * $actorLimit is the most actors the game accepts (its actor_limit); without one, the older plugin's limit.
     *
     * @return array{status: int, body: array<string, mixed>, etag?: string}
     */
    public function watch(string $playthroughId, int $gamets, int $actorLimit = OghmaUpdateRules::LEGACY_ACTOR_LIMIT): array
    {
        if (($this->activePlaythrough)() !== $playthroughId) {
            return ['status' => 409, 'body' => ['error' => 'inactive_playthrough']];
        }
        if (!($this->enabled)()) {
            $body = ['version' => self::OFF_VERSION, 'enabled' => false, 'quests' => [], 'actors' => [], 'holds' => [], 'hold_probes' => [],
                'known' => ['quest_stages' => [], 'actor_deaths' => [], 'hold_owners' => []]];

            return ['status' => 200, 'body' => $body, 'etag' => self::OFF_VERSION];
        }
        $rules = ($this->rules)();
        $watch = $rules->watchSet($actorLimit);
        $watched = self::watchedKeys($watch);
        $recorded = ($this->known)($playthroughId, $gamets);
        // Only watched milestones are compared by the game, so only those are listed.
        $known = [
            'quest_stages' => array_values(array_filter($recorded['quest_stages'], static fn (array $item): bool => isset($watched[
                QuestProgressRequest::itemKey(['kind' => 'quest_stage', ...$item])
            ]))),
            'actor_deaths' => array_values(array_filter($recorded['actor_deaths'], static fn (array $item): bool => isset($watched[
                QuestProgressRequest::itemKey(['kind' => 'actor_death', ...$item, 'stage' => null])
            ]))),
            'houses_owned' => array_values(array_filter($recorded['houses_owned'] ?? [], static fn (array $item): bool => isset($watched[
                QuestProgressRequest::itemKey(['kind' => OghmaUpdateRules::KIND_HOUSE_OWNED, ...$item, 'stage' => null])
            ]))),
            'hold_owners' => array_values(array_filter($recorded['hold_owners'] ?? [], static fn (array $item): bool => isset($watched[
                QuestProgressRequest::itemKey(['kind' => OghmaUpdateRules::KIND_HOLD_OWNER, 'plugin' => $item['plugin'], 'form_id' => $item['form_id'],
                    'stage' => OghmaUpdateRules::HOLD_OWNERS[$item['owner']] ?? -1])
            ]))),
        ];
        $body = ['version' => $rules->version, 'enabled' => true, 'quests' => $watch['quests'], 'actors' => $watch['actors'],
            'holds' => $watch['holds'], 'hold_probes' => $watch['hold_probes'], 'houses' => $watch['houses'], 'known' => $known];
        // World Oghma also watches each hold's sitting Jarl. An older plugin ignores the list.
        $jarls = $this->world !== null ? ($this->world)() : null;
        if ($jarls !== null) {
            $body['jarls'] = ['faction' => $jarls->faction, 'holds' => array_map(static fn (array $hold): array => [
                'plugin' => $hold['plugin'], 'form_id' => $hold['form_id'], 'editor_id' => $hold['editor_id'],
                'candidates' => array_map(static fn (array $candidate): array => ['plugin' => $candidate['plugin'], 'form_id' => $candidate['form_id']],
                    $hold['candidates']),
            ], $jarls->holds)];
            $body['bounties'] = array_map(static fn (array $hold): array => [
                'plugin' => $hold['plugin'], 'form_id' => $hold['form_id'], 'editor_id' => $hold['editor_id'],
                'faction' => ['plugin' => $hold['crime_faction']['plugin'], 'form_id' => $hold['crime_faction']['form_id']],
            ], $jarls->holds);
            $body['known']['hold_bounties'] = array_values(array_filter($recorded['hold_bounties'] ?? [],
                static fn (array $item): bool => $jarls->hold($item['plugin'], $item['form_id']) !== null));
            $body['known']['hold_jarls'] = array_values(array_filter($recorded['hold_jarls'] ?? [],
                static fn (array $item): bool => $jarls->hold($item['plugin'], $item['form_id']) !== null));
        }
        // The actor count tells a limited watch from a full one; the version is the same for both.
        $etag = substr(hash('sha256', $rules->version . '|' . ($jarls?->version ?? '') . '|' . count($watch['actors'])
            . json_encode($body['known'], JSON_THROW_ON_ERROR)), 0, 16);

        return ['status' => 200, 'body' => $body, 'etag' => $etag];
    }

    /**
     * Applies one report and returns the HTTP status and body to answer with.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function report(QuestProgressRequest $request): array
    {
        $items = count($request->add) + count($request->remove);
        if (!($this->enabled)()) {
            return ['status' => 200, 'body' => ['inserted' => 0, 'appended' => 0, 'removed' => 0, 'dropped' => $items]];
        }
        $rules = ($this->rules)();
        if (!hash_equals($rules->version, $request->watchVersion)) {
            return ['status' => 409, 'body' => ['error' => 'watch_stale']];
        }
        $watch = $rules->watchSet();
        $watched = self::watchedKeys($watch);
        $jarls = $this->world !== null ? ($this->world)() : null;
        $isWatched = static fn (array $item): bool => match ($item['kind']) {
            QuestProgressRequest::KIND_HOLD_JARL => $jarls !== null && self::isCandidate($jarls, $item),
            QuestProgressRequest::KIND_HOLD_BOUNTY => $jarls !== null && $jarls->hold($item['plugin'], $item['form_id']) !== null,
            default => isset($watched[QuestProgressRequest::itemKey($item)]),
        };
        $add = self::holdChangesFirst(array_values(array_filter($request->add, $isWatched)), $watch['holds']);
        $remove = array_values(array_filter($request->remove, $isWatched));
        $dropped = $items - count($add) - count($remove);
        if ($add === [] && $remove === []) {
            $this->reapplyAfterSnapshot($request, $rules);

            return ['status' => 200, 'body' => ['inserted' => 0, 'appended' => 0, 'removed' => 0, 'dropped' => $dropped]];
        }

        $result = ($this->apply)($request, $add, $remove, $rules);
        if (($result['outcome'] ?? null) !== QuestMilestoneDAO::ACCEPTED) {
            $reason = ($result['reason'] ?? null) === 'inactive_session' ? 'inactive_session' : 'inactive_playthrough';

            return ['status' => 409, 'body' => ['error' => $reason]];
        }
        $this->reapplyAfterSnapshot($request, $rules);

        return ['status' => 200, 'body' => [
            'inserted' => (int) $result['inserted'],
            'appended' => (int) $result['appended'],
            'removed' => (int) $result['removed'],
            'dropped' => $dropped + (int) $result['duplicates'],
        ]];
    }

    /**
     * After a load's snapshot, matches every milestone the active playthrough holds against the rules once more.
     *
     * It adds only appends the playthrough lacks (a newer rule package, a new article), never changes one, and runs
     * at most once per load because the game sends one snapshot per session. A live report never runs it.
     */
    private function reapplyAfterSnapshot(QuestProgressRequest $request, OghmaUpdateRules $rules): void
    {
        if ($this->reapply !== null && $request->type === QuestProgressRequest::TYPE_SNAPSHOT
            && ($this->activePlaythrough)() === $request->playthroughId) {
            ($this->reapply)($rules);
        }
    }

    /**
     * Orders hold_owner items so another side's hold comes before a starting side's, and marks each starting side's.
     *
     * A starting side's item gets "needs_one_of": the keys of the hold's other
     * sides, one of which must be held for it to be stored
     * (QuestMilestoneDAO::apply()). Other items keep their order and are unchanged.
     *
     * @param list<array<string, mixed>> $add Watched add items.
     * @param list<array{plugin: string, form_id: string, initial: string}> $holds
     * @return list<array<string, mixed>>
     */
    private static function holdChangesFirst(array $add, array $holds): array
    {
        $initial = [];
        foreach ($holds as $hold) {
            $initial[strtolower($hold['plugin']) . ':' . $hold['form_id']] = OghmaUpdateRules::HOLD_OWNERS[$hold['initial']];
        }
        $first = [];
        $last = [];
        foreach ($add as $item) {
            $start = $item['kind'] === OghmaUpdateRules::KIND_HOLD_OWNER ? ($initial[strtolower($item['plugin']) . ':' . $item['form_id']] ?? null) : null;
            if ($start === null || $item['stage'] !== $start) {
                $first[] = $item;
                continue;
            }
            $item['needs_one_of'] = array_values(array_map(
                static fn (int $owner): string => QuestProgressRequest::itemKey(['kind' => OghmaUpdateRules::KIND_HOLD_OWNER, ...$item, 'stage' => $owner]),
                array_filter(OghmaUpdateRules::HOLD_OWNERS, static fn (int $owner): bool => $owner !== $start)
            ));
            $last[] = $item;
        }

        return [...$first, ...$last];
    }

    /**
     * Tells whether a hold_jarl item names a listed hold and, unless no Jarl sits, one of that hold's candidates.
     *
     * @param array{plugin: string, form_id: string, aliases: array<string, mixed>} $item
     */
    private static function isCandidate(OghmaJarls $jarls, array $item): bool
    {
        $hold = $jarls->hold($item['plugin'], $item['form_id']);
        $jarl = $item['aliases']['jarl'] ?? null;

        return $hold !== null && ($jarl === null || OghmaJarls::candidate($hold, $jarl['plugin'], $jarl['form_id']) !== null);
    }

    /**
     * Returns the keys of every watched milestone.
     *
     * @param array{quests: list<array<string, mixed>>, actors: list<array<string, mixed>>, holds?: list<array<string, mixed>>} $watch
     * @return array<string, true>
     */
    private static function watchedKeys(array $watch): array
    {
        $keys = [];
        foreach ($watch['quests'] as $quest) {
            foreach ($quest['stages'] as $stage) {
                $keys[QuestProgressRequest::itemKey(['kind' => 'quest_stage', 'plugin' => $quest['plugin'], 'form_id' => $quest['form_id'], 'stage' => $stage])] = true;
            }
        }
        foreach ($watch['houses'] ?? [] as $house) {
            $keys[QuestProgressRequest::itemKey(['kind' => OghmaUpdateRules::KIND_HOUSE_OWNED, 'plugin' => $house['plugin'], 'form_id' => $house['form_id'], 'stage' => null])] = true;
        }
        foreach ($watch['actors'] as $actor) {
            $keys[QuestProgressRequest::itemKey(['kind' => 'actor_death', 'plugin' => $actor['plugin'], 'form_id' => $actor['form_id'], 'stage' => null])] = true;
        }
        foreach ($watch['holds'] ?? [] as $hold) {
            foreach ($hold['owners'] as $owner) {
                $keys[QuestProgressRequest::itemKey(['kind' => OghmaUpdateRules::KIND_HOLD_OWNER, 'plugin' => $hold['plugin'], 'form_id' => $hold['form_id'],
                    'stage' => OghmaUpdateRules::HOLD_OWNERS[$owner]])] = true;
            }
        }

        return $keys;
    }
}
