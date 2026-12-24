<?php

/**
 * Filtered by dialogue.unprompted.decide: a line core is about to speak without the player asking.
 *
 * kind says which: idle (a bored line), rechat (the next NPC of a Rechat
 * exchange), narration (a narrator welcome, random or bored line), core_comment
 * (a companion, event or quest comment), director (an automatic Director
 * moment), bgl (a Background Life conversation), combat_bark or greeting.
 * candidates are the NPCs core may still pick from, and speakerCharacterId is
 * core's pick when it already has one. NPCs muted or busy through an override
 * are already left out.
 *
 * A handler may narrow the candidates or skip the line. To speak in its place,
 * skip it and call game()->startTurn() with the length you want. The filter
 * runs while the game waits, so it must be quick.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class UnpromptedDecisionPayload
{
    public const KINDS = ['idle', 'rechat', 'narration', 'core_comment', 'director', 'bgl', 'combat_bark', 'greeting'];

    /**
     * @param string $kind One of KINDS.
     * @param list<array{characterId: int, name: string}> $candidates The NPCs core may pick from.
     * @param int|null $speakerCharacterId Core's pick, or null when core has not picked yet or a narrator speaks.
     * @param string|null $skipReason Set by skip(): no line is spoken.
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $playthroughId,
        public readonly int $gamets,
        public readonly array $candidates = [],
        public readonly ?int $speakerCharacterId = null,
        public readonly ?string $skipReason = null,
    ) {
    }

    /**
     * Returns a copy that speaks no line; $reason, lowercase snake_case of at most 40 characters, is logged.
     *
     * @throws InvalidArgumentException When the reason is not lowercase snake_case.
     */
    public function skip(string $reason): self
    {
        if (preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $reason) !== 1) {
            throw new InvalidArgumentException('A skip reason is lowercase snake_case of at most 40 characters, such as "quiet_scene".');
        }

        return new self($this->kind, $this->playthroughId, $this->gamets, $this->candidates, $this->speakerCharacterId, $reason);
    }

    /**
     * Returns a copy whose candidates keep only the listed character ids; ids that were not candidates are ignored.
     *
     * When core's pick is left out, the speaker is cleared, so core picks again from the rest or stays quiet.
     *
     * @param list<int> $characterIds
     */
    public function withCandidates(array $characterIds): self
    {
        $kept = array_values(array_filter(
            $this->candidates,
            static fn (array $candidate): bool => in_array($candidate['characterId'], $characterIds, true)
        ));
        $speaker = $this->speakerCharacterId !== null && in_array($this->speakerCharacterId, $characterIds, true)
            ? $this->speakerCharacterId : null;

        return new self($this->kind, $this->playthroughId, $this->gamets, $kept, $speaker, $this->skipReason);
    }
}
