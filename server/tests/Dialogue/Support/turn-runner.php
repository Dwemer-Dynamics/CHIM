<?php

/**
 * Runs one dialogue request through the real API router in its own process, for DialogueTurnHarness.
 *
 * request.php declares its functions once per process, so each turn needs a fresh one. The database layer is
 * booted on the harness's test schema (CHIM_TURN_SCHEMA) before the router runs; the router then handles the
 * body in CHIM_TURN_BODY exactly as it handles a game's POST to /api/v1/dialogue/request.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ApiBadge;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\RequestBody;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Chim\Tests\Support\AbsentSharedKeyStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;

require __DIR__ . '/../../../vendor/autoload.php';

// As tests/bootstrap.php: no shared provider keys of this machine are read. Diagnostics go to the run's folder.
ApiBadge::useSharedKeys(new AbsentSharedKeyStore());
DiagnosticEvents::useFixture((string) getenv('CHIM_TURN_DIR'));
Database::registerTypes();
$configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../../core/entities/base'], true);
$configuration->enableNativeLazyObjects(true);
$connection = DriverManager::getConnection(PostgresTestSchema::connectionParameters(), $configuration);
$connection->executeStatement('SET search_path TO ' . getenv('CHIM_TURN_SCHEMA') . ', public');
Database::bootWith(new EntityManager($connection, $configuration));

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/chim/api/v1/dialogue/request';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['CONTENT_TYPE'] = 'application/json';
RequestBody::replace((string) getenv('CHIM_TURN_BODY'));
// The 202 answer goes to stdout; the harness reads the turn's effects from the database and the fake services.
require __DIR__ . '/../../../api/index.php';
