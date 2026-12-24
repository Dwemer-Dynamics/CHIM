<?php

declare(strict_types=1);

namespace Chim\Tests\Plugins;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractPlugin;
use Chim\Core\Entities\System\Plugin;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Managers\PluginManager\PluginState;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PluginManagerTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/plugins';

    private string $workDirectory;
    private PluginManager $manager;

    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        (new SchemaTool($entityManager))->createSchema([$entityManager->getClassMetadata(AbstractPlugin::class)]);
        Database::bootWith($entityManager);

        // The manager works on a copy, so tests can change manifests freely.
        $this->workDirectory = sys_get_temp_dir() . '/chim-plugins-' . bin2hex(random_bytes(4));
        foreach (['alpha', 'beta', 'bad-manifest'] as $id) {
            $this->copyFolder(self::FIXTURES . '/' . $id, $this->workDirectory . '/plugins/' . $id);
        }
        $this->manager = new PluginManager($this->workDirectory . '/plugins', $this->workDirectory . '/cache/plugins.php');
    }

    protected function tearDown(): void
    {
        $this->removeFolder($this->workDirectory);
    }

    public function testScanInstallsNewPluginsDisabledAndMarksBrokenOnes(): void
    {
        $report = $this->manager->scan();

        self::assertSame('installed (disabled)', $report['alpha']);
        self::assertSame('installed (disabled)', $report['beta']);
        self::assertStringStartsWith('invalid:', $report['bad-manifest']);
        self::assertSame(PluginState::Disabled->value, Plugin::find('alpha')?->getState());
        self::assertSame(PluginState::Invalid->value, Plugin::find('bad-manifest')?->getState());
        self::assertSame([], $this->registry()->ids());
    }

    public function testRequiredPluginsMustBeEnabledFirstAndCannotBeDisabledWhileUsed(): void
    {
        $this->manager->scan();

        $this->assertRefused(fn () => $this->manager->enable('beta'), "needs 'alpha' ^1.0 enabled first");
        $this->manager->enable('alpha');
        $this->manager->enable('beta');
        self::assertSame(['alpha', 'beta'], $this->registry()->ids());
        self::assertSame(['beta'], array_values(array_diff($this->registry()->idsFor('tts.text'), ['alpha'])));

        $this->assertRefused(fn () => $this->manager->disable('alpha'), 'is required by beta');
        $this->manager->disable('beta');
        $this->manager->disable('alpha');
        self::assertSame([], $this->registry()->ids());
        $this->assertRefused(fn () => $this->manager->enable('bad-manifest'), 'cannot be enabled');
    }

    public function testAnPluginThatKeepsFailingIsSwitchedOff(): void
    {
        $this->manager->scan();
        $this->manager->enable('alpha');

        for ($failure = 1; $failure < PluginManager::MAX_FAILURES; $failure++) {
            self::assertFalse($this->manager->record('alpha', "failure {$failure}"));
        }
        self::assertTrue($this->manager->record('alpha', 'the last straw'));

        $row = Plugin::find('alpha');
        self::assertSame(PluginState::AutoDisabled->value, $row?->getState());
        self::assertStringContainsString('the last straw', (string) $row?->getLastError());
        self::assertSame([], $this->registry()->ids());

        $this->manager->enable('alpha');
        self::assertSame(0, Plugin::find('alpha')?->getFailureCount());
        self::assertNull(Plugin::find('alpha')?->getLastError());
    }

    public function testNewerFolderVersionWaitsForAnUpgradeAndOlderIsRefused(): void
    {
        $this->manager->scan();
        $this->setVersion('alpha', '1.1.0');

        self::assertSame('upgrade waiting: 1.0.0 -> 1.1.0', $this->manager->scan()['alpha']);
        $this->assertRefused(fn () => $this->manager->enable('alpha'), 'cannot be enabled');
        $this->manager->upgrade('alpha');
        self::assertSame('1.1.0', Plugin::find('alpha')?->getVersion());
        self::assertSame(PluginState::Disabled->value, Plugin::find('alpha')?->getState());

        $this->setVersion('alpha', '1.0.5');
        self::assertStringContainsString('older than the installed 1.1.0', $this->manager->scan()['alpha']);
    }

    public function testRemovedFolderIsMarkedMissingAndComesBackDisabled(): void
    {
        $this->manager->scan();
        $this->manager->enable('alpha');
        rename($this->workDirectory . '/plugins/alpha', $this->workDirectory . '/alpha-away');

        self::assertSame('missing', $this->manager->scan()['alpha']);
        self::assertSame([], $this->registry()->ids());

        rename($this->workDirectory . '/alpha-away', $this->workDirectory . '/plugins/alpha');
        self::assertSame('disabled', $this->manager->scan()['alpha']);
    }

    /**
     * Reads the registry the manager compiled.
     */
    private function registry(): PluginRegistry
    {
        return PluginRegistry::load($this->workDirectory . '/cache/plugins.php');
    }

    /**
     * Checks that an action is refused with a message containing $expected.
     */
    private function assertRefused(callable $action, string $expected): void
    {
        try {
            $action();
            self::fail("The action should have been refused with '{$expected}'.");
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString($expected, $exception->getMessage());
        }
    }

    /**
     * Changes the version in the working copy of a manifest.
     */
    private function setVersion(string $id, string $version): void
    {
        $file = $this->workDirectory . '/plugins/' . $id . '/plugin.json';
        $manifest = json_decode((string) file_get_contents($file), true);
        $manifest['version'] = $version;
        file_put_contents($file, json_encode($manifest));
    }

    /**
     * Copies a folder with its subfolders.
     */
    private function copyFolder(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        foreach (scandir($from) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            is_dir("{$from}/{$name}") ? $this->copyFolder("{$from}/{$name}", "{$to}/{$name}") : copy("{$from}/{$name}", "{$to}/{$name}");
        }
    }

    /**
     * Deletes a folder with everything in it.
     */
    private function removeFolder(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                is_dir("{$path}/{$name}") ? $this->removeFolder("{$path}/{$name}") : unlink("{$path}/{$name}");
            }
        }
        rmdir($path);
    }
}
