<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'molliepayments_subscription_discrepancy')]
class SubscriptionDiscrepancy
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    public string $fingerprint;

    #[ORM\Column(length: 96, nullable: true, unique: true)]
    public ?string $recoveryIncident = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $recoveryRetryAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $recoveryNotifiedAt = null;
}
