<?php

/**
 * Tests claiming one delivered Soul Gaze queue message before any vision provider is called.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Core\DbManager\Dao\UseSoulGazeClaimDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\UseSoulGazeAction;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class UseSoulGazeClaimTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const SESSION = '5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b';
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const RID = 'FF000D62';

    private ?PostgresTestSchema $schema = null;
    private Connection $connection;
    private int $characterId;
    private int $connectorId;

    /**
     * Creates a bound NPC with a vision connector, or skips when PostgreSQL is unavailable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::SESSION);
        $this->characterId = Npc::registerRuntimeActor(900, 'Aela', self::RID, null, null, null, null, null, null, null)['character_id'];
        $this->connectorId = (int) $this->connection->fetchOne(
            "INSERT INTO core_itt_connector (driver, label) VALUES ('openai', 'Vision') RETURNING id"
        );
        $profileId = (int) $this->connection->fetchOne(
            'INSERT INTO core_profiles (label, itt_connector_id) VALUES (:label, :connector) RETURNING id',
            ['label' => 'Aela', 'connector' => $this->connectorId]
        );
        $this->connection->executeStatement(
            'UPDATE core_npc SET profile_id = :profile WHERE character_id = :id',
            ['profile' => $profileId, 'id' => $this->characterId]
        );
    }

    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * The switch and the connector are required before a claim, and the same delivered message is taken once.
     */
    public function testTheDeliveredMessageIsClaimedOnceAfterAuthorization(): void
    {
        $messageId = $this->queue('delivered', true);
        $denied = UseSoulGazeAction::prepareVision($messageId, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::RID);
        $this->assertSame(['ok' => false, 'error' => UseSoulGazeAction::ERROR_UNAUTHORIZED], $denied);
        $this->assertSame(0, $this->claims());

        $this->connection->executeStatement('UPDATE core_profiles SET itt_connector_id = NULL');
        (new ConfigManager())->set(ConfigManager::USE_SOULGAZE_AUTHORIZED, true);
        $unseen = UseSoulGazeAction::prepareVision($messageId, self::PLAYTHROUGH, self::SESSION, self::SESSION, self::RID);
        $this->assertSame(['ok' => false, 'error' => UseSoulGazeAction::ERROR_MISMATCH], $unseen);
        $blind = UseSoulGazeAction::prepareVision($messageId, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::RID);
        $this->assertSame(['ok' => false, 'error' => UseSoulGazeAction::ERROR_NO_CONNECTOR], $blind);
        $this->assertSame(0, $this->claims());

        $this->connection->executeStatement(
            'UPDATE core_profiles SET itt_connector_id = :connector',
            ['connector' => $this->connectorId]
        );
        Database::getEntityManager()->clear();
        $completed = $this->queue('completed', true);
        $this->assertSame(
            ['ok' => false, 'error' => UseSoulGazeAction::ERROR_NOT_DELIVERED],
            UseSoulGazeAction::prepareVision($completed, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::RID)
        );
        $claimed = UseSoulGazeAction::prepareVision($messageId, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::RID);
        $this->assertSame(['ok' => true, 'connector_id' => $this->connectorId], $claimed);
        $this->assertSame(
            ['ok' => false, 'error' => UseSoulGazeAction::ERROR_ALREADY_CLAIMED],
            UseSoulGazeAction::prepareVision($messageId, self::PLAYTHROUGH, self::SESSION, self::CHAIN, self::RID)
        );
        $this->assertSame(1, $this->claims());
        $this->assertSame(
            ['ok' => false, 'error' => UseSoulGazeAction::ERROR_INACTIVE_PLAYTHROUGH],
            UseSoulGazeAction::prepareVision($messageId, '9a1b2c3d-0000-4000-8000-000000000001', self::SESSION, self::CHAIN, self::RID)
        );
        $this->assertTrue(UseSoulGazeClaimDAO::recordDescription($messageId, 'A torchlit hall.'));
        $this->assertFalse(UseSoulGazeClaimDAO::recordDescription($messageId, 'A torchlit hall.'));
        $this->assertTrue(UseSoulGazeClaimDAO::matchesDescription($messageId, 'A torchlit hall.'));
        $scene = UseSoulGazeAction::boundScene($this->request() + [InspectAction::MESSAGE_FIELD => $messageId], 'A torchlit hall.');
        $this->assertSame(['soulgaze' => true, 'character_id' => $this->characterId], $scene);
        $this->assertFalse(UseSoulGazeAction::boundScene($this->request() + [InspectAction::MESSAGE_FIELD => $messageId], 'Somewhere else.'));
    }

    /**
     * Stores one queue row for this line. The result boolean is exact only when $exact is true.
     */
    private function queue(string $status, bool $exact): int
    {
        $request = $this->request();
        $payload = DialogueActions::payload(
            $request,
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::RID],
            $this->characterId,
            UseSoulGazeAction::ACTION,
            $exact ? UseSoulGazeAction::result() : [UseSoulGazeAction::RESULT_FIELD => 1]
        );
        $this->connection->insert('core_message_queue', [
            'message_type' => DialogueActions::MESSAGE_TYPE,
            'request_id' => self::CHAIN,
            'request_scope' => 'dialogue',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'request_payload' => json_encode($request, JSON_THROW_ON_ERROR),
            'request_created_at' => '2026-11-27 12:00:00+00',
            'created_at' => '2026-11-27 12:00:00+00',
            'status' => $status,
            'completed_at' => '2026-11-27 12:00:01+00',
            'delivered_at' => $status === 'delivered' ? gmdate('Y-m-d H:i:s+00') : null,
            'expires_at' => '2099-01-01 00:00:00+00',
            'notify_clients' => 'false',
            'notify_attempts' => 0,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * Returns the direct player line stored on the queue message.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => self::SESSION,
            'gamets' => 10,
            'gametm' => 11,
            'chain_id' => self::CHAIN,
            'location' => ['cell_rid' => '000165A4'],
            'actors' => ['present' => [['rid' => self::RID, 'name' => 'Aela', 'distance' => 0]]],
            'dialogue' => [
                'speaker_rid' => RuntimeId::PLAYER,
                'text' => 'Look.',
                'input_mode' => 'standard',
            ],
            'routing' => ['target_mode' => 'direct', 'listener_rid' => self::RID],
        ];
    }

    /**
     * Returns how many vision claims exist.
     */
    private function claims(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_use_soulgaze_claim');
    }
}
