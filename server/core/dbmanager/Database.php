<?php

/**
 * Sets up database access once per process: creates the shared Doctrine EntityManager
 * and hands it to every DAO, so application code only works with entity classes.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager;

use Chim\Core\DbManager\Dao\ActionBaseDAO;
use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Core\DbManager\Dao\ActionOfferCaptureDAO;
use Chim\Core\DbManager\Dao\ActionReceiptDAO;
use Chim\Core\DbManager\Dao\ApiBadgeDAO;
use Chim\Core\DbManager\Dao\AssistantDAO;
use Chim\Core\DbManager\Dao\BglDAO;
use Chim\Core\DbManager\Dao\BglLetterDAO;
use Chim\Core\DbManager\Dao\BglNavDAO;
use Chim\Core\DbManager\Dao\BookDAO;
use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;
use Chim\Core\DbManager\Dao\UseSoulGazeClaimDAO;
use Chim\Core\DbManager\Dao\CompanionReadingDAO;
use Chim\Core\DbManager\Dao\DirectorSceneNoteDAO;
use Chim\Core\DbManager\Dao\DirectorScenePlanDAO;
use Chim\Core\DbManager\Dao\DirectorMomentDAO;
use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Dao\PrismaHistoryReadDAO;
use Chim\Core\DbManager\Dao\ConfigSettingDAO;
use Chim\Core\DbManager\Dao\DialogueRequestDAO;
use Chim\Core\DbManager\Dao\DialogueResponseDAO;
use Chim\Core\DbManager\Dao\PluginDAO;
use Chim\Core\DbManager\Dao\PluginDataDAO;
use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Core\DbManager\Dao\PluginEventDAO;
use Chim\Core\DbManager\Dao\FactionDAO;
use Chim\Core\DbManager\Dao\GestureVariantAdminDAO;
use Chim\Core\DbManager\Dao\GestureVariantDAO;
use Chim\Core\DbManager\Dao\ItemDescriptionCustomDAO;
use Chim\Core\DbManager\Dao\ItemDescriptionDAO;
use Chim\Core\DbManager\Dao\ItemDescriptionAdminDAO;
use Chim\Core\DbManager\Dao\QuestAuthoringDAO;
use Chim\Core\DbManager\Dao\VanillaQuestDecisionDAO;
use Chim\Core\DbManager\Dao\QuestMilestoneDAO;
use Chim\Core\DbManager\Dao\OghmaGameplayDAO;
use Chim\Core\DbManager\Dao\RumorScanDAO;
use Chim\Core\DbManager\Dao\OghmaUpdateDAO;
use Chim\Core\DbManager\Dao\OghmaUpdateRuleDAO;
use Chim\Core\DbManager\Dao\InteractCompositionDAO;
use Chim\Core\DbManager\Dao\InteractRunDAO;
use Chim\Core\DbManager\Dao\IttConnectorDAO;
use Chim\Core\DbManager\Dao\LlmConnectorDAO;
use Chim\Core\DbManager\Dao\LlmRequestLogDAO;
use Chim\Core\DbManager\Dao\LocationDAO;
use Chim\Core\DbManager\Dao\MediaRequestLogDAO;
use Chim\Core\DbManager\Dao\LocationCatalogReadDAO;
use Chim\Core\DbManager\Dao\EventTypeReadDAO;
use Chim\Core\DbManager\Dao\HomeSummaryReadDAO;
use Chim\Core\DbManager\Dao\EventCalendarReadDAO;
use Chim\Core\DbManager\Dao\RequestOutcomeReadDAO;
use Chim\Core\DbManager\Dao\DialogueWordsReadDAO;
use Chim\Core\DbManager\Dao\MemoryDAO;
use Chim\Core\DbManager\Dao\MemoryRecordDAO;
use Chim\Core\DbManager\Dao\MemoryRecallAuditDAO;
use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\DbManager\Dao\NarratorNpcActionDAO;
use Chim\Core\DbManager\Dao\NpcActorDAO;
use Chim\Core\DbManager\Dao\NpcFavoriteDAO;
use Chim\Core\DbManager\Dao\NpcSentimentDAO;
use Chim\Core\DbManager\Dao\NpcSentimentRecalculationDAO;
use Chim\Core\DbManager\Dao\SentimentDecisionCacheDAO;
use Chim\Core\DbManager\Dao\NpcBiographyImportDAO;
use Chim\Core\DbManager\Dao\NpcBiographyApplicationDAO;
use Chim\Core\DbManager\Dao\NpcBiographyGenerationDAO;
use Chim\Core\DbManager\Dao\NpcBiographyTemplateDAO;
use Chim\Core\DbManager\Dao\NpcDynamicBiographyDAO;
use Chim\Core\DbManager\Dao\NpcGreetingDAO;
use Chim\Core\DbManager\Dao\NpcDAO;
use Chim\Core\DbManager\Dao\OghmaArticleDAO;
use Chim\Core\DbManager\Dao\OghmaCatalogStateDAO;
use Chim\Core\DbManager\Dao\OghmaCustomDAO;
use Chim\Core\DbManager\Dao\OghmaSubjectDAO;
use Chim\Core\DbManager\Dao\PhysicalObservationDAO;
use Chim\Core\DbManager\Dao\PlayerDiaryDAO;
use Chim\Core\DbManager\Dao\PlaythroughDAO;
use Chim\Core\DbManager\Dao\PlaythroughCopyDAO;
use Chim\Core\DbManager\Dao\GameFileDAO;
use Chim\Core\DbManager\Dao\LoadOrderReadDAO;
use Chim\Core\DbManager\Dao\ProfileDAO;
use Chim\Core\DbManager\Dao\ProfileSettingsPresetDAO;
use Chim\Core\DbManager\Dao\QueuedMessageDAO;
use Chim\Core\DbManager\Dao\ReplyRatingDAO;
use Chim\Core\DbManager\Dao\RequestedDiaryDAO;
use Chim\Core\DbManager\Dao\ServerDAO;
use Chim\Core\DbManager\Dao\SkyrimStatSnapshotDAO;
use Chim\Core\DbManager\Dao\SttConnectorDAO;
use Chim\Core\DbManager\Dao\TtsConnectorDAO;
use Chim\Core\DbManager\Dao\TtsFillerDAO;
use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Core\DbManager\Dao\NpcPerceptionDAO;
use Chim\Core\DbManager\Dao\VisionDescriptionDAO;
use Chim\Core\DbManager\Dao\WorkerUnitDAO;
use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Core\Entities\System\NpcBiographyCatalog;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\ORMSetup;
use Chim\Lib\DiagnosticEvents;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class Database
{
    // Every DAO that needs the shared EntityManager. A new DAO is added here and nowhere else.
    private const DAOS = [
        ActionBaseDAO::class,
        ActionMetadataDAO::class,
        ActionOfferCaptureDAO::class,
        ActionReceiptDAO::class,
        ApiBadgeDAO::class,
        AssistantDAO::class,
        BglDAO::class,
        BglLetterDAO::class,
        BglNavDAO::class,
        BookDAO::class,
        ComeCloserIssuedDAO::class,
        UseSoulGazeClaimDAO::class,
        CompanionReadingDAO::class,
        ContextEventDAO::class,
        PrismaHistoryReadDAO::class,
        ConfigSettingDAO::class,
        DialogueRequestDAO::class,
        DialogueResponseDAO::class,
        DirectorSceneNoteDAO::class,
        DirectorScenePlanDAO::class,
        DirectorMomentDAO::class,
        PluginDAO::class,
        PluginDataDAO::class,
        PluginGameDAO::class,
        PluginEventDAO::class,
        GestureVariantAdminDAO::class,
        GestureVariantDAO::class,
        ItemDescriptionCustomDAO::class,
        ItemDescriptionDAO::class,
        ItemDescriptionAdminDAO::class,
        QuestAuthoringDAO::class,
        VanillaQuestDecisionDAO::class,
        QuestMilestoneDAO::class,
        OghmaUpdateDAO::class,
        OghmaGameplayDAO::class,
        RumorScanDAO::class,
        OghmaUpdateRuleDAO::class,
        InteractCompositionDAO::class,
        InteractRunDAO::class,
        IttConnectorDAO::class,
        LlmConnectorDAO::class,
        LlmRequestLogDAO::class,
        MediaRequestLogDAO::class,
        LocationDAO::class,
        LocationCatalogReadDAO::class,
        EventTypeReadDAO::class,
        HomeSummaryReadDAO::class,
        EventCalendarReadDAO::class,
        RequestOutcomeReadDAO::class,
        DialogueWordsReadDAO::class,
        MemoryDAO::class,
        MemoryRecordDAO::class,
        MemoryRecallAuditDAO::class,
        NpcTaskDAO::class,
        FactionDAO::class,
        NarratorNpcActionDAO::class,
        NpcActorDAO::class,
        NpcFavoriteDAO::class,
        NpcSentimentDAO::class,
        NpcSentimentRecalculationDAO::class,
        SentimentDecisionCacheDAO::class,
        NpcBiographyImportDAO::class,
        NpcBiographyApplicationDAO::class,
        NpcBiographyGenerationDAO::class,
        NpcBiographyTemplateDAO::class,
        NpcDynamicBiographyDAO::class,
        NpcGreetingDAO::class,
        NpcDAO::class,
        OghmaArticleDAO::class,
        OghmaCatalogStateDAO::class,
        OghmaCustomDAO::class,
        OghmaSubjectDAO::class,
        PhysicalObservationDAO::class,
        PlayerDiaryDAO::class,
        PlaythroughDAO::class,
        PlaythroughCopyDAO::class,
        GameFileDAO::class,
        LoadOrderReadDAO::class,
        ProfileDAO::class,
        ProfileSettingsPresetDAO::class,
        QueuedMessageDAO::class,
        ReplyRatingDAO::class,
        RequestedDiaryDAO::class,
        ServerDAO::class,
        SkyrimStatSnapshotDAO::class,
        SttConnectorDAO::class,
        TtsConnectorDAO::class,
        TtsFillerDAO::class,
        SoulgazeImageDAO::class,
        NpcPerceptionDAO::class,
        VisionDescriptionDAO::class,
        WorkerUnitDAO::class,
    ];

    // Column types the entities use beyond Doctrine's own, by name.
    private const TYPES = [
        PreciseDateTimeType::NAME => PreciseDateTimeType::class,
    ];

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const REQUIRED_SETTINGS = ['host', 'port', 'database', 'username', 'password'];

    private static ?EntityManagerInterface $entityManager = null;

    /**
     * Connects with the settings in config/config.inc.php and configures every DAO.
     *
     * Calling it again in the same process does nothing, so every entry point can
     * call it without checking whether another part already did.
     *
     * @throws InvalidArgumentException When a database setting is missing.
     */
    public static function boot(): void
    {
        self::initialize(false);
    }

    /** Only setup and the migration runner may inspect a database before it is current. */
    public static function bootForMaintenance(): void
    {
        self::initialize(true);
    }

    private static function initialize(bool $maintenance): void
    {
        if (self::$entityManager !== null) {
            return;
        }

        try {
            $manager = self::createEntityManager(require self::CONFIG_FILE);
            if (!$maintenance) {
                // Never publish an incompatible connection to the DAOs, even if a caller retries.
                ReleaseDatabase::checkHistory($manager->getConnection(), true);
                NpcBiographyCatalog::requireInstalled($manager->getConnection());
            }
            self::bootWith($manager);
        } catch (Throwable $exception) {
            DiagnosticEvents::failure(DiagnosticEvents::DB_BOOT_FAILED);
            throw $exception;
        }
        DiagnosticEvents::recover(DiagnosticEvents::DB_BOOT_RECOVERED);
    }

    /**
     * Configures every DAO with an EntityManager created elsewhere, such as an in-memory database in tests.
     *
     * This replaces any EntityManager set up before.
     */
    public static function bootWith(EntityManagerInterface $entityManager): void
    {
        self::registerTypes();
        self::$entityManager = $entityManager;

        foreach (self::DAOS as $daoClass) {
            $daoClass::configure($entityManager);
        }
    }

    /**
     * Returns the shared EntityManager, for tools that need Doctrine itself, such as migrations.
     *
     * @throws LogicException When boot() has not been called.
     */
    public static function getEntityManager(): EntityManagerInterface
    {
        return self::$entityManager ?? throw new LogicException(
            'Database::boot() must be called before the database is used.'
        );
    }

    /**
     * Makes the project's own column types known to Doctrine.
     *
     * Doctrine keeps types in one list for the whole process, so this runs once.
     * Tests that build their own schema call it before creating tables.
     */
    public static function registerTypes(): void
    {
        foreach (self::TYPES as $name => $typeClass) {
            if (!Type::hasType($name)) {
                Type::addType($name, $typeClass);
            }
        }
    }

    /**
     * Builds the Doctrine EntityManager for the application's PostgreSQL database.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException When a database setting is missing.
     */
    private static function createEntityManager(array $config): EntityManagerInterface
    {
        foreach (self::REQUIRED_SETTINGS as $setting) {
            if (!array_key_exists($setting, $config)) {
                throw new InvalidArgumentException("Database configuration is missing '{$setting}'.");
            }
        }

        self::registerTypes();
        $ormConfiguration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../entities'], false);
        $ormConfiguration->enableNativeLazyObjects(true);
        $ormConfiguration->setMiddlewares([self::applicationSession()]);
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => $config['host'],
            'port' => $config['port'],
            'dbname' => $config['database'],
            'user' => $config['username'],
            'password' => $config['password'],
            'sslmode' => 'disable',
        ], $ormConfiguration);

        return new EntityManager($connection, $ormConfiguration);
    }

    /**
     * Resolve application objects in public and interpret timestamps in UTC on each connection.
     */
    private static function applicationSession(): Middleware
    {
        return new class () implements Middleware {
            public function wrap(Driver $driver): Driver
            {
                return new class ($driver) extends AbstractDriverMiddleware {
                    public function connect(#[\SensitiveParameter] array $params): Driver\Connection
                    {
                        $connection = parent::connect($params);
                        $connection->exec('SET search_path TO public');
                        $connection->exec("SET TIME ZONE 'UTC'");

                        return $connection;
                    }
                };
            }
        };
    }
}
