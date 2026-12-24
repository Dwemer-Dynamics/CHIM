<?php

/**
 * Checks a small sample of the items the NPC the player addresses has equipped, and words it for that NPC's prompt.
 *
 * The game may send the sample as dialogue_target_equipment with the player's
 * original direct line, for the NPC the line is routed to (routing.listener_rid)
 * and nobody else. It is bound to that exact turn the same way as the nearby
 * equipped items (NearbyEquippedItems): the same listener, session, chain and
 * game time. A sample that does not fit that turn, or whose shape is wrong, is
 * dropped as a whole; the line goes on without it. A single bad item is only
 * left out, by the same rules, bounds, wording and item blacklist as the
 * nearby sample.
 *
 * The sample names items only. It carries no slot and no body coverage, so the
 * prompt never says where an item is worn, and never says what the NPC is or
 * is not wearing elsewhere. A sample with no usable item gives no section.
 *
 * Nothing is stored. The nearby actors section and its exclusions, the
 * listener inventory, the actor roster and the action choices are unchanged.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\CharacterManager\SkillObservation;
use Chim\Managers\PromptManager\PromptContextSelection;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class DialogueTargetEquipment {
    public const FIELD = 'dialogue_target_equipment';
    // The excluded prompt sections key that leaves the section out; nearby_actors and its keys do not.
    public const SECTION = 'dialogue_target.equipment';
    private const TAG = 'target_equipment';
    private const FIELDS = ['owner_rid', 'session_id', 'chain_id', 'gamets', 'gametm', 'items'];
    private const TURN_FIELDS = ['session_id', 'chain_id', 'gamets', 'gametm'];
    private const MAX_TURN_ID_BYTES = 128;

    /**
     * Binds the original direct player line: the NPC it is routed to and its turn stamps.
     *
     * The same checks as NearbyEquippedItems::binding() without the other present
     * actors, so a change to the people around never drops the addressed NPC's own items.
     *
     * @return array<string, mixed>|null
     */
    public static function binding(array $input): ?array {
        $binding = SkillObservation::binding($input);
        if (($input['type'] ?? null) !== 'dialogue.request' || $binding === null
            || ($input['dialogue']['speaker_rid'] ?? null) !== RuntimeId::PLAYER
            || ($input['routing']['listener_rid'] ?? null) !== $binding['owner_rid']) {
            return null;
        }
        return $binding;
    }

    /**
     * Returns the checked sample of the original direct line, or null so the line goes on without it.
     *
     * $sample is the value as the request decoded it, objects preferred (see
     * NearbyEquippedItems::validate()); an explicit null is rejected. The owner must
     * be exactly the line's listener, and the stamps exactly the line's.
     *
     * @return array{binding: array<string, mixed>, owner_rid: string, items: list<array<string, mixed>>}|null
     */
    public static function validate(array $original, mixed $sample): ?array {
        $binding = self::binding($original);
        $envelope = NearbyEquippedItems::record($sample, self::FIELDS);
        if ($binding === null || $envelope === null || !NearbyEquippedItems::fitsJsonBound($sample)
            || $envelope['owner_rid'] !== $binding['owner_rid']
            || !is_string($envelope['session_id']) || $envelope['session_id'] === '' || strlen($envelope['session_id']) > self::MAX_TURN_ID_BYTES
            || !is_string($envelope['chain_id']) || $envelope['chain_id'] === '' || strlen($envelope['chain_id']) > self::MAX_TURN_ID_BYTES
            || !is_int($envelope['gamets']) || !is_int($envelope['gametm'])
            || !is_array($envelope['items']) || !array_is_list($envelope['items'])
            || count($envelope['items']) > NearbyEquippedItems::MAX_ITEMS) {
            return null;
        }
        foreach (self::TURN_FIELDS as $field) {
            if ($envelope[$field] !== $binding[$field]) {
                return null;
            }
        }
        // No usable item says nothing about what the NPC has equipped.
        $items = NearbyEquippedItems::items($envelope['items']);
        return $items === [] ? null : ['binding' => $binding, 'owner_rid' => $binding['owner_rid'], 'items' => $items];
    }

    /**
     * Words the items as one escaped line, without hidden item names, or '' when none is left.
     *
     * The nearby sample's wording is reused: names only, in the game's order, within its length bound.
     *
     * @param array{owner_rid: string, items: list<array<string, mixed>>} $equipment A result of validate().
     */
    public static function project(array $equipment, PromptContextSelection $selection): string {
        $lines = NearbyEquippedItems::project(['targets' => [$equipment['owner_rid'] => $equipment['items']]], $selection);
        return $lines[$equipment['owner_rid']] ?? '';
    }

    /**
     * Tells whether the rendered system message already lists every shown item of the sample as equipped, in the
     * NPC's inventory section, so the target_equipment section would only repeat it.
     *
     * @param array{owner_rid: string, items: list<array<string, mixed>>} $equipment A result of validate().
     */
    public static function repeatsInventory(array $equipment, string $system, PromptContextSelection $selection): bool {
        $names = array_filter(array_column($equipment['items'], 'name'), static fn (string $name): bool => !$selection->hidesItem($name));
        if ($names === []) {
            return false;
        }
        $text = str_replace(['&apos;', '&quot;', '&#039;'], ["'", '"', "'"], $system);
        foreach ($names as $name) {
            if (preg_match('/^- ' . preg_quote(htmlspecialchars($name, ENT_NOQUOTES | ENT_HTML5, 'UTF-8'), '/') . '(?: x\d+)?(?: \((?:book|note)\))? \(equipped\)$/m', $text) !== 1) {
                return false;
            }
        }
        return true;
    }

    /**
     * Returns the private target_equipment section for the answering NPC, from project()'s escaped line.
     */
    public static function render(string $line, bool $markdown): string {
        return PromptManager::formatSection(self::TAG, '<' . self::TAG . ">\n"
            . "A sample, not a full list or where each is worn.\n"
            . $line . "\n</" . self::TAG . '>', $markdown);
    }
}
