<?php

/**
 * Holds what the game reports about one confirmed change of an NPC's worn equipment, checked field by field.
 *
 * The game sends it only for a follower whose worn difference in one item
 * exchange its own receipts proved, after the exchange's equipment fact was
 * queued. Everything here comes from the game plugin and is not trusted: the
 * ids are only checked for their form, and the server resolves the NPC and
 * checks the load afterwards.
 */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class EquipmentChange
{
    // The body's type field.
    public const TYPE = 'vision.equipment';

    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // The keys a body has; any other key is refused, so nothing more is ever taken from the game.
    private const KEYS = ['type', 'playthrough_id', 'session_id', 'subject_rid', 'observed_tm'];

    /**
     * Keeps already checked values; use fromArray() to create one.
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly string $sessionId,
        public readonly string $subjectRid,
        public readonly int $observedTm,
    ) {
    }

    /**
     * Checks a decoded request body and returns its values in canonical form.
     *
     * observed_tm is the game's time when the exchange closed, on the same
     * clock as a background frame's frame_tm, so the two can be ordered
     * within one load.
     *
     * @throws InvalidArgumentException When the body is not exactly a well-formed report; the message names no sent value.
     */
    public static function fromArray(mixed $body): self
    {
        if (!is_array($body) || array_is_list($body) || array_diff(array_keys($body), self::KEYS) !== [] || ($body['type'] ?? null) !== self::TYPE) {
            throw new InvalidArgumentException('An equipment report needs exactly type, playthrough_id, session_id, subject_rid and observed_tm.');
        }
        $playthrough = $body['playthrough_id'] ?? null;
        $session = $body['session_id'] ?? null;
        if (!is_string($playthrough) || preg_match(self::UUID_PATTERN, $playthrough) !== 1
            || !is_string($session) || preg_match(self::UUID_PATTERN, $session) !== 1) {
            throw new InvalidArgumentException('An equipment report needs its playthrough and session.');
        }
        $subject = RuntimeId::tryParse($body['subject_rid'] ?? null);
        if ($subject === null || $subject->isPlayer()) {
            throw new InvalidArgumentException('An equipment report needs the runtime id of an NPC.');
        }
        $observedTm = $body['observed_tm'] ?? null;
        if (!is_int($observedTm) || $observedTm < 0) {
            throw new InvalidArgumentException('An equipment report needs the time it was observed as a whole number.');
        }

        return new self($playthrough, $session, $subject->value, $observedTm);
    }
}
