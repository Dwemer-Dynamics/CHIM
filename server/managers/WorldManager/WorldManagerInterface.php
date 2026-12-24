<?php

/**
 * Describes what the ContextManager needs to know about the world around a dialogue.
 */
declare(strict_types=1);

namespace Chim\Managers\WorldManager;

interface WorldManagerInterface
{
    /**
     * Describes the world at a game moment.
     *
     * Always returns the keys location, hold, interior, weather, date, time,
     * period and items; a value that is not known is null (items: an empty list).
     * Each item has name, type, distance and description (null when not known).
     *
     * $observation holds what the game reported about the player's surroundings
     * for this request. The caller checks and freezes it before passing it in;
     * see the README for its shape. Without it, hold, interior and weather are null.
     *
     * @param array<string, mixed>|null $crosshairTarget The object the player is looking at, as sent by the game.
     * @param array{hold?: string|null, interior?: bool|null, weather?: string|null}|null $observation
     * @return array<string, mixed>
     */
    public function describe(int $gamets, ?string $locationName, ?array $crosshairTarget, ?array $observation = null, ?array $nearbyItems = null): array;
}
