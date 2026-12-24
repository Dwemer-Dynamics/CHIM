<?php

// Validates a bounded sample of loose objects observed near the answering NPC.
declare(strict_types=1);

namespace Chim\Managers\WorldManager;

use Chim\Managers\CharacterManager\FactionObservation;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class NearbyItemObservation {
    public const FIELD = 'nearby_items';
    public const CAPABILITY = 'nearby_item_rpc';
    public const METHOD = 'dialogue.nearby_items.get';
    private const MAX_ITEMS = 12;
    private const MAX_DISTANCE = 600.0;
    private const MAX_NAME_BYTES = 384;
    private const MAX_JSON_BYTES = 16384;
    private const TYPES = ['WEAP', 'ARMO', 'AMMO', 'MISC', 'BOOK', 'ALCH', 'INGR', 'KEYM', 'SLGM', 'SCRL'];

    // Bind the original direct player line to its cell and an NPC in the captured audience.
    public static function origin(array $input): ?array {
        $origin = FactionObservation::origin($input);
        $cell = self::readId($input['location']['cell_rid'] ?? null);
        $present = $input['actors']['present'] ?? null;
        if ($origin === null || $cell === null || !is_array($present)) {
            return null;
        }
        foreach ($present as $actor) {
            if (is_array($actor) && self::readId($actor['rid'] ?? null)?->value === $origin['owner_rid']) {
                return $origin + ['cell_rid' => $cell->value];
            }
        }
        return null;
    }

    // Require the exact admitted request and its request-time capture stamps before projecting items.
    public static function validateReply(array $reply, array $binding): ?array {
        foreach ($binding as $field => $value) {
            if (($reply[$field] ?? null) !== $value) {
                return null;
            }
        }
        if (($reply['capture_gamets'] ?? null) !== $binding['gamets']
            || ($reply['capture_gametm'] ?? null) !== $binding['gametm']) {
            return null;
        }
        return self::validate($reply, $binding['owner_rid'], $binding['cell_rid']);
    }

    // The shared dialogue RPC checks the original turn and capture time. Check the item payload
    // separately against the already admitted NPC and original cell before using any of its rows.
    public static function validate(mixed $value, string $expectedOwner, string $expectedCell): ?array {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !is_bool($value['partial'] ?? null)
            || !is_array($value['items'] ?? null) || !array_is_list($value['items']) || count($value['items']) > self::MAX_ITEMS
            || strlen(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > self::MAX_JSON_BYTES) {
            throw new InvalidArgumentException('Invalid nearby_items snapshot.');
        }
        $owner = self::readId($value['owner_rid'] ?? null);
        $cell = self::readId($value['cell_rid'] ?? null);
        if ($owner === null || $owner->isPlayer() || $cell === null) {
            throw new InvalidArgumentException('Invalid nearby_items observer or cell.');
        }
        if ($owner->value !== $expectedOwner || $cell->value !== $expectedCell) {
            return null;
        }

        $items = [];
        $lookedAt = null;
        foreach ($value['items'] as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException('Invalid nearby_items entry.');
            }
            $ref = self::readId($item['rid'] ?? null);
            $base = self::readId($item['base_rid'] ?? null);
            $plugin = CrosshairDescription::canonicalPlugin($item['base_plugin'] ?? null);
            $name = $item['name'] ?? null;
            $type = $item['form_type'] ?? null;
            $distance = $item['distance'] ?? null;
            // Optional flags from newer plugins; an older plugin leaves them out and they read as false.
            $stealing = $item['stealing'] ?? false;
            $lookingAt = $item['looking_at'] ?? false;
            if ($ref === null || $ref->isPlayer() || $ref->value === $owner->value || $ref->value === $cell->value
                || $base === null || $base->isRuntime() || $base->value === $ref->value || $plugin === null
                || !is_string($name) || strlen($name) > self::MAX_NAME_BYTES || trim($name) === ''
                || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0
                || !in_array($type, self::TYPES, true)
                || (!is_int($distance) && !is_float($distance)) || !is_finite((float) $distance)
                || $distance < 0 || $distance > self::MAX_DISTANCE
                || !is_bool($stealing) || !is_bool($lookingAt)) {
                throw new InvalidArgumentException('Invalid nearby_items entry.');
            }
            // The player has one crosshair target, so at most one placed reference can carry it.
            if ($lookingAt && $lookedAt !== null && $lookedAt !== $ref->value) {
                throw new InvalidArgumentException('Invalid nearby_items crosshair entry.');
            }
            if (isset($items[$ref->value])) {
                continue;
            }
            $items[$ref->value] = ['rid' => $ref->value, 'base_rid' => $base->value, 'base_plugin' => $plugin,
                'name' => trim($name), 'form_type' => $type, 'distance' => (float) $distance]
                + ($stealing ? ['stealing' => true] : [])
                + ($lookingAt ? ['looking_at' => true] : []);
            if ($lookingAt) {
                $lookedAt = $ref->value;
            }
        }

        $items = array_values($items);
        usort($items, static fn (array $a, array $b): int =>
            ($a['distance'] <=> $b['distance']) ?: strcmp($a['rid'], $b['rid']));
        return ['owner_rid' => $owner->value, 'cell_rid' => $cell->value, 'partial' => $value['partial'], 'items' => $items];
    }

    // Bound ID parsing before passing untrusted text to the shared FormID reader.
    private static function readId(mixed $value): ?RuntimeId {
        $id = is_string($value) && strlen($value) <= 10 ? RuntimeId::tryParse($value) : null;
        return $id?->value === '00000000' ? null : $id;
    }
}
