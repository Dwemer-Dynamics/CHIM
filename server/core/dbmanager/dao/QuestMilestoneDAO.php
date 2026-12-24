<?php

/**
 * Records the watched quest milestones the game reports and the dynamic Oghma appends they cause.
 *
 * Every write runs in one short transaction that locks the active playthrough
 * row for update (PlaythroughDAO::withActivePlaythrough, serialized) and
 * requires the request's load session to be the one the server follows, as
 * vanilla quest decisions do. Reports therefore apply one at a time, so a rule
 * that requires two stages fires even when they arrive in two reports at once.
 * The work is database-only: no model, HTTP or game call runs inside it.
 *
 * A milestone is stored once per playthrough. Inserting a repeat does
 * nothing, and only a milestone actually inserted is matched against the
 * rules, so a resent or overlapping report never appends twice. Removing a
 * milestone (a snapshot from another branch of the same playthrough) removes
 * its appends through the foreign key.
 *
 * A hold_owner milestone records that a Civil War hold passed to a side; its
 * stage is the side's number (OghmaUpdateRules::HOLD_OWNERS). An add item may
 * carry "needs_one_of" milestone keys: it is stored only when one of them is
 * already held, and is otherwise counted with the duplicates.
 *
 * A hold_jarl milestone records the Jarl now sitting in a hold (or none) in
 * aliases.jarl. Like hold_owner it can repeat, keyed by game time; a Jarl that
 * is already the hold's newest is not stored again. A hold_bounty milestone
 * records the player's bounty in a hold in aliases.bounty the same way. A
 * house_owned milestone is stored once, like a quest stage.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Managers\OghmaManager\OghmaUpdateRules;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class QuestMilestoneDAO
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    // The ledger only holds watched milestones; a list beyond this is not read past.
    private const MAX_KNOWN = 5000;
    private const MAX_LIST = 200;
    // A hold's sitting Jarl (QuestProgressRequest). A hold's Jarl can change again later, so it is keyed by game time
    // like hold_owner.
    private const KIND_HOLD_JARL = 'hold_jarl';
    private const KIND_HOLD_BOUNTY = 'hold_bounty';
    private const KIND_HOUSE_OWNED = 'house_owned';

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Configures the shared DAO with the application's EntityManager.
     */
    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$entityManager = $entityManager;
    }

    /**
     * Applies one report: removes the milestones the game says are not done, stores the new ones, then their appends.
     *
     * All new milestones are stored before any rule is matched, so a rule that
     * requires other stages fires whichever order they arrive in.
     * $matcher gets the keys of the milestones this report stored and every
     * milestone the playthrough now holds, and returns the appends to store
     * (OghmaUpdateRules::matches()); it must only compute. An append whose
     * required stage is no longer held is removed.
     *
     * @param list<array{kind: string, plugin: string, form_id: string, editor_id: ?string, stage: ?int, log_entry: ?int, aliases: array<string, mixed>, needs_one_of?: list<string>}> $add
     * @param list<array{kind: string, plugin: string, form_id: string, stage: ?int}> $remove
     * @param callable(list<string>, array<string, array{milestone_id: int, log_entry: ?int, aliases: array<string, mixed>}>): list<array{milestone_id: int, rule_id: string, append_index: int, append: array<string, ?string>, requires: list<string>}> $matcher
     * @return array{outcome: string, reason?: string, inserted?: int, appended?: int, removed?: int, duplicates?: int}
     */
    public static function apply(
        string $playthroughId,
        string $sessionId,
        int $gamets,
        int $gametm,
        string $detectedBy,
        array $add,
        array $remove,
        callable $matcher,
        string $packageVersion,
    ): array {
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use (
            $playthroughId, $sessionId, $gamets, $gametm, $detectedBy, $add, $remove, $matcher, $packageVersion
        ): array {
            if (!PlaythroughDAO::companionCommentSessionMatches($playthroughId, $sessionId)) {
                return ['outcome' => self::REJECTED, 'reason' => 'inactive_session'];
            }
            $connection = self::connection();
            $removed = 0;
            foreach ($remove as $milestone) {
                $removed += $connection->executeStatement(
                    'DELETE FROM core_game_milestone WHERE playthrough_id = :playthrough AND kind = :kind '
                    . 'AND lower(subject_plugin) = lower(:plugin) AND subject_form_id = :form AND COALESCE(stage, -1) = :stage',
                    [
                        'playthrough' => $playthroughId,
                        'kind' => $milestone['kind'],
                        'plugin' => $milestone['plugin'],
                        'form' => $milestone['form_id'],
                        'stage' => $milestone['stage'] ?? -1,
                    ]
                );
            }
            $newKeys = [];
            $duplicates = 0;
            foreach ($add as $milestone) {
                if (($milestone['needs_one_of'] ?? []) !== [] && !self::holdsAny($connection, $playthroughId, $milestone['needs_one_of'])) {
                    $duplicates++;
                    continue;
                }
                $isHold = $milestone['kind'] === OghmaUpdateRules::KIND_HOLD_OWNER;
                $isJarl = $milestone['kind'] === self::KIND_HOLD_JARL;
                $isBounty = $milestone['kind'] === self::KIND_HOLD_BOUNTY;
                // A hold that already has this side as its newest owner has not changed hands, and a hold whose newest
                // Jarl is this one has the same Jarl.
                if (($isHold && self::currentHoldOwner($connection, $playthroughId, $milestone['plugin'], $milestone['form_id']) === $milestone['stage'])
                    || ($isJarl
                        && self::currentJarl($connection, $playthroughId, $milestone['plugin'], $milestone['form_id']) === self::jarlKey($milestone['aliases']['jarl'] ?? null))
                    || ($isBounty
                        && self::currentBounty($connection, $playthroughId, $milestone['plugin'], $milestone['form_id']) === ($milestone['aliases']['bounty'] ?? null))
                ) {
                    $duplicates++;
                    continue;
                }
                $conflict = "ON CONFLICT (playthrough_id, kind, lower(subject_plugin), subject_form_id, COALESCE(stage, -1)) WHERE kind IN ('quest_stage', 'actor_death', 'house_owned') DO NOTHING ";
                if ($isHold) {
                    $conflict = "ON CONFLICT (playthrough_id, lower(subject_plugin), subject_form_id, stage, gamets, gametm) WHERE kind = 'hold_owner' DO NOTHING ";
                } elseif ($isJarl) {
                    $conflict = "ON CONFLICT (playthrough_id, lower(subject_plugin), subject_form_id, gamets, gametm) WHERE kind = 'hold_jarl' DO NOTHING ";
                } elseif ($isBounty) {
                    $conflict = "ON CONFLICT (playthrough_id, lower(subject_plugin), subject_form_id, gamets, gametm) WHERE kind = 'hold_bounty' DO NOTHING ";
                }
                $milestoneId = $connection->fetchOne(
                    'INSERT INTO core_game_milestone (playthrough_id, kind, subject_plugin, subject_form_id, subject_editor_id, stage, '
                    . 'log_entry, aliases, gamets, gametm, detected_by, session_id) VALUES (:playthrough, :kind, :plugin, :form, :editor, '
                    . ':stage, :entry, CAST(:aliases AS JSONB), :gamets, :gametm, :detected, :session) '
                    . $conflict
                    . 'RETURNING milestone_id',
                    [
                        'playthrough' => $playthroughId,
                        'kind' => $milestone['kind'],
                        'plugin' => $milestone['plugin'],
                        'form' => $milestone['form_id'],
                        'editor' => $milestone['editor_id'],
                        'stage' => $milestone['stage'],
                        'entry' => $milestone['log_entry'],
                        'aliases' => json_encode((object) $milestone['aliases'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'gamets' => $gamets,
                        'gametm' => $gametm,
                        'detected' => $detectedBy,
                        'session' => $sessionId,
                    ]
                );
                if ($milestoneId === false) {
                    $duplicates++;
                    continue;
                }
                $newKeys[] = self::key($milestone['kind'], $milestone['plugin'], $milestone['form_id'], $milestone['stage']);
            }

            $appended = 0;
            if ($newKeys !== []) {
                foreach ($matcher($newKeys, self::held($connection, $playthroughId)) as $match) {
                    $append = $match['append'];
                    $appended += $connection->executeStatement(
                        'INSERT INTO core_oghma_update (playthrough_id, milestone_id, gamets, gametm, topic, basic_text, basic_tags, '
                        . 'advanced_text, advanced_tags, source, rule_id, append_index, provenance) VALUES (:playthrough, :milestone, '
                        . ":gamets, :gametm, :topic, :basicText, :basicTags, :advancedText, :advancedTags, 'rule', :rule, :index, "
                        . 'CAST(:provenance AS JSONB)) ON CONFLICT (milestone_id, rule_id, append_index) WHERE milestone_id IS NOT NULL DO NOTHING',
                        [
                            'playthrough' => $playthroughId,
                            'milestone' => $match['milestone_id'],
                            'gamets' => $gamets,
                            'gametm' => $gametm,
                            'topic' => $append['topic'],
                            'basicText' => $append['basic_text'],
                            'basicTags' => $append['basic_tags'],
                            'advancedText' => $append['advanced_text'],
                            'advancedTags' => $append['advanced_tags'],
                            'rule' => $match['rule_id'],
                            'index' => $match['append_index'],
                            'provenance' => json_encode(
                                $match['requires'] === [] ? ['package_version' => $packageVersion]
                                    : ['package_version' => $packageVersion, 'requires' => $match['requires']],
                                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                            ),
                        ]
                    );
                }
            }
            if ($removed > 0) {
                self::dropUnsupported($connection, $playthroughId);
            }

            return ['outcome' => self::ACCEPTED, 'inserted' => count($newKeys), 'appended' => $appended, 'removed' => $removed, 'duplicates' => $duplicates];
        }, true);

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED
            ? $outcome['result']
            : ['outcome' => self::REJECTED, 'reason' => (string) ($outcome['reason'] ?? 'inactive_playthrough')];
    }

    /**
     * Matches every milestone the active playthrough already holds against the rules again and stores the appends it lacks.
     *
     * Used after an author adds, changes or turns on a rule, so it applies to
     * stages already reached. An append keeps the game time of its milestone.
     * Existing appends are never changed (append only), and rules turned off
     * since keep what they already appended until an author suppresses it.
     *
     * @param callable(list<string>, array<string, array<string, mixed>>): list<array{milestone_id: int, rule_id: string, append_index: int, append: array<string, ?string>, requires: list<string>}> $matcher
     * @return int How many appends were added; 0 without an active playthrough.
     */
    public static function reapply(callable $matcher, string $packageVersion): int
    {
        $connection = self::connection();
        $playthroughId = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthroughId)) {
            return 0;
        }
        $outcome = PlaythroughDAO::withActivePlaythrough($playthroughId, static function () use ($playthroughId, $matcher, $packageVersion): int {
            $connection = self::connection();
            $held = self::held($connection, $playthroughId);
            if ($held === []) {
                return 0;
            }
            $times = [];
            foreach ($held as $milestone) {
                $times[$milestone['milestone_id']] = [$milestone['gamets'], $milestone['gametm']];
            }
            $added = 0;
            foreach ($matcher(array_keys($held), $held) as $match) {
                [$gamets, $gametm] = $times[$match['milestone_id']];
                $append = $match['append'];
                $added += $connection->executeStatement(
                    'INSERT INTO core_oghma_update (playthrough_id, milestone_id, gamets, gametm, topic, basic_text, basic_tags, '
                    . 'advanced_text, advanced_tags, source, rule_id, append_index, provenance) VALUES (:playthrough, :milestone, '
                    . ":gamets, :gametm, :topic, :basicText, :basicTags, :advancedText, :advancedTags, 'rule', :rule, :index, "
                    . 'CAST(:provenance AS JSONB)) ON CONFLICT (milestone_id, rule_id, append_index) WHERE milestone_id IS NOT NULL DO NOTHING',
                    [
                        'playthrough' => $playthroughId,
                        'milestone' => $match['milestone_id'],
                        'gamets' => $gamets,
                        'gametm' => $gametm,
                        'topic' => $append['topic'],
                        'basicText' => $append['basic_text'],
                        'basicTags' => $append['basic_tags'],
                        'advancedText' => $append['advanced_text'],
                        'advancedTags' => $append['advanced_tags'],
                        'rule' => $match['rule_id'],
                        'index' => $match['append_index'],
                        'provenance' => json_encode(
                            $match['requires'] === [] ? ['package_version' => $packageVersion, 'reapplied' => true]
                                : ['package_version' => $packageVersion, 'reapplied' => true, 'requires' => $match['requires']],
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
                        ),
                    ]
                );
            }

            return $added;
        }, true);

        return $outcome['outcome'] === PlaythroughDAO::ACCEPTED ? (int) $outcome['result'] : 0;
    }

    /**
     * Returns, for the active playthrough, the keys of the held milestones and how many appends each rule made.
     *
     * @return array{held: array<string, true>, appends: array<string, int>}
     */
    public static function activeRuleUse(): array
    {
        $connection = self::connection();
        $playthroughId = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthroughId)) {
            return ['held' => [], 'appends' => []];
        }
        $held = array_fill_keys(array_keys(self::held($connection, $playthroughId)), true);
        $appends = [];
        foreach ($connection->fetchAllAssociative(
            "SELECT rule_id, count(*) AS n FROM core_oghma_update WHERE playthrough_id = :playthrough AND source = 'rule' GROUP BY rule_id",
            ['playthrough' => $playthroughId]
        ) as $row) {
            $appends[(string) $row['rule_id']] = (int) $row['n'];
        }

        return ['held' => $held, 'appends' => $appends];
    }

    /**
     * Returns what the World State view reads for the active playthrough, or null without one.
     *
     * held maps every held milestone key (key()) to its game time; hold_owners maps each Civil War hold with a
     * recorded change ("plugin|form_id", plugin in lower case) to the side of its newest change and when it happened.
     *
     * hold_jarls maps each hold with a recorded Jarl the same way to its newest Jarl (null: none sits) and when;
     * hold_bounties maps each hold with a recorded bounty to the newest bounty and when.
     *
     * @return array{playthrough_id: string, held: array<string, int>, hold_owners: array<string, array{side: int, gamets: int}>,
     *     hold_jarls: array<string, array{jarl: ?array{plugin: string, form_id: string}, gamets: int}>,
     *     hold_bounties: array<string, array{bounty: int, gamets: int}>}|null
     */
    public static function activeWorldState(): ?array
    {
        $connection = self::connection();
        $playthroughId = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthroughId)) {
            return null;
        }
        $owners = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT DISTINCT ON (lower(subject_plugin), subject_form_id) subject_plugin, subject_form_id, stage, gamets FROM core_game_milestone '
            . "WHERE playthrough_id = :playthrough AND kind = 'hold_owner' "
            . 'ORDER BY lower(subject_plugin), subject_form_id, gamets DESC, gametm DESC, milestone_id DESC',
            ['playthrough' => $playthroughId]
        ) as $row) {
            $owners[strtolower((string) $row['subject_plugin']) . '|' . $row['subject_form_id']] = ['side' => (int) $row['stage'], 'gamets' => (int) $row['gamets']];
        }

        $jarls = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT DISTINCT ON (lower(subject_plugin), subject_form_id) subject_plugin, subject_form_id, aliases, gamets FROM core_game_milestone '
            . "WHERE playthrough_id = :playthrough AND kind = 'hold_jarl' "
            . 'ORDER BY lower(subject_plugin), subject_form_id, gamets DESC, gametm DESC, milestone_id DESC',
            ['playthrough' => $playthroughId]
        ) as $row) {
            $jarls[strtolower((string) $row['subject_plugin']) . '|' . $row['subject_form_id']] = [
                'jarl' => self::storedJarl((string) $row['aliases']),
                'gamets' => (int) $row['gamets'],
            ];
        }
        $bounties = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT DISTINCT ON (lower(subject_plugin), subject_form_id) subject_plugin, subject_form_id, aliases, gamets FROM core_game_milestone '
            . "WHERE playthrough_id = :playthrough AND kind = 'hold_bounty' "
            . 'ORDER BY lower(subject_plugin), subject_form_id, gamets DESC, gametm DESC, milestone_id DESC',
            ['playthrough' => $playthroughId]
        ) as $row) {
            $aliases = json_decode((string) $row['aliases'], true);
            $bounties[strtolower((string) $row['subject_plugin']) . '|' . $row['subject_form_id']] = [
                'bounty' => is_array($aliases) && is_int($aliases['bounty'] ?? null) ? $aliases['bounty'] : 0,
                'gamets' => (int) $row['gamets'],
            ];
        }

        return [
            'playthrough_id' => $playthroughId,
            'held' => array_map(static fn (array $milestone): int => $milestone['gamets'], self::held($connection, $playthroughId)),
            'hold_owners' => $owners,
            'hold_jarls' => $jarls,
            'hold_bounties' => $bounties,
        ];
    }

    /**
     * Deletes the playthrough's rule appends whose required quest stages are no longer all held.
     *
     * Used after milestones are removed by a snapshot or cut by a load; the
     * caller's connection and transaction are used.
     */
    public static function dropUnsupported(Connection $connection, string $playthroughId): int
    {
        return $connection->executeStatement(
            'DELETE FROM core_oghma_update u WHERE u.playthrough_id = :playthrough AND u.provenance->\'requires\' IS NOT NULL '
            . "AND EXISTS (SELECT 1 FROM jsonb_array_elements_text(u.provenance->'requires') r(k) WHERE NOT EXISTS ("
            . "SELECT 1 FROM core_game_milestone m WHERE m.playthrough_id = u.playthrough_id AND m.kind || '|' || lower(m.subject_plugin) "
            . "|| '|' || m.subject_form_id || '|' || COALESCE(m.stage, -1) = r.k))",
            ['playthrough' => $playthroughId]
        );
    }

    /**
     * Tells whether the playthrough holds a milestone with one of these keys.
     *
     * @param list<string> $keys Milestone keys as key() builds them.
     */
    private static function holdsAny(Connection $connection, string $playthroughId, array $keys): bool
    {
        $params = ['playthrough' => $playthroughId];
        $names = [];
        foreach (array_values($keys) as $index => $key) {
            $params['k' . $index] = $key;
            $names[] = ':k' . $index;
        }

        return $connection->fetchOne(
            "SELECT 1 FROM core_game_milestone m WHERE m.playthrough_id = :playthrough AND m.kind || '|' || lower(m.subject_plugin) "
            . "|| '|' || m.subject_form_id || '|' || COALESCE(m.stage, -1) IN (" . implode(', ', $names) . ') LIMIT 1',
            $params
        ) !== false;
    }

    /**
     * Returns the side that holds a Civil War hold after its newest recorded change, or null when none is recorded.
     */
    private static function currentHoldOwner(Connection $connection, string $playthroughId, string $plugin, string $formId): ?int
    {
        $stage = $connection->fetchOne(
            "SELECT stage FROM core_game_milestone WHERE playthrough_id = :playthrough AND kind = 'hold_owner' "
            . 'AND lower(subject_plugin) = lower(:plugin) AND subject_form_id = :form ORDER BY gamets DESC, gametm DESC, milestone_id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'plugin' => $plugin, 'form' => $formId]
        );

        return $stage === false || $stage === null ? null : (int) $stage;
    }

    /**
     * Returns the newest recorded Jarl of a hold as jarlKey() writes it, or null when none is recorded.
     */
    private static function currentJarl(Connection $connection, string $playthroughId, string $plugin, string $formId): ?string
    {
        $aliases = $connection->fetchOne(
            "SELECT aliases FROM core_game_milestone WHERE playthrough_id = :playthrough AND kind = 'hold_jarl' "
            . 'AND lower(subject_plugin) = lower(:plugin) AND subject_form_id = :form ORDER BY gamets DESC, gametm DESC, milestone_id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'plugin' => $plugin, 'form' => $formId]
        );
        return is_string($aliases) ? self::jarlKey(self::storedJarl($aliases)) : null;
    }

    /**
     * Returns the Jarl a stored hold_jarl row names in its aliases, or null when none sits.
     *
     * @return array{plugin: string, form_id: string}|null
     */
    private static function storedJarl(string $aliases): ?array
    {
        $decoded = json_decode($aliases, true);
        $jarl = is_array($decoded) && is_array($decoded['jarl'] ?? null) ? $decoded['jarl'] : null;

        return $jarl === null ? null : ['plugin' => (string) ($jarl['plugin'] ?? ''), 'form_id' => (string) ($jarl['form_id'] ?? '')];
    }

    /**
     * Returns the newest recorded bounty of the player in a hold, or null when none is recorded.
     */
    private static function currentBounty(Connection $connection, string $playthroughId, string $plugin, string $formId): ?int
    {
        $aliases = $connection->fetchOne(
            "SELECT aliases FROM core_game_milestone WHERE playthrough_id = :playthrough AND kind = 'hold_bounty' "
            . 'AND lower(subject_plugin) = lower(:plugin) AND subject_form_id = :form ORDER BY gamets DESC, gametm DESC, milestone_id DESC LIMIT 1',
            ['playthrough' => $playthroughId, 'plugin' => $plugin, 'form' => $formId]
        );
        $decoded = is_string($aliases) ? json_decode($aliases, true) : null;

        return is_array($decoded) && is_int($decoded['bounty'] ?? null) ? $decoded['bounty'] : null;
    }

    /**
     * Returns a Jarl's identity for comparison: "none" when no Jarl sits, else its lower-case plugin and form ID.
     *
     * @param array{plugin: string, form_id: string}|null $jarl
     */
    private static function jarlKey(?array $jarl): string
    {
        return $jarl === null ? 'none' : strtolower((string) $jarl['plugin']) . ':' . $jarl['form_id'];
    }

    /**
     * Returns every milestone of the playthrough by its key, with what a rule may match on.
     *
     * A hold can change hands to the same side more than once; its newest change is the one kept under the key.
     *
     * @return array<string, array{milestone_id: int, log_entry: ?int, aliases: array<string, mixed>, gamets: int, gametm: int}>
     */
    private static function held(Connection $connection, string $playthroughId): array
    {
        $held = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT milestone_id, kind, subject_plugin, subject_form_id, stage, log_entry, aliases, gamets, gametm FROM core_game_milestone '
            . 'WHERE playthrough_id = :playthrough ORDER BY gamets DESC, gametm DESC, milestone_id DESC LIMIT ' . self::MAX_KNOWN,
            ['playthrough' => $playthroughId]
        ) as $row) {
            $key = self::key((string) $row['kind'], (string) $row['subject_plugin'], (string) $row['subject_form_id'], $row['stage'] === null ? null : (int) $row['stage']);
            if (isset($held[$key])) {
                continue;
            }
            $aliases = json_decode((string) $row['aliases'], true);
            $held[$key] = [
                'milestone_id' => (int) $row['milestone_id'],
                'log_entry' => $row['log_entry'] === null ? null : (int) $row['log_entry'],
                'aliases' => is_array($aliases) ? $aliases : [],
                'gamets' => (int) $row['gamets'],
                'gametm' => (int) $row['gametm'],
            ];
        }

        return $held;
    }

    /**
     * Returns a milestone's key, the same as OghmaUpdateRules::triggerKey(): kind, lower-case plugin, form ID, stage or -1.
     */
    private static function key(string $kind, string $plugin, string $formId, ?int $stage): string
    {
        return $kind . '|' . strtolower($plugin) . '|' . $formId . '|' . ($stage ?? -1);
    }

    /**
     * Returns the milestones the playthrough holds at or before a game time, for the game to compare its own state with.
     *
     * A hold is listed once, with the side of its newest change at that time: the game reports a change only when
     * the side it reads differs, so a hold taken back and then lost again is reported again.
     *
     * A hold's Jarl is listed the same way, with the Jarl of its newest change (null when none sits).
     *
     * @return array{quest_stages: list<array{plugin: string, form_id: string, stage: int}>, actor_deaths: list<array{plugin: string, form_id: string}>,
     *     hold_owners: list<array{plugin: string, form_id: string, owner: string}>,
     *     hold_jarls: list<array{plugin: string, form_id: string, jarl: ?array{plugin: string, form_id: string}}>,
     *     houses_owned: list<array{plugin: string, form_id: string}>, hold_bounties: list<array{plugin: string, form_id: string, bounty: int}>}
     */
    public static function known(string $playthroughId, int $gamets): array
    {
        $rows = self::connection()->fetchAllAssociative(
            'SELECT kind, subject_plugin, subject_form_id, stage, aliases FROM core_game_milestone '
            . 'WHERE playthrough_id = :playthrough AND gamets <= :gamets '
            . 'ORDER BY kind, lower(subject_plugin), subject_form_id, gamets, gametm, milestone_id LIMIT ' . self::MAX_KNOWN,
            ['playthrough' => $playthroughId, 'gamets' => $gamets]
        );
        $known = ['quest_stages' => [], 'actor_deaths' => [], 'hold_owners' => [], 'hold_jarls' => [], 'houses_owned' => [], 'hold_bounties' => []];
        $bounties = [];
        $owners = array_flip(OghmaUpdateRules::HOLD_OWNERS);
        $holds = [];
        $jarls = [];
        foreach ($rows as $row) {
            $subject = strtolower((string) $row['subject_plugin']) . '|' . $row['subject_form_id'];
            if ($row['kind'] === 'quest_stage') {
                $known['quest_stages'][] = ['plugin' => (string) $row['subject_plugin'], 'form_id' => (string) $row['subject_form_id'], 'stage' => (int) $row['stage']];
            } elseif ($row['kind'] === OghmaUpdateRules::KIND_HOLD_OWNER) {
                // Rows come oldest first, so the newest change of each hold is the one left.
                $holds[$subject] = $row;
            } elseif ($row['kind'] === self::KIND_HOLD_JARL) {
                $jarls[$subject] = ['plugin' => (string) $row['subject_plugin'], 'form_id' => (string) $row['subject_form_id'],
                    'jarl' => self::storedJarl((string) $row['aliases'])];
            } elseif ($row['kind'] === self::KIND_HOLD_BOUNTY) {
                $aliases = json_decode((string) $row['aliases'], true);
                $bounties[$subject] = ['plugin' => (string) $row['subject_plugin'], 'form_id' => (string) $row['subject_form_id'],
                    'bounty' => is_array($aliases) && is_int($aliases['bounty'] ?? null) ? $aliases['bounty'] : 0];
            } elseif ($row['kind'] === self::KIND_HOUSE_OWNED) {
                $known['houses_owned'][] = ['plugin' => (string) $row['subject_plugin'], 'form_id' => (string) $row['subject_form_id']];
            } elseif ($row['kind'] === 'actor_death') {
                $known['actor_deaths'][] = ['plugin' => (string) $row['subject_plugin'], 'form_id' => (string) $row['subject_form_id']];
            }
        }
        $known['hold_jarls'] = array_values($jarls);
        $known['hold_bounties'] = array_values($bounties);
        foreach ($holds as $row) {
            if (isset($owners[(int) $row['stage']])) {
                $known['hold_owners'][] = ['plugin' => (string) $row['subject_plugin'], 'form_id' => (string) $row['subject_form_id'], 'owner' => $owners[(int) $row['stage']]];
            }
        }

        return $known;
    }

    /**
     * Lists the active playthrough's milestones, newest first, with how many appends each caused.
     *
     * @return array{playthrough_id: ?string, items: list<array<string, mixed>>, has_more: bool}
     */
    public static function listActive(int $limit, int $offset): array
    {
        $limit = max(1, min(self::MAX_LIST, $limit));
        $connection = self::connection();
        $playthrough = $connection->fetchOne('SELECT playthrough_id FROM core_playthrough WHERE active');
        if (!is_string($playthrough)) {
            return ['playthrough_id' => null, 'items' => [], 'has_more' => false];
        }
        $rows = $connection->fetchAllAssociative(
            'SELECT m.milestone_id, m.kind, m.subject_plugin, m.subject_form_id, m.subject_editor_id, m.stage, m.log_entry, '
            . 'm.gamets, m.detected_by, (SELECT count(*) FROM core_oghma_update u WHERE u.milestone_id = m.milestone_id) AS appends '
            . 'FROM core_game_milestone m WHERE m.playthrough_id = :playthrough '
            . 'ORDER BY m.gamets DESC, m.milestone_id DESC LIMIT ' . ($limit + 1) . ' OFFSET ' . max(0, $offset),
            ['playthrough' => $playthrough]
        );
        $items = array_map(static fn (array $row): array => [
            'milestone_id' => (int) $row['milestone_id'],
            'kind' => (string) $row['kind'],
            'plugin' => (string) $row['subject_plugin'],
            'form_id' => (string) $row['subject_form_id'],
            'editor_id' => $row['subject_editor_id'] === null ? null : (string) $row['subject_editor_id'],
            'stage' => $row['stage'] === null ? null : (int) $row['stage'],
            'log_entry' => $row['log_entry'] === null ? null : (int) $row['log_entry'],
            'gamets' => (int) $row['gamets'],
            'detected_by' => (string) $row['detected_by'],
            'appends' => (int) $row['appends'],
        ], array_slice($rows, 0, $limit));

        return ['playthrough_id' => $playthrough, 'items' => $items, 'has_more' => count($rows) > $limit];
    }

    /**
     * Returns the connection behind the shared EntityManager.
     */
    private static function connection(): Connection
    {
        return (self::$entityManager ?? throw new LogicException('Database::boot() must be called first.'))->getConnection();
    }
}
