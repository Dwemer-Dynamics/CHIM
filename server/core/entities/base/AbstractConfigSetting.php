<?php

declare(strict_types=1);

namespace Chim\Core\Entities\Base;

use Chim\Core\DbManager\Types\PreciseDateTimeType;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'core_config_setting')]
class AbstractConfigSetting
{
    #[ORM\Id]
    #[ORM\Column(name: 'config_key', type: 'text')]
    protected string $key;

    #[ORM\Column(name: 'config_value', type: 'json', options: ['jsonb' => true])]
    protected mixed $value;

    #[ORM\Column(name: 'updated_at', type: PreciseDateTimeType::NAME)]
    protected DateTimeImmutable $updatedAt;

    public function __construct(string $key, mixed $value, DateTimeImmutable $updatedAt)
    {
        $this->key = $key;
        $this->value = $value;
        $this->updatedAt = $updatedAt;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public function setValue(mixed $value, DateTimeImmutable $updatedAt): void
    {
        $this->value = $value;
        $this->updatedAt = $updatedAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
