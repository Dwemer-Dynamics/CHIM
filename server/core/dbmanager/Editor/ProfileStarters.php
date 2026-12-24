<?php

/**
 * Starter profiles of the Profiles page. One starter ships today: the Followers profile, the "Possible followers"
 * rule that gives it to new NPCs in PotentialFollowerFaction, and the follower profile when that is empty. More
 * starters are added as data in PROFILES and RULES.
 *
 * Nothing is created on install. The page previews what Create would do, then creates only what is missing, in one
 * transaction. Each starter profile stores metadata.starter = {key, version}; a profile without that marker is never
 * changed, so a user's own "Followers" stays and the starter is named "Followers (starter)". A starter whose settings
 * still equal the shipped settings of its stored version is unedited and takes a newer shipped version; an edited one
 * is never overwritten. Starters change behaviour settings only: no prompt, connector, slot, diary connector, dynamic
 * profile or Background Life control. Existing NPCs keep their profile until the user runs Apply to existing NPCs.
 * Remove deletes the starter rules and the starter profiles no NPC, other rule or narrator uses, and clears the
 * follower profile when it pointed at a removed one. The hidden Global profile (ID 1) stays the fallback.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Editor;

use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\ProfileSettingsPreset;
use Chim\Managers\ConfigManager\ConfigManager;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class ProfileStarters
{
    public const METADATA_KEY = 'starter';

    /**
     * The shipped starters. settings holds only keys whose value differs from the built-in default, so every other
     * setting still follows Global. changes says the same in plain words for the preview.
     */
    public const PROFILES = [
        'companion' => [
            'label' => 'Followers', 'version' => 4,
            'summary' => 'Your party and possible followers: remember more and talk more.',
            'settings' => [
                'context.max_events' => 120,
                'memory.gap_memories.limit' => 3,
                'dialogue.companion_comments.chance' => 20,
                'dialogue.interjections.chance' => 15,
                'quest.npc_comments.chance' => 25,
                'dialogue.event_comments.chance' => 60,
                'dialogue.auto_greeting.enabled' => true,
                'dialogue.rechat.allow_actions' => true,
                'bgl.relation' => 'companion',
                'dialogue.private_thoughts.enabled' => true,
                'diary.auto.enabled' => true,
                'diary.auto.nearby' => false,
            ],
            'changes' => [
                'Longer history: 120 events and 3 gap memories',
                'Comments more: after fights 20%, on overheard talk 15%, on quests 25%, on game events 60%',
                'Greets you after two game days apart',
                'May sleep, toast or play a song in a Rechat follow-up',
                'Background Life treats them as a companion',
                'Private thoughts on (part of the same reply, no extra model call)',
                'Auto Diary on: after a wait in your party they write a diary entry (one extra model call each, at most 4 per wait)',
            ],
        ],
    ];

    /**
     * The settings earlier versions shipped, by starter key and version, so an unedited older starter can take the
     * current version. Version 1 is the first; add the replaced settings here when a version is bumped.
     *
     * @var array<string, array<int, array<string, mixed>>>
     */
    private const HISTORY = [
        // Version 1 kept 40 history events, which became fewer than the default once that rose to 80.
        'companion' => [1 => [
            'context.max_events' => 40, 'context.max_tokens' => 3000, 'memory.gap_memories.limit' => 3,
            'dialogue.companion_comments.chance' => 20, 'dialogue.interjections.chance' => 15, 'quest.npc_comments.chance' => 25,
            'dialogue.event_comments.chance' => 60, 'dialogue.auto_greeting.enabled' => true, 'dialogue.rechat.allow_actions' => true,
            'bgl.relation' => 'companion', 'dialogue.private_thoughts.enabled' => true, 'diary.auto.nearby' => false,
        ], 2 => [
            // Version 2 left Auto Diary off; version 3 turns it on for followers.
            'context.max_events' => 120, 'context.max_tokens' => 3000, 'memory.gap_memories.limit' => 3,
            'dialogue.companion_comments.chance' => 20, 'dialogue.interjections.chance' => 15, 'quest.npc_comments.chance' => 25,
            'dialogue.event_comments.chance' => 60, 'dialogue.auto_greeting.enabled' => true, 'dialogue.rechat.allow_actions' => true,
            'bgl.relation' => 'companion', 'dialogue.private_thoughts.enabled' => true, 'diary.auto.nearby' => false,
        ], 3 => [
            // Version 3 kept a 3,000-token history; version 4 follows the default, which rose to 10,000.
            'context.max_events' => 120, 'context.max_tokens' => 3000, 'memory.gap_memories.limit' => 3,
            'dialogue.companion_comments.chance' => 20, 'dialogue.interjections.chance' => 15, 'quest.npc_comments.chance' => 25,
            'dialogue.event_comments.chance' => 60, 'dialogue.auto_greeting.enabled' => true, 'dialogue.rechat.allow_actions' => true,
            'bgl.relation' => 'companion', 'dialogue.private_thoughts.enabled' => true, 'diary.auto.enabled' => true,
            'diary.auto.nearby' => false,
        ]],
    ];

    /**
     * The rule ladder, top first. who names the NPCs in the preview sentence. Each faction is a verified Skyrim.esm
     * FormID: PotentialFollowerFaction is the client's PlayerFollowers.h value and the rule editor's Basic shortcut.
     */
    public const RULES = [
        ['label' => 'Possible followers', 'who' => 'possible follower', 'priority' => 100, 'faction' => 'Skyrim.esm|0005C84D', 'profile' => 'companion'],
    ];

    // The starter the follower profile is set to when that is empty.
    public const FOLLOWER_STARTER = 'companion';

    private const NAME_SUFFIX = ' (starter)';
    private const MAX_NAME_TRIES = 20;

    public function __construct(private readonly Connection $connection, private readonly ConfigManager $config = new ConfigManager())
    {
    }

    /**
     * What Create and Remove would do now: each starter with its status and changes, each rule with its status and
     * how many NPCs already met it catches, the follower profile, and the revision Create and Remove must send back.
     *
     * @param array<string, mixed> $body {}
     * @return array<string, mixed>
     */
    public function preview(array $body): array
    {
        if ($body !== []) {
            throw EditError::invalid('The starter preview takes an empty JSON object.');
        }
        $state = $this->state();
        $ladder = new NpcProfileRuleLadder($this->connection);
        $known = null;
        $countsNote = null;
        $rules = [];
        foreach ($state['rules'] as $rule) {
            $matches = null;
            if ($countsNote === null) {
                try {
                    $preview = $ladder->preview(['draft' => ['faction' => $rule['faction'], 'priority' => $rule['priority']]]);
                    $known = $preview['known'];
                    $matches = $preview['draft']['matches'];
                } catch (EditError $error) {
                    // Too many NPCs to count; the rules still work for new NPCs.
                    $countsNote = $error->getMessage();
                }
            }
            $rules[] = array_diff_key($rule, ['rule_ids' => true]) + ['matches' => $matches];
        }

        return [
            'revision' => $state['revision'],
            'profiles' => array_map(static fn (array $profile): array => array_diff_key($profile, ['metadata' => true]), array_values($state['profiles'])),
            'rules' => $rules,
            'known' => $known,
            'counts_note' => $countsNote,
            'follower' => $state['follower'],
        ];
    }

    /**
     * Creates the missing starters and rules, updates unedited older starters, and sets the follower profile to the
     * follower starter when it is empty, all in one transaction, if nothing changed since the preview.
     *
     * @param array<string, mixed> $body {"expected_revision": string}
     * @return array<string, mixed>
     */
    public function create(array $body): array
    {
        $revision = self::revisionOf($body);
        $done = $this->connection->transactional(function (Connection $connection) use ($revision): array {
            $state = $this->lockedState($revision);
            $created = [];
            $updated = [];
            $ids = [];
            foreach ($state['profiles'] as $key => $profile) {
                $shipped = self::PROFILES[$key];
                $marker = [self::METADATA_KEY => ['key' => $key, 'version' => $shipped['version']]];
                if ($profile['status'] === 'missing') {
                    $metadata = $this->validated([ConfigManager::OVERRIDES_FIELD => $shipped['settings']] + $marker);
                    $ids[$key] = (int) $connection->fetchOne(
                        'INSERT INTO core_profiles (label, metadata) VALUES (?, CAST(? AS jsonb)) RETURNING id',
                        [$profile['label'], self::json($metadata)]
                    );
                    $created[] = ['key' => $key, 'id' => $ids[$key], 'label' => $profile['label']];
                    continue;
                }
                $ids[$key] = $profile['id'];
                if ($profile['status'] === 'update') {
                    // Unedited means its settings equal the older shipped ones exactly, so the whole object is replaced.
                    $metadata = array_merge($profile['metadata'], [ConfigManager::OVERRIDES_FIELD => $shipped['settings']], $marker);
                    $connection->executeStatement('UPDATE core_profiles SET metadata = CAST(? AS jsonb) WHERE id = ?', [self::json($this->validated($metadata)), $profile['id']]);
                    $updated[] = ['key' => $key, 'id' => $profile['id'], 'label' => $profile['label'], 'version' => $shipped['version']];
                }
            }

            $rules = [];
            foreach ($state['rules'] as $rule) {
                if ($rule['status'] !== 'missing') {
                    continue;
                }
                NpcProfileRuleValues::checkCreateCapacity($connection);
                $id = (int) $connection->fetchOne(
                    'INSERT INTO core_npc_profile_rule (label, enabled, priority, profile_id, faction) VALUES (?, TRUE, ?, ?, ?) RETURNING id',
                    [$rule['label'], $rule['priority'], $ids[$rule['profile']], NpcProfileRuleValues::normalize('faction', $rule['faction'])]
                );
                $rules[] = ['id' => $id, 'label' => $rule['label']];
            }

            $follower = null;
            if ($state['follower']['status'] === 'empty') {
                $follower = $ids[self::FOLLOWER_STARTER];
                $this->config->set(ConfigManager::FOLLOWER_PROFILE_ID, $follower, $state['follower_stored']);
            }

            return ['created' => $created, 'updated' => $updated, 'rules_created' => $rules, 'follower_profile_id' => $follower];
        });

        return $done + ['preview' => $this->preview([])];
    }

    /**
     * Deletes the starter rules and the starter profiles nothing else uses, and clears the follower profile when it
     * pointed at a removed starter, in one transaction, if nothing changed since the preview. Profiles still in use
     * are kept and listed with the reason.
     *
     * @param array<string, mixed> $body {"expected_revision": string}
     * @return array<string, mixed>
     */
    public function remove(array $body): array
    {
        $revision = self::revisionOf($body);
        $done = $this->connection->transactional(function (Connection $connection) use ($revision): array {
            $state = $this->lockedState($revision);
            $ruleIds = array_merge([], ...array_column($state['rules'], 'rule_ids'));
            if ($ruleIds !== []) {
                $connection->executeStatement('DELETE FROM core_npc_profile_rule WHERE id IN (?)', [$ruleIds], [ArrayParameterType::INTEGER]);
            }
            $narrators = $connection->fetchOne("SELECT 1 WHERE to_regclass('core_narrator_authored') IS NOT NULL") !== false;
            $removed = [];
            $kept = [];
            foreach ($state['profiles'] as $key => $profile) {
                $id = $profile['id'];
                if ($id === null) {
                    continue;
                }
                // The same checks as deleting a profile in the editor.
                $npcs = (int) $connection->fetchOne('SELECT COUNT(*) FROM core_npc WHERE profile_id = ?', [$id]);
                $reason = match (true) {
                    $npcs > 0 => 'npcs',
                    $connection->fetchOne('SELECT 1 FROM core_npc_profile_rule WHERE profile_id = ? LIMIT 1', [$id]) !== false => 'rules',
                    $narrators && $connection->fetchOne(
                        "SELECT 1 FROM core_narrator_authored WHERE NOT retired AND settings->'profile_id' = to_jsonb(CAST(? AS integer)) LIMIT 1",
                        [$id]
                    ) !== false => 'narrator',
                    default => null,
                };
                if ($reason !== null) {
                    $kept[] = ['key' => $key, 'id' => $id, 'label' => $profile['label'], 'reason' => $reason, 'npcs' => $npcs];
                    continue;
                }
                $connection->executeStatement('DELETE FROM core_profiles WHERE id = ? AND settings_role IS NULL', [$id]);
                $removed[] = ['key' => $key, 'id' => $id, 'label' => $profile['label']];
            }
            $cleared = in_array($state['follower']['profile_id'], array_column($removed, 'id'), true);
            if ($cleared) {
                ConfigSetting::saveValue(ConfigManager::FOLLOWER_PROFILE_ID, null, $state['follower_stored'], false);
            }

            return ['rules_removed' => count($ruleIds), 'removed' => $removed, 'kept' => $kept, 'follower_cleared' => $cleared];
        });

        return $done + ['preview' => $this->preview([])];
    }

    /**
     * Reads the starters, the rules, the follower profile and their revision.
     *
     * @return array{profiles: array<string, array<string, mixed>>, rules: list<array<string, mixed>>, follower: array<string, mixed>, follower_stored: array{present: bool, value?: mixed}, revision: string}
     */
    private function state(bool $locked = false): array
    {
        $lock = $locked ? ' FOR UPDATE' : '';
        $starterRows = $this->connection->fetchAllAssociative(
            "SELECT id, label, metadata FROM core_profiles WHERE settings_role IS NULL AND metadata -> 'starter' ->> 'key' IN (?) ORDER BY id" . $lock,
            [array_keys(self::PROFILES)],
            [ArrayParameterType::STRING]
        );
        // Labels a new starter could collide with: the shipped names and their "(starter)" forms, ignoring case.
        $labels = array_map(mb_strtolower(...), $this->connection->fetchFirstColumn(
            'SELECT label FROM core_profiles WHERE label IS NOT NULL AND ('
            . implode(' OR ', array_fill(0, count(self::PROFILES), "LOWER(label) LIKE ? ESCAPE '!'")) . ') ORDER BY id',
            array_map(static fn (array $profile): string => strtr(mb_strtolower($profile['label']), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%', array_values(self::PROFILES))
        ));
        $profiles = [];
        foreach (self::PROFILES as $key => $shipped) {
            $profiles[$key] = ['key' => $key, 'name' => $shipped['label'], 'id' => null, 'label' => null, 'version' => $shipped['version'], 'stored_version' => null,
                'status' => 'missing', 'summary' => $shipped['summary'], 'changes' => $shipped['changes'], 'metadata' => null];
        }
        foreach ($starterRows as $row) {
            $metadata = json_decode((string) $row['metadata'], true);
            $key = $metadata[self::METADATA_KEY]['key'];
            if ($profiles[$key]['id'] !== null) {
                // A copy that kept the marker is an ordinary profile; the oldest one is the starter.
                continue;
            }
            $version = $metadata[self::METADATA_KEY]['version'] ?? null;
            $version = is_int($version) ? $version : null;
            $current = self::PROFILES[$key];
            $original = $version === $current['version'] ? $current['settings'] : (self::HISTORY[$key][$version ?? 0] ?? null);
            $stored = $metadata[ConfigManager::OVERRIDES_FIELD] ?? [];
            $unedited = $original !== null && ProfileSettingsPreset::canonicalJson($stored) === ProfileSettingsPreset::canonicalJson($original);
            $profiles[$key] = [
                'id' => (int) $row['id'],
                'label' => (string) $row['label'],
                'stored_version' => $version,
                'status' => !$unedited ? 'edited' : ($version === $current['version'] ? 'ready' : 'update'),
                'metadata' => $metadata,
            ] + $profiles[$key];
        }
        foreach ($profiles as $key => $profile) {
            if ($profile['id'] === null) {
                $profiles[$key]['label'] = self::freeName(self::PROFILES[$key]['label'], $labels);
                $labels[] = mb_strtolower($profiles[$key]['label']);
            }
        }

        $ruleRows = $this->connection->fetchAllAssociative(
            'SELECT id, label, enabled, priority, profile_id, race, gender, actor_class, plugin, local_formid, faction FROM core_npc_profile_rule ORDER BY id' . $lock
        );
        $rules = [];
        foreach (self::RULES as $definition) {
            $target = $profiles[$definition['profile']]['id'];
            // An equivalent rule names the same faction alone and gives the same starter, whether it is on or off.
            $equivalent = array_filter($ruleRows, static fn (array $row): bool => $target !== null
                && (int) $row['profile_id'] === $target
                && $row['race'] === null && $row['gender'] === null && $row['actor_class'] === null && $row['plugin'] === null
                && mb_strtolower((string) $row['faction']) === mb_strtolower($definition['faction']));
            $rules[] = $definition + [
                'status' => $equivalent !== [] ? 'present' : 'missing',
                'rule_ids' => array_values(array_map(static fn (array $row): int => (int) $row['id'], $equivalent)),
            ];
        }

        $stored = ConfigSetting::readValues([ConfigManager::FOLLOWER_PROFILE_ID]);
        $followerStored = array_key_exists(ConfigManager::FOLLOWER_PROFILE_ID, $stored)
            ? ['present' => true, 'value' => $stored[ConfigManager::FOLLOWER_PROFILE_ID]] : ['present' => false];
        $followerId = $this->config->get(ConfigManager::FOLLOWER_PROFILE_ID);
        $followerId = is_int($followerId) ? $followerId : null;
        $followerLabel = $followerId === null ? false : $this->connection->fetchOne('SELECT label FROM core_profiles WHERE id = ?', [$followerId]);
        $starterId = $profiles[self::FOLLOWER_STARTER]['id'];
        $follower = [
            'starter' => self::FOLLOWER_STARTER,
            'profile_id' => $followerId,
            'label' => $followerLabel === false || $followerLabel === null ? null : (string) $followerLabel,
            'status' => $followerId === null ? 'empty' : ($followerId === $starterId ? 'starter' : 'other'),
        ];

        $revision = hash('sha256', self::json([
            array_map(static fn (array $row): array => [(int) $row['id'], (string) $row['label'], ProfileSettingsPreset::canonicalJson(json_decode((string) $row['metadata'], true))], $starterRows),
            $labels,
            array_map(static fn (array $row): array => array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, array_values($row)), $ruleRows),
            $followerStored,
        ]));

        return ['profiles' => $profiles, 'rules' => $rules, 'follower' => $follower, 'follower_stored' => $followerStored, 'revision' => $revision];
    }

    /** Takes the starter and rule locks, reads the state again and refuses when it changed since the preview. */
    private function lockedState(string $revision): array
    {
        if ($this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement("SELECT pg_advisory_xact_lock(hashtext('chim.profile-starters'), 0)");
            // The lock rule creation and reordering take, so no rule changes while the ladder is checked and written.
            $this->connection->executeStatement("SELECT pg_advisory_xact_lock(hashtext('chim.npc-profile-rule'), 0)");
            // The follower setting's own write lock, so it cannot change between this check and the write.
            $this->connection->executeStatement(
                "SELECT pg_advisory_xact_lock(hashtext('chim.config'), hashtext(CAST(:key AS text)))",
                ['key' => ConfigManager::FOLLOWER_PROFILE_ID]
            );
        }
        $state = $this->state(true);
        if (!hash_equals($state['revision'], $revision)) {
            throw EditError::conflict('Profiles or rules changed since the preview. Open the starter profiles again and check them.');
        }

        return $state;
    }

    /** Checks the starter settings the way a profile save checks them. */
    private function validated(array $metadata): array
    {
        try {
            return $this->config->validateMetadata(ConfigManager::SCOPE_PROFILE, $metadata, null) ?? $metadata;
        } catch (\InvalidArgumentException) {
            throw EditError::conflict('A shipped starter setting is not valid on this server. Nothing was changed.');
        }
    }

    /**
     * The shipped name, or "name (starter)", "name (starter 2)" … when a profile already has it, ignoring case.
     *
     * @param list<string> $taken Lowercase labels.
     */
    private static function freeName(string $label, array $taken): string
    {
        for ($index = 0; $index <= self::MAX_NAME_TRIES; $index++) {
            $candidate = match ($index) {
                0 => $label,
                1 => $label . self::NAME_SUFFIX,
                default => $label . ' (starter ' . $index . ')',
            };
            if (!in_array(mb_strtolower($candidate), $taken, true)) {
                return $candidate;
            }
        }
        throw EditError::conflict('Could not choose a free name for the ' . $label . ' starter. Rename one of your profiles.');
    }

    /** Reads the one property Create and Remove take. */
    private static function revisionOf(array $body): string
    {
        $revision = $body['expected_revision'] ?? null;
        if (array_keys($body) !== ['expected_revision'] || !is_string($revision) || preg_match('/\A[0-9a-f]{64}\z/', $revision) !== 1) {
            throw EditError::invalid('Send expected_revision: the revision of the starter preview you reviewed.');
        }

        return $revision;
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
