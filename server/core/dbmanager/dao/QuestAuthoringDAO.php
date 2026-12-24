<?php

/**
 * Stores authored AI quests: per-playthrough drafts, immutable revisions and explicit activation.
 *
 * Every write runs inside PlaythroughDAO::withActivePlaythrough(), so it only
 * happens while the given playthrough is the active one and a save, load or
 * switch waits for it to commit; the active playthrough is compared, never
 * substituted. Writers of one playthrough also take a per-playthrough
 * transaction advisory lock, so the draft and activation limits below are
 * counted and enforced without races. Saves and loads never touch these
 * tables, so a saved draft or an activation survives loading an earlier save
 * of the same playthrough; switching playthroughs shows only that
 * playthrough's quests. Activation registers eligibility only and needs no
 * game ACK; progress lives in the game co-save, owned by quest progression.
 * deactivate() is the only way back: the game's stop request removes
 * activations (never drafts or revisions) for the current load.
 *
 * Revisions are insert-only (the migration's trigger refuses UPDATE). A
 * revision lists the NPCs its steps name in character_ids without a foreign
 * key, so deleting an NPC is never blocked; activation and the progression
 * read re-check that the NPC is still registered in core_npc.
 *
 * A revision may also carry an explicit cast in its definition: registered
 * NPCs the author gave the quest's Current Quest section, checked like step
 * NPCs on save and activation but kept out of character_ids, so the
 * progression read and its bound are unchanged. A definition saved without a
 * cast stores exactly what it stored before, so it replays as before and has
 * an empty cast. listStarringDefinitions() reads the active revisions that
 * cast one NPC. Authored topics live in the same definition and name only a
 * cast NPC as their giver, so the cast check covers them and the same read
 * returns them.
 *
 * The definition shape (v1) is validated by the quest definition validator
 * before it reaches this DAO; only what storage depends on is checked here:
 * a JSON object of at most DEFINITION_MAX_BYTES with version 1 and a
 * non-empty steps list whose every trigger names a positive character_id.
 *
 * Defaults: at most MAX_QUESTS_PER_PLAYTHROUGH quests (drafts) per
 * playthrough, MAX_REVISIONS_PER_QUEST saved revisions per quest and
 * MAX_ACTIVE_PER_PLAYTHROUGH active quests per playthrough. Activation is
 * capped at the same 32 that listActiveDefinitions() returns, so an active
 * quest is never silently left out of the progression read. Refused writes
 * return a reason instead of evicting anything.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\QuestAuthoring\QuestDefinition;
use Chim\Managers\QuestAuthoring\QuestDefinitionInvalid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use JsonException;
use LogicException;

final class QuestAuthoringDAO
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';

    // Quests (drafts) one playthrough may hold.
    public const MAX_QUESTS_PER_PLAYTHROUGH = 64;
    // Saved revisions one quest may hold; revisions are never pruned because an activation may pin any of them.
    public const MAX_REVISIONS_PER_QUEST = 50;
    // Active quests one playthrough may hold; equal to ACTIVE_DEFINITIONS_LIMIT so none is starved.
    public const MAX_ACTIVE_PER_PLAYTHROUGH = 32;
    // Entries listActiveDefinitions() returns at most.
    public const ACTIVE_DEFINITIONS_LIMIT = 32;
    // Entries listStarringDefinitions() returns at most: every active quest, which one progress read can take.
    public const STARRING_DEFINITIONS_LIMIT = 32;
    // Encoded JSON size a stored definition may have, in bytes.
    public const DEFINITION_MAX_BYTES = 32768;
    // Distinct NPCs one definition may name; matches the migration's CHECK.
    public const MAX_CHARACTERS_PER_DEFINITION = QuestDefinition::MAX_STEPS;
    // Registered NPCs listCharacters() returns at most.
    public const CHARACTER_LIST_MAX = 500;
    // IDs findCharacters() looks up at most.
    public const CHARACTER_LOOKUP_MAX = 64;

    public const DEFINITION_VERSION = 1;

    // Only the canonical lowercase form, as PlaythroughDAO requires.
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Lists the quests of the playthrough, newest change first, with each one's latest revision and activation.
     *
     * Returns nothing unless the playthrough is the active one, so another
     * playthrough's drafts are never shown. Bounded by MAX_QUESTS_PER_PLAYTHROUGH.
     *
     * @return list<array{quest_id: string, latest_revision: int, definition: array<string, mixed>,
     *     active_revision: ?int, activated_at: ?string, created_at: string, updated_at: string}>
     */
    public static function listDrafts(string $playthroughId): array
    {
        if (!self::isUuid($playthroughId)) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT q.quest_id, q.latest_revision, d.definition, a.revision AS active_revision, a.activated_at, '
            . 'q.created_at, q.updated_at '
            . 'FROM core_ai_quest q '
            . 'JOIN core_playthrough p ON p.playthrough_id = q.playthrough_id AND p.active '
            . 'JOIN core_ai_quest_definition d ON d.playthrough_id = q.playthrough_id AND d.quest_id = q.quest_id '
            . 'AND d.revision = q.latest_revision '
            . 'LEFT JOIN core_ai_quest_activation a ON a.playthrough_id = q.playthrough_id AND a.quest_id = q.quest_id '
            . 'WHERE q.playthrough_id = :playthrough '
            . 'ORDER BY q.updated_at DESC, q.quest_id LIMIT ' . self::MAX_QUESTS_PER_PLAYTHROUGH,
            ['playthrough' => $playthroughId]
        );

        return array_map(static fn (array $row): array => [
            'quest_id' => (string) $row['quest_id'],
            'latest_revision' => (int) $row['latest_revision'],
            'definition' => self::decode($row['definition']),
            'active_revision' => $row['active_revision'] === null ? null : (int) $row['active_revision'],
            'activated_at' => $row['activated_at'] === null ? null : (string) $row['activated_at'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ], $rows);
    }

    /**
     * Lists up to $limit registered NPCs by name, for choosing a step's character; at most CHARACTER_LIST_MAX.
     *
     * @return list<array{character_id: int, name: string}>
     */
    public static function listCharacters(int $limit = self::CHARACTER_LIST_MAX): array
    {
        $limit = max(0, min($limit, self::CHARACTER_LIST_MAX));
        if ($limit === 0) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT character_id, canonical_name FROM core_npc ORDER BY lower(canonical_name), character_id LIMIT ' . $limit
        );

        return array_map(static fn (array $row): array => [
            'character_id' => (int) $row['character_id'],
            'name' => (string) $row['canonical_name'],
        ], $rows);
    }

    /**
     * Returns the names of those given IDs that are registered NPCs, keyed by character ID: the validator's allowlist.
     *
     * Unknown or non-positive IDs are simply absent. More than
     * CHARACTER_LOOKUP_MAX distinct IDs returns null, so a caller never
     * mistakes a truncated lookup for an unregistered NPC.
     *
     * @param list<int> $characterIds
     * @return array<int, string>|null
     */
    public static function findCharacters(array $characterIds): ?array
    {
        $ids = self::positiveIds($characterIds);
        if (count($ids) > self::CHARACTER_LOOKUP_MAX) {
            return null;
        }
        if ($ids === []) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT character_id, canonical_name FROM core_npc WHERE character_id IN (:ids) ORDER BY character_id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $names = [];
        foreach ($rows as $row) {
            $names[(int) $row['character_id']] = (string) $row['canonical_name'];
        }

        return $names;
    }

    /**
     * Saves a validated definition as a new immutable revision of a quest of the active playthrough.
     *
     * With $questId null a new quest is created with a server-assigned UUID
     * and revision 1. Retrying the same create request and definition is idempotent. Otherwise
     * $expectedRevision must be the quest's latest revision, and the new one
     * is latest + 1. Saving the same definition as the latest revision writes
     * nothing and reports replayed: a retried save, or one with no change.
     * Saving never activates and never changes an activation.
     *
     * Rejections (reason): inactive_playthrough, invalid_playthrough_id,
     * invalid_quest_id, invalid_definition, unknown_character (with
     * character_ids), unknown_quest, stale_revision (with latest_revision),
     * draft_limit, revision_limit, draft_request_conflict, active_revision_locked.
     *
     * @param array<string, mixed> $definition
     * @return array{outcome: string, reason?: string, quest_id?: string, revision?: int, created?: bool,
     *     replayed?: bool, latest_revision?: int, character_ids?: list<int>}
     */
    public static function saveDraft(string $playthroughId, ?string $questId, ?int $expectedRevision, array $definition, ?string $requestId = null): array
    {
        if (!self::isUuid($playthroughId)) {
            return self::rejected('invalid_playthrough_id');
        }
        if ($questId !== null && !self::isUuid($questId)) {
            return self::rejected('invalid_quest_id');
        }
        if ($questId === null && ($requestId === null || !self::isUuid($requestId))) {
            return self::rejected('invalid_draft_request');
        }
        $characterIds = self::definitionCharacterIds($definition);
        if ($characterIds === null) {
            return self::rejected('invalid_definition');
        }
        try {
            $definition = QuestDefinition::normalize($definition, $characterIds, true);
        } catch (QuestDefinitionInvalid) {
            return self::rejected('invalid_definition');
        }
        $encoded = self::encode($definition);
        if ($encoded === null) {
            return self::rejected('invalid_definition');
        }
        $registered = self::withCast($characterIds, QuestDefinition::castOf($definition));

        return self::withPlaythroughLock($playthroughId, static function (Connection $connection) use (
            $playthroughId,
            $questId,
            $expectedRevision,
            $encoded,
            $characterIds,
            $registered,
            $definition,
            $requestId
        ): array {
            $missing = self::missingCharacters($connection, $registered);
            if ($missing !== []) {
                return self::rejected('unknown_character') + ['character_ids' => $missing];
            }

            if ($questId === null) {
                $existing = $connection->fetchAssociative(
                    'SELECT q.quest_id, q.latest_revision, (d.definition = CAST(:definition AS jsonb)) AS same_definition, '
                    . 'EXISTS (SELECT 1 FROM core_ai_quest_activation a WHERE a.playthrough_id = q.playthrough_id '
                    . 'AND a.quest_id = q.quest_id) AS active '
                    . 'FROM core_ai_quest q JOIN core_ai_quest_definition d ON d.playthrough_id = q.playthrough_id '
                    . 'AND d.quest_id = q.quest_id AND d.revision = 1 '
                    . 'WHERE q.playthrough_id = :playthrough AND q.create_request_id = :request',
                    ['definition' => $encoded, 'playthrough' => $playthroughId, 'request' => $requestId]
                );
                if ($existing !== false) {
                    if (!$existing['same_definition'] || (int) $existing['latest_revision'] !== 1 || $existing['active']) {
                        return self::rejected('draft_request_conflict');
                    }
                    return ['outcome' => self::ACCEPTED, 'quest_id' => $existing['quest_id'], 'revision' => 1,
                        'created' => false, 'replayed' => true, 'definition' => $definition];
                }
                $count = (int) $connection->fetchOne(
                    'SELECT COUNT(*) FROM core_ai_quest WHERE playthrough_id = :playthrough',
                    ['playthrough' => $playthroughId]
                );
                if ($count >= self::MAX_QUESTS_PER_PLAYTHROUGH) {
                    return self::rejected('draft_limit');
                }
                $newId = (string) $connection->fetchOne(
                    'INSERT INTO core_ai_quest (quest_id, playthrough_id, latest_revision, create_request_id) '
                    . 'VALUES (gen_random_uuid(), :playthrough, 1, :request) RETURNING quest_id',
                    ['playthrough' => $playthroughId, 'request' => $requestId]
                );
                self::insertRevision($connection, $playthroughId, $newId, 1, $encoded, $characterIds);

                return ['outcome' => self::ACCEPTED, 'quest_id' => $newId, 'revision' => 1, 'created' => true, 'replayed' => false, 'definition' => $definition];
            }

            $latest = $connection->fetchOne(
                'SELECT latest_revision FROM core_ai_quest WHERE quest_id = :quest AND playthrough_id = :playthrough FOR UPDATE',
                ['quest' => $questId, 'playthrough' => $playthroughId]
            );
            if ($latest === false) {
                return self::rejected('unknown_quest');
            }
            $latest = (int) $latest;
            if ($connection->fetchOne(
                'SELECT 1 FROM core_ai_quest_activation WHERE playthrough_id = :playthrough AND quest_id = :quest',
                ['playthrough' => $playthroughId, 'quest' => $questId]
            ) !== false) {
                return self::rejected('active_revision_locked');
            }
            $unchanged = (bool) $connection->fetchOne(
                'SELECT definition = CAST(:definition AS jsonb) FROM core_ai_quest_definition '
                . 'WHERE playthrough_id = :playthrough AND quest_id = :quest AND revision = :revision',
                ['definition' => $encoded, 'playthrough' => $playthroughId, 'quest' => $questId, 'revision' => $latest]
            );
            if ($unchanged) {
                return ['outcome' => self::ACCEPTED, 'quest_id' => $questId, 'revision' => $latest, 'created' => false, 'replayed' => true, 'definition' => $definition];
            }
            if ($expectedRevision !== $latest) {
                return self::rejected('stale_revision') + ['latest_revision' => $latest];
            }
            if ($latest >= self::MAX_REVISIONS_PER_QUEST) {
                return self::rejected('revision_limit') + ['latest_revision' => $latest];
            }
            $revision = $latest + 1;
            self::insertRevision($connection, $playthroughId, $questId, $revision, $encoded, $characterIds);
            $connection->executeStatement(
                'UPDATE core_ai_quest SET latest_revision = :revision, updated_at = CURRENT_TIMESTAMP '
                . 'WHERE quest_id = :quest AND playthrough_id = :playthrough',
                ['revision' => $revision, 'quest' => $questId, 'playthrough' => $playthroughId]
            );

            return ['outcome' => self::ACCEPTED, 'quest_id' => $questId, 'revision' => $revision, 'created' => false, 'replayed' => false, 'definition' => $definition];
        });
    }

    /**
     * Activates exactly the latest saved revision of a quest in the active playthrough.
     *
     * Activating the revision that is already active writes nothing and
     * reports already_active, so a retried activation is safe. An active
     * quest is never swapped to another revision. Every NPC the revision
     * names, in its steps or its cast, must still be registered; those rows
     * are key-share locked until commit, so none is deleted mid-activation.
     * No game ACK is involved.
     *
     * Rejections (reason): inactive_playthrough, invalid_playthrough_id,
     * invalid_quest_id, invalid_revision, unknown_quest, not_latest_revision
     * (with latest_revision), active_revision_locked (with active_revision),
     * active_limit, unknown_character (with character_ids).
     *
     * @return array{outcome: string, reason?: string, quest_id?: string, revision?: int, already_active?: bool,
     *     latest_revision?: int, active_revision?: int, character_ids?: list<int>}
     */
    public static function activate(string $playthroughId, string $questId, int $revision): array
    {
        if (!self::isUuid($playthroughId)) {
            return self::rejected('invalid_playthrough_id');
        }
        if (!self::isUuid($questId)) {
            return self::rejected('invalid_quest_id');
        }
        if ($revision < 1) {
            return self::rejected('invalid_revision');
        }

        return self::withPlaythroughLock($playthroughId, static function (Connection $connection) use (
            $playthroughId,
            $questId,
            $revision
        ): array {
            $latest = $connection->fetchOne(
                'SELECT latest_revision FROM core_ai_quest WHERE quest_id = :quest AND playthrough_id = :playthrough FOR UPDATE',
                ['quest' => $questId, 'playthrough' => $playthroughId]
            );
            if ($latest === false) {
                return self::rejected('unknown_quest');
            }
            $active = $connection->fetchOne(
                'SELECT revision FROM core_ai_quest_activation WHERE playthrough_id = :playthrough AND quest_id = :quest',
                ['playthrough' => $playthroughId, 'quest' => $questId]
            );
            if ($active !== false) {
                if ((int) $active === $revision) {
                    $stored = $connection->fetchOne(
                        'SELECT definition FROM core_ai_quest_definition WHERE playthrough_id = :playthrough AND quest_id = :quest AND revision = :revision',
                        ['playthrough' => $playthroughId, 'quest' => $questId, 'revision' => $revision]
                    );
                    return ['outcome' => self::ACCEPTED, 'quest_id' => $questId, 'revision' => $revision, 'already_active' => true, 'definition' => self::decode($stored)];
                }

                return self::rejected('active_revision_locked') + ['active_revision' => (int) $active];
            }
            if ((int) $latest !== $revision) {
                return self::rejected('not_latest_revision') + ['latest_revision' => (int) $latest];
            }
            $count = (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM core_ai_quest_activation WHERE playthrough_id = :playthrough',
                ['playthrough' => $playthroughId]
            );
            if ($count >= self::MAX_ACTIVE_PER_PLAYTHROUGH) {
                return self::rejected('active_limit');
            }
            $stored = $connection->fetchAssociative(
                'SELECT character_ids, definition FROM core_ai_quest_definition '
                . 'WHERE playthrough_id = :playthrough AND quest_id = :quest AND revision = :revision',
                ['playthrough' => $playthroughId, 'quest' => $questId, 'revision' => $revision]
            );
            $characterIds = self::parseIntArray($stored === false ? null : $stored['character_ids']);
            if ($characterIds === []) {
                return self::rejected('unknown_quest');
            }
            $cast = self::decode($stored['definition'])['cast'] ?? [];
            $missing = self::missingCharacters($connection, self::withCast($characterIds, is_array($cast) ? $cast : []));
            if ($missing !== []) {
                return self::rejected('unknown_character') + ['character_ids' => $missing];
            }
            $connection->executeStatement(
                'INSERT INTO core_ai_quest_activation (playthrough_id, quest_id, revision, activated_at) '
                . 'VALUES (:playthrough, :quest, :revision, CURRENT_TIMESTAMP)',
                ['playthrough' => $playthroughId, 'quest' => $questId, 'revision' => $revision]
            );

            return ['outcome' => self::ACCEPTED, 'quest_id' => $questId, 'revision' => $revision, 'already_active' => false, 'definition' => self::decode($stored['definition'])];
        });
    }

    /**
     * Stops AI quests of the active playthrough for its current load by removing their activations.
     *
     * With $questId the one quest is stopped; with null every activated quest
     * of the playthrough is. Only activations are removed: every quest,
     * draft and immutable revision stays, so a stopped quest can be edited
     * and activated again from the AI Quest Manager. The write runs only while
     * the playthrough is active and $sessionId is the load session the server
     * follows, serialized with the playthrough's other quest writes. Stopping
     * nothing (an unknown quest, one not active, or no activation at all) is
     * accepted with an empty list, so a retried stop is safe. Like activation,
     * this is not rewound by a later load. Nothing outside the database is
     * called here.
     *
     * Rejections (reason): inactive_playthrough, inactive_session,
     * invalid_playthrough_id, invalid_quest_id.
     *
     * @return array{outcome: string, reason?: string, stopped?: list<array{quest_id: string, revision: int}>}
     */
    public static function deactivate(string $playthroughId, string $sessionId, ?string $questId): array
    {
        if (!self::isUuid($playthroughId)) {
            return self::rejected('invalid_playthrough_id');
        }
        if ($questId !== null && !self::isUuid($questId)) {
            return self::rejected('invalid_quest_id');
        }

        return self::withPlaythroughLock($playthroughId, static function (Connection $connection) use (
            $playthroughId,
            $sessionId,
            $questId
        ): array {
            if (!PlaythroughDAO::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return self::rejected('inactive_session');
            }
            $sql = 'DELETE FROM core_ai_quest_activation WHERE playthrough_id = :playthrough';
            $parameters = ['playthrough' => $playthroughId];
            if ($questId !== null) {
                $sql .= ' AND quest_id = :quest';
                $parameters['quest'] = $questId;
            }
            $rows = $connection->fetchAllAssociative($sql . ' RETURNING quest_id, revision', $parameters);
            $stopped = array_map(static fn (array $row): array => [
                'quest_id' => (string) $row['quest_id'],
                'revision' => (int) $row['revision'],
            ], $rows);
            // RETURNING has no order, so the answer is sorted for a stable reply.
            usort($stopped, static fn (array $left, array $right): int => strcmp($left['quest_id'], $right['quest_id']));

            return ['outcome' => self::ACCEPTED, 'stopped' => $stopped];
        });
    }

    /**
     * Lists the active quest revisions of the active playthrough that name the given registered NPC.
     *
     * Read-only: no lock, request or session state is written. Returns
     * nothing unless $playthroughId is the active playthrough and the NPC is
     * still registered. Filtered by participant before the bound, ordered by
     * activation time, at most ACTIVE_DEFINITIONS_LIMIT entries.
     *
     * @return list<array{quest_id: string, revision: int, definition: array<string, mixed>}>
     */
    public static function listActiveDefinitions(string $playthroughId, int $characterId): array
    {
        if (!self::isUuid($playthroughId) || $characterId < 1 || $characterId > QuestDefinition::MAX_CHARACTER_ID) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT a.quest_id, a.revision, d.definition '
            . 'FROM core_ai_quest_activation a '
            . 'JOIN core_playthrough p ON p.playthrough_id = a.playthrough_id AND p.active '
            . 'JOIN core_ai_quest_definition d ON d.playthrough_id = a.playthrough_id AND d.quest_id = a.quest_id '
            . 'AND d.revision = a.revision '
            . 'WHERE a.playthrough_id = :playthrough AND d.character_ids @> ARRAY[CAST(:character AS integer)] '
            . 'AND EXISTS (SELECT 1 FROM core_npc n WHERE n.character_id = :character) '
            . 'ORDER BY a.activated_at, a.quest_id LIMIT ' . self::ACTIVE_DEFINITIONS_LIMIT,
            ['playthrough' => $playthroughId, 'character' => $characterId]
        );

        return array_map(static fn (array $row): array => [
            'quest_id' => (string) $row['quest_id'],
            'revision' => (int) $row['revision'],
            'definition' => self::decode($row['definition']),
        ], $rows);
    }

    /**
     * Lists every activated quest revision of the active playthrough with its pinned definition, oldest activation first.
     *
     * Read-only. Unlike listActiveDefinitions() no NPC filter applies: an
     * activation whose NPC was deleted since is still listed, because its
     * progress lives in the game. More than MAX_ACTIVE_PER_PLAYTHROUGH
     * activations, which only rows written outside this DAO can produce,
     * returns null, so a truncated list is never taken for the whole one. A
     * stored definition that no longer validates comes back as null.
     *
     * @return list<array{quest_id: string, revision: int, definition: ?array<string, mixed>}>|null
     */
    public static function listActivations(string $playthroughId): ?array
    {
        if (!self::isUuid($playthroughId)) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT a.quest_id, a.revision, d.definition '
            . 'FROM core_ai_quest_activation a '
            . 'JOIN core_playthrough p ON p.playthrough_id = a.playthrough_id AND p.active '
            . 'JOIN core_ai_quest_definition d ON d.playthrough_id = a.playthrough_id AND d.quest_id = a.quest_id '
            . 'AND d.revision = a.revision '
            . 'WHERE a.playthrough_id = :playthrough '
            . 'ORDER BY a.activated_at, a.quest_id LIMIT ' . (self::MAX_ACTIVE_PER_PLAYTHROUGH + 1),
            ['playthrough' => $playthroughId]
        );
        if (count($rows) > self::MAX_ACTIVE_PER_PLAYTHROUGH) {
            return null;
        }

        return array_map(static function (array $row): array {
            // Revalidated with its own NPCs as the allowlist: only the shape is checked, not who is still registered.
            $definition = self::decode($row['definition']);
            $characterIds = self::definitionCharacterIds($definition);
            try {
                $definition = $characterIds === null ? null : QuestDefinition::normalize($definition, $characterIds, true);
            } catch (QuestDefinitionInvalid) {
                $definition = null;
            }

            return ['quest_id' => (string) $row['quest_id'], 'revision' => (int) $row['revision'], 'definition' => $definition];
        }, $rows);
    }

    /**
     * Lists the active quest revisions of the active playthrough whose explicit cast names the given registered NPC.
     *
     * Read-only, for the answering NPC's Current Quest section. Only the
     * activated (pinned) revision counts: a cast in a newer draft, a step
     * naming the NPC or a generator's character choice grants nothing, and a
     * revision saved without a cast never matches. Returns nothing unless
     * $playthroughId is the active playthrough and the NPC is still
     * registered. Filtered by cast before the bound, ordered by activation
     * time, at most STARRING_DEFINITIONS_LIMIT entries; a stored definition
     * that no longer validates is left out.
     *
     * @return list<array{quest_id: string, revision: int, definition: array<string, mixed>}>
     */
    public static function listStarringDefinitions(string $playthroughId, int $characterId): array
    {
        if (!self::isUuid($playthroughId) || $characterId < 1 || $characterId > QuestDefinition::MAX_CHARACTER_ID) {
            return [];
        }
        $rows = self::connection()->fetchAllAssociative(
            'SELECT a.quest_id, a.revision, d.definition '
            . 'FROM core_ai_quest_activation a '
            . 'JOIN core_playthrough p ON p.playthrough_id = a.playthrough_id AND p.active '
            . 'JOIN core_ai_quest_definition d ON d.playthrough_id = a.playthrough_id AND d.quest_id = a.quest_id '
            . 'AND d.revision = a.revision '
            . "WHERE a.playthrough_id = :playthrough AND d.definition -> 'cast' @> CAST(:cast AS jsonb) "
            . 'AND EXISTS (SELECT 1 FROM core_npc n WHERE n.character_id = :character) '
            . 'ORDER BY a.activated_at, a.quest_id LIMIT ' . self::STARRING_DEFINITIONS_LIMIT,
            ['playthrough' => $playthroughId, 'cast' => '[' . $characterId . ']', 'character' => $characterId]
        );
        $entries = [];
        foreach ($rows as $row) {
            // Revalidated as listActivations() does; the normalized cast must still name the NPC.
            $definition = self::decode($row['definition']);
            $characterIds = self::definitionCharacterIds($definition);
            try {
                $definition = $characterIds === null ? null : QuestDefinition::normalize($definition, $characterIds, true);
            } catch (QuestDefinitionInvalid) {
                $definition = null;
            }
            if ($definition !== null && in_array($characterId, QuestDefinition::castOf($definition), true)) {
                $entries[] = ['quest_id' => (string) $row['quest_id'], 'revision' => (int) $row['revision'], 'definition' => $definition];
            }
        }

        return $entries;
    }

    /**
     * Returns the signature of every asset call the game acknowledged for the playthrough, by unit.
     *
     * @return array<string, string>
     */
    public static function findAssetSyncSignatures(string $playthroughId): array
    {
        if (!self::isUuid($playthroughId)) {
            return [];
        }
        $rows = self::connection()->fetchAllKeyValue(
            'SELECT unit, signature FROM core_ai_quest_asset_sync WHERE playthrough_id = :playthrough',
            ['playthrough' => $playthroughId]
        );

        return array_map('strval', $rows);
    }

    /**
     * Records that the game acknowledged the asset call of one unit, replacing that unit's earlier signature.
     */
    public static function recordAssetSync(string $playthroughId, string $unit, string $signature): void
    {
        self::connection()->executeStatement(
            'INSERT INTO core_ai_quest_asset_sync (playthrough_id, unit, signature) VALUES (:playthrough, :unit, :signature) '
            . 'ON CONFLICT (playthrough_id, unit) DO UPDATE SET signature = EXCLUDED.signature, synced_at = CURRENT_TIMESTAMP',
            ['playthrough' => $playthroughId, 'unit' => $unit, 'signature' => $signature]
        );
    }

    /**
     * Runs a quest write while the playthrough is active, serialized with the playthrough's other quest writes.
     *
     * @param callable(Connection): array<string, mixed> $write
     * @return array<string, mixed>
     */
    private static function withPlaythroughLock(string $playthroughId, callable $write): array
    {
        $connection = self::connection();
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($connection, $playthroughId, $write): array {
            $connection->executeStatement(
                "SELECT pg_advisory_xact_lock(hashtext('chim.ai_quest'), hashtext(CAST(:playthrough AS text)))",
                ['playthrough' => $playthroughId]
            );

            return $write($connection);
        });
        if ($outcome['outcome'] !== PlaythroughDAO::ACCEPTED) {
            return self::rejected((string) ($outcome['reason'] ?? 'inactive_playthrough'));
        }

        return $outcome['result'];
    }

    /**
     * Inserts one immutable revision.
     *
     * @param list<int> $characterIds
     */
    private static function insertRevision(
        Connection $connection,
        string $playthroughId,
        string $questId,
        int $revision,
        string $encoded,
        array $characterIds
    ): void {
        $connection->executeStatement(
            'INSERT INTO core_ai_quest_definition (playthrough_id, quest_id, revision, definition, character_ids, created_at) '
            . 'VALUES (:playthrough, :quest, :revision, CAST(:definition AS jsonb), CAST(:characters AS integer[]), CURRENT_TIMESTAMP)',
            [
                'playthrough' => $playthroughId,
                'quest' => $questId,
                'revision' => $revision,
                'definition' => $encoded,
                'characters' => '{' . implode(',', $characterIds) . '}',
            ]
        );
    }

    /**
     * Returns those IDs that are not registered NPCs, key-share locking the registered ones until commit.
     *
     * @param list<int> $characterIds
     * @return list<int>
     */
    private static function missingCharacters(Connection $connection, array $characterIds): array
    {
        $found = $connection->fetchFirstColumn(
            'SELECT character_id FROM core_npc WHERE character_id IN (:ids) FOR KEY SHARE',
            ['ids' => $characterIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $found = array_map('intval', $found);

        return array_values(array_diff($characterIds, $found));
    }

    /**
     * Returns the sorted distinct character IDs the definition's steps name, or null when storage cannot rely on it.
     *
     * @param array<string, mixed> $definition
     * @return list<int>|null
     */
    private static function definitionCharacterIds(array $definition): ?array
    {
        if (($definition['version'] ?? null) !== self::DEFINITION_VERSION) {
            return null;
        }
        $steps = $definition['steps'] ?? null;
        if (!is_array($steps) || $steps === [] || !array_is_list($steps)) {
            return null;
        }
        $ids = [];
        foreach ($steps as $step) {
            $id = is_array($step) && is_array($step['trigger'] ?? null) ? ($step['trigger']['character_id'] ?? null) : null;
            if (!is_int($id) || $id < 1 || $id > QuestDefinition::MAX_CHARACTER_ID) {
                return null;
            }
            $ids[$id] = $id;
        }
        if (count($ids) > self::MAX_CHARACTERS_PER_DEFINITION) {
            return null;
        }
        sort($ids);

        return array_values($ids);
    }

    /**
     * Returns the sorted distinct positive IDs of the step NPCs and the cast: every NPC that must be registered.
     *
     * @param list<int> $characterIds
     * @param array<mixed> $cast
     * @return list<int>
     */
    private static function withCast(array $characterIds, array $cast): array
    {
        $ids = self::positiveIds([...$characterIds, ...$cast]);
        sort($ids);

        return $ids;
    }

    /**
     * Encodes the definition as a JSON object, or null when it does not encode or exceeds DEFINITION_MAX_BYTES.
     *
     * @param array<string, mixed> $definition
     */
    private static function encode(array $definition): ?string
    {
        if (array_is_list($definition)) {
            return null;
        }
        try {
            $encoded = json_encode($definition, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            return null;
        }

        return strlen($encoded) <= self::DEFINITION_MAX_BYTES ? $encoded : null;
    }

    /**
     * Decodes a stored definition.
     *
     * @return array<string, mixed>
     */
    private static function decode(mixed $stored): array
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Parses a PostgreSQL integer[] text value such as {1,2}.
     *
     * @return list<int>
     */
    private static function parseIntArray(mixed $stored): array
    {
        if (!is_string($stored) || preg_match('/\A\{([0-9,]*)\}\z/', $stored, $match) !== 1 || $match[1] === '') {
            return [];
        }

        return array_map('intval', explode(',', $match[1]));
    }

    /**
     * Returns the distinct positive integers of the list.
     *
     * @param array<mixed> $values
     * @return list<int>
     */
    private static function positiveIds(array $values): array
    {
        $ids = [];
        foreach ($values as $value) {
            if (is_int($value) && $value > 0) {
                $ids[$value] = $value;
            }
        }

        return array_values($ids);
    }

    /**
     * Tells whether the value is a canonical lowercase UUID.
     */
    private static function isUuid(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, $value) === 1;
    }

    /**
     * Builds a refusal.
     *
     * @return array{outcome: string, reason: string}
     */
    private static function rejected(string $reason): array
    {
        return ['outcome' => self::REJECTED, 'reason' => $reason];
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
