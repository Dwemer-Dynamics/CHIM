<?php

/**
 * Provides Doctrine persistence operations for game files (.esm, .esp, .esl) and the active load order.
 */
declare(strict_types=1);

namespace Chim\Core\DbManager\Dao;

use Chim\Core\Entities\Base\AbstractGameFile;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class GameFileDAO
{
    private static ?self $instance = null;

    private function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public static function configure(EntityManagerInterface $entityManager): void
    {
        self::$instance = new self($entityManager);
    }

    public static function find(string $canonicalName): ?AbstractGameFile
    {
        return self::getInstance()->getRepository()->find($canonicalName);
    }

    /** @return array<int, AbstractGameFile> */
    public static function findAll(): array
    {
        return self::getInstance()->getRepository()->findAll();
    }

    /**
     * Returns the plugins whose reported name matches, ignoring letter case.
     *
     * @return array<int, AbstractGameFile>
     */
    public static function findByReportedName(string $reportedName): array
    {
        return self::getInstance()->entityManager
            ->createQueryBuilder()
            ->select('p')
            ->from(AbstractGameFile::class, 'p')
            ->where('LOWER(p.reportedName) = :reportedName')
            ->setParameter('reportedName', mb_strtolower($reportedName))
            ->getQuery()
            ->getResult();
    }

    /**
     * Returns the plugins that currently use a runtime FormID prefix, such as 05 or FE001.
     *
     * More than one row means the stored load order is inconsistent; the caller
     * decides how to report that instead of this method picking one.
     *
     * @return array<int, AbstractGameFile>
     */
    public static function findByFormidPrefix(string $formidPrefix): array
    {
        return self::getInstance()->entityManager
            ->createQueryBuilder()
            ->select('p')
            ->from(AbstractGameFile::class, 'p')
            ->where('p.formidPrefix = :formidPrefix')
            ->setParameter('formidPrefix', $formidPrefix)
            ->getQuery()
            ->getResult();
    }

    /**
     * Replaces the active load order with a validated manifest in one transaction.
     *
     * Plugins in the manifest are inserted or updated by canonical name. Plugins
     * not in it keep their row, but lose their prefix so old runtime IDs cannot
     * match them. Nothing is deleted, so stable links to plugins are preserved.
     *
     * @param array<int, array{canonical_name: string, reported_name: string, is_light: bool,
     *     compile_index: int, small_file_compile_index: int, partial_index: int,
     *     formid_prefix: string}> $entries
     */
    public static function synchronizeLoadOrder(array $entries, DateTimeImmutable $moment): void
    {
        $dao = self::getInstance();
        $dao->entityManager->wrapInTransaction(static function () use ($dao, $entries, $moment): void {
            $stored = [];
            foreach ($dao->getRepository()->findAll() as $plugin) {
                $stored[$plugin->getCanonicalName()] = $plugin;
            }

            foreach ($entries as $entry) {
                $plugin = $stored[$entry['canonical_name']] ?? new AbstractGameFile($entry['canonical_name']);
                $plugin->applyManifestEntry(
                    $entry['reported_name'],
                    $entry['is_light'],
                    $entry['compile_index'],
                    $entry['small_file_compile_index'],
                    $entry['partial_index'],
                    $entry['formid_prefix'],
                    $moment
                );
                $dao->entityManager->persist($plugin);
                unset($stored[$entry['canonical_name']]);
            }

            foreach ($stored as $missingPlugin) {
                if ($missingPlugin->getFormidPrefix() !== '') {
                    $missingPlugin->deactivate($moment);
                }
            }
            $dao->entityManager->flush();
        });
    }

    private static function getInstance(): self
    {
        return self::$instance ?? throw new \LogicException(
            'Database::boot() must be called before querying plugins.'
        );
    }

    private function getRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(AbstractGameFile::class);
    }
}
