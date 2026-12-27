<?php

/**
 * Filtered by speech.transcript: the text speech-to-text heard, before it goes back to the game.
 *
 * The game then sends it like a typed line, so withText() can fix a name the speech model keeps getting wrong,
 * and drop() throws the recording away (the game gets an empty transcript). openMic tells an open mic recording
 * from push-to-talk; streaming tells a live stream from an uploaded recording. Private narrator speech never
 * reaches this filter.
 *
 * chim has already fixed misheard names it was sure of: heardText is what speech-to-text wrote before that, or null
 * when nothing changed. listenerName is the NPC the player spoke to, or null when the game did not say; knownNames
 * are the names chim matched against (the listener, the party, nearby NPCs and the player), empty when unknown.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class SpeechTranscriptPayload
{
    /**
     * @param list<string> $knownNames
     */
    public function __construct(
        public readonly string $text,
        public readonly bool $openMic,
        public readonly bool $streaming,
        public readonly bool $dropped = false,
        public readonly ?string $heardText = null,
        public readonly ?string $listenerName = null,
        public readonly array $knownNames = [],
    ) {
    }

    /**
     * Returns a copy with other text.
     *
     * @throws InvalidArgumentException When the text is empty; use drop() instead.
     */
    public function withText(string $text): self
    {
        if (trim($text) === '') {
            throw new InvalidArgumentException('The transcript cannot be empty; use drop() to throw it away.');
        }

        return new self($text, $this->openMic, $this->streaming, false, $this->heardText, $this->listenerName, $this->knownNames);
    }

    /**
     * Returns a copy that throws the recording away; later filters still see it, marked dropped.
     */
    public function drop(): self
    {
        return new self($this->text, $this->openMic, $this->streaming, true, $this->heardText, $this->listenerName, $this->knownNames);
    }
}
