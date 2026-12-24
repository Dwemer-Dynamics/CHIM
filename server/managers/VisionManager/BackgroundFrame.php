<?php

/**
 * Holds what the game says about one background frame, checked field by field before anything else reads it.
 *
 * Everything here comes from the game plugin and is not trusted: the ids are
 * only checked for their form, and the server resolves them to its own NPCs
 * and locations afterwards. No name is ever taken from the request.
 */
declare(strict_types=1);

namespace Chim\Managers\VisionManager;

use Chim\Core\Entities\System\VisionDescription;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class BackgroundFrame
{
    // The value of the mode field that marks a background frame; without it the request is a key-press observation.
    public const MODE = 'background';
    // The most NPCs in view a frame may list; more are refused, not cut.
    public const MAX_VISIBLE = 8;

    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Keeps already checked values; use fromFields() to create one.
     *
     * @param list<string> $visibleRids
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly string $sessionId,
        public readonly string $subjectKind,
        public readonly string $subjectRid,
        public readonly array $visibleRids,
        public readonly int $gamets,
        public readonly ?int $frameTm = null,
    ) {
    }

    /**
     * Checks the fields of a background request and returns them in canonical form.
     *
     * frame_tm, the game's time when the frame was taken, is optional: an
     * older game sends none, and its frame cannot be ordered against an
     * equipment change of its load.
     *
     * @param array<string, mixed> $fields playthrough, session, subject, subject_rid, visible_rids, gamets and frame_tm, as sent.
     * @throws InvalidArgumentException When a field is missing or malformed; the message names no sent value.
     */
    public static function fromFields(array $fields): self
    {
        $playthrough = $fields['playthrough'] ?? null;
        $session = $fields['session'] ?? null;
        if (!is_string($playthrough) || preg_match(self::UUID_PATTERN, $playthrough) !== 1
            || !is_string($session) || preg_match(self::UUID_PATTERN, $session) !== 1) {
            throw new InvalidArgumentException('A background frame needs its playthrough and session.');
        }
        $kind = $fields['subject'] ?? null;
        $subject = RuntimeId::tryParse($fields['subject_rid'] ?? null);
        if (!in_array($kind, VisionDescription::KINDS, true) || $subject === null || $subject->isPlayer()) {
            throw new InvalidArgumentException('A background frame needs a subject of npc or location and its runtime id.');
        }
        $gamets = $fields['gamets'] ?? null;
        if (!is_string($gamets) || preg_match('/\A[0-9]{1,18}\z/', $gamets) !== 1) {
            throw new InvalidArgumentException('A background frame needs its game time.');
        }

        $frameTm = $fields['frame_tm'] ?? null;
        if ($frameTm !== null && (!is_string($frameTm) || preg_match('/\A[0-9]{1,18}\z/', $frameTm) !== 1)) {
            throw new InvalidArgumentException('The time a background frame was taken must be a whole number.');
        }

        return new self(
            $playthrough,
            $session,
            $kind,
            $subject->value,
            self::visibleRids($fields['visible_rids'] ?? ''),
            (int) $gamets,
            $frameTm === null ? null : (int) $frameTm
        );
    }

    /**
     * Reads the comma-separated ids of the NPCs in view: each a runtime id, none twice, never the player.
     *
     * @return list<string>
     */
    private static function visibleRids(mixed $list): array
    {
        if (!is_string($list) || strlen($list) > 128) {
            throw new InvalidArgumentException('The NPCs in view must be a short list of runtime ids.');
        }
        $rids = [];
        foreach ($list === '' ? [] : explode(',', $list) as $entry) {
            $rid = RuntimeId::tryParse($entry);
            if ($rid === null || $rid->isPlayer() || in_array($rid->value, $rids, true) || count($rids) >= self::MAX_VISIBLE) {
                throw new InvalidArgumentException('The NPCs in view must be at most ' . self::MAX_VISIBLE . ' different runtime ids.');
            }
            $rids[] = $rid->value;
        }

        return $rids;
    }
}
