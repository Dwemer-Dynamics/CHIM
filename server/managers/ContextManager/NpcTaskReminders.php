<?php

/**
 * Chooses the dialogue turns that may hear an NPC's open task reminders, and reads them while the turn is still current.
 *
 * Only the player's own ordinary typed or spoken line to one placed NPC
 * qualifies (admits()): a line to another NPC, a group or Rechat root, a
 * Rechat follow-up, an observation, a book or an action reading never does,
 * and neither does a runtime (FF) NPC, whose rid may name another actor
 * after a load. The caller writes the reminders after every plugin hook,
 * so no plugin or shared section sees them. The read (read()) holds the
 * active playthrough while the request's load session and pending line are
 * still current, so a stale load reads nothing. Nothing is written, no
 * model or game is called, and nothing marks a reminder done: only an
 * author's explicit completion does (NpcTaskDAO::complete()).
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ReferenceResolver\ActorReferenceResolver;
use Chim\Managers\ReferenceResolver\ReferenceField;
use Chim\Managers\ReferenceResolver\ReferenceResolution;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Throwable;

final class NpcTaskReminders
{
    // Request fields of a Rechat exchange, a group line included; any of them keeps the turn from hearing reminders.
    private const RECHAT_FIELDS = ['rechat_mode', 'rechat_child_mode', 'rechat_audience', 'rechat_root'];

    /**
     * Tells whether this turn is the player's ordinary line to the placed NPC it routes to, the only turn that hears its reminders.
     *
     * $plainPlayerLine is the caller's own view of the turn: the player's
     * line, with no Rechat follow-up, observation, book, book summary or
     * action reading. The speaker must be the player, by the resolution and by
     * the request; the listener must be the request's routing listener,
     * resolved to a registered NPC through a plugin reference, never a runtime
     * (FF) rid or the player. Names and any character_id the request carries
     * are never read. A malformed reference field admits nothing.
     *
     * @param array<string, mixed> $input The accepted request.
     */
    public static function admits(array $input, ReferenceResolution $speaker, ?ReferenceResolution $listener, bool $plainPlayerLine): bool
    {
        if (!$plainPlayerLine || $listener === null || !$listener->isResolved() || $listener->formId === null
            || !is_int($listener->stableId) || $speaker->rid !== RuntimeId::PLAYER) {
            return false;
        }
        $rid = RuntimeId::tryParse($listener->rid);
        if ($rid === null || $rid->isPlayer() || $rid->isRuntime()) {
            return false;
        }
        foreach (self::RECHAT_FIELDS as $field) {
            if (array_key_exists($field, $input)) {
                return false;
            }
        }
        if (!is_array($input['dialogue'] ?? null) || !is_array($input['routing'] ?? null)
            || !in_array($input['dialogue']['input_mode'] ?? null, ['standard', 'voice'], true)) {
            return false;
        }
        try {
            return ReferenceField::readRid($input['dialogue'], 'speaker', 'speaker_rid', ActorReferenceResolver::REFERENCE_TYPE) === RuntimeId::PLAYER
                && ReferenceField::readRid($input['routing'], 'listener', 'listener_rid', ActorReferenceResolver::REFERENCE_TYPE) === $listener->rid;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Returns the NPC's open reminders while this playthrough is the active one, its load is $sessionId and $stillCurrent() holds; else [].
     *
     * One short transaction: the active playthrough row is held shared, so a
     * save, load or switch waits for the read instead of changing what it
     * belongs to. $stillCurrent runs under that lock and must only read; the
     * dialogue route checks there that the line is still pending and that the
     * listener's rid still resolves to $characterId. Any failure reads nothing,
     * so ordinary dialogue goes on without reminders.
     *
     * @param callable(): bool $stillCurrent
     * @return list<string> See NpcTaskDAO::remindersForPrompt().
     */
    public static function read(string $playthroughId, mixed $sessionId, int $characterId, callable $stillCurrent): array
    {
        if (!is_string($sessionId) || $sessionId === '') {
            return [];
        }
        try {
            $outcome = Playthrough::withActivePlaythrough($playthroughId, static fn (): array =>
                Playthrough::companionCommentSessionMatches($playthroughId, $sessionId) && $stillCurrent() === true
                    ? NpcTaskDAO::remindersForPrompt($playthroughId, $characterId)
                    : []);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('NpcTaskReminders', 'Reading NPC task reminders', $exception);
            return [];
        }

        return $outcome['result'] ?? [];
    }
}
