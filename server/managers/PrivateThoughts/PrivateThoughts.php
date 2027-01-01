<?php

/**
 * Checks, attaches and reads an NPC's private thought: an unspoken reflection kept with one of its own replies.
 *
 * The model writes the thought in the optional internal_thought field of its
 * JSON reply. It is kept only from a complete reply the provider ended with
 * "stop", only when it is clean text of at most MAX_LENGTH characters and the
 * reply's character is the owner. It is attached once to the owner's dialogue
 * line of the same playthrough and request, and shown again only to that NPC,
 * for lines its rendered history already shows and the game confirmed with
 * reason played: the line started, or was shown without audio, which is not
 * proof it played to its end. The local viewer reads one line of one playthrough.
 * Storage and its rules are in PrivateThoughtDAO.
 *
 * The feature is off unless ConfigManager resolves SETTING to JSON true for
 * that NPC (ownerName()): the NPC's own value, then its assigned named
 * profile, then Global. A missing NPC, a failed read or any other value stays
 * off. Which request may still write is decided by the caller before it uses
 * this class. Failures never fail the dialogue: an attach that cannot be
 * stored is logged, and a prompt read or switch read that fails returns no thoughts.
 */
declare(strict_types=1);

namespace Chim\Managers\PrivateThoughts;

use Chim\Core\DbManager\Dao\PrivateThoughtDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Lib\Logger;
use Chim\Managers\ConfigManager\ConfigManager;
use JsonException;
use Throwable;

final class PrivateThoughts
{
    // ConfigManager::DIALOGUE_PRIVATE_THOUGHTS_ENABLED. ownerName() uses that resolver and stays off when it does not.
    public const SETTING = 'dialogue.private_thoughts.enabled';

    // The optional reply field the model writes the thought in.
    public const FIELD = 'internal_thought';

    // The longest thought kept, in characters.
    public const MAX_LENGTH = 600;

    // What the model is told about the field (the donor's default private_npc_thoughts prompt).
    public const INSTRUCTIONS = 'Write message first. After all dialogue and action fields, write internal_thought: one or two '
        . 'brief sentences in your own character voice, at most 600 characters. Reflect on an observation, motive or decision '
        . 'grounded in your available knowledge. Keep uncertainty explicit; do not invent facts or speak to another person. '
        . 'Use an empty string when no useful reflection arises. Never put private thoughts or thought tags in message.';

    // The reply field and its description, in the shape the dialogue parser's extra fields take.
    public const RESPONSE_FIELDS = [self::FIELD => self::INSTRUCTIONS];

    // The most thoughts one prompt shows again, and the most rendered event IDs one read looks at.
    public const MAX_PROMPT_THOUGHTS = 4;
    public const MAX_READ_IDS = 64;
    // The most event IDs one batch viewer read accepts at once.
    public const MAX_VIEWER_BATCH = 100;

    private const LOG = 'PrivateThoughts';

    /**
     * Returns the NPC's canonical name when private thoughts resolve to on, else null.
     *
     * The decision is ConfigManager::isOn() for SETTING, the same order as explain():
     * the NPC, then its assigned named profile, then Global. An unknown NPC, a blank
     * name or a failed read stays off and does not use a later level.
     */
    public static function ownerName(int $characterId): ?string
    {
        if ($characterId < 1) {
            return null;
        }
        try {
            if (!(new ConfigManager())->isOn(self::SETTING, $characterId)) {
                return null;
            }
            $name = trim((string) (Npc::findByCharacterId($characterId)?->getCanonicalName() ?? ''));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG, 'Private thought setting not read (' . $exception::class . '); the feature stays off.');

            return null;
        }

        return $name === '' || !mb_check_encoding($name, 'UTF-8') ? null : $name;
    }

    /**
     * Tells whether a reply field name is FIELD or differs from it only in case or in characters other than ASCII letters
     * and digits, such as "Internal_Thought" or "internal-thought"; a plugin may ask for none of them.
     */
    public static function isPrivateField(string $name): bool
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name))
            === strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', self::FIELD));
    }

    /**
     * Returns the clean thought of a complete reply, or null when there is none to keep.
     *
     * $raw is the whole reply text; it must be one JSON object with a string
     * message, and the provider must have stopped with "stop", so a reply cut
     * off by length, a filter or an unknown reason keeps nothing. Its
     * character must be named and be the owner. The dialogue parser never
     * reads FIELD, so this is the thought's only check: any other value there
     * keeps nothing and leaves the reply as it is.
     */
    public static function extract(string $raw, ?string $finishReason, string $ownerName): ?string
    {
        if ($finishReason !== 'stop') {
            return null;
        }
        try {
            $reply = json_decode(trim($raw), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($reply) || array_is_list($reply) || !is_string($reply['message'] ?? null)
            || !is_string($reply['character'] ?? null) || !self::sameName($reply['character'], $ownerName)
        ) {
            return null;
        }

        return self::clean($reply[self::FIELD] ?? null);
    }

    /**
     * Attaches a thought to the owner's dialogue line of this playthrough and request; returns whether it was stored.
     *
     * Call it once, with the event of the owner's first reply segment of the
     * request: the history joins a reply's segments into one line that keeps
     * the first segment's event ID. Nothing is stored for an invalid argument,
     * an event that is gone, cancelled or closed without the game confirming
     * it as played, or a request that already has a thought; a database
     * failure is logged and answered false. Inside an open transaction the
     * insert runs in a savepoint, so its failure leaves that transaction
     * usable. A thought on a pending line is deleted again if the line later
     * closes unheard.
     */
    public static function attach(
        int $eventId,
        string $playthroughId,
        string $requestId,
        int $ownerCharacterId,
        string $ownerName,
        string $thought
    ): bool {
        $thought = self::clean($thought);
        $ownerName = trim($ownerName);
        if ($thought === null || $eventId < 1 || $ownerCharacterId < 1 || trim($playthroughId) === ''
            || trim($requestId) === '' || $ownerName === '' || !mb_check_encoding($ownerName, 'UTF-8')
        ) {
            return false;
        }
        $connection = null;
        $savepoint = false;
        try {
            $entityManager = Database::getEntityManager();
            PrivateThoughtDAO::configure($entityManager);
            $connection = $entityManager->getConnection();
            if ($connection->isTransactionActive()) {
                // A nested transaction is a savepoint.
                $connection->beginTransaction();
                $savepoint = true;
            }
            $stored = PrivateThoughtDAO::attach($eventId, $playthroughId, $requestId, $ownerCharacterId, $ownerName, $thought);
            if ($savepoint) {
                $connection->commit();
                $savepoint = false;
            }

            return $stored;
        } catch (Throwable $exception) {
            if ($savepoint) {
                try {
                    $connection->rollBack();
                } catch (Throwable) {
                    // The outer transaction's owner sees its own failure.
                }
            }
            Logger::log(Logger::ERROR, self::LOG, "Event {$eventId}: thought not stored (" . $exception::class . '); the dialogue is kept.');

            return false;
        }
    }

    /**
     * Returns the owner's thoughts on lines its rendered history already shows, by event ID, newest first.
     *
     * Only the newest MAX_READ_IDS IDs are looked at and at most
     * MAX_PROMPT_THOUGHTS come back. A failed read returns none.
     *
     * @param array<int, mixed> $renderedEventIds The event IDs of the history lines the prompt shows.
     * @return array<int, string>
     */
    public static function forOwner(string $playthroughId, int $ownerCharacterId, array $renderedEventIds): array
    {
        $ids = array_values(array_unique(array_filter($renderedEventIds, static fn (mixed $id): bool => is_int($id) && $id > 0)));
        if ($ids === [] || $ownerCharacterId < 1 || trim($playthroughId) === '') {
            return [];
        }
        rsort($ids);
        try {
            PrivateThoughtDAO::configure(Database::getEntityManager());

            return PrivateThoughtDAO::findForOwner(
                $playthroughId,
                $ownerCharacterId,
                array_slice($ids, 0, self::MAX_READ_IDS),
                self::MAX_PROMPT_THOUGHTS
            );
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, self::LOG, 'Thoughts not read for the prompt (' . $exception::class . ').');

            return [];
        }
    }

    /**
     * Returns the owner's name and the thought kept with one heard line of a playthrough, for the local viewer, or null.
     *
     * It does not depend on the owner's current setting: turning the feature
     * off stops new thoughts and prompt reads, not the viewer.
     *
     * @return array{owner: string, text: string}|null
     */
    public static function forViewer(string $playthroughId, int $eventId): ?array
    {
        if ($eventId < 1 || trim($playthroughId) === '') {
            return null;
        }
        if (!PrivateThoughtDAO::isConfigured()) {
            PrivateThoughtDAO::configure(Database::getEntityManager());
        }

        return PrivateThoughtDAO::findForViewer($playthroughId, $eventId);
    }

    /**
     * Returns the owner's name and thought for up to MAX_VIEWER_BATCH heard events of one playthrough, keyed by event ID.
     *
     * Like forViewer(), this does not depend on the owner's current setting and ignores invalid or unheard event IDs.
     *
     * @param array<int, mixed> $eventIds
     * @return array<int, array{owner: string, text: string}>
     */
    public static function forViewerBatch(string $playthroughId, array $eventIds): array
    {
        if (trim($playthroughId) === '') {
            return [];
        }
        $ids = array_values(array_unique(array_filter(
            $eventIds,
            static fn (mixed $id): bool => is_int($id) && $id > 0
        )));
        if ($ids === []) {
            return [];
        }
        if (!PrivateThoughtDAO::isConfigured()) {
            PrivateThoughtDAO::configure(Database::getEntityManager());
        }

        return PrivateThoughtDAO::findForViewerBatch($playthroughId, array_slice($ids, 0, self::MAX_VIEWER_BATCH));
    }

    /**
     * Returns a trimmed thought of valid UTF-8 without NUL and of 1 to MAX_LENGTH characters, or null.
     */
    private static function clean(mixed $value): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return null;
        }
        $thought = trim($value);

        return $thought === '' || mb_strlen($thought, 'UTF-8') > self::MAX_LENGTH ? null : $thought;
    }

    /**
     * Tells whether two character names are the same, ignoring case and surrounding spaces.
     */
    private static function sameName(string $name, string $ownerName): bool
    {
        $owner = trim($ownerName);

        return $owner !== '' && mb_strtolower(trim($name), 'UTF-8') === mb_strtolower($owner, 'UTF-8');
    }
}
