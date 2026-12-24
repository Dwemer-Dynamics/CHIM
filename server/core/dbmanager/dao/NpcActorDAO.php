<?php

/**
 * Provides Doctrine persistence operations for links between NPC profiles and game actors.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractNpcActor;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;

class NpcActorDAO
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    /**
     * Returns the actor link of one actor reference, or null when none is stored.
     */
    public static function find(string $plugin, string $refId): ?AbstractNpcActor
    {
        return self::getInstance()->entityManager
            ->createQueryBuilder()
            ->select('a')
            ->from(AbstractNpcActor::class, 'a')
            ->where('a.plugin = :plugin')
            ->andWhere('a.refId = :refId')
            ->setParameter('plugin', $plugin)
            ->setParameter('refId', $refId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    /** @return array<int, AbstractNpcActor> */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    /**
     * Returns the actor references linked to an NPC, sorted by plugin and FormID.
     *
     * @return array<int, AbstractNpcActor>
     */
    public static function findByCharacterId(int $characterId): array
    {
        return self::getInstance()->getRepository()->findBy(['characterId' => $characterId], ['plugin' => 'ASC', 'refId' => 'ASC']);
    }

    /**
     * Returns the actor links stored for a plugin and local FormID.
     *
     * (plugin, refid) is the table's key, so at most one row exists. The list
     * form lets callers still report ambiguity if that rule were ever broken.
     *
     * @return array<int, AbstractNpcActor>
     */
    public static function findByPluginAndRefId(string $plugin, string $refId): array
    {
        $actor = self::find($plugin, $refId);

        return $actor === null ? [] : [$actor];
    }

    /**
     * Sets the descriptive fields that are still empty, leaving stored values unchanged.
     *
     * One UPDATE does it, so two requests filling the same actor cannot
     * overwrite each other. A null argument never changes anything.
     */
    public static function fillMissingDescription(
        string $plugin,
        string $refId,
        ?string $race,
        ?string $gender,
        ?string $actorClass,
        ?string $basePlugin,
        ?string $baseFormid,
        ?string $templatePlugin = null,
        ?string $templateFormid = null
    ): void {
        self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_npc_actor SET '
            . "race = COALESCE(NULLIF(race, ''), :race), "
            . "gender = COALESCE(NULLIF(gender, ''), :gender), "
            . "actor_class = COALESCE(NULLIF(actor_class, ''), :actorClass), "
            . "base_plugin = COALESCE(NULLIF(base_plugin, ''), :basePlugin), "
            . "base_formid = COALESCE(NULLIF(base_formid, ''), :baseFormid), "
            . "template_plugin = COALESCE(NULLIF(template_plugin, ''), :templatePlugin), "
            . "template_formid = COALESCE(NULLIF(template_formid, ''), :templateFormid) "
            . 'WHERE plugin = :plugin AND refid = :refId',
            [
                'race' => $race,
                'gender' => $gender,
                'actorClass' => $actorClass,
                'basePlugin' => $basePlugin,
                'baseFormid' => $baseFormid,
                'templatePlugin' => $templatePlugin,
                'templateFormid' => $templateFormid,
                'plugin' => $plugin,
                'refId' => $refId,
            ]
        );
    }

    /**
     * Stores whether the game marks the actor essential now, replacing the stored flag: a quest can change it.
     */
    public static function setEssential(string $plugin, string $refId, bool $essential): void
    {
        self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_npc_actor SET is_essential = :essential WHERE plugin = :plugin AND refid = :refId',
            ['essential' => $essential, 'plugin' => $plugin, 'refId' => $refId],
            ['essential' => ParameterType::BOOLEAN]
        );
    }

    /**
     * Stores whether the game reports the actor as a vampire now, replacing the stored flag: a cure clears it.
     */
    public static function setVampire(string $plugin, string $refId, bool $vampire): void
    {
        self::getInstance()->entityManager->getConnection()->executeStatement(
            'UPDATE core_npc_actor SET is_vampire = :vampire WHERE plugin = :plugin AND refid = :refId',
            ['vampire' => $vampire, 'plugin' => $plugin, 'refId' => $refId],
            ['vampire' => ParameterType::BOOLEAN]
        );
    }

    /**
     * Runs an editor create, change or delete of one actor link under the key's lock, in one transaction.
     *
     * The key's advisory lock and then the actor row are locked before
     * anything is written, so the edit cannot interleave with npc.add or a
     * rename of the same actor. It is refused with missing_character, and
     * nothing is written, when $newCharacterId does not name an existing NPC.
     * $write (the editor's own flush, on the same connection) then runs.
     * Hard deletion stays a hard deletion. Without PostgreSQL (the editor's
     * SQLite tests) there are no locks and $write just runs in a transaction.
     *
     * @return array{outcome: string, reason?: string}
     */
    public static function editCurrentLink(string $plugin, string $refId, ?int $newCharacterId, callable $write): array
    {
        $connection = self::getInstance()->entityManager->getConnection();
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->transactional(static fn () => $write());

            return ['outcome' => 'accepted'];
        }

        return $connection->transactional(static function (Connection $connection) use ($plugin, $refId, $newCharacterId, $write): array {
            self::lockActorKey($connection, $plugin, $refId);
            $connection->executeQuery(
                'SELECT 1 FROM core_npc_actor WHERE plugin = :plugin AND refid = :refId FOR UPDATE',
                ['plugin' => $plugin, 'refId' => $refId]
            )->free();
            if ($newCharacterId !== null
                && $connection->fetchOne('SELECT 1 FROM core_npc WHERE character_id = :characterId FOR SHARE', ['characterId' => $newCharacterId]) === false) {
                return ['outcome' => 'rejected', 'reason' => 'missing_character'];
            }
            $write();

            return ['outcome' => 'accepted'];
        });
    }

    /**
     * Takes the advisory lock of one actor key for the rest of the caller's transaction (PostgreSQL only).
     *
     * Every writer of an actor link takes it before the actor row, then the
     * character row, so writers of the same key are serialized and cannot
     * deadlock. Repeated calls in one transaction do not wait.
     */
    public static function lockActorKey(Connection $connection, string $plugin, string $refId): void
    {
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return;
        }
        $connection->executeStatement(
            "SELECT pg_advisory_xact_lock(hashtext('chim.actor'), hashtext(CAST(:plugin AS text) || '/' || CAST(:refId AS text)))",
            ['plugin' => $plugin, 'refId' => $refId]
        );
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying NPC actors.'
        );
    }

    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractNpcActor::class);
    }
}
