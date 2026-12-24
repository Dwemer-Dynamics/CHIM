<?php

/**
 * Normalizes a Background Life encounter result against an immutable server roster.
 *
 * Combat acceptance follows HerikaServer lib/background_life_encounters.php at
 * 6b45d9fa2650c2d806136e4cf6cac583b5f6337f: chimBglValidateCombatResolution, the
 * loot gate in chimBglFinalizeCombatEncounter, chimBglEligibleLootItems, and the
 * transfer checks in chimBglHandleLootEncounterAction. FormIDs go through
 * RuntimeId. A denied death is rewritten to the donor's incapacitated outcome.
 * Inventory that is missing, or that does not explicitly say an item is
 * unequipped and not a quest item, yields nothing eligible. The returned loot
 * rows are requested counts only. This class does not reserve rows, dispatch
 * commands, call a model, or talk to the network or the UI.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Core\DbManager\Dao\BglEncounterDAO;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class BglEncounterResolution
{
    public const MAX_PARTICIPANTS = 6;

    public const SIDES = ['aggressor', 'defender'];

    public const WINNING_SIDES = ['aggressor', 'defender', 'none'];

    public const RESULTS = ['victory', 'draw', 'interrupted'];

    public const OUTCOMES = [
        'unhurt',
        'minor_wound',
        'serious_wound',
        'incapacitated',
        'surrendered',
        'escaped',
        'dead',
    ];

    public const LOOT_SOURCE_OUTCOMES = ['dead', 'incapacitated', 'surrendered'];

    public const DEFAULT_NARRATIVE = 'The encounter ended.';

    /**
     * Accepts a combat proposal whose actors are the roster's stable characters.
     *
     * The roster is read and never written. Every roster entry needs its own
     * positive character id and its own FormID. The initiator and the target
     * are the ones the server passed in: the initiator must be an aggressor,
     * the target a defender, and both sides must appear. Two to six distinct
     * roster characters are accepted. A second copy of a character, or anyone
     * outside the roster, rejects the proposal. A death is kept only when that
     * victim's own fact allows it and the victim is neither essential nor
     * protected; otherwise the outcome becomes incapacitated.
     *
     * @param array<string, mixed> $resolution
     * @param list<array<string, mixed>> $roster Server-owned candidate facts.
     * @return array{
     *     result: string,
     *     winning_side: string,
     *     narrative: string,
     *     participants: array<string, array{character_id: int, refid: string, side: string, outcome: string}>
     * }|null
     */
    public static function normalizeCombat(
        array $resolution,
        array $roster,
        string $initiatorRef,
        string $targetRef,
    ): ?array {
        $byRef = self::indexRoster($roster);
        $initiator = self::refid($initiatorRef);
        $target = self::refid($targetRef);
        if ($byRef === null || $initiator === '' || $target === '' || $initiator === $target) {
            return null;
        }
        if (!is_array($resolution['participants'] ?? null)) {
            return null;
        }

        $participants = [];
        foreach ($resolution['participants'] as $participant) {
            if (!is_array($participant) || !is_string($participant['side'] ?? null) || !is_string($participant['outcome'] ?? null)) {
                return null;
            }
            $refid = self::refid($participant['refid'] ?? null);
            $side = strtolower(trim($participant['side']));
            $outcome = strtolower(trim($participant['outcome']));
            if (!isset($byRef[$refid]) || isset($participants[$refid]) || !in_array($side, self::SIDES, true) || !in_array($outcome, self::OUTCOMES, true)) {
                return null;
            }
            if ($refid === $initiator && $side !== 'aggressor') {
                return null;
            }
            if ($refid === $target && $side !== 'defender') {
                return null;
            }
            $characterId = $byRef[$refid]['character_id'];
            if (array_key_exists('character_id', $participant) && $participant['character_id'] !== $characterId) {
                return null;
            }
            if ($outcome === 'dead' && self::lethalDenied($byRef[$refid])) {
                $outcome = 'incapacitated';
            }
            $participants[$refid] = [
                'character_id' => $characterId,
                'refid' => $refid,
                'side' => $side,
                'outcome' => $outcome,
            ];
        }

        if (count($participants) < 2 || count($participants) > self::MAX_PARTICIPANTS || !isset($participants[$initiator], $participants[$target])) {
            return null;
        }
        $sides = [];
        foreach ($participants as $participant) {
            $sides[$participant['side']] = true;
        }
        if (count($sides) !== 2) {
            return null;
        }

        if (array_key_exists('winning_side', $resolution) && !is_string($resolution['winning_side'])) {
            return null;
        }
        $winningSide = strtolower(trim((string) ($resolution['winning_side'] ?? 'none')));
        if (!in_array($winningSide, self::WINNING_SIDES, true)) {
            return null;
        }

        $result = $resolution['result'] ?? '';
        $narrative = $resolution['narrative'] ?? null;

        return [
            'result' => is_string($result) && in_array($result, self::RESULTS, true) ? $result : 'interrupted',
            'winning_side' => $winningSide,
            'narrative' => is_string($narrative) && trim($narrative) !== '' ? trim($narrative) : self::DEFAULT_NARRATIVE,
            'participants' => $participants,
        ];
    }

    /**
     * Lists unequipped, non-quest stacks from one verified inventory fact.
     *
     * Returns null when the fact is missing or not verified, including when an
     * equipment base id cannot be read. A verified inventory can still yield an
     * empty list: an item is left out unless it explicitly says it is unequipped
     * and not a quest item, its keywords are a list with no quest keyword, and
     * its count is a positive integer. Nothing here means an item moved.
     *
     * @param array<string, mixed> $holder
     * @return array<string, array{itemid: string, name: string, count: int}>|null
     */
    public static function eligibleLoot(array $holder): ?array
    {
        if (($holder['verified'] ?? null) !== true || !is_array($holder['equipment'] ?? null) || !is_array($holder['inventory'] ?? null)) {
            return null;
        }

        $equippedIds = [];
        foreach ($holder['equipment'] as $key => $value) {
            if (!is_string($key) || !str_ends_with($key, '_baseid')) {
                continue;
            }
            $equippedId = self::refid(is_string($value) ? $value : null);
            if ($equippedId === '') {
                return null;
            }
            $equippedIds[$equippedId] = true;
        }

        $eligible = [];
        $repeated = [];
        foreach ($holder['inventory'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemId = self::refid(is_string($item['baseid'] ?? null) ? $item['baseid'] : null);
            if ($itemId === '' || isset($repeated[$itemId]) || isset($equippedIds[$itemId])) {
                continue;
            }
            if (isset($eligible[$itemId])) {
                unset($eligible[$itemId]);
                $repeated[$itemId] = true;
                continue;
            }
            if (!array_key_exists('equipped', $item) || !self::donorFalse($item['equipped'])) {
                continue;
            }
            if (!array_key_exists('is_quest_item', $item) || !self::donorFalse($item['is_quest_item'])) {
                continue;
            }
            if (!is_int($item['count'] ?? null) || $item['count'] <= 0 || !self::keywordsAreNonquest($item['keywords'] ?? null)) {
                continue;
            }
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            $eligible[$itemId] = [
                'itemid' => $itemId,
                'name' => $name !== '' ? $name : $itemId,
                'count' => $item['count'],
            ];
        }

        return $eligible;
    }

    /**
     * Lists lootable stacks from a verified native actor row using stable item identity.
     * Worn, quest, ambiguous, and unverified stacks are never offered.
     *
     * @return array<string, array{plugin: string, base_id: string, name: string, count: int}>|null
     */
    public static function eligibleObservedLoot(array $actor): ?array
    {
        if (($actor['status'] ?? null) !== BglEncounterBroker::STATUS_OBSERVED
            || !is_array($actor['inventory']['items'] ?? null) || !is_array($actor['equipment'] ?? null)
        ) {
            return null;
        }

        $eligible = [];
        $seen = [];
        foreach ($actor['inventory']['items'] as $item) {
            $plugin = $item['plugin'] ?? null;
            $base = $item['base_id'] ?? null;
            if (!is_string($plugin) || !is_string($base)) {
                return null;
            }
            $key = $plugin . ':' . $base;
            if (isset($seen[$key])) {
                unset($eligible[$key]);
                continue;
            }
            $seen[$key] = true;
            if (($item['equipped'] ?? null) !== false || ($item['is_quest_item'] ?? null) !== false
                || !is_int($item['count'] ?? null) || $item['count'] < 1
            ) {
                continue;
            }
            $eligible[$key] = ['plugin' => $plugin, 'base_id' => $base, 'name' => $item['name'], 'count' => $item['count']];
        }

        return $eligible;
    }

    /**
     * Accepts loot requests from one encounter's winners and defeated inventories.
     *
     * Recipients are only participants on the winning side whose own fact opts
     * in. Sources are the other side, and only with a dead, incapacitated, or
     * surrendered outcome and a verified eligible stack. Counts for the same
     * source, recipient, and item add up, and the total per source stack cannot
     * exceed that stack. An actor, item, or encounter id from anywhere else
     * rejects the whole proposal. The result lists requested counts and does
     * not report that anything was taken.
     *
     * @param array<string, mixed> $encounter
     * @param array<string, mixed> $proposal
     * @return array{
     *     encounter_id: string,
     *     requests: list<array{
     *         source_character_id: int,
     *         source_refid: string,
     *         recipient_character_id: int,
     *         recipient_refid: string,
     *         itemid: string,
     *         name: string,
     *         count: int
     *     }>
     * }|null
     */
    public static function normalizeLoot(array $encounter, array $proposal): ?array
    {
        $encounterId = self::encounterId($encounter['id'] ?? null);
        if ($encounterId === null || $encounterId !== self::encounterId($proposal['encounter_id'] ?? null)) {
            return null;
        }
        if (!is_string($encounter['winning_side'] ?? null) || !is_array($encounter['participants'] ?? null) || !is_array($proposal['transfers'] ?? null)) {
            return null;
        }
        $winningSide = strtolower(trim($encounter['winning_side']));
        if (!in_array($winningSide, self::SIDES, true)) {
            return null;
        }
        $byRef = self::indexRoster($encounter['participants']);
        if ($byRef === null) {
            return null;
        }

        $winners = [];
        $sources = [];
        foreach ($byRef as $refid => $candidate) {
            if (!is_string($candidate['side'] ?? null) || !is_string($candidate['outcome'] ?? null)) {
                return null;
            }
            $side = strtolower(trim($candidate['side']));
            $outcome = strtolower(trim($candidate['outcome']));
            if (!in_array($side, self::SIDES, true) || !in_array($outcome, self::OUTCOMES, true)) {
                return null;
            }
            if ($side === $winningSide && self::donorTrue($candidate['allows_loot'] ?? false)) {
                $winners[$refid] = $candidate;
            }
            if ($side !== $winningSide && in_array($outcome, self::LOOT_SOURCE_OUTCOMES, true)) {
                $items = array_key_exists('observation', $candidate)
                    ? (is_array($candidate['observation']) ? self::eligibleObservedLoot($candidate['observation']) : null)
                    : self::eligibleLoot($candidate);
                if ($items !== null && $items !== []) {
                    $sources[$refid] = ['character_id' => $candidate['character_id'], 'items' => $items];
                }
            }
        }

        $requests = [];
        $reserved = [];
        foreach ($proposal['transfers'] as $transfer) {
            if (!is_array($transfer)) {
                return null;
            }
            $sourceRef = self::refid($transfer['source_refid'] ?? null);
            $recipientRef = self::refid($transfer['recipient_refid'] ?? null);
            $itemKey = $transfer['itemid'] ?? null;
            $itemId = is_string($itemKey) && str_contains($itemKey, ':') ? $itemKey : self::refid($itemKey);
            $count = $transfer['count'] ?? null;
            if (!isset($sources[$sourceRef], $winners[$recipientRef], $sources[$sourceRef]['items'][$itemId]) || !is_int($count) || $count <= 0 || $count > 999) {
                return null;
            }
            $sourceId = $sources[$sourceRef]['character_id'];
            $recipientId = $winners[$recipientRef]['character_id'];
            if ((array_key_exists('source_character_id', $transfer) && $transfer['source_character_id'] !== $sourceId)
                || (array_key_exists('recipient_character_id', $transfer) && $transfer['recipient_character_id'] !== $recipientId)) {
                return null;
            }
            $stackKey = $sourceRef . ':' . $itemId;
            $reserved[$stackKey] = ($reserved[$stackKey] ?? 0) + $count;
            if ($reserved[$stackKey] > $sources[$sourceRef]['items'][$itemId]['count']) {
                return null;
            }
            $requestKey = $sourceRef . ':' . $recipientRef . ':' . $itemId;
            if (isset($requests[$requestKey])) {
                $requests[$requestKey]['count'] += $count;
                if ($requests[$requestKey]['count'] > 999) {
                    return null;
                }
                continue;
            }
            $item = $sources[$sourceRef]['items'][$itemId];
            $requests[$requestKey] = [
                'source_character_id' => $sourceId,
                'source_refid' => $sourceRef,
                'recipient_character_id' => $recipientId,
                'recipient_refid' => $recipientRef,
                'itemid' => $itemId,
                'name' => $item['name'],
                'count' => $count,
            ];
        }

        if ($requests === [] || count($requests) > BglEncounterDAO::MAX_LOOT_LINES) {
            return null;
        }

        return ['encounter_id' => $encounterId, 'requests' => array_values($requests)];
    }

    /**
     * Indexes unique stable characters by canonical FormID.
     *
     * A repeated character id or FormID, or an entry that is not a stable
     * character, means the roster cannot be trusted and the caller must reject.
     *
     * @param list<array<string, mixed>> $roster
     * @return array<string, array<string, mixed>>|null
     */
    private static function indexRoster(array $roster): ?array
    {
        $byRef = [];
        $seenCharacters = [];
        foreach ($roster as $candidate) {
            if (!is_array($candidate) || !is_int($candidate['character_id'] ?? null) || $candidate['character_id'] <= 0) {
                return null;
            }
            $refid = self::refid(is_string($candidate['refid'] ?? null) ? $candidate['refid'] : null);
            $characterId = $candidate['character_id'];
            if ($refid === '' || isset($byRef[$refid]) || isset($seenCharacters[$characterId])) {
                return null;
            }
            $seenCharacters[$characterId] = true;
            $byRef[$refid] = $candidate;
        }

        return $byRef;
    }

    /**
     * Tells whether this victim's own facts forbid a lethal outcome.
     *
     * @param array<string, mixed> $candidate
     */
    private static function lethalDenied(array $candidate): bool
    {
        if (!self::donorTrue($candidate['allows_lethal'] ?? false)) {
            return true;
        }
        $stats = $candidate['stats'] ?? null;

        return !is_array($stats)
            || !self::donorFalse($stats['is_essential'] ?? null)
            || !self::donorFalse($stats['is_protected'] ?? null);
    }

    /**
     * Accepts the donor's explicit true spellings and nothing softer.
     */
    private static function donorTrue(mixed $value): bool
    {
        return $value === true
            || $value === 1
            || $value === '1'
            || $value === 't'
            || $value === 'true'
            || $value === 'on';
    }

    /**
     * Accepts the donor's explicit false spellings. Absence is neither.
     */
    private static function donorFalse(mixed $value): bool
    {
        return $value === false
            || $value === 0
            || $value === '0'
            || $value === 'f'
            || $value === 'false'
            || $value === 'off';
    }

    /**
     * Requires a real keyword list whose entries do not name a quest item.
     */
    private static function keywordsAreNonquest(mixed $keywords): bool
    {
        if (!is_array($keywords)) {
            return false;
        }
        foreach ($keywords as $keyword) {
            if (!is_string($keyword) || str_contains(strtolower($keyword), 'quest')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the canonical FormID, or an empty string when it is not one.
     */
    private static function refid(mixed $value): string
    {
        return RuntimeId::tryParse($value)?->value ?? '';
    }

    /**
     * Returns a non-empty encounter id, or null when the value is not one.
     */
    private static function encounterId(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_string($value)) {
            return null;
        }
        $id = trim($value);

        return $id === '' ? null : $id;
    }
}
