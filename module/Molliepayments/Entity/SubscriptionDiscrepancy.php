<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'molliepayments_subscription_discrepancy')]
class SubscriptionDiscrepancy
{
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    public string $fingerprint;
}
