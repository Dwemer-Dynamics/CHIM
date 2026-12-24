<?php

/**
 * Describes the active playthrough's world state for the World State panel of World Oghma: who holds each Civil War hold,
 * how the war and the main quest stand, and what has happened in the DLC stories, the guilds and the holds, and which
 * notable people are dead.
 *
 * Read only, and built from what World Oghma already records: the playthrough's milestones (core_game_milestone)
 * matched against the World Oghma rules that apply now. A state is reached when one of its rules' triggers is held
 * and every stage that rule requires is held too, the same test the rules use to append. Milestones only record what
 * has happened, so a state not reached is "not yet", never "false". Every state is listed with whether it was reached,
 * and the summary counts both. A hold with no recorded change is held by the side the rules say
 * held it when the war began.
 *
 * Each state shows its rule's own text (what NPCs learn from it), so the view and the articles never disagree.
 * A state whose rules were all deleted is left out.
 *
 * Each hold also shows its sitting Jarl and the player's bounty there as the game last reported them (OghmaJarls names
 * the candidates). The Player card also shows dragon-slayer tiers from the newest game stats of the playthrough. Notable Deaths
 * also lists every other NPC with an Oghma article whose death the game reported (the death watch Dynamic Oghma
 * turns on), named from the article's topic. Each enabled plugin that ships World Oghma rules gets a card of its own,
 * one event per rule in the plugin's order, named by the rule's label.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\DbManager\Dao\QuestMilestoneDAO;
use Chim\Core\DbManager\Dao\SkyrimStatSnapshotDAO;
use Chim\Core\Entities\System\OghmaSubject;
use Chim\Managers\PluginManager\PluginHost;
use RuntimeException;

final class OghmaWorldState
{
    // The sections and their states, in story order. A state names the rule that marks it, or several rules joined by
    // "|" when any one of them does (two endings of one quest stage, or the same event on either side).
    private const SECTIONS = [
        ['id' => 'civil_war', 'title' => 'Civil War', 'states' => [
            'cw03.whiterun-sides-with-empire' => 'Whiterun sided with the Empire',
            'cwpostwhiterun.whiterun-held' => 'Stormcloak assault on Whiterun beaten back',
            'cw02a.jagged-crown-legion' => 'Jagged Crown taken for the Legion',
            'cw02b.jagged-crown-stormcloaks' => 'Jagged Crown taken for Ulfric',
            'mq302.peace-council' => 'Peace council at High Hrothgar',
            'cwobj.imperial-victory' => 'Imperial victory: Windhelm fell',
            'cwobj.stormcloak-victory' => 'Stormcloak victory: Solitude fell',
        ]],
        ['id' => 'main_quest', 'title' => 'Main Quest', 'states' => [
            'mq101.helgen-destroyed' => 'Dragons return: Helgen destroyed',
            'mq103.dragonstone' => 'Dragonstone recovered',
            'mq104.western-watchtower' => 'First dragon slain at the Western Watchtower',
            'mq105.greybeards-recognize' => 'Greybeards recognize the Dragonborn',
            'mq106.dragons-rising' => 'Dragons are being raised from their tombs',
            'mq201.thalmor-embassy' => 'Thalmor Embassy infiltrated',
            'mq202.esbern-found' => 'Esbern found in the Ratway',
            'mq203.sky-haven-temple' => 'Blades reclaim Sky Haven Temple',
            'mq204.summit' => 'Paarthurnax met on the Throat of the World',
            'mq206.dragonrend' => 'Dragonrend learned',
            'mq301.alduin-fled' => 'Alduin struck down and fled',
            'mq303.skuldafn' => 'Alduin\'s portal at Skuldafn opened',
            'mq304.sovngarde' => 'Dragonborn entered Sovngarde',
            'mq305.alduin-defeated' => 'Alduin destroyed',
            'mqpaarthurnax.blades-demand' => 'Blades demand Paarthurnax\'s death',
        ]],
        ['id' => 'dawnguard', 'title' => 'Dawnguard', 'states' => [
            'dlc1vq01.vigilants-attacked' => 'Vampires destroyed the Hall of the Vigilant',
            'dlc1hunter.fort-dawnguard' => 'Fort Dawnguard manned again',
            'dlc1vq01.serana-awakened' => 'Serana awakened in Dimhollow Crypt',
            'dlc1vq02.serana-home' => 'Accepted Harkon\'s gift (Volkihar)',
            'dlc1vq02.serana-home-refused' => 'Refused Harkon\'s gift (Dawnguard)',
            'dlc1vq03h.prophecy|dlc1vq03v.prophecy' => 'Harkon\'s Tyranny of the Sun revealed',
            'dlc1vq03h.moth-priest-taken|dlc1vq03v.moth-priest-taken' => 'Moth Priest\'s escort ambushed near Dragon Bridge',
            'dlc1vq07.vyrthur' => 'Vyrthur overthrown; Auriel\'s Bow taken',
            'dlc1vq08.harkon-destroyed' => 'Harkon destroyed',
        ]],
        ['id' => 'dragonborn', 'title' => 'Dragonborn (Solstheim)', 'states' => [
            'dlc2mq01.solstheim-compelled' => 'Solstheim\'s people compelled in their sleep',
            'dlc2mq03.skaal-freed' => 'The Skaal freed',
            'dlc2mq03b.stones-cleansed' => 'All-Maker Stones cleansed',
            'dlc2mq06.miraak-defeated' => 'Miraak defeated',
            'dlc2rr01.falx-carius' => 'Ash spawn attacks on Raven Rock ended',
            'dlc2rr02.vendil-ulen' => 'Plot against Raven Rock\'s councilor ended',
            'dlc2mh01.thirsk-retaken' => 'Nords retook Thirsk Mead Hall',
            'dlc2mh02.thirsk-rieklings' => 'Rieklings hold Thirsk Mead Hall',
        ]],
        ['id' => 'guilds', 'title' => 'Guilds', 'states' => [
            'c05.silver-hand-destroyed' => 'Companions destroyed the Silver Hand',
            'c06.new-harbinger' => 'Companions have a new Harbinger',
            'mg05.winterhold-anomalies' => 'Magical anomalies struck Winterhold',
            'mg08.eye-of-magnus' => 'Eye of Magnus crisis over; the College has a new Arch-Mage',
            'tg06.mercer-exposed' => 'Mercer Frey exposed as a traitor',
            'tgleadership.new-guild-master' => 'Thieves Guild has a new Guild Master',
            'tg09.key-returned' => 'Skeleton Key returned to Nocturnal',
            'db10.sanctuary-burned' => 'Falkreath Sanctuary burned by the Penitus Oculatus',
            'dbrepair.dawnstar-sanctuary' => 'Dark Brotherhood restored the Dawnstar Sanctuary',
            'db11.emperor-assassinated' => 'Emperor Titus Mede II assassinated',
            'dbdestroy.sanctuary-destroyed' => 'Dark Brotherhood wiped out',
        ]],
        ['id' => 'player', 'title' => 'Player', 'states' => [
            'thane.whiterun' => 'Thane of Whiterun',
            'thane.haafingar' => 'Thane of Haafingar',
            'thane.reach' => 'Thane of the Reach',
            'thane.eastmarch' => 'Thane of Eastmarch',
            'thane.rift' => 'Thane of the Rift',
            'thane.falkreath' => 'Thane of Falkreath',
            'thane.hjaalmarch' => 'Thane of Hjaalmarch',
            'thane.pale' => 'Thane of the Pale',
            'thane.winterhold' => 'Thane of Winterhold',
            'marriage.engaged' => 'Engaged to be married',
            'marriage.married' => 'Married at the Temple of Mara',
            'byoh.lakeview-land' => 'Bought land for Lakeview Manor',
            'byoh.windstad-land' => 'Bought land for Windstad Manor',
            'byoh.heljarchen-land' => 'Bought land for Heljarchen Hall',
            'house.breezehome' => 'Owns Breezehome (Whiterun)',
            'house.proudspire-manor' => 'Owns Proudspire Manor (Solitude)',
            'house.honeyside' => 'Owns Honeyside (Riften)',
            'house.vlindrel-hall' => 'Owns Vlindrel Hall (Markarth)',
            'house.hjerim' => 'Owns Hjerim (Windhelm)',
            'house.severin-manor' => 'Owns Severin Manor (Raven Rock)',
            'mg08.eye-of-magnus' => 'Arch-Mage, with the Arch-Mage\'s quarters',
        ]],
        ['id' => 'daedric', 'title' => 'Daedric Princes', 'states' => [
            'da01.azuras-star|da01.black-star' => 'Azura: the Star recovered from Ilinalta\'s Deep',
            'da02.boethiah-champion' => 'Boethiah: a new champion claimed the Ebony Mail',
            'da03.clavicus-vile' => 'Clavicus Vile: the Rueful Axe bargain',
            'da04.oghma-infinium' => 'Hermaeus Mora: the Oghma Infinium released',
            'da05.sinding-killed|da05.sinding-spared' => 'Hircine: Sinding\'s hunt at Bloated Man\'s Grotto',
            'da06.largashbur' => 'Malacath: the curse on Largashbur lifted',
            'da07.mehrunes-razor' => 'Mehrunes Dagon: the Razor reforged',
            'da08.ebony-blade' => 'Mephala: the Ebony Blade taken from Dragonsreach',
            'da09.dawnbreaker' => 'Meridia: Malkoran destroyed, Dawnbreaker claimed',
            'da10.mace-claimed' => 'Molag Bal: the Mace claimed',
            'da11.namira' => 'Namira: her shrine in Reachcliff Cave reclaimed',
            'da13.peryite' => 'Peryite: Orchendor killed in Bthardamz',
            'da14.sanguine' => 'Sanguine: the night to remember and the Rose',
            'da15.pelagius' => 'Sheogorath: the Wabbajack from Pelagius\'s mind',
            'da16.skull-taken' => 'Vaermina: the Skull of Corruption taken',
        ]],
        ['id' => 'holds', 'title' => 'Holds & Cities', 'states' => [
            'ms01.forsworn-conspiracy' => 'Markarth: Forsworn conspiracy uncovered',
            'ms02.madanach-escaped' => 'Markarth: Madanach escaped Cidhna Mine',
            'ms11.wuunferth-blamed' => 'Windhelm: Wuunferth jailed as the Butcher',
            'ms11.calixto-unmasked' => 'Windhelm: the Butcher unmasked as Calixto',
            't03.gildergreen-sap|t03.gildergreen-sapling' => 'Whiterun: the Gildergreen restored',
            'ms08.saadia-protected' => 'Whiterun: Alik\'r hunters defeated',
            'ms08.saadia-taken' => 'Whiterun: Saadia handed to the Alik\'r',
            'ms09.thorald-200|ms09.thorald' => 'Whiterun: Thorald Gray-Mane freed from the Thalmor',
            'tg03.honningbrew' => 'Whiterun: Honningbrew Meadery\'s owner arrested',
            'tg02.goldenglow-burned' => 'Riften: Goldenglow Estate burned',
            'ms14.morthal-vampires' => 'Morthal: the vampires behind the fire destroyed',
            'da16.nightmares-ended' => 'Dawnstar: the nightmares ended',
            'ms06.potema' => 'Solitude: Potema the Wolf Queen destroyed',
            'ms05.bards-college' => 'Solitude: Burning of King Olaf allowed again',
            'ms07.icerunner' => 'Solitude: the Icerunner ran aground',
            'ms10.blood-horkers' => 'East Empire Company broke the Blood Horkers',
        ]],
        ['id' => 'deaths', 'title' => 'Notable Deaths', 'states' => [
            'db11.emperor-assassinated' => 'Emperor Titus Mede II',
            'cwobj.imperial-victory' => 'Ulfric Stormcloak',
            'cwobj.stormcloak-victory' => 'General Tullius',
            'mqpaarthurnax.slain' => 'Paarthurnax',
            'c03.skjor-killed' => 'Skjor',
            'c04.kodlak-killed' => 'Kodlak Whitemane',
            'mg05.savos-aren-killed' => 'Savos Aren',
            'tg08b.mercer-dead' => 'Mercer Frey',
            'db05.vittoria-vici' => 'Vittoria Vici',
            'db06.gaius-maro' => 'Gaius Maro',
            'db01.grelod-killed' => 'Grelod the Kind',
            'ms01.eltrys-killed' => 'Eltrys',
            'ms02.madanach-killed' => 'Madanach',
            'dlc1vq07.vyrthur' => 'Arch-Curate Vyrthur',
            'dlc1vq08.harkon-destroyed' => 'Lord Harkon',
            'dlc2mq06.storn-dies' => 'Storn Crag-Strider',
            'death.silus-vesuius' => 'Silus Vesuius',
            'death.brother-verulus' => 'Brother Verulus',
            'death.erandur' => 'Erandur',
        ]],
    ];
    // Hold names as players read them; any other hold shows its editor ID without "HoldLocation".
    // Dragon-slayer tiers by dragon souls absorbed (the game's "Dragon Souls Collected" stat).
    private const DRAGON_TIERS = [1 => 'Absorbed a first dragon soul', 10 => 'Dragonslayer: 10 dragon souls', 25 => 'Legendary dragonslayer: 25 dragon souls'];
    private const HOLD_NAMES = ['PaleHoldLocation' => 'The Pale', 'RiftHoldLocation' => 'The Rift', 'ReachHoldLocation' => 'The Reach',
        'FalkreathHoldLocation' => 'Falkreath'];

    /**
     * Returns the world state of the active playthrough, every event with whether it happened; with none, nothing has happened and holds keep their starting side.
     *
     * A hold's jarl is null until the game has reported one; its name is null when no Jarl sits.
     *
     * @return array{playthrough_active: bool, rules_version: string, summary: array<string, mixed>,
     *     holds: list<array<string, mixed>>, sections: list<array{id: string, title: string, states: list<array<string, mixed>>}>}
     */
    public static function describe(): array
    {
        $rules = OghmaUpdateRules::current();
        $listing = $rules->listing();
        $world = QuestMilestoneDAO::activeWorldState();
        $held = $world['held'] ?? [];
        $sides = array_flip(OghmaUpdateRules::HOLD_OWNERS);

        $holds = [];
        foreach ($listing as $entry) {
            $trigger = is_array($entry['raw']['trigger'] ?? null) ? $entry['raw']['trigger'] : [];
            if (($trigger['kind'] ?? '') !== OghmaUpdateRules::KIND_HOLD_OWNER) {
                continue;
            }
            $form = strtolower((string) $trigger['plugin']) . '|' . $trigger['form_id'];
            $editorId = (string) ($trigger['editor_id'] ?? $trigger['form_id']);
            $holds[$form] ??= [
                'plugin' => (string) $trigger['plugin'],
                'form_id' => (string) $trigger['form_id'],
                'name' => self::holdName($editorId),
                'editor_id' => $editorId,
                'initial' => (string) ($trigger['initial'] ?? ''),
                'texts' => [],
            ];
            $holds[$form]['texts'][(string) ($trigger['owner'] ?? '')] = self::text($entry['raw']);
        }
        $holdRows = [];
        $sideCounts = ['imperial' => 0, 'sons' => 0];
        $jarls = OghmaJarls::load();
        foreach ($holds as $form => $hold) {
            $change = $world['hold_owners'][$form] ?? null;
            $side = $change === null ? $hold['initial'] : ($sides[$change['side']] ?? $hold['initial']);
            $changed = $change !== null && $side !== $hold['initial'];
            if (isset($sideCounts[$side])) {
                $sideCounts[$side]++;
            }
            $holdRows[] = [
                'name' => $hold['name'],
                'editor_id' => $hold['editor_id'],
                'side' => $side,
                'initial' => $hold['initial'],
                'changed' => $changed,
                'gamets' => $change['gamets'] ?? null,
                'text' => $change === null ? null : ($hold['texts'][$side] ?? null),
                'jarl' => self::jarl($jarls, $hold, $world['hold_jarls'][$form] ?? null),
                'bounty' => $world['hold_bounties'][$form]['bounty'] ?? null,
            ];
        }

        $sections = [];
        $reached = [];
        $total = [];
        foreach (self::SECTIONS as $section) {
            $states = [];
            foreach ($section['states'] as $ruleIds => $label) {
                $gamets = null;
                $text = null;
                $exists = false;
                foreach (explode('|', $ruleIds) as $ruleId) {
                    $raw = $listing[$ruleId]['raw'] ?? null;
                    if (!is_array($raw) || !is_array($raw['trigger'] ?? null)) {
                        continue;
                    }
                    $exists = true;
                    $text ??= self::text($raw);
                    $at = self::reachedAt($raw['trigger'], $held);
                    // The earliest of the rules that fired dates the state and gives its text.
                    if ($at !== null && ($gamets === null || $at < $gamets)) {
                        $gamets = $at;
                        $text = self::text($raw);
                    }
                }
                if (!$exists) {
                    continue;
                }
                $total[$ruleIds] = true;
                if ($gamets !== null) {
                    $reached[$ruleIds] = true;
                }
                $states[] = ['rule_id' => $ruleIds, 'label' => $label, 'reached' => $gamets !== null, 'gamets' => $gamets, 'text' => $text];
            }
            if ($states !== []) {
                $sections[] = ['id' => $section['id'], 'title' => $section['title'], 'states' => $states];
            }
        }

        $sections = self::withReportedDeaths($sections, $held, $reached, $total);
        $sections = self::withDragonTiers($sections, $world === null ? null : (string) $world['playthrough_id'], $reached, $total);
        $sections = self::withPluginSections($sections, $listing, $held, $reached, $total);

        $war = 'war';
        if ($reached['cwobj.imperial-victory'] ?? false) {
            $war = 'imperial';
        } elseif ($reached['cwobj.stormcloak-victory'] ?? false) {
            $war = 'sons';
        } elseif ($reached['mq302.peace-council'] ?? false) {
            $war = 'truce';
        }
        $latest = null;
        $mainQuest = array_values(array_filter(self::SECTIONS, static fn (array $section): bool => $section['id'] === 'main_quest'))[0]['states'];
        foreach ($mainQuest as $ruleIds => $label) {
            // The furthest step in story order, not the newest by game time; the Blades' demand is a side branch.
            if (isset($reached[$ruleIds]) && $ruleIds !== 'mqpaarthurnax.blades-demand') {
                $latest = $label;
            }
        }

        return [
            'playthrough_active' => $world !== null,
            'rules_version' => $rules->version,
            'summary' => [
                'civil_war' => $war,
                'holds' => $sideCounts,
                'main_quest' => $latest,
                'reached' => count($reached),
                'total' => count($total),
            ],
            'holds' => $holdRows,
            'sections' => $sections,
        ];
    }

    /**
     * Adds the dragon-slayer tiers to the Player card, reached by the newest "Dragon Souls Collected" stat the game sent
     * for the playthrough. Stats carry no game time, so a reached tier has no day.
     *
     * @param list<array{id: string, title: string, states: list<array<string, mixed>>}> $sections
     * @param array<string, true> $reached
     * @param array<string, true> $total
     * @return list<array{id: string, title: string, states: list<array<string, mixed>>}>
     */
    private static function withDragonTiers(array $sections, ?string $playthroughId, array &$reached, array &$total): array
    {
        $souls = 0;
        if ($playthroughId !== null) {
            // An unreadable stored snapshot leaves the tiers unreached rather than failing the whole panel.
            try {
                $snapshot = SkyrimStatSnapshotDAO::findLatest($playthroughId);
            } catch (RuntimeException) {
                $snapshot = null;
            }
            $souls = is_int($snapshot['counters']['Dragon Souls Collected'] ?? null) ? $snapshot['counters']['Dragon Souls Collected'] : 0;
        }
        foreach ($sections as &$section) {
            if ($section['id'] !== 'player') {
                continue;
            }
            foreach (self::DRAGON_TIERS as $threshold => $label) {
                $key = 'dragon-souls.' . $threshold;
                $total[$key] = true;
                if ($souls >= $threshold) {
                    $reached[$key] = true;
                }
                $section['states'][] = ['rule_id' => $key, 'label' => $label, 'reached' => $souls >= $threshold, 'gamets' => null,
                    'text' => $souls >= $threshold ? "{{player}} has absorbed {$souls} dragon souls." : null];
            }
        }
        unset($section);

        return $sections;
    }

    /**
     * Adds to Notable Deaths every NPC with an article whose death milestone the playthrough holds and the card does
     * not already name, newest first, each named from its article topic (OghmaUpdateRules::subjectName()).
     *
     * @param list<array{id: string, title: string, states: list<array<string, mixed>>}> $sections
     * @param array<string, int> $held Held milestone keys with their game time.
     * @param array<string, true> $reached Reached state keys, counted in the summary; reported deaths are added.
     * @param array<string, true> $total Every state key, counted in the summary; reported deaths are added.
     * @return list<array{id: string, title: string, states: list<array<string, mixed>>}>
     */
    private static function withReportedDeaths(array $sections, array $held, array &$reached, array &$total): array
    {
        $topics = [];
        foreach (OghmaSubject::loadedBindings() as $binding) {
            $formId = substr(strtoupper($binding['formid']), -6);
            $topics[OghmaUpdateRules::triggerKey(['kind' => OghmaUpdateRules::KIND_ACTOR_DEATH, 'plugin' => $binding['plugin'], 'form_id' => $formId])]
                = $binding['topic'];
        }
        $deaths = [];
        foreach ($held as $key => $gamets) {
            if (!str_starts_with($key, OghmaUpdateRules::KIND_ACTOR_DEATH . '|') || !isset($topics[$key])) {
                continue;
            }
            $deaths[] = ['rule_id' => $key, 'label' => OghmaUpdateRules::subjectName($topics[$key]), 'reached' => true, 'gamets' => $gamets, 'text' => null];
        }
        usort($deaths, static fn (array $a, array $b): int => $b['gamets'] <=> $a['gamets']);
        foreach ($sections as &$section) {
            if ($section['id'] !== 'deaths') {
                continue;
            }
            $named = array_flip(array_map(static fn (array $state): string => mb_strtolower($state['label']), $section['states']));
            foreach ($deaths as $death) {
                if (!isset($named[mb_strtolower($death['label'])])) {
                    $named[mb_strtolower($death['label'])] = true;
                    $section['states'][] = $death;
                    $reached[$death['rule_id']] = true;
                    $total[$death['rule_id']] = true;
                }
            }
        }
        unset($section);

        return $sections;
    }

    /**
     * Returns a hold's name from its location's editor ID ("WhiterunHoldLocation" is "Whiterun", "RiftHoldLocation"
     * "The Rift").
     */
    public static function holdName(string $editorId): string
    {
        return self::HOLD_NAMES[$editorId] ?? (preg_replace('/HoldLocation$/', '', $editorId) ?: $editorId);
    }

    /**
     * Returns a hold's last reported Jarl with its name from the candidate list, or null when none was reported.
     *
     * @param array{plugin: string, form_id: string} $hold
     * @param array{jarl: ?array{plugin: string, form_id: string}, gamets: int}|null $reported
     * @return array{name: ?string, gamets: int}|null name is null when no Jarl sits or the Jarl is not a listed candidate.
     */
    private static function jarl(OghmaJarls $jarls, array $hold, ?array $reported): ?array
    {
        if ($reported === null) {
            return null;
        }
        $listed = $jarls->hold($hold['plugin'], $hold['form_id']);
        $candidate = $listed !== null && $reported['jarl'] !== null
            ? OghmaJarls::candidate($listed, $reported['jarl']['plugin'], $reported['jarl']['form_id'])
            : null;

        return ['name' => $candidate['name'] ?? null, 'gamets' => $reported['gamets']];
    }

    /**
     * Adds a card for each enabled plugin that ships World Oghma rules, titled with the plugin's name.
     *
     * Each of its rules is one event, labelled by the rule's "label" (its note, then its ID, without one). As with the
     * stock cards, a rule the user turned off still shows, and one the user replaced shows the user's version.
     *
     * @param list<array{id: string, title: string, states: list<array<string, mixed>>}> $sections
     * @param array<string, array{raw: array<string, mixed>}> $listing OghmaUpdateRules::listing().
     * @param array<string, int> $held
     * @param array<string, true> $reached
     * @param array<string, true> $total
     * @return list<array{id: string, title: string, states: list<array<string, mixed>>}>
     */
    private static function withPluginSections(array $sections, array $listing, array $held, array &$reached, array &$total): array
    {
        foreach (PluginHost::shared()->worldRules() as $pluginId => $plugin) {
            $states = [];
            foreach ($plugin['rules'] as $shipped) {
                $ruleId = (string) $shipped['id'];
                $raw = $listing[$ruleId]['raw'] ?? null;
                // Left out when a stock rule already has this ID, as the rules ignore the plugin's one.
                if (($listing[$ruleId]['plugin'] ?? null) !== $pluginId || !is_array($raw) || !is_array($raw['trigger'] ?? null)) {
                    continue;
                }
                $gamets = self::reachedAt($raw['trigger'], $held);
                $total[$ruleId] = true;
                if ($gamets !== null) {
                    $reached[$ruleId] = true;
                }
                $label = $plugin['labels'][$ruleId] ?? (is_string($raw['note'] ?? null) && trim($raw['note']) !== '' ? trim($raw['note']) : $ruleId);
                $states[] = ['rule_id' => $ruleId, 'label' => $label, 'reached' => $gamets !== null, 'gamets' => $gamets, 'text' => self::text($raw)];
            }
            if ($states !== []) {
                $sections[] = ['id' => 'plugin:' . $pluginId, 'title' => $plugin['name'], 'states' => $states];
            }
        }

        return $sections;
    }

    /**
     * Returns the game time a rule's trigger was reached with all its required stages, or null when it is not.
     *
     * @param array<string, mixed> $trigger A rule's trigger as written.
     * @param array<string, int> $held Held milestone keys with their game time.
     */
    private static function reachedAt(array $trigger, array $held): ?int
    {
        $gamets = $held[OghmaUpdateRules::triggerKey($trigger)] ?? null;
        if ($gamets === null) {
            return null;
        }
        foreach (is_array($trigger['requires'] ?? null) ? $trigger['requires'] : [] as $required) {
            $requiredAt = is_array($required) ? ($held[OghmaUpdateRules::triggerKey(['kind' => OghmaUpdateRules::KIND_QUEST_STAGE] + $required)] ?? null) : null;
            if ($requiredAt === null) {
                return null;
            }
            $gamets = max($gamets, $requiredAt);
        }

        return $gamets;
    }

    /**
     * Returns a rule's first appended text, basic level first: what NPCs learn when it fires.
     *
     * @param array<string, mixed> $rule A rule as written.
     */
    private static function text(array $rule): ?string
    {
        foreach (is_array($rule['appends'] ?? null) ? $rule['appends'] : [] as $append) {
            foreach (['basic_text', 'advanced_text'] as $field) {
                if (is_string($append[$field] ?? null) && trim($append[$field]) !== '') {
                    return $append[$field];
                }
            }
        }

        return null;
    }
}
