<?php

declare(strict_types=1);

namespace Box\Mod\Molliepayments\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Module-owned audit record. Runtime writes use DBAL to avoid stale ORM state. */
#[ORM\Entity]
#[ORM\Table(name: 'molliepayments_attempt')]
#[ORM\UniqueConstraint(name: 'mp_active_invoice', columns: ['active_invoice'])]
#[ORM\UniqueConstraint(name: 'mp_provider_payment', columns: ['gateway_id', 'environment', 'payment_id'])]
#[ORM\UniqueConstraint(name: 'mp_idempotency', columns: ['idempotency_key'])]
#[ORM\UniqueConstraint(name: 'mp_subscription_order', columns: ['subscription_order_id'])]
#[ORM\Index(name: 'mp_invoice', columns: ['invoice_id'])]
class MolliePaymentAttempt
{
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    public string $id;

    #[ORM\Column(type: 'integer')]
    public int $invoiceId;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $activeInvoice = null;

    #[ORM\Column(type: 'integer')]
    public int $gatewayId;

    #[ORM\Column(type: 'integer')]
    public int $clientId;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $paymentId = null;

    #[ORM\Column(length: 4)]
    public string $environment;

    #[ORM\Column(type: 'decimal', precision: 18, scale: 2)]
    public string $amount;

    #[ORM\Column(length: 3)]
    public string $currency;

    #[ORM\Column(length: 24)]
    public string $status = 'creating';

    #[ORM\Column(length: 64)]
    public string $idempotencyKey;

    // A non-reversible binding prevents replay with a rotated API credential.
    #[ORM\Column(length: 64)]
    public string $credentialFingerprint;

    #[ORM\Column(type: 'text')]
    public string $request;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    #[ORM\Column(length: 32, nullable: true)]
    public ?string $lease = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $leaseUntil = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $settledTransactionId = null;

    #[ORM\Column(length: 64, nullable: true)]
    public ?string $error = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $creationRetryAt = null;

    #[ORM\Column(length: 32, nullable: true)]
    public ?string $consentVersion = null;

    // Immutable local v4 scope; never sent as provider metadata.
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $consentScope = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $consentText = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $consentAcceptedAt = null;

    #[ORM\Column(length: 24, nullable: true)]
    public ?string $onboardingStatus = null;

    #[ORM\Column(length: 128, nullable: true)]
    public ?string $mandateId = null;

    #[ORM\Column(length: 24, nullable: true)]
    public ?string $mandateStatus = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $mandateVerifiedAt = null;

    #[ORM\Column(type: 'integer', nullable: true)]
    public ?int $subscriptionOrderId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $subscriptionRequest = null;

    #[ORM\Column(length: 128, nullable: true)]
    public ?string $subscriptionId = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $subscriptionTerminatedAt = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $mandateRetryAt = null;
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    public ?int $mandateRetries = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $subscriptionRetryAt = null;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $subscriptionRecoveryStartedAt = null;
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    public ?int $subscriptionRetries = null;

    #[ORM\Column(length: 32, nullable: true)]
    public ?string $recoveryNotified = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $recoveryNoticeAt = null;
    #[ORM\Column(length: 40, nullable: true)]
    public ?string $subscriptionFailure = null;
}
