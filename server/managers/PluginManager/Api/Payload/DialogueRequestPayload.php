<?php

/**
 * Filtered by dialogue.request.received: a checked player line from the DLL, before it is stored and answered.
 *
 * The result is checked again with the same rules, so a handler cannot make
 * the request invalid. See api/v1/dialogue/PLAN.md for the fields. skip()
 * drops the line: it is neither stored nor answered.
 * withListener() sends the line to another NPC who is present.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class DialogueRequestPayload
{
    /**
     * @param array<string, mixed> $input The dialogue.request object.
     * @param string|null $skipReason Set by skip(): the line is dropped.
     */
    public function __construct(public readonly array $input, public readonly ?string $skipReason = null)
    {
    }

    /**
     * Returns the player's words.
     */
    public function text(): string
    {
        return (string) ($this->input['dialogue']['text'] ?? '');
    }

    /**
     * Returns a copy with a changed request.
     *
     * @param array<string, mixed> $input
     */
    public function withInput(array $input): self
    {
        return new self($input, $this->skipReason);
    }

    /**
     * Returns a copy where the player said other words.
     */
    public function withText(string $text): self
    {
        $input = $this->input;
        $input['dialogue']['text'] = $text;

        return new self($input, $this->skipReason);
    }

    /**
     * Returns the actors the game listed as present for this line, as {rid, name}; the candidates of withListener().
     *
     * @return list<array{rid: string, name: string}>
     */
    public function presentActors(): array
    {
        $present = $this->input['actors']['present'] ?? null;
        $actors = [];
        foreach (is_array($present) ? $present : [] as $actor) {
            if (is_array($actor) && is_string($actor['rid'] ?? null) && $actor['rid'] !== '' && is_string($actor['name'] ?? null)
                && trim($actor['name']) !== '' && ($actor['is_creature'] ?? false) !== true) {
                $actors[] = ['rid' => strtoupper($actor['rid']), 'name' => trim($actor['name'])];
            }
        }

        return $actors;
    }

    /**
     * Returns a copy where the player's line goes to another NPC who is present: that NPC answers it.
     *
     * $rid is a rid of presentActors(). The routing names that NPC with reason "plugin". Data the game read for
     * the first NPC, such as its inventory, is dropped by core's checks after the filter, and actions the game
     * offered for that NPC are not offered.
     *
     * @throws InvalidArgumentException When $rid is not a present NPC.
     */
    public function withListener(string $rid): self
    {
        $rid = strtoupper(trim($rid));
        foreach ($this->presentActors() as $actor) {
            if ($actor['rid'] !== $rid) {
                continue;
            }
            $input = $this->input;
            $routing = is_array($input['routing'] ?? null) ? $input['routing'] : [];
            unset($routing['listener']);
            $routing['listener_rid'] = $rid;
            $routing['listener_name'] = $actor['name'];
            $routing['reason'] = 'plugin';
            $input['routing'] = $routing;

            return new self($input, $this->skipReason);
        }

        throw new InvalidArgumentException("{$rid} is not an NPC present for this line; use one of presentActors().");
    }

    /**
     * Returns a copy that drops the player's line before it is stored or answered; the game gets an "ignored" answer.
     *
     * $reason (lowercase words and underscores, up to 40 characters, else "skipped") is logged and sent to the game.
     * Later handlers still run and see skipReason; withInput() and withText() keep it.
     */
    public function skip(string $reason): self
    {
        $reason = preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $reason) === 1 ? $reason : 'skipped';

        return new self($this->input, $this->skipReason ?? $reason);
    }
}
