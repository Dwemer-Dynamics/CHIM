<?php

/**
 * Stores the factions npc.add reports for an NPC and reads them back for profile rules and prompts.
 *
 * The game sends every membership. Which of them a prompt may name is decided
 * here with FactionCatalog: an NPC hears of its own public and secret
 * factions, and of other NPCs only their public ones. Hidden factions reach no
 * prompt. Profile rules see every membership, as they are server settings.
 * A failure to read or store factions is logged and leaves them out; it never
 * fails a registration or a line.
 */
declare(strict_types=1);

namespace Chim\Managers\FactionManager;

use Chim\Core\Entities\System\Faction;
use Chim\Lib\SoftFailure;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\NearbyActorFactions;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Throwable;

final class NpcFactions
{
    // The most factions a prompt names for the answering NPC, and for each NPC near it.
    public const MAX_OWN = 12;
    public const MAX_PER_NEARBY = 6;
    // actors.present rows read, and NPCs described, however long the list is.
    private const SCAN_MAX = 16;
    private const MAX_NEARBY_ACTORS = 8;
    private const SKYRIM_ESM = 'skyrim.esm';
    private const LOG_CLASSIFIER = 'NpcFactions';

    /**
     * Stores the reported factions in the catalog and returns what the registration needs of them.
     *
     * A faction whose runtime ID no loaded plugin owns, or whose reported
     * plugin is not that owner, is left out. matchKeys are the lowercase
     * texts a profile rule may name: each faction's "plugin|local_formid",
     * game name and shown name. Null means nothing was reported or the
     * catalog could not be written, so stored memberships stay as they are.
     *
     * @param list<array{rid: RuntimeId, plugin: string, name: string, rank: int, vendor: bool, crime: bool}>|null $reported
     * @return array{memberships: array<int, array{rank: int, crime: bool}>, matchKeys: list<string>}|null
     */
    public static function prepare(?array $reported, RuntimeReferenceResolver $resolver): ?array
    {
        if ($reported === null) {
            return null;
        }
        try {
            $factions = [];
            $state = [];
            // One manifest read per plugin: an NPC's factions come from few plugins.
            $owners = [];
            foreach ($reported as $entry) {
                $rid = $entry['rid'];
                $prefix = $rid->pluginPrefix();
                if (!array_key_exists($prefix, $owners)) {
                    $owners[$prefix] = $resolver->decode($rid->value)?->plugin;
                }
                $plugin = $owners[$prefix];
                if ($plugin === null || LoadOrderSynchronizer::canonicalName($entry['plugin']) !== $plugin) {
                    continue;
                }
                $localFormid = $rid->localFormId();
                $key = $plugin . '|' . $localFormid;
                $factions[$key] = ['plugin' => $plugin, 'local_formid' => $localFormid, 'game_name' => $entry['name'], 'is_vendor' => $entry['vendor']];
                $state[$key] = ['rank' => $entry['rank'], 'crime' => $entry['crime']];
            }

            $memberships = [];
            $matchKeys = [];
            foreach (Faction::synchronize($factions) as $key => $row) {
                $memberships[(int) $row['id']] = $state[$key];
                array_push($matchKeys, $key, $row['game_name'], FactionCatalog::describe($row)['label']);
            }
            $matchKeys = array_values(array_unique(array_filter(
                array_map(mb_strtolower(...), $matchKeys),
                static fn (string $text): bool => $text !== ''
            )));

            return ['memberships' => $memberships, 'matchKeys' => $matchKeys];
        } catch (Throwable $exception) {
            SoftFailure::log(self::LOG_CLASSIFIER, 'Storing the reported factions', $exception);

            return null;
        }
    }

    /**
     * Replaces the NPC's memberships with a result of prepare(); null keeps the stored ones.
     *
     * @param array{memberships: array<int, array{rank: int, crime: bool}>, matchKeys: list<string>}|null $prepared
     */
    public static function store(int $characterId, ?array $prepared): void
    {
        if ($prepared === null) {
            return;
        }
        try {
            Faction::replaceMemberships($characterId, $prepared['memberships']);
        } catch (Throwable $exception) {
            SoftFailure::log(self::LOG_CLASSIFIER, 'Storing the factions of an NPC', $exception);
        }
    }

    /**
     * Returns the factions the answering NPC knows it belongs to: public and secret ones.
     *
     * Empty while the NPC's Prompt sections list leaves character.groups out.
     * A trader whose vendor faction has no showable name is still told
     * that it trades, unless the user hid that faction.
     *
     * @return list<array{name: string, description: string, secret: bool, trades: bool}>
     */
    public static function own(int $characterId): array
    {
        try {
            $rows = Faction::findByCharacters([$characterId])[$characterId] ?? [];
            if ($rows === [] || !(new ConfigManager())->listenerFactionsEnabled($characterId)) {
                return [];
            }
            $shown = [];
            $trades = false;
            $unnamedTrade = false;
            foreach (self::ordered($rows) as [$row, $faction]) {
                if ($faction['visibility'] === FactionCatalog::VISIBILITY_HIDDEN) {
                    $unnamedTrade = $unnamedTrade || ($faction['vendor'] && $faction['source'] !== 'user');
                    continue;
                }
                $name = mb_strtolower($faction['label']);
                if (isset($shown[$name]) || count($shown) >= self::MAX_OWN) {
                    continue;
                }
                $trades = $trades || $faction['vendor'];
                $shown[$name] = [
                    'name' => $faction['label'],
                    'description' => $faction['description'],
                    'secret' => $faction['visibility'] === FactionCatalog::VISIBILITY_SECRET,
                    'trades' => $faction['vendor'],
                ];
            }
            if ($unnamedTrade && !$trades) {
                $shown[] = ['name' => 'Merchants', 'description' => 'You sell goods or services.', 'secret' => false, 'trades' => false];
            }

            return array_values($shown);
        } catch (Throwable $exception) {
            SoftFailure::log(self::LOG_CLASSIFIER, 'Reading the factions of an NPC', $exception);

            return [];
        }
    }

    /**
     * Returns the public factions of the NPCs near the answering one, by exact runtime ID.
     *
     * Only the first SCAN_MAX actors are read. The player, creatures, the
     * answering NPC and an actor that resolves to no NPC get none.
     *
     * @param list<mixed> $actors actors.present as the request carries it.
     * @return array<string, list<array{name: string, description: string}>>
     */
    public static function nearby(array $actors, int $listenerId, ?RuntimeReferenceResolver $resolver = null): array
    {
        try {
            $resolver ??= RuntimeReferenceResolver::createDefault();
            $characters = [];
            foreach (array_slice($actors, 0, self::SCAN_MAX) as $actor) {
                $rid = is_array($actor) ? ($actor['rid'] ?? null) : null;
                $parsed = is_string($rid) ? RuntimeId::tryParse($rid) : null;
                if ($parsed === null || $parsed->isPlayer() || ($actor['is_creature'] ?? false) === true || isset($characters[$rid])) {
                    continue;
                }
                $resolved = $resolver->resolve(ActorReferenceResolver::REFERENCE_TYPE, $rid);
                if (!$resolved->isResolved() || !is_int($resolved->stableId) || $resolved->stableId === $listenerId) {
                    continue;
                }
                $characters[$rid] = $resolved->stableId;
                if (count($characters) >= self::MAX_NEARBY_ACTORS) {
                    break;
                }
            }
            $stored = Faction::findByCharacters(array_values(array_unique($characters)));
            $nearby = [];
            foreach ($characters as $rid => $characterId) {
                $groups = [];
                foreach (self::ordered($stored[$characterId] ?? []) as [, $faction]) {
                    if ($faction['visibility'] === FactionCatalog::VISIBILITY_PUBLIC && count($groups) < self::MAX_PER_NEARBY) {
                        $groups[mb_strtolower($faction['label'])] = ['name' => $faction['label'], 'description' => $faction['description']];
                    }
                }
                if ($groups !== []) {
                    $nearby[(string) $rid] = array_values($groups);
                }
            }

            return $nearby;
        } catch (Throwable $exception) {
            SoftFailure::log(self::LOG_CLASSIFIER, 'Reading the factions of nearby NPCs', $exception);

            return [];
        }
    }

    /**
     * Words the game's per-line sample of allowlisted Skyrim.esm groups (NearbyActorFactions), keeping only public ones.
     *
     * A name, description or visibility saved on the Factions page applies to
     * the sample too, so a group hidden there is not told through it.
     *
     * @param list<int> $localIds
     * @return list<array{name: string, description: string}>
     */
    public static function sample(array $localIds): array
    {
        $forms = [];
        foreach ($localIds as $localId) {
            if (NearbyActorFactions::name($localId) !== null) {
                $formid = sprintf('%08X', $localId);
                $forms[self::SKYRIM_ESM . '|' . $formid] = ['plugin' => self::SKYRIM_ESM, 'local_formid' => $formid, 'local_id' => $localId];
            }
        }
        try {
            $stored = Faction::findByForms($forms);
        } catch (Throwable $exception) {
            // Without the catalog a user's choice to hide a group cannot be honoured, so the sample is left out.
            SoftFailure::log(self::LOG_CLASSIFIER, 'Reading the sampled factions', $exception);

            return [];
        }
        $groups = [];
        foreach ($forms as $key => $form) {
            $faction = FactionCatalog::describe($stored[$key] ?? [
                'plugin' => $form['plugin'],
                'local_formid' => $form['local_formid'],
                'game_name' => (string) NearbyActorFactions::name($form['local_id']),
                'is_vendor' => false,
                'custom_name' => null,
                'custom_description' => null,
                'visibility' => null,
            ]);
            if ($faction['visibility'] === FactionCatalog::VISIBILITY_PUBLIC) {
                $groups[] = [
                    'name' => $faction['label'],
                    'description' => $faction['description'] !== '' ? $faction['description'] : NearbyActorFactions::description($form['local_id']),
                ];
            }
        }

        return $groups;
    }

    /**
     * Joins two sets of nearby rows by position; a faction already named in a row is not repeated.
     *
     * @param array<int, list<array{name: string, description: string}>> $first
     * @param array<int, list<array{name: string, description: string}>> $second
     * @return array<int, list<array{name: string, description: string}>>
     */
    public static function merge(array $first, array $second): array
    {
        foreach ($second as $row => $groups) {
            $named = [];
            foreach ([...($first[$row] ?? []), ...$groups] as $group) {
                $named[mb_strtolower($group['name'])] ??= $group;
            }
            $first[$row] = array_values($named);
        }

        return $first;
    }

    /**
     * Tells whether a stored Skyrim.esm faction is hidden from every prompt.
     */
    public static function isHidden(string $localFormid): bool
    {
        $key = self::SKYRIM_ESM . '|' . strtoupper($localFormid);
        $stored = Faction::findByForms([$key => ['plugin' => self::SKYRIM_ESM, 'local_formid' => strtoupper($localFormid)]]);

        return isset($stored[$key]) && FactionCatalog::describe($stored[$key])['visibility'] === FactionCatalog::VISIBILITY_HIDDEN;
    }

    /**
     * Describes each stored row and puts the most telling factions first, so a bound keeps those.
     *
     * Described factions come first, then the one the NPC answers to for crimes, then trades, then higher ranks.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{0: array<string, mixed>, 1: array{label: string, description: string, visibility: string, source: string, vendor: bool}}>
     */
    private static function ordered(array $rows): array
    {
        $described = array_map(static fn (array $row): array => [$row, FactionCatalog::describe($row)], $rows);
        usort($described, static fn (array $left, array $right): int => [
            $right[1]['description'] !== '', (bool) $right[0]['is_crime'], $right[1]['vendor'], (int) $right[0]['faction_rank'], $left[1]['label'],
        ] <=> [
            $left[1]['description'] !== '', (bool) $left[0]['is_crime'], $left[1]['vendor'], (int) $left[0]['faction_rank'], $right[1]['label'],
        ]);

        return $described;
    }
}
