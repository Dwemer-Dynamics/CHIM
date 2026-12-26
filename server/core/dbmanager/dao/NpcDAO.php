<?php

/**
 * Provides Doctrine persistence operations for NPC profiles.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractNpc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\NpcDataKeys;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\NpcRegistration\NpcRegistrationRequest;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use LogicException;

class NpcDAO
{
    // metadata.kind of an object the player turned into an NPC.
    public const OBJECT_KIND = 'object';
    // metadata.private of an object NPC that only the player hears.
    public const PRIVATE_OBJECT = 'private';
    // metadata.talk_while_carried false: an object NPC the player carries is not present and never answers.
    public const TALK_WHILE_CARRIED = 'talk_while_carried';
    // The NPC setting that puts an NPC on the Background Life roster (BglDAO reads the same key).
    private const BACKGROUND_LIFE_SETTING = 'bgl.enabled';

    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /** Link an exact co-save placement to the authored profile, including when a later save reused the FF reference. */
    public static function bindCreatedActor(NpcRegistrationRequest $request, string $base, string $plugin): int
    {
        $db = self::getInstance()->entityManager->getConnection();
        return $db->transactional(static function () use ($db, $request, $base, $plugin): int {
            $scope = PlaythroughDAO::captureTimelineSession();
            if ($scope['session_id'] !== $request->sessionId) {
                throw new LogicException('Character belongs to a different load.');
            }
            $rid = $request->rid->value;
            NpcActorDAO::lockActorKey($db, NpcActor::RUNTIME_PLUGIN, $rid);
            $row = $db->fetchAssociative('SELECT * FROM core_character_creation
                WHERE creation_key=? AND playthrough_id=? AND base_formid=? FOR UPDATE',
                [$request->creationKey, $scope['playthrough_id'], $base]);
            if (!$row || ($row['bound_session'] === $request->sessionId && $row['bound_rid'] !== $rid)) {
                throw new LogicException('Invalid character placement.');
            }
            // Check ownership as well as the local ID, including on co-save reload without the menu catalog.
            $recipe = json_decode($row['recipe'], true, 16, JSON_THROW_ON_ERROR);
            $owner = str_starts_with($recipe['face'], 'donor/') || !str_contains($recipe['face'], ':')
                ? 'chim.esp' : explode(':', $recipe['face'], 2)[0];
            if ($owner !== $plugin) {
                throw new LogicException('Character base plugin mismatch.');
            }
            $id = (int) $row['character_id'];
            if ($row['bound_rid'] && $row['bound_rid'] !== $rid) {
                $db->executeStatement("DELETE FROM core_npc_actor WHERE plugin='' AND character_id=? AND refid=?", [$id, $row['bound_rid']]);
            }
            $db->executeStatement("INSERT INTO core_npc_actor
                (plugin, refid, character_id, name, race, gender, actor_class, base_plugin, base_formid)
                VALUES ('', ?, ?, ?, ?, ?, ?, ?, ?)
                ON CONFLICT (plugin,refid) DO UPDATE SET character_id=EXCLUDED.character_id, name=EXCLUDED.name,
                race=EXCLUDED.race, gender=EXCLUDED.gender, actor_class=EXCLUDED.actor_class,
                base_plugin=EXCLUDED.base_plugin, base_formid=EXCLUDED.base_formid, template_plugin=NULL, template_formid=NULL",
                [$rid, $id, $request->name, $request->race, $request->gender, $request->actorClass, $plugin, $base]);
            if ($row['bound_session'] === null) {
                $metadata = self::decodeMetadata($db->fetchOne('SELECT metadata FROM core_npc WHERE character_id=? FOR UPDATE', [$id]));
                $metadata['settings']['bgl.enabled'] = $recipe['background'];
                $db->executeStatement('UPDATE core_npc SET metadata=? WHERE character_id=?', [$metadata, $id], [0 => Types::JSON]);
            }
            $db->executeStatement('UPDATE core_character_creation SET bound_session=?, bound_rid=? WHERE character_id=?',
                [$request->sessionId, $rid, $id]);
            return $id;
        });
    }

    public static function find(int $characterId): ?AbstractNpc
    {
        return self::getInstance()->getRepository()->find($characterId);
    }

    /** @return array<int, AbstractNpc> */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    /**
     * Returns the number of persisted NPCs.
     */
    public static function count(): int
    {
        return self::getInstance()->getRepository()->count([]);
    }

    /**
     * Creates an NPC and links it to an actor reference, unless the reference already belongs to an NPC.
     *
     * Both rows are written in one transaction. The actor insert skips a
     * reference that another request linked first; the transaction is then
     * rolled back, which also removes the NPC just created, and the existing
     * owner is returned instead. character_id is generated by the database.
     *
     * @param list<string> $factionKeys The new NPC's factions as profile rules name them (NpcProfileRuleDAO::selection()).
     * @return array{character_id: int, created: bool}
     * @throws LogicException When the reference is neither inserted nor found, which means broken data.
     */
    public static function createWithActor(
        int $createdGamets,
        string $name,
        string $plugin,
        string $refId,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $basePlugin,
        ?string $baseFormid,
        ?string $templatePlugin = null,
        ?string $templateFormid = null,
        array $factionKeys = []
    ): array {
        $connection = self::getInstance()->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            // The key's advisory lock comes before its row, as for every other actor writer, so they cannot deadlock.
            NpcActorDAO::lockActorKey($connection, $plugin, $refId);
            $owner = $connection->fetchOne(
                'SELECT character_id FROM core_npc_actor WHERE plugin = :plugin AND refid = :refId',
                ['plugin' => $plugin, 'refId' => $refId]
            );
            if ($owner !== false) {
                $connection->commit();

                return ['character_id' => (int) $owner, 'created' => false];
            }
            $runtime = $plugin === NpcActor::RUNTIME_PLUGIN;
            $characterId = self::insertRegisteredNpc(
                $connection, $name, $createdGamets, $race, $gender, $actorClass,
                $runtime ? $templatePlugin : $basePlugin,
                $runtime ? $templateFormid : $baseFormid,
                $factionKeys
            );
            $inserted = $connection->executeStatement(
                'INSERT INTO core_npc_actor '
                . '(character_id, plugin, refid, name, race, gender, actor_class, base_plugin, base_formid, template_plugin, template_formid) '
                . 'VALUES (:characterId, :plugin, :refId, :name, :race, :gender, :actorClass, :basePlugin, :baseFormid, '
                . ':templatePlugin, :templateFormid) '
                . 'ON CONFLICT (plugin, refid) DO NOTHING',
                [
                    'characterId' => $characterId,
                    'plugin' => $plugin,
                    'refId' => $refId,
                    'name' => $name,
                    'race' => $race,
                    'gender' => $gender,
                    'actorClass' => $actorClass,
                    'basePlugin' => $basePlugin,
                    'baseFormid' => $baseFormid,
                    'templatePlugin' => $templatePlugin,
                    'templateFormid' => $templateFormid,
                ]
            );
            if ($inserted === 1) {
                NpcBiographyApplicationDAO::applyNew(
                    $connection, $characterId, $plugin, $refId,
                    $runtime ? $templatePlugin : $basePlugin,
                    $runtime ? $templateFormid : $baseFormid
                );
                $connection->commit();

                return ['character_id' => $characterId, 'created' => true];
            }
            $connection->rollBack();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }

        // Another request linked the reference first; its NPC is the answer.
        $owner = $connection->fetchOne(
            'SELECT character_id FROM core_npc_actor WHERE plugin = :plugin AND refid = :refId',
            ['plugin' => $plugin, 'refId' => $refId]
        );
        if ($owner === false) {
            throw new LogicException("Actor {$plugin}/{$refId} was neither inserted nor found.");
        }

        return ['character_id' => (int) $owner, 'created' => false];
    }

    /**
     * Finds or creates the NPC of an actor created at run time, stored under the empty plugin with its full rid.
     *
     * A link with the same name is the same actor. A link with another name
     * means the game reused the FormID: a new NPC is created at $createdGamets
     * and the link moves to it, remembering the previous NPC and name for
     * information; a load never moves it back. The previous NPC keeps its
     * data. A rid never linked is created as in createWithActor().
     *
     * @return array{character_id: int, created: bool, replaced_character_id: int|null}
     */
    public static function registerRuntimeActor(
        int $createdGamets,
        string $name,
        string $rid,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $basePlugin,
        ?string $baseFormid,
        ?string $templatePlugin,
        ?string $templateFormid,
        array $factionKeys = []
    ): array {
        $connection = self::getInstance()->entityManager->getConnection();
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
        $key = ['plugin' => NpcActor::RUNTIME_PLUGIN, 'refId' => $rid];

        $connection->beginTransaction();
        try {
            // The key's advisory lock comes before its row, as for every other actor writer, so they cannot deadlock.
            NpcActorDAO::lockActorKey($connection, NpcActor::RUNTIME_PLUGIN, $rid);
            $current = $connection->fetchAssociative(
                'SELECT a.character_id, a.name, EXISTS (
                    SELECT 1 FROM core_character_creation c WHERE c.character_id=a.character_id AND c.creation_key IS NOT NULL
                ) AS created_actor FROM core_npc_actor a WHERE a.plugin = :plugin AND a.refid = :refId' . $lock,
                $key
            );
            // A reused FF ID with a matching name must never take over a creator profile.
            if ($current === false || (!$current['created_actor'] && (string) $current['name'] === $name)) {
                $connection->commit();
                if ($current !== false) {
                    return ['character_id' => (int) $current['character_id'], 'created' => false, 'replaced_character_id' => null];
                }
                $registration = self::createWithActor(
                    $createdGamets,
                    $name,
                    NpcActor::RUNTIME_PLUGIN,
                    $rid,
                    $race,
                    $gender,
                    $actorClass,
                    $basePlugin,
                    $baseFormid,
                    $templatePlugin,
                    $templateFormid,
                    $factionKeys
                );

                return $registration + ['replaced_character_id' => null];
            }

            $characterId = self::insertRegisteredNpc(
                $connection, $name, $createdGamets, $race, $gender, $actorClass, $templatePlugin, $templateFormid, $factionKeys
            );
            // The descriptive fields belong to the new actor, so they are replaced, not filled.
            $connection->executeStatement(
                'UPDATE core_npc_actor SET character_id = :characterId, name = :name, race = :race, gender = :gender, '
                . 'actor_class = :actorClass, base_plugin = :basePlugin, base_formid = :baseFormid, '
                . 'template_plugin = :templatePlugin, template_formid = :templateFormid, '
                . 'replaced_character_id = :replaced, replaced_name = :replacedName '
                . 'WHERE plugin = :plugin AND refid = :refId',
                $key + [
                    'characterId' => $characterId,
                    'name' => $name,
                    'race' => $race,
                    'gender' => $gender,
                    'actorClass' => $actorClass,
                    'basePlugin' => $basePlugin,
                    'baseFormid' => $baseFormid,
                    'templatePlugin' => $templatePlugin,
                    'templateFormid' => $templateFormid,
                    'replaced' => (int) $current['character_id'],
                    'replacedName' => $current['name'],
                ]
            );
            NpcBiographyApplicationDAO::applyNew(
                $connection, $characterId, NpcActor::RUNTIME_PLUGIN, $rid, $templatePlugin, $templateFormid
            );
            $connection->commit();

            return ['character_id' => $characterId, 'created' => true, 'replaced_character_id' => (int) $current['character_id']];
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Sets the initial profile only as part of the new NPC row, inside the actor transaction.
     *
     * A dragon (a race whose editor ID names a dragon, or Alduin's; not a dragon
     * priest) starts with the dragon voice filter, which its editor can change.
     */
    private static function insertRegisteredNpc(
        Connection $connection,
        string $name,
        int $createdGamets,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $plugin,
        ?string $formid,
        array $factionKeys
    ): int {
        [$profile, $parameters, $types] = NpcProfileRuleDAO::selection(
            $connection, $race, $gender, $actorClass, $plugin, $formid, $factionKeys
        );
        $raceId = strtolower($race ?? '');
        $dragon = (str_contains($raceId, 'dragon') && !str_contains($raceId, 'dragonpriest')) || $raceId === 'alduinrace';

        return (int) $connection->fetchOne(
            'INSERT INTO core_npc (canonical_name, created_gamets, profile_id, voicefilter) '
            . 'VALUES (:name, :createdGamets, ' . $profile . ', :voiceFilter) RETURNING character_id',
            ['name' => $name, 'createdGamets' => $createdGamets, 'voiceFilter' => $dragon ? 'dragon' : null] + $parameters,
            $types
        );
    }

    /**
     * Returns the stored voice name of an NPC, or null when it is empty or the NPC does not exist.
     *
     * Read straight from the table, so a voice filled after the NPC entity was loaded is seen.
     */
    public static function findVoiceId(int $characterId): ?string
    {
        $voiceId = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT voiceid FROM core_npc WHERE character_id = :characterId',
            ['characterId' => $characterId]
        );

        return is_string($voiceId) && trim($voiceId) !== '' ? $voiceId : null;
    }

    /** Reads current simulation goals without reusing a previously hydrated NPC. */
    public static function findBackgroundLifeGoals(int $characterId): ?string
    {
        $goals = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT background_life_goals FROM core_npc WHERE character_id = :characterId',
            ['characterId' => $characterId]
        );

        return is_string($goals) ? $goals : null;
    }

    /**
     * Returns only the two public texts of these NPCs, as stored, by character_id; an NPC that does not exist is left out.
     *
     * No other column is read, so nothing private about the NPC can reach the caller.
     *
     * @param list<int> $characterIds
     * @return array<int, array{public_summary: ?string, public_appearance: ?string}>
     */
    public static function findPublicProfiles(array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = self::getInstance()->entityManager->getConnection()->fetchAllAssociative(
            'SELECT character_id, public_summary, public_appearance FROM core_npc WHERE character_id IN (:ids)',
            ['ids' => $characterIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $profiles = [];
        foreach ($rows as $row) {
            $profiles[(int) $row['character_id']] = [
                'public_summary' => is_string($row['public_summary']) ? $row['public_summary'] : null,
                'public_appearance' => is_string($row['public_appearance']) ? $row['public_appearance'] : null,
            ];
        }

        return $profiles;
    }

    /**
     * Returns registered NPCs by name, then character_id, as {character_id, canonical_name}; only ids and names are read.
     *
     * $nameContains filters by a case-insensitive part of the name ('' lists every NPC). $exact matches the whole name
     * instead, ignoring case.
     *
     * @return list<array{character_id: int, canonical_name: string}>
     */
    public static function listNames(string $nameContains, bool $exact, int $limit, int $offset): array
    {
        $parameters = ['limit' => $limit, 'offset' => $offset];
        $where = '';
        if ($exact) {
            $where = 'WHERE lower(canonical_name) = :name ';
            $parameters['name'] = mb_strtolower($nameContains);
        } elseif ($nameContains !== '') {
            $where = "WHERE lower(canonical_name) LIKE :name ESCAPE '\\' ";
            $parameters['name'] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($nameContains)) . '%';
        }
        $rows = self::getInstance()->entityManager->getConnection()->fetchAllAssociative(
            'SELECT character_id, canonical_name FROM core_npc ' . $where
            . 'ORDER BY lower(canonical_name), character_id LIMIT :limit OFFSET :offset',
            $parameters,
            ['limit' => Types::INTEGER, 'offset' => Types::INTEGER]
        );

        return array_map(
            static fn (array $row): array => ['character_id' => (int) $row['character_id'], 'canonical_name' => (string) $row['canonical_name']],
            $rows
        );
    }

    /**
     * Returns the stored voicefilter column of an NPC as it is, or null when it is NULL or the NPC does not exist.
     */
    public static function findVoiceFilter(int $characterId): ?string
    {
        $voiceFilter = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT voicefilter FROM core_npc WHERE character_id = :characterId',
            ['characterId' => $characterId]
        );

        return is_string($voiceFilter) ? $voiceFilter : null;
    }

    /**
     * Returns the Custom text of an NPC (core_npc_custom), or null when it has none.
     */
    public static function findCustom(int $characterId): ?string
    {
        return self::readCustoms(self::getInstance()->entityManager->getConnection(), [$characterId])[$characterId] ?? null;
    }

    /**
     * Returns the Custom text of each of these NPCs that has one, by character_id, read on the given connection.
     *
     * @param list<int> $characterIds
     * @return array<int, string>
     */
    public static function readCustoms(Connection $connection, array $characterIds): array
    {
        if ($characterIds === []) {
            return [];
        }
        $rows = $connection->fetchAllKeyValue(
            'SELECT character_id, custom FROM core_npc_custom WHERE character_id IN (:ids)',
            ['ids' => $characterIds],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $customs = [];
        foreach ($rows as $characterId => $custom) {
            $customs[(int) $characterId] = (string) $custom;
        }

        return $customs;
    }

    /**
     * Replaces the Custom text of exactly this NPC on the given connection; null deletes it.
     *
     * The caller checks the text (NpcProfileValues::validateCustom()) and owns
     * the transaction, so Custom is written together with the NPC's record.
     */
    public static function writeCustom(Connection $connection, int $characterId, ?string $custom): void
    {
        if ($custom === null) {
            $connection->executeStatement('DELETE FROM core_npc_custom WHERE character_id = :id', ['id' => $characterId]);

            return;
        }
        $connection->executeStatement(
            'INSERT INTO core_npc_custom (character_id, custom) VALUES (:id, :custom) '
            . 'ON CONFLICT (character_id) DO UPDATE SET custom = EXCLUDED.custom',
            ['id' => $characterId, 'custom' => $custom]
        );
    }

    /**
     * Returns the inventory stored in extended_data for an NPC, or null when none is stored.
     *
     * Only that key is read, so the rest of the row is not loaded.
     *
     * @return array<string, mixed>|null
     */
    public static function findInventory(int $characterId): ?array
    {
        $stored = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT extended_data -> CAST(:key AS text) FROM core_npc WHERE character_id = :characterId',
            ['key' => NpcDataKeys::EXTENDED_INVENTORY, 'characterId' => $characterId]
        );
        $inventory = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($inventory) ? $inventory : null;
    }

    /**
     * Merges $state into extended_data.state and, when given, replaces extended_data.inventory, in one UPDATE.
     *
     * Keys of the stored state that $state does not name stay as they are, and
     * other extended_data keys are not touched, so other writers keep their changes.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed>|null $inventory
     */
    public static function storeGameState(int $characterId, array $state, ?array $inventory): void
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
        $base = "CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data ELSE '{}'::jsonb END";
        $parts = [$base];
        $params = ['characterId' => $characterId];
        if ($state !== []) {
            $key = NpcDataKeys::EXTENDED_STATE;
            $parts[] = "jsonb_build_object('{$key}', (CASE WHEN jsonb_typeof(extended_data -> '{$key}') = 'object' "
                . "THEN extended_data -> '{$key}' ELSE '{}'::jsonb END) || CAST(:state AS jsonb))";
            $params['state'] = json_encode($state, $flags);
        }
        if ($inventory !== null) {
            $parts[] = "jsonb_build_object('" . NpcDataKeys::EXTENDED_INVENTORY . "', CAST(:inventory AS jsonb))";
            $params['inventory'] = json_encode($inventory, $flags);
        }
        if (count($parts) === 1) {
            return;
        }
        self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_npc SET extended_data = ' . implode(' || ', $parts) . ' WHERE character_id = :characterId',
            $params
        );
    }

    /**
     * Returns the race stored for an NPC's actor at registration.
     *
     * The lowest plugin and refid is used when the NPC has several actors.
     * Historical faction lists in extended_data are not read.
     *
     * @return array{race: ?string}
     */
    public static function findKnowledgeFacts(int $characterId): array
    {
        $race = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT a.race FROM core_npc_actor a WHERE a.character_id = :characterId AND a.race IS NOT NULL '
            . 'ORDER BY a.plugin, a.refid LIMIT 1',
            ['characterId' => $characterId]
        );

        return ['race' => is_string($race) ? $race : null];
    }

    /**
     * Turns this NPC's own individual memory bank on or off.
     *
     * On stores the integer 1. Off removes the key. No profile or global value is written or read.
     */
    public static function setIndividualMemoryEnabled(int $characterId, bool $enabled): void
    {
        $connection = self::getInstance()->entityManager->getConnection();
        if ($enabled) {
            $connection->executeStatement(
                "UPDATE core_npc SET extended_data = jsonb_set("
                . "CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data ELSE '{}'::jsonb END, "
                . "'{" . MemoryDAO::INDIVIDUAL_MEMORY_KEY . "}', '1'::jsonb, true) WHERE character_id = :id",
                ['id' => $characterId]
            );

            return;
        }
        $connection->executeStatement(
            "UPDATE core_npc SET extended_data = CASE WHEN jsonb_typeof(extended_data) = 'object' "
            . "THEN extended_data - '" . MemoryDAO::INDIVIDUAL_MEMORY_KEY . "' ELSE extended_data END WHERE character_id = :id",
            ['id' => $characterId]
        );
    }

    /**
     * Tells whether this NPC alone has the individual memory bank on.
     */
    public static function individualMemoryEnabled(int $characterId): bool
    {
        return MemoryDAO::npcIndividualMemoryEnabled($characterId);
    }

    /**
     * Returns the NPC's middle-term summaries keyed by the gamets they reach, oldest first.
     *
     * Keys that are not game times, and values that are not text, are left out.
     *
     * @return array<int, string>
     */
    public static function findMiddleTermMemory(int $characterId): array
    {
        $stored = self::getInstance()->entityManager->getConnection()->fetchOne(
            "SELECT extended_data->'middle_term_memory' FROM core_npc WHERE character_id = :characterId",
            ['characterId' => $characterId]
        );

        return self::decodeSummaries($stored);
    }

    /**
     * Reads stored middle-term JSON into summaries keyed by gamets, oldest first; anything else is ignored.
     *
     * @return array<int, string>
     */
    private static function decodeSummaries(mixed $stored): array
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        $summaries = [];
        foreach (is_array($decoded) ? $decoded : [] as $gamets => $text) {
            if (preg_match('/^[0-9]+$/', (string) $gamets) === 1 && is_string($text)) {
                $summaries[(int) $gamets] = $text;
            }
        }
        ksort($summaries);

        return $summaries;
    }

    /**
     * Replaces the NPC's middle-term summaries, only if its newest summary still reaches $expectedLastGamets.
     *
     * Only extended_data.middle_term_memory changes, in one UPDATE, so other
     * writers of the NPC row keep their changes. -1 means the NPC had no
     * summary. Returns false when the NPC moved on in the meantime (another
     * run wrote first, or a save was loaded), and nothing is changed then.
     *
     * @param array<int, string> $summaries
     */
    public static function replaceMiddleTermMemory(int $characterId, int $expectedLastGamets, array $summaries): bool
    {
        $updated = self::getInstance()->entityManager->getConnection()->executeStatement(
            "UPDATE core_npc n SET extended_data = jsonb_set("
            . "CASE WHEN jsonb_typeof(n.extended_data) = 'object' THEN n.extended_data ELSE '{}'::jsonb END, "
            . "'{middle_term_memory}', CAST(:summaries AS jsonb)) "
            . 'WHERE n.character_id = :characterId AND ' . self::middleTermCursorSql() . ' = :expected',
            [
                'characterId' => $characterId,
                'expected' => $expectedLastGamets,
                'summaries' => json_encode((object) $summaries, JSON_THROW_ON_ERROR),
            ]
        );

        return $updated === 1;
    }

    /**
     * Captures the middle-term work of one NPC in the worker's shared-control capture transaction, or null when it does not qualify.
     *
     * Transaction-neutral: runs in Playthrough::captureWorkerControl()'s
     * transaction and never begins or ends one. Picks one eligible current
     * actor endpoint deterministically (lowest plugin/refid), then locks in
     * the common order: actor key advisory lock, actor row, character row,
     * profile row, NPC defaults profile row. Returns the exact endpoint (key and owner), the name,
     * profile and middle-term setting of each level used (the NPC defaults one
     * only when no NPC or profile override decides), the raw stored summaries and the cursor,
     * all read with plain SQL so no cached entity can hide a change. Null when
     * no eligible endpoint is left, the NPC is inactive or middle-term memory
     * is off for it, or its cursor is no longer $candidateCursor.
     *
     * @param array<string, mixed> $control The captured control values (control_revision and playthrough_id).
     * @return array<string, mixed>|null
     */
    public static function captureMiddleTermWork(array $control, int $characterId, bool $globalEnabled, int $candidateCursor): ?array
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $key = $connection->fetchAssociative(
            'SELECT a.plugin, a.refid FROM core_npc_actor a WHERE a.character_id = :characterId ORDER BY a.plugin, a.refid LIMIT 1',
            ['characterId' => $characterId]
        );
        if ($key === false) {
            return null;
        }
        $state = self::lockMiddleTermState($connection, (string) $key['plugin'], (string) $key['refid'], $characterId, $globalEnabled);
        if ($state === null || $state['cursor'] !== $candidateCursor) {
            return null;
        }

        return $state + ['global_enabled' => $globalEnabled];
    }

    /**
     * Publishes a captured middle-term summary inside the worker's guarded publication; returns whether it was written.
     *
     * Transaction-neutral: runs in Playthrough::withCurrentWorkerCapture()'s
     * transaction, which already checked the captured control values. Takes
     * the same locks as the capture, in the same order, then the captured
     * memory rows in ID order, and requires the exact original endpoint
     * (same key and owner, still eligible, even when another body
     * of the same character would be), the same name, profile, settings and
     * stored summaries, the original cursor, and the same memories with the
     * same times and texts. $currentMemories re-reads the memories the
     * summary would now be built from (the worker's unchanged selection); it
     * must give exactly the captured ones. Only then is the original cursor
     * CAS written, on the same connection. Nothing is written otherwise.
     *
     * @param array<string, mixed> $control The captured control values (control_revision and playthrough_id).
     * @param array<string, mixed> $work What captureMiddleTermWork() returned.
     * @param list<array{id: int, gamets: int, text: string}> $memories The captured input memories.
     * @param callable(): list<array{id: int, gamets: int, text: string}> $currentMemories
     * @param array<int, string> $summaries
     */
    public static function commitMiddleTermWork(array $control, array $work, array $memories, callable $currentMemories, bool $globalEnabled, array $summaries): bool
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $endpoint = $work['endpoint'];
        $state = self::lockMiddleTermState(
            $connection, $endpoint['plugin'], $endpoint['refid'], $endpoint['character_id'], $work['global_enabled']
        );
        if ($state === null || $globalEnabled !== $work['global_enabled']) {
            return false;
        }
        foreach (['endpoint', 'name', 'profile_id', 'own_setting', 'profile_setting', 'defaults_setting', 'stored_summaries', 'cursor'] as $field) {
            if ($state[$field] !== $work[$field]) {
                return false;
            }
        }
        $ids = array_column($memories, 'id');
        $locked = $ids === [] ? [] : $connection->fetchAllAssociative(
            'SELECT id, gamets, text FROM core_memory WHERE id IN (:ids) ORDER BY id FOR SHARE',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::INTEGER]
        );
        $byId = [];
        foreach ($locked as $row) {
            $byId[(int) $row['id']] = ['id' => (int) $row['id'], 'gamets' => (int) $row['gamets'], 'text' => (string) $row['text']];
        }
        foreach ($memories as $memory) {
            if (($byId[$memory['id']] ?? null) !== $memory) {
                return false;
            }
        }
        if ($currentMemories() !== $memories) {
            return false;
        }

        return self::replaceMiddleTermMemory($endpoint['character_id'], $work['cursor'], $summaries);
    }

    /**
     * Locks one actor endpoint and its character for middle-term work and returns their raw values, or null when not eligible.
     *
     * Lock order after the caller's control lock: actor key advisory lock,
     * actor row (shared), character row (FOR UPDATE, since the publication
     * writes it), profile row (shared), then the NPC defaults profile row
     * (shared). The NPC defaults setting is captured only when it decides
     * (neither the NPC nor the profile holds a valid override), so an edit of
     * any deciding level between capture and publication is seen, while a
     * defaults edit under an explicit override is not. The endpoint must still be linked to
     * $characterId and the character must pass the shared middle-term
     * eligibility condition.
     *
     * @return array<string, mixed>|null
     */
    private static function lockMiddleTermState(
        Connection $connection,
        string $plugin,
        string $refId,
        int $characterId,
        bool $globalEnabled
    ): ?array {
        NpcActorDAO::lockActorKey($connection, $plugin, $refId);
        $actor = $connection->fetchAssociative(
            'SELECT a.character_id FROM core_npc_actor a WHERE a.plugin = :plugin AND a.refid = :refId FOR SHARE',
            ['plugin' => $plugin, 'refId' => $refId]
        );
        if ($actor === false || (int) $actor['character_id'] !== $characterId) {
            return null;
        }
        // Lock the NPC, then its profile, before reading either, so the values below are the ones held.
        $profileId = $connection->fetchOne('SELECT n.profile_id FROM core_npc n WHERE n.character_id = :characterId FOR UPDATE', ['characterId' => $characterId]);
        if ($profileId === false) {
            return null;
        }
        $connection->executeQuery(
            'SELECT 1 FROM core_profiles WHERE id = CAST(:profile AS integer) FOR SHARE',
            ['profile' => $profileId]
        )->free();
        $connection->executeQuery(
            'SELECT 1 FROM core_profiles WHERE settings_role = :role FOR SHARE',
            ['role' => ConfigManager::NPC_DEFAULTS_ROLE]
        )->free();
        // Each level's value as the eligibility test reads it, so a change to any spelling of the key is seen.
        // The NPC defaults value decides, and so is captured, only when neither the NPC nor its assigned profile holds a valid override; otherwise it reads as NULL, so a defaults edit
        // cannot cancel work an explicit override decides.
        $npc = $connection->fetchAssociative(
            'SELECT n.canonical_name, n.profile_id, lvl.own_setting, lvl.profile_setting, '
            . 'CASE WHEN lvl.own_setting IS NULL AND lvl.profile_setting IS NULL THEN '
            . MemoryDAO::npcDefaultsOverride() . ' END AS defaults_setting, '
            . "COALESCE(n.extended_data->'middle_term_memory', 'null'::jsonb)::text AS stored_summaries, "
            . self::middleTermCursorSql() . ' AS cursor FROM core_npc n '
            . 'LEFT JOIN core_profiles p ON p.id = n.profile_id '
            . 'CROSS JOIN LATERAL (SELECT ' . MemoryDAO::middleTermOverride('n') . ' AS own_setting, '
            . MemoryDAO::middleTermOverride('p') . ' AS profile_setting) lvl '
            . 'WHERE n.character_id = :characterId AND ' . MemoryDAO::middleTermEligibleSql(),
            ['characterId' => $characterId, 'globalEnabled' => $globalEnabled ? 'true' : 'false']
        );
        if ($npc === false) {
            return null;
        }

        return [
            'endpoint' => [
                'plugin' => $plugin,
                'refid' => $refId,
                'character_id' => $characterId,
            ],
            'name' => (string) $npc['canonical_name'],
            'profile_id' => $npc['profile_id'] === null ? null : (int) $npc['profile_id'],
            'own_setting' => $npc['own_setting'],
            'profile_setting' => $npc['profile_setting'],
            'defaults_setting' => $npc['defaults_setting'],
            'stored_summaries' => (string) $npc['stored_summaries'],
            'cursor' => (int) $npc['cursor'],
            'summaries' => self::decodeSummaries($npc['stored_summaries']),
        ];
    }

    /**
     * Returns the SQL for the gamets the newest middle-term summary of row "n" reaches, or -1 without summaries.
     */
    private static function middleTermCursorSql(): string
    {
        return "COALESCE((SELECT MAX(k::bigint) FROM jsonb_object_keys("
            . "CASE WHEN jsonb_typeof(n.extended_data->'middle_term_memory') = 'object' "
            . "THEN n.extended_data->'middle_term_memory' ELSE '{}'::jsonb END) k WHERE k ~ '^[0-9]+$'), -1)";
    }

    /**
     * Overwrites the NPC's name and the name of one of its actor links, and returns the NPC's name before.
     *
     * Both rows are written in one transaction, with the NPC row locked (FOR
     * UPDATE on PostgreSQL) so two renames of the same NPC cannot interleave.
     * Returns null, and changes nothing, when the NPC does not exist.
     */
    public static function rename(int $characterId, string $plugin, string $refId, string $name): ?string
    {
        return self::getInstance()->entityManager->getConnection()->transactional(
            static fn (): ?string => self::renameInTransaction($characterId, $plugin, $refId, $name)
        );
    }

    /**
     * Does rename() in the caller's transaction, which it never begins, commits or rolls back.
     */
    private static function renameInTransaction(int $characterId, string $plugin, string $refId, string $name): ?string
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
        $stored = $connection->fetchOne(
            'SELECT canonical_name FROM core_npc WHERE character_id = :characterId' . $lock,
            ['characterId' => $characterId]
        );
        if ($stored === false) {
            return null;
        }
        $connection->executeStatement(
            'UPDATE core_npc SET canonical_name = :name WHERE character_id = :characterId',
            ['name' => $name, 'characterId' => $characterId]
        );
        $connection->executeStatement(
            'UPDATE core_npc_actor SET name = :name WHERE character_id = :characterId AND plugin = :plugin AND refid = :refId',
            ['name' => $name, 'characterId' => $characterId, 'plugin' => $plugin, 'refId' => $refId]
        );

        return (string) $stored;
    }

    /** Save only the stable voice name. A runtime FormID can change with load order. */
    public static function fillMissingVoice(int $characterId, ?string $voiceId): void {
        if ($voiceId !== null) {
            self::getInstance()->entityManager->getConnection()->executeStatement(
                "UPDATE core_npc SET voiceid = COALESCE(NULLIF(voiceid, ''), :voiceId) WHERE character_id = :characterId",
                ['voiceId' => $voiceId, 'characterId' => $characterId]
            );
        }
    }

    /**
     * Sets metadata.active and metadata.activation_reason under a row lock, and returns the result.
     *
     * Like the voice type, the metadata JSON is read and written back under a
     * row lock, so other keys are kept and two requests cannot both activate
     * it with different reasons. A missing NPC is reported inactive.
     *
     * @return array{active: bool, reason: string|null}
     */
    public static function activate(int $characterId, string $reason, bool $active = true): array
    {
        return self::getInstance()->entityManager->getConnection()->transactional(
            static fn (): array => self::activateInTransaction($characterId, $reason, $active)
        );
    }

    /**
     * Does activate() in the caller's transaction, which it never begins, commits or rolls back.
     *
     * @return array{active: bool, reason: string|null}
     */
    private static function activateInTransaction(int $characterId, string $reason, bool $active = true): array
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
        $stored = $connection->fetchOne(
            'SELECT metadata FROM core_npc WHERE character_id = :characterId' . $lock,
            ['characterId' => $characterId]
        );
        if ($stored === false) {
            return ['active' => false, 'reason' => null];
        }
        $metadata = self::decodeMetadata($stored);
        // Discovery follows the current client policy until the player explicitly toggles AI.
        $current = self::activationOf($metadata);
        // Only the player's activation can release a manual off, even during plugin uninstall.
        if ($current['reason'] === 'manual_off' && $reason !== 'manual') {
            return $current;
        }
        $explicit = in_array($current['reason'], ['manual', 'plugin'], true);
        if (($explicit && in_array($reason, ['policy', 'inactive'], true)) ||
            ($active && $current['active']) || (!$active && !$current['active'] && $current['reason'] === $reason)) {
            return $current;
        }
        $metadata['active'] = $active;
        $metadata['activation_reason'] = $reason;
        $connection->update(
            'core_npc',
            ['metadata' => $metadata],
            ['character_id' => $characterId],
            ['metadata' => Types::JSON]
        );

        return self::activationOf($metadata);
    }

    /**
     * Marks an NPC as an object the player turned into an NPC, filling its biography and voice where still empty.
     *
     * metadata.kind becomes "object". Background Life is switched off in the
     * NPC's own settings unless the user already chose a value, so it is never
     * enrolled automatically. lock_profile 1 and dynamic_profile 0 keep the
     * biography writers from rewriting the authored text. $replaceBio writes
     * $bio over a biography template applied at creation; otherwise it only
     * fills an empty one. metadata.private records whether only the player
     * hears it. It is taken from the plugin on the first registration only;
     * after that the NPC editor owns it (with talk_while_carried), and every
     * registration result tells the plugin the stored values. The
     * metadata is read and written back under a row lock, like activate(), so
     * no other key is lost.
     */
    public static function markObject(int $characterId, ?string $bio, ?string $voiceId, bool $replaceBio, bool $private = false): void
    {
        $connection = self::getInstance()->entityManager->getConnection();
        $connection->transactional(static function () use ($connection, $characterId, $bio, $voiceId, $replaceBio, $private): void {
            $lock = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform ? ' FOR UPDATE' : '';
            $stored = $connection->fetchOne('SELECT metadata FROM core_npc WHERE character_id = :characterId' . $lock, ['characterId' => $characterId]);
            if ($stored === false) {
                return;
            }
            $metadata = self::decodeMetadata($stored);
            // Queue only the first registration. The worker fills gaps after this transaction commits.
            if (($metadata['kind'] ?? null) !== self::OBJECT_KIND) {
                $metadata['object_profile'] = 'pending';
                $metadata[self::PRIVATE_OBJECT] = $private;
            }
            $metadata['kind'] = self::OBJECT_KIND;
            $settings = is_array($metadata['settings'] ?? null) ? $metadata['settings'] : [];
            $settings += [self::BACKGROUND_LIFE_SETTING => false];
            $metadata['settings'] = $settings;
            $connection->executeStatement(
                'UPDATE core_npc SET metadata = :metadata, lock_profile = 1, dynamic_profile = 0, '
                . ($replaceBio && $bio !== null ? 'npc_static_bio = :bio, ' : "npc_static_bio = COALESCE(NULLIF(npc_static_bio, ''), :bio), ")
                . "voiceid = COALESCE(NULLIF(voiceid, ''), :voiceId) "
                . 'WHERE character_id = :characterId',
                ['metadata' => $metadata, 'bio' => $bio, 'voiceId' => $voiceId, 'characterId' => $characterId],
                ['metadata' => Types::JSON]
            );
        });
    }

    /**
     * Returns the settings the plugin applies to an object NPC, from its metadata (JSON text or decoded).
     *
     * Absent keys keep the defaults: heard by everyone nearby and talking while carried.
     *
     * @return array{private: bool, talk_while_carried: bool}|null Null when the metadata is not an object NPC's.
     */
    public static function objectSettingsOf(mixed $stored): ?array
    {
        $metadata = is_array($stored) ? $stored : self::decodeMetadata($stored);
        if (($metadata['kind'] ?? null) !== self::OBJECT_KIND) {
            return null;
        }

        return [
            self::PRIVATE_OBJECT => ($metadata[self::PRIVATE_OBJECT] ?? false) === true,
            self::TALK_WHILE_CARRIED => ($metadata[self::TALK_WHILE_CARRIED] ?? true) !== false,
        ];
    }

    /**
     * Returns the stored object NPC settings of an NPC (objectSettingsOf), or null when it is no object NPC.
     *
     * @return array{private: bool, talk_while_carried: bool}|null
     */
    public static function objectSettings(int $characterId): ?array
    {
        $stored = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT metadata FROM core_npc WHERE character_id = :characterId',
            ['characterId' => $characterId]
        );

        return $stored === false ? null : self::objectSettingsOf($stored);
    }

    /**
     * Tells whether the NPC is an object the player turned into an NPC (metadata.kind "object").
     */
    public static function isObject(int $characterId): bool
    {
        $stored = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT metadata FROM core_npc WHERE character_id = :characterId',
            ['characterId' => $characterId]
        );

        return $stored !== false && (self::decodeMetadata($stored)['kind'] ?? null) === self::OBJECT_KIND;
    }

    /**
     * Tells whether the NPC is an object NPC the player made private (metadata.private true).
     */
    public static function isPrivateObject(int $characterId): bool
    {
        $stored = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT metadata FROM core_npc WHERE character_id = :characterId',
            ['characterId' => $characterId]
        );
        if ($stored === false) {
            return false;
        }
        $metadata = self::decodeMetadata($stored);

        return ($metadata['kind'] ?? null) === self::OBJECT_KIND && ($metadata[self::PRIVATE_OBJECT] ?? false) === true;
    }

    /**
     * Returns the stored activation of an NPC, read straight from the table; a missing NPC is inactive.
     *
     * @return array{active: bool, reason: string|null}
     */
    public static function findActivation(int $characterId): array
    {
        $stored = self::getInstance()->entityManager->getConnection()->fetchOne(
            'SELECT metadata FROM core_npc WHERE character_id = :characterId',
            ['characterId' => $characterId]
        );

        return self::activationOf($stored === false ? [] : self::decodeMetadata($stored));
    }

    /**
     * Decodes a stored metadata value into an array; null or malformed JSON gives an empty one.
     *
     * @return array<string, mixed>
     */
    private static function decodeMetadata(mixed $stored): array
    {
        $metadata = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($metadata) ? $metadata : [];
    }

    /**
     * Reads the activation keys of decoded metadata.
     *
     * @param array<string, mixed> $metadata
     * @return array{active: bool, reason: string|null}
     */
    private static function activationOf(array $metadata): array
    {
        $active = ($metadata['active'] ?? null) === true;
        $reason = $metadata['activation_reason'] ?? null;

        return ['active' => $active, 'reason' => is_string($reason) ? $reason : null];
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new LogicException(
            'Database::boot() must be called before querying NPCs.'
        );
    }

    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractNpc::class);
    }
}
