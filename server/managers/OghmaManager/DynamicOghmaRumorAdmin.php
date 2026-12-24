<?php

/**
 * The Dynamic Oghma page's rumor tools: list the rumors made, add a rumor by hand, and extend a live rumor.
 *
 * A hand-written rumor is the original CHIM's "Add rumor": a line heard in one
 * hold, or everywhere, for some game days. It is stored as a fact (source
 * manual) on the hold's article, or on Skyrim's, for the active playthrough at
 * its current game time (OghmaUpdateDAO::addRumor()); it is never judged and
 * never spreads, and loading an earlier save keeps it, as it is the author's
 * decision. Extending writes a renewal; rumors are never edited. Both work
 * only while Gameplay Dynamic Oghma reaches prompts.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

use Chim\Core\DbManager\Dao\OghmaUpdateDAO;
use Chim\Core\Entities\System\OghmaValues;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\WorldManager\WorldManager;
use DomainException;
use InvalidArgumentException;
use OutOfBoundsException;

final class DynamicOghmaRumorAdmin
{
    public const EVERYWHERE = 'everywhere';
    // The article a hold's rumors go on, by hold tag (the catalog names some holds' articles with "the" or "hold").
    private const HOLD_TOPICS = [
        'haafingar' => 'haafingar', 'hjaalmarch' => 'hjaalmarch', 'pale' => 'the_pale', 'winterhold' => 'winterhold',
        'eastmarch' => 'eastmarch', 'rift' => 'rift', 'falkreath' => 'falkreath_hold', 'reach' => 'reach',
        'whiterun' => 'whiterun', 'solstheim' => 'solstheim',
    ];
    private const EVERYWHERE_TOPIC = 'skyrim';
    private const DEFAULT_TYPE = 'general';
    private const DEFAULT_LIFETIME_DAYS = 7;
    private const MAX_DAYS = 365;
    private const MAX_TEXT = 400;
    private const TYPE_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /**
     * Adds one rumor by hand: {where, type?, text, lifetime_days?}; returns its ID.
     *
     * where is a hold tag (such as "rift") or "everywhere"; type a short word (default "general"); lifetime_days 1 to
     * 365 (default 7). Every NPC of the hold (or everyone) hears it at once.
     *
     * @return array{update_id: int}
     * @throws InvalidArgumentException When a value is not valid.
     * @throws DomainException When Gameplay Dynamic Oghma is off or in shadow mode.
     * @throws OutOfBoundsException When no playthrough is active.
     */
    public static function addRumor(mixed $input): array
    {
        if (!is_array($input) || array_diff(array_keys($input), ['where', 'type', 'text', 'lifetime_days']) !== []) {
            throw new InvalidArgumentException('Send where, text and optionally type and lifetime_days.');
        }
        $where = $input['where'] ?? null;
        if (!is_string($where) || ($where !== self::EVERYWHERE && !isset(self::HOLD_TOPICS[$where]))) {
            throw new InvalidArgumentException('where is one of ' . implode(', ', array_keys(self::HOLD_TOPICS)) . ' or everywhere.');
        }
        $type = $input['type'] ?? self::DEFAULT_TYPE;
        if (!is_string($type) || preg_match(self::TYPE_PATTERN, $type = strtolower(trim($type))) !== 1) {
            throw new InvalidArgumentException('type is one short lower-case word.');
        }
        $text = OghmaValues::validateText($input['text'] ?? null, 'text');
        if ($text === null || mb_strlen($text, 'UTF-8') > self::MAX_TEXT) {
            throw new InvalidArgumentException('text is 1 to ' . self::MAX_TEXT . ' characters.');
        }
        $days = $input['lifetime_days'] ?? self::DEFAULT_LIFETIME_DAYS;
        if (!is_int($days) || $days < 1 || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException('lifetime_days is 1 to ' . self::MAX_DAYS . '.');
        }
        self::requireReachesPrompts();
        $everywhere = $where === self::EVERYWHERE;
        $id = OghmaUpdateDAO::addRumor($everywhere ? self::EVERYWHERE_TOPIC : self::HOLD_TOPICS[$where], $text,
            $everywhere ? 'common' : $where, $days, ['rule' => 'manual_rumor', 'rumor_type' => $type, 'where' => $where]);

        return ['update_id' => $id ?? throw new OutOfBoundsException('No playthrough is active. Load a save in the game first.')];
    }

    /**
     * Extends one live rumor: it is told {days} (1 to 365) more game days from now, once per game day.
     *
     * "extended" is false when that changes nothing: the rumor has no lifetime or already lives longer, or it was
     * extended earlier that game day.
     *
     * @return array{update_id: int, extended: bool}
     * @throws InvalidArgumentException When days is not valid.
     * @throws DomainException When Gameplay Dynamic Oghma is off or in shadow mode.
     * @throws OutOfBoundsException When there is no such rumor in the active playthrough.
     */
    public static function extend(int $updateId, mixed $input): array
    {
        $days = is_array($input) ? ($input['days'] ?? null) : null;
        if (!is_int($days) || $days < 1 || $days > self::MAX_DAYS || array_diff(array_keys((array) $input), ['days']) !== []) {
            throw new InvalidArgumentException('Send days, 1 to ' . self::MAX_DAYS . '.');
        }
        self::requireReachesPrompts();

        return ['update_id' => $updateId, 'extended' => OghmaUpdateDAO::extend($updateId, $days)
            ?? throw new OutOfBoundsException('No such rumor in the active playthrough.')];
    }

    /**
     * Lists the rumors of the active playthrough, one per happening (OghmaUpdateDAO::listRumors()), each with how far
     * it has travelled.
     *
     * "reach" lists the steps in order (witnesses, hold, factions, neighbouring holds, all of Skyrim): the tags each
     * reached and when ("gamets"), or when it is due ("due_gamets"; null until the judge's verdict). A step is planned
     * only as far as the rumor's severity reaches, and a step the settings never take (common_days 0) is left out.
     * "next" is the first step still to come while the rumor is live or pending, else null. No step is planned while
     * rumors do not spread (rumors.enabled off), nor one due once the rumor has stopped being told. A hand-written rumor
     * is heard at once by its hold, or by all of Skyrim, and never spreads. "legendary_lore" says whether a legendary
     * rumor stays as lore after it ends.
     *
     * @param list<string> $states
     * @return array<string, mixed>
     */
    public static function listRumors(array $states, ?string $source, ?string $severity, ?string $hold, ?string $query, int $limit, int $offset): array
    {
        $settings = OghmaGameplaySettings::load();
        $page = OghmaUpdateDAO::listRumors($states, $source, $severity, $hold, $query, $limit, $offset, $settings->severity->legendaryLore);
        $order = [OghmaGameplayRules::STEP_WITNESS, OghmaGameplayRules::STEP_HOLD, OghmaGameplayRules::STEP_FACTION,
            OghmaGameplayRules::STEP_NEIGHBOUR, OghmaGameplayRules::STEP_COMMON];
        foreach ($page['items'] as &$item) {
            $reach = array_fill_keys($order, null);
            $reach[OghmaGameplayRules::STEP_WITNESS] = $item['witnesses'] === [] ? null : ['tags' => $item['witnesses'], 'gamets' => $item['gamets']];
            if ($item['by_hand']) {
                // Its audience is its hold (or everyone), not witnesses.
                $item['witnesses'] = [];
                $reach[OghmaGameplayRules::STEP_WITNESS] = null;
                $where = $item['reason']['where'] ?? null;
                $reach[$where === self::EVERYWHERE ? OghmaGameplayRules::STEP_COMMON : OghmaGameplayRules::STEP_HOLD]
                    = ['tags' => [$where === self::EVERYWHERE ? 'common' : (string) $where], 'gamets' => $item['gamets']];
            }
            // Steps already taken: a murder's later witnesses join the witnesses; the others merge by step.
            foreach ($item['steps'] as $step) {
                $name = (string) ($step['step'] ?? '');
                if (($step['kind'] ?? null) !== 'spread' || !array_key_exists($name, $reach)) {
                    continue;
                }
                $tags = OghmaValues::parseTags((string) ($step['tags'] ?? ''));
                $reach[$name] = [
                    'tags' => array_values(array_unique([...($reach[$name]['tags'] ?? []), ...$tags])),
                    'gamets' => min($reach[$name]['gamets'] ?? PHP_INT_MAX, (int) $step['gamets']),
                ];
            }
            // Steps still to come: the plan as far as the severity reaches, due once the judge has spoken.
            $plan = RumorSeverity::isSeverity($item['reason']['severity'] ?? null)
                ? $settings->severity->capPlan($item['plan'], (string) $item['reason']['severity']) : $item['plan'];
            $judged = $item['judge'] !== null || !RumorSeverity::isSeverity($item['reason']['severity'] ?? null);
            $item['next'] = null;
            foreach ($order as $name) {
                $days = OghmaGameplayRules::stepDays($name, $settings->rumorDays);
                if (!$settings->rumors || $item['by_hand'] || $reach[$name] !== null || !is_array($plan[$name] ?? null) || $days === null) {
                    continue;
                }
                $due = $judged ? $item['gamets'] + $days * WorldManager::GAMETS_PER_DAY : null;
                if ($due !== null && $item['expires_gamets'] !== null && $due >= $item['expires_gamets']) {
                    continue;
                }
                $reach[$name] = ['tags' => array_values(array_filter($plan[$name], 'is_string')), 'gamets' => null, 'due_gamets' => $due];
                if ($item['next'] === null && in_array($item['state'], ['live', 'pending'], true)) {
                    $item['next'] = ['step' => $name, 'due_gamets' => $due];
                }
            }
            $item['reach'] = array_values(array_filter(array_map(
                static fn (string $name): ?array => $reach[$name] === null ? null : ['step' => $name] + $reach[$name],
                $order
            )));
            $item['renewals'] = count(array_filter($item['steps'], static fn (array $step): bool => ($step['kind'] ?? null) === 'renew'));
            unset($item['plan'], $item['steps']);
        }
        unset($item);

        return $page + ['legendary_lore' => $settings->severity->legendaryLore];
    }

    /**
     * Refuses a change while rumors cannot reach prompts.
     *
     * @throws DomainException When Gameplay Dynamic Oghma is off or in shadow mode.
     */
    private static function requireReachesPrompts(): void
    {
        if (!OghmaGameplaySettings::reachesPrompts(new ConfigManager())) {
            throw new DomainException('Turn on Dynamic Oghma (and turn off shadow mode) to add or extend rumors.');
        }
    }
}
