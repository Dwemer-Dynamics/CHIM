<?php

/**
 * Names the NPC profile fields an editor version may keep, and compares them.
 *
 * Identity, actor links, voice, profile assignment, settings, the
 * sentiment seeds, plugin state and
 * other metadata are not in this list. sentiments is never snapshotted
 * or restored.
 * Game-save copies in core_npc_history are a different record and are never
 * read or written here.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use InvalidArgumentException;
use JsonException;

final class NpcProfileRevision
{
    // Previous profiles kept for one NPC. Older revision ids are removed first.
    public const RETENTION = 30;

    // X-Chim-Request value required to restore a version from a page of this server.
    public const RESTORE_MARKER = 'npc-profile-restore';

    /**
     * Biography and profile text, then structured goals.
     *
     * The order is the order stored in every version. skills is retired and
     * custom lives outside core_npc, so neither is included.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'prompt_head',
        'core',
        'base',
        'npc_static_bio',
        'personality',
        'occupation',
        'appearance',
        'speechstyle',
        'oghma_knowledge_tags',
        'emote_moods',
        'tags',
        'public_summary',
        'public_appearance',
        'background_life_goals',
        'goals',
    ];

    /**
     * Returns the previous allowlisted profile when the edit changes one, or null when it does not.
     *
     * @param array<string, mixed> $before The NPC record before the edit.
     * @param array<string, mixed> $after The NPC record after the edit's values were checked.
     * @return array<string, mixed>|null
     */
    public static function changedPrevious(array $before, array $after): ?array
    {
        $previous = self::select($before);
        if (self::canonical($previous) === self::canonical(self::select($after))) {
            return null;
        }

        return $previous;
    }

    /**
     * Returns the lowercase SHA-256 of the canonical allowlisted values.
     *
     * Object keys are sorted and list order is kept, the same encoding a
     * version uses to decide that a profile changed. The result is 64 hex
     * characters. The sentiments column is not part of it.
     *
     * @param array<string, mixed> $record An NPC record or an allowlisted profile.
     */
    public static function hash(array $record): string
    {
        return hash('sha256', self::canonical(self::select($record)));
    }

    /**
     * Returns a stored profile when it has exactly the allowlisted fields, in storage order.
     *
     * Key order is not part of the check: a JSON store may return object keys in another order.
     *
     * @return array<string, mixed>
     */
    public static function checkedProfile(mixed $profile): array
    {
        if (!is_array($profile) || array_is_list($profile)) {
            throw new InvalidArgumentException('This profile version cannot be restored.');
        }
        $keys = array_keys($profile);
        $expected = self::COLUMNS;
        sort($keys);
        sort($expected);
        if ($keys !== $expected) {
            throw new InvalidArgumentException('This profile version cannot be restored.');
        }
        $ordered = [];
        foreach (self::COLUMNS as $column) {
            $ordered[$column] = $profile[$column];
        }

        return $ordered;
    }

    /**
     * Copies the allowlisted fields in storage order.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public static function select(array $record): array
    {
        $profile = [];
        foreach (self::COLUMNS as $column) {
            $profile[$column] = $record[$column] ?? null;
        }

        return $profile;
    }

    /**
     * Returns a stable encoding so key order inside a goal does not look like a change.
     */
    private static function canonical(mixed $value): string
    {
        try {
            return json_encode(self::normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('A profile field cannot be stored as JSON.', 0, $exception);
        }
    }

    /**
     * Sorts object keys and leaves list order as it is.
     */
    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(self::normalize(...), $value);
        }
        ksort($value);
        foreach ($value as $key => $item) {
            $value[$key] = self::normalize($item);
        }

        return $value;
    }
}
