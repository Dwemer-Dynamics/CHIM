<?php

/**
 * Remembers a unit of background work that keeps failing, so it is retried later instead of on every run.
 *
 * A row exists only while the unit fails; a success deletes it. Deleting the
 * table only makes failing units be retried sooner: no result depends on it.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_worker_unit')]
class AbstractWorkerUnit
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    protected string $worker;

    #[ORM\Id]
    #[ORM\Column(name: 'unit_key', type: 'text')]
    protected string $unitKey;

    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    protected int $failures = 0;

    #[ORM\Column(name: 'last_error', type: 'text', nullable: true)]
    protected ?string $lastError = null;

    #[ORM\Column(name: 'retry_after', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $retryAfter;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;
}
