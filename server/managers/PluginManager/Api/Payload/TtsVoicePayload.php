<?php

/**
 * Filtered by tts.voice: the voice an NPC's reply is about to be spoken with.
 *
 * It runs once per reply, before the voice cache key is made, so a filter must give the same voice every time for
 * the same NPC and input (for example from a setting or the NPC's own data, never at random). voiceId is the NPC's
 * saved or fallback voice; "" means the connector's default. withVoiceId() names a voice the NPC's connector knows;
 * it replaces the fallback chain for this reply. The same voice is used for the reply's filler clips.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class TtsVoicePayload
{
    private const MAX_VOICE_ID_LENGTH = 200;

    /**
     * @param int|null $characterId The NPC that answers, when it is registered.
     * @param bool $changed True once a filter chose the voice.
     */
    public function __construct(
        public readonly ?int $characterId,
        public readonly string $voiceId,
        public readonly bool $changed = false,
    ) {
    }

    /**
     * Returns a copy that speaks the reply with another voice of the NPC's connector.
     *
     * @throws InvalidArgumentException When the voice id is empty or longer than 200 characters.
     */
    public function withVoiceId(string $voiceId): self
    {
        $voiceId = trim($voiceId);
        if ($voiceId === '' || mb_strlen($voiceId) > self::MAX_VOICE_ID_LENGTH) {
            throw new InvalidArgumentException('A voice id is 1 to ' . self::MAX_VOICE_ID_LENGTH . ' characters.');
        }

        return new self($this->characterId, $voiceId, true);
    }
}
