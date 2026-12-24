<?php

/**
 * Stores one game file (.esm, .esp or .esl) and where it currently sits in the load order.
 *
 * The canonical name is the stable key. The indices and FormID prefix describe
 * the most recent manifest sent by the DLL; a plugin missing from that
 * manifest keeps its row but has an empty prefix, so runtime IDs never match it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_game_files')]
#[ORM\Index(name: 'core_game_files_formid_prefix_idx', columns: ['formid_prefix'])]
class AbstractGameFile
{
    #[ORM\Id]
    #[ORM\Column(name: 'canonical_name', type: 'string', length: 255)]
    protected string $canonicalName;

    #[ORM\Column(name: 'reported_name', type: 'text')]
    protected string $reportedName;

    #[ORM\Column(name: 'is_light', type: 'boolean', options: ['default' => false])]
    protected bool $isLight = false;

    #[ORM\Column(name: 'compile_index', type: 'integer', options: ['default' => 0])]
    protected int $compileIndex = 0;

    #[ORM\Column(name: 'small_file_compile_index', type: 'integer', options: ['default' => 0])]
    protected int $smallFileCompileIndex = 0;

    #[ORM\Column(name: 'partial_index', type: 'integer', options: ['default' => 0])]
    protected int $partialIndex = 0;

    #[ORM\Column(name: 'formid_prefix', type: 'text', options: ['default' => ''])]
    protected string $formidPrefix = '';

    #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
    protected \DateTimeImmutable $updatedAt;

    /**
     * Creates a plugin row for a canonical name seen for the first time.
     */
    public function __construct(string $canonicalName)
    {
        $this->canonicalName = $canonicalName;
    }

    /**
     * Records the plugin's place in the load order reported by the latest manifest.
     */
    public function applyManifestEntry(
        string $reportedName,
        bool $isLight,
        int $compileIndex,
        int $smallFileCompileIndex,
        int $partialIndex,
        string $formidPrefix,
        DateTimeImmutable $updatedAt
    ): void {
        $this->reportedName = $reportedName;
        $this->isLight = $isLight;
        $this->compileIndex = $compileIndex;
        $this->smallFileCompileIndex = $smallFileCompileIndex;
        $this->partialIndex = $partialIndex;
        $this->formidPrefix = $formidPrefix;
        $this->updatedAt = $updatedAt;
    }

    /**
     * Marks the plugin as not loaded by clearing its prefix; the row and its stable links stay.
     */
    public function deactivate(DateTimeImmutable $updatedAt): void
    {
        $this->formidPrefix = '';
        $this->updatedAt = $updatedAt;
    }

    /**
     * Returns the normalized plugin name used as the key.
     */
    public function getCanonicalName(): string
    {
        return $this->canonicalName;
    }

    /**
     * Returns the plugin name exactly as the game reported it.
     */
    public function getReportedName(): string
    {
        return $this->reportedName;
    }

    /**
     * Tells whether the plugin uses the light (ESL) FormID layout.
     */
    public function isLight(): bool
    {
        return $this->isLight;
    }

    /**
     * Returns the normal load-order index.
     */
    public function getCompileIndex(): int
    {
        return $this->compileIndex;
    }

    /**
     * Returns the light plugin index.
     */
    public function getSmallFileCompileIndex(): int
    {
        return $this->smallFileCompileIndex;
    }

    /**
     * Returns the combined index the game reports for the plugin.
     */
    public function getPartialIndex(): int
    {
        return $this->partialIndex;
    }

    /**
     * Returns the runtime FormID prefix, or an empty string when the plugin is not loaded.
     */
    public function getFormidPrefix(): string
    {
        return $this->formidPrefix;
    }

    /**
     * Returns when the plugin row was last changed by a manifest.
     */
    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
