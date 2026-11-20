<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'molliepayments_collection_policy')]
class CollectionPolicy
{
    // Zero identifies the installation cutoff. Positive IDs identify paused host clients.
    #[ORM\Id]
    #[ORM\Column(type: Types::BIGINT)]
    public int $clientId;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $activationAt = null;

    // No Phase 1 action sets this independent opt-in. Existing installations upgrade with NULL.
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $chargeActivationAt = null;
}
