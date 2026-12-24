<?php

/**
 * Describes the Skyrim knowledge an NPC has that belongs in a dialogue prompt.
 */
declare(strict_types=1);

namespace Chim\Managers\OghmaManager;

interface OghmaManagerInterface
{
    /**
     * Returns the knowledge articles an NPC knows, each as {topic, source, access, content}.
     *
     * The place and the player's line only choose which topics are looked
     * at; the knowledge tags decide what the NPC may know, after any
     * "who knows this" condition an authored entry carries.
     *
     * @param string|null $knowledgeTags The NPC's oghma_knowledge_tags, as stored on the server.
     * @param string|null $playerText The player's line, when the request has one.
     * @param bool $routeEligible Whether the line is the player's own current line with nothing private or special in
     *     the turn. A model is asked only when this is true, built-in matching names no topic, the line is an explicit
     *     lore question and a routing connector is assigned; false never asks a model.
     * @param string|null $holdName The hold of the current place as the caller already knows it (the game's, else the
     *     location catalog's); only a forced location admission uses it, never to guess a hold.
     * @param int|null $gamets The request's game time; it words how long ago each dynamic Oghma append happened.
     * @return array<int, array<string, mixed>>
     */
    public function knowledgeFor(int $characterId, ?string $knowledgeTags, ?string $locationName, ?string $playerText = null, bool $routeEligible = false, ?string $holdName = null, ?string $requestId = null, ?int $gamets = null): array;
}
