<?php

/**
 * Maps an author's Enabled choice for one gesture variant (core_gesture_variant_choice).
 *
 * The stock catalog row (core_gesture_variant) keeps the shipped default; a
 * choice row, by donor_identity, overrides it. Switching back to the default
 * removes the choice, so the Animations page lists a variant as Manual only
 * while the author's choice differs from stock.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_gesture_variant_choice')]
class AbstractGestureVariantChoice
{
    #[ORM\Id]
    #[ORM\Column(name: 'donor_identity', type: 'text')]
    protected string $donorIdentity;

    #[ORM\Column(type: 'boolean')]
    protected bool $enabled = false;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME, options: ['default' => new CurrentTimestamp()])]
    protected DateTimeImmutable $updatedAt;
}
