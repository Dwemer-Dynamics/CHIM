<?php

/**
 * Validates the item transfer or equipment change carried by an npc.action event, and maps it to its detail row.
 *
 * The fact is an ordinary npc.action context event whose payload.action is
 * items_transferred or equipment_changed; core_context_event stays the
 * canonical record and core_physical_observation keeps one detail row per
 * event. The wire is described in WIRE-CONTRACT.md. A malformed fact is
 * refused before anything is stored, so the narrative text written from it
 * never states more than the game sent.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class PhysicalFact
{
    public const ITEMS_TRANSFERRED = 'items_transferred';
    public const EQUIPMENT_CHANGED = 'equipment_changed';
    // Items moved from the actor to the target, or from the target to the actor.
    public const GIVE = 'give';
    public const TAKE = 'take';
    // The base form of gold coins, as a canonical runtime ID.
    public const GOLD_FORM_ID = '0000000F';

    // The detail row's kind for each action.
    private const KINDS = [self::ITEMS_TRANSFERRED => 'item_transfer', self::EQUIPMENT_CHANGED => 'equip_change'];
    private const ACTOR = 'actor';
    private const TARGET = 'target';
    private const MAX_ITEMS = 32;
    private const MAX_NAME_LENGTH = 128;
    private const MAX_COUNT = 1000000;

    /**
     * Keeps already validated values; use fromInput() to create one.
     *
     * @param array<int, array{name: string, count?: int, equipped?: bool, form_id?: string}> $items
     */
    private function __construct(
        public readonly string $action,
        public readonly ?string $direction,
        public readonly array $items,
        public readonly ?string $playerRole,
        public readonly bool $trade = false,
    ) {
    }

    /**
     * Returns the fact an event carries, null when it carries none, or refuses a malformed one.
     *
     * @throws InvalidArgumentException When the payload or the roles do not describe a valid fact.
     */
    public static function fromInput(ContextEventInput $input): ?self
    {
        $action = $input->payload['action'] ?? null;
        if (!self::isFact($input->typeName, $input->payload)) {
            return null;
        }
        $transfer = $action === self::ITEMS_TRANSFERRED;

        $actor = self::onlyRole($input, self::ACTOR, true);
        $target = self::onlyRole($input, self::TARGET, $transfer);
        if (!$transfer && $target !== null) {
            throw new InvalidArgumentException('An equipment change has no target; characters who see it have the witness role.');
        }
        if ($target !== null && self::sameReference($actor, $target)) {
            throw new InvalidArgumentException('The actor and the target of a physical fact must be different characters.');
        }
        $direction = $input->payload['direction'] ?? null;
        if ($transfer && $direction !== self::GIVE && $direction !== self::TAKE) {
            throw new InvalidArgumentException('payload.direction must be give or take.');
        }

        $trade = $input->payload['trade'] ?? false;
        if (!is_bool($trade)) {
            throw new InvalidArgumentException('payload.trade must be true or false.');
        }
        if ($trade && !$transfer) {
            throw new InvalidArgumentException('Only an item transfer can be a trade.');
        }

        $items = $input->payload['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('payload.items must be a list of 1 to ' . self::MAX_ITEMS . ' items.');
        }
        $playerRole = self::isPlayer($actor) ? self::ACTOR : ($target !== null && self::isPlayer($target) ? self::TARGET : null);

        return new self(
            $action,
            $transfer ? $direction : null,
            array_map(static fn (mixed $item, int $index): array => self::item($item, $index, $transfer), $items, array_keys($items)),
            $playerRole,
            $trade
        );
    }

    /**
     * Tells whether a stored or incoming event is an item transfer or equipment change.
     *
     * @param array<string, mixed> $payload
     */
    public static function isFact(string $eventType, array $payload): bool
    {
        $action = $payload['action'] ?? null;

        return $eventType === ContextEventType::NpcAction->value && is_string($action) && isset(self::KINDS[$action]);
    }

    /**
     * Returns the detail row's kind: item_transfer or equip_change.
     */
    public function kind(): string
    {
        return self::KINDS[$this->action];
    }

    /**
     * Returns the payload of the detail row: action, direction (transfers only), trade (trades only), items and player_role.
     *
     * @return array<string, mixed>
     */
    public function detailPayload(): array
    {
        $payload = ['action' => $this->action];
        if ($this->direction !== null) {
            $payload['direction'] = $this->direction;
        }
        if ($this->trade) {
            $payload['trade'] = true;
        }

        return $payload + ['items' => $this->items, 'player_role' => $this->playerRole];
    }

    /**
     * Tells whether every item of the fact is gold, by its form_id.
     */
    public function onlyGold(): bool
    {
        foreach ($this->items as $item) {
            if (($item['form_id'] ?? null) !== self::GOLD_FORM_ID) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns [character_id, other_character_id] of the detail row, chosen by role from the stored characters.
     *
     * With the player as one side, character_id is the NPC on the other side
     * and other_character_id is NULL. Otherwise character_id is the actor and
     * other_character_id the target. A side whose rid is still unresolved is
     * NULL; the choice follows the roles, never the order references resolve in.
     *
     * @param array<int, array<string, mixed>> $characters
     * @return array{0: int|null, 1: int|null}
     */
    public static function subjectsOf(array $characters): array
    {
        $ids = [self::ACTOR => null, self::TARGET => null];
        $player = null;
        foreach ($characters as $entry) {
            $role = $entry['role'] ?? null;
            if (!array_key_exists($role, $ids)) {
                continue;
            }
            if (isset($entry['player'])) {
                $player = $role;
            } elseif (is_int($entry['character_id'] ?? null)) {
                $ids[$role] ??= $entry['character_id'];
            }
        }

        return match ($player) {
            self::ACTOR => [$ids[self::TARGET], null],
            self::TARGET => [$ids[self::ACTOR], null],
            default => [$ids[self::ACTOR], $ids[self::TARGET]],
        };
    }

    /**
     * Returns the one character with a role, or refuses the fact when it has more, or none and the role is required.
     *
     * @return array{rid: string|null, character_id: int|null, role?: string}|null
     */
    private static function onlyRole(ContextEventInput $input, string $role, bool $required): ?array
    {
        $found = array_values(array_filter($input->characters, static fn (array $character): bool => $character['role'] === $role));
        if (count($found) > 1 || ($required && $found === [])) {
            throw new InvalidArgumentException("A physical fact needs exactly one character with the {$role} role.");
        }

        return $found[0] ?? null;
    }

    /**
     * Tells whether two references name the same rid or character_id.
     *
     * @param array{rid: string|null, character_id: int|null} $a
     * @param array{rid: string|null, character_id: int|null} $b
     */
    private static function sameReference(array $a, array $b): bool
    {
        return ($a['rid'] !== null && $a['rid'] === $b['rid']) || ($a['character_id'] !== null && $a['character_id'] === $b['character_id']);
    }

    /**
     * Tells whether a reference is the player.
     *
     * @param array{rid: string|null} $reference
     */
    private static function isPlayer(array $reference): bool
    {
        return $reference['rid'] === RuntimeId::PLAYER;
    }

    /**
     * Validates one item: a name, a count for transfers, equipped for equipment changes, and an optional form_id.
     *
     * Other fields of the item stay in the event payload but not in the detail row.
     *
     * @return array{name: string, count?: int, equipped?: bool, form_id?: string}
     */
    private static function item(mixed $item, int $index, bool $transfer): array
    {
        $field = "payload.items[{$index}]";
        if (!is_array($item) || array_is_list($item)) {
            throw new InvalidArgumentException("{$field} must be an object.");
        }
        $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
            throw new InvalidArgumentException("{$field}.name must be text of 1 to " . self::MAX_NAME_LENGTH . ' characters.');
        }
        $normalized = ['name' => $name];

        if ($transfer) {
            $count = $item['count'] ?? null;
            if (!is_int($count) || $count < 1 || $count > self::MAX_COUNT) {
                throw new InvalidArgumentException("{$field}.count must be an integer from 1 to " . self::MAX_COUNT . '.');
            }
            $normalized['count'] = $count;
        } else {
            if (!is_bool($item['equipped'] ?? null)) {
                throw new InvalidArgumentException("{$field}.equipped must be true or false.");
            }
            $normalized['equipped'] = $item['equipped'];
        }

        if (array_key_exists('form_id', $item)) {
            $formId = RuntimeId::tryParse($item['form_id']);
            if ($formId === null) {
                throw new InvalidArgumentException("{$field}.form_id must be a hexadecimal FormID.");
            }
            $normalized['form_id'] = $formId->value;
        }

        return $normalized;
    }
}
