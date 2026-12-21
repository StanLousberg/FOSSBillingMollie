<?php

declare(strict_types=1);

use Box\Mod\Email\Entity\EmailTemplate;
use Box\Mod\Email\Entity\QueuedEmail;
use Box\Mod\Email\Service as EmailService;
use Box\Mod\Invoice\Api\Guest;
use Box\Mod\Invoice\Entity\GatewayChargeAttempt;
use Box\Mod\Invoice\Entity\Invoice;
use Box\Mod\Invoice\Entity\InvoiceCardCharge;
use Box\Mod\Invoice\Entity\InvoiceCredit;
use Box\Mod\Invoice\Entity\InvoiceItem;
use Box\Mod\Invoice\Entity\PayGateway;
use Box\Mod\Invoice\Entity\Subscription;
use Box\Mod\Invoice\Entity\Tax;
use Box\Mod\Invoice\Event\AfterAdminInvoiceIssueEvent;
use Box\Mod\Invoice\Event\AfterAdminInvoicePaymentReceivedEvent;
use Box\Mod\Invoice\Event\AfterInvoiceIsDueEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceIssueEvent;
use Box\Mod\Invoice\Event\BeforeAdminInvoiceSendReminderEvent;
use Box\Mod\Invoice\Event\BeforeInvoiceIsDueEvent;
use Box\Mod\Invoice\Service as InvoiceService;
use Box\Mod\Invoice\ServiceSavedCards;
use Box\Mod\Invoice\ServiceSubscription;
use Box\Mod\Invoice\ServiceTax;
use Box\Mod\Molliepayments\Support\RecurringEligibility;
use Box\Mod\Molliepayments\Support\SubscriptionInterval;
use Box\Mod\Order\Entity\ClientOrderCancelRequest;
use Box\Mod\Order\Event\AfterAdminOrderUpdateEvent;
use Box\Mod\Order\Event\BeforeAdminOrderUpdateEvent;
use Doctrine\ORM\Tools\SchemaTool;
use FOSSBilling\Core\Api\Proxy;
use FOSSBilling\Core\Exception\InformationException;
use FOSSBilling\Core\Period;
use FOSSBilling\Core\Twig\TwigFactory;

require_once dirname(__DIR__) . '/MultiOrderContext.php';

function mollieNativeSubscriptionContext(): object
{
    if (!method_exists(Invoice::class, 'isSubscriptionPaymentDraft')
        || !method_exists(InvoiceService::class, 'applyCredit')
        || !class_exists(GatewayChargeAttempt::class)) {
        test()->markTestSkipped('This characterization requires the newer native subscription renewal and payment paths.');
    }
    $ctx = mollieOnboarding(molliePaymentContext());
    (new SchemaTool($ctx->em))->createSchema(array_map($ctx->em->getClassMetadata(...), [Tax::class, GatewayChargeAttempt::class, InvoiceCredit::class, InvoiceCardCharge::class, ClientOrderCancelRequest::class]));
    $ctx->invoiceService = new InvoiceService();
    $ctx->invoiceService->setDi($ctx->di);
    $ctx->services['invoice'] = $ctx->invoiceService;
    $ctx->subscriptions = new ServiceSubscription();
    $ctx->subscriptions->setDi($ctx->di);
    $ctx->services['invoice/subscription'] = $ctx->subscriptions;
    $ctx->order->setPrice('12.34')->setExpiresAt(new DateTimeImmutable('2030-01-15'));
    $ctx->di['period'] = $ctx->di->protect(static fn (string $code): Period => new Period($code));
    $ctx->services['invoice/tax'] = new ServiceTax();
    $ctx->services['invoice/tax']->setDi($ctx->di);
    $ctx->services['system']->shouldReceive('getParamValue')->byDefault()->andReturnNull();
    $ctx->em->flush();

    return $ctx;
}

function mollieNativeRegisterSubscription(object $ctx): Subscription
{
    $id = $ctx->subscriptions->create($ctx->client, $ctx->gateway, [
        'sid' => 'sub_disposable', 'status' => 'active', 'period' => '1M',
        'amount' => '12.34', 'currency' => 'EUR', 'rel_type' => 'invoice', 'rel_id' => $ctx->invoice->getId(),
    ]);

    return $ctx->em->find(Subscription::class, $id);
}

test('native invoice subscription period uses renewal price and requires exactly one order', function (array $additionalPeriods, ?string $expected, array $intervals): void {
    $ctx = mollieNativeSubscriptionContext();
    foreach ($additionalPeriods as $period) {
        mollieExtraOrder($ctx, $period);
    }

    $scope = RecurringEligibility::scope($ctx->em, $ctx->invoice);
    expect($ctx->subscriptions->getSubscriptionPeriod($ctx->invoice))->toBe($expected)
        ->and(array_map(SubscriptionInterval::fromPeriod(...), array_column($scope['recurring_orders'], 'period')))->toBe($intervals);
})->with([
    'monthly alone' => [[], '1M', ['1 month']],
    'compatible monthly' => [['1M'], null, ['1 month', '1 month']],
    'monthly and annual' => [['1Y'], null, ['1 month', '12 months']],
    'monthly and one-time' => [[null], null, ['1 month']],
    'Mollie cannot represent biennial' => [['2Y'], null, ['1 month', null]],
]);

test('Mollie intervals preserve cadence and enforce the documented upper bounds', function (string $period, ?string $expected): void {
    expect(SubscriptionInterval::fromPeriod($period))->toBe($expected);
})->with([
    ['1D', '1 day'], ['365D', '365 days'], ['366D', null], ['1W', '1 week'],
    ['52W', '52 weeks'], ['53W', null], ['12M', '12 months'], ['13M', null],
    ['1Y', '12 months'], ['2Y', null], ['0M', null], ['', null],
]);

test('native source ownership includes even the unrelated one-time order but renewal resolves one order', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $oneTime = mollieExtraOrder($ctx, null);
    mollieNativeRegisterSubscription($ctx);

    expect($ctx->subscriptions->hasActiveSubscriptionForOrder($ctx->order))->toBeTrue()
        ->and($ctx->subscriptions->hasUncanceledSubscriptionForOrder($oneTime))->toBeTrue()
        ->and($ctx->invoiceService->getOrderIdFromInvoice($ctx->invoice->getId()))->toBe($ctx->order->getId());
    expect(fn () => $ctx->subscriptions->assertNoSharedSubscriptionForOrder($oneTime))
        ->toThrow(InformationException::class, 'Reconcile the shared gateway subscription');
});

test('native order cancellation treats all live members on the same source invoice as shared', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $other = mollieExtraOrder($ctx);
    $link = mollieNativeRegisterSubscription($ctx);

    expect(fn () => $ctx->subscriptions->assertNoSharedSubscriptionForOrder($other))
        ->toThrow(InformationException::class, 'Reconcile the shared gateway subscription');
    expect($link->getStatus())->toBe('active')
        ->and($ctx->subscriptions->hasUncanceledSubscriptionForOrder($ctx->order))->toBeTrue();
});

test('native merge keys separate differing renewal dates and currencies', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $other = mollieExtraOrder($ctx);
    $mergeKey = new ReflectionMethod(InvoiceService::class, 'renewalMergeKey');
    $key = $mergeKey->invoke($ctx->invoiceService, $ctx->order);
    expect($mergeKey->invoke($ctx->invoiceService, $other))->toBe($key);
    $other->setExpiresAt(new DateTimeImmutable('2030-01-16'));
    expect($mergeKey->invoke($ctx->invoiceService, $other))->not->toBe($key);
    $other->setExpiresAt($ctx->order->getExpiresAt())->setCurrency('USD');
    expect($mergeKey->invoke($ctx->invoiceService, $other))->not->toBe($key);
});

test('ordinary native renewals accept credit even while marked subscription renewals reject it', function (bool $marked): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieNativeRegisterSubscription($ctx);
    $ctx->invoice->setStatus('paid');
    $ctx->order->setStatus('active');
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    $ctx->em->flush();
    $renewal = $ctx->invoiceService->generateForOrder($ctx->order, subscriptionPayment: $marked);
    $ctx->invoiceService->issueInvoice($renewal, ['use_credits' => false]);
    mollieCredit($ctx, '20.00');

    expect($renewal->isSubscriptionPaymentDraft())->toBe($marked)
        ->and($ctx->subscriptions->hasActiveSubscriptionForOrder($ctx->order))->toBeTrue()
        ->and($ctx->invoiceService->payInvoiceWithCredits($renewal))->toBe(!$marked)
        ->and($renewal->getStatus())->toBe($marked ? 'unpaid' : 'paid');
})->with([true, false]);

test('guest payment can still obtain competing payment instructions for a marked invoice assigned to Mollie', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieNativeRegisterSubscription($ctx);
    $ctx->invoice->setGateway($ctx->gateway)->setHashExpiresAt(new DateTimeImmutable('+1 day'));
    $ctx->invoice->setSubscriptionPaymentDraft();
    $ctx->item->setTask(InvoiceItem::TASK_RENEW);
    $other = new PayGateway();
    $other->setGateway('Custom')->setName('Disposable offline method')->setEnabled(true)->setAllowSingle(true);
    $other->setConfig(mollieGatewayValue('config', ['single' => 'Disposable payment instructions']));
    $ctx->em->persist($other);
    $ctx->em->flush();

    $ctx->di['api_system'] = new Proxy($ctx->client);
    $ctx->services['system']->shouldReceive('renderAdapterTplString')->with('Disposable payment instructions', Mockery::type('array'))->andReturn('Disposable payment instructions');
    $guest = new Guest();
    $guest->setDi($ctx->di);
    $guest->setService($ctx->invoiceService);
    $guest->setIp('192.0.2.1');

    $payment = $guest->payment(['hash' => $ctx->invoice->getHash(), 'gateway_id' => $other->getId()]);
    expect($payment['result'])->toBe('Disposable payment instructions')
        ->and($payment['subscription'])->toBeFalse();
});

test('native renewal issuance exposes exact gross amount, covered orders, periods and date', function (bool $merged): void {
    $ctx = mollieNativeSubscriptionContext();
    $ctx->order->setStatus('active')->setQuantity(2);
    $ctx->services['system']->shouldReceive('getParamValue')->with('tax_enabled', false)->andReturn(true);
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    $rate = new Tax();
    $rate->setName('Fixture tax')->setTaxrate('20')->setLevel(1);
    $ctx->em->persist($rate);
    mollieExtraLine($ctx, 'setup');
    mollieExtraLine($ctx, 'discount');
    $orders = [$ctx->order];
    if ($merged) {
        $other = mollieExtraOrder($ctx);
        $other->setQuantity(1);
        $orders[] = $other;
    }
    $ctx->em->flush();

    $seen = [];
    $ctx->di['event_dispatcher']->addListener(BeforeAdminInvoiceIssueEvent::class, function ($event) use ($ctx, &$seen): void {
        $seen[] = $ctx->em->find(Invoice::class, $event->invoiceId)->isIssued();
    });
    $ctx->di['event_dispatcher']->addListener(AfterAdminInvoiceIssueEvent::class, function ($event) use ($ctx, &$seen): void {
        $seen[] = $ctx->em->find(Invoice::class, $event->invoiceId)->isIssued();
    });

    $invoice = $merged ? $ctx->invoiceService->generateMergedInvoiceForOrders($orders) : $ctx->invoiceService->generateForOrder($ctx->order);
    expect($ctx->invoiceService->issueInvoice($invoice, ['use_credits' => false]))->toBeTrue();
    $lines = $ctx->em->getRepository(InvoiceItem::class)->findByInvoiceId($invoice->getId());
    expect($seen)->toBe([false, true])
        ->and($invoice->getCurrency())->toBe('EUR')
        ->and($invoice->getDueAt()->format('Y-m-d'))->toBe('2030-01-15')
        ->and(array_map(fn (InvoiceItem $line) => $line->getOrderId(), $lines))->toBe(array_map(fn ($order) => $order->getId(), $orders))
        ->and(array_unique(array_map(fn (InvoiceItem $line) => $line->getPeriod(), $lines)))->toBe(['1M'])
        ->and(array_unique(array_map(fn (InvoiceItem $line) => $line->getTask(), $lines)))->toBe([InvoiceItem::TASK_RENEW])
        ->and(number_format($ctx->invoiceService->getTotalWithTax($invoice), 2, '.', ''))->toBe($merged ? '44.42' : '29.62');
})->with([false, true]);

test('staff and before-due reminder can be vetoed but the overdue sender bypasses that event', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieNativeRegisterSubscription($ctx);
    $ctx->invoice->setSubscriptionPaymentDraft();
    $ctx->invoice->setDueAt(new DateTimeImmutable('+3 days'));
    $ctx->client->setBillingEmail('billing@example.invalid');
    $ctx->em->flush();
    $vetoes = 0;
    $ctx->di['event_dispatcher']->addListener(BeforeAdminInvoiceSendReminderEvent::class, function () use (&$vetoes): never {
        ++$vetoes;
        throw new InformationException('Automatic collection remains active');
    });
    $ctx->services['email'] = Mockery::mock();
    $ctx->services['email']->shouldReceive('sendTemplate')->once()->with(Mockery::on(
        static fn (array $mail): bool => $mail['code'] === 'mod_invoice_due_after' && $mail['client_billing_email'] === 'billing@example.invalid'
    ));
    expect(fn () => $ctx->invoiceService->sendInvoiceReminder($ctx->invoice))->toThrow(InformationException::class, 'Automatic collection remains active');
    $ctx->invoiceService->onEventBeforeInvoiceIsDue(new BeforeInvoiceIsDueEvent($ctx->invoice->getId(), 3, [3]));
    expect($vetoes)->toBe(2);
    $ctx->invoice->setDueAt(new DateTimeImmutable('-5 days'));
    $ctx->em->flush();
    $ctx->invoiceService->onEventAfterInvoiceIsDue(new AfterInvoiceIsDueEvent($ctx->invoice->getId(), 5, [5]));
    $ctx->em->refresh($ctx->invoice);
    expect($vetoes)->toBe(2)->and($ctx->invoice->getRemindedAt())->not->toBeNull();
});

test('staff saved-method charge reaches the provider boundary on a marked invoice assigned to Mollie', function (string $gatewayName): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieNativeRegisterSubscription($ctx);
    $ctx->invoice->setGateway($ctx->gateway)->setSubscriptionPaymentDraft();
    $other = new PayGateway();
    $other->setGateway($gatewayName)->setName($gatewayName)->setEnabled(true)->setAllowSingle(true);
    $ctx->em->persist($other);
    $ctx->em->flush();

    require_once PATH_LIBRARY . '/Payment/Adapter/' . $gatewayName . '.php';
    $adapter = Mockery::mock('Payment_Adapter_' . $gatewayName);
    $adapter->shouldReceive('gatewayId')->andReturn($other->getId());
    $adapter->shouldReceive('savedCard')->with($ctx->client->getId())->andReturn(['card' => 'Disposable method']);
    $adapter->shouldReceive('chargeSavedCard')->once()->with($ctx->invoice, Mockery::type('string'))
        ->andThrow(new InformationException('Fixture declined'));
    $savedCards = new ServiceSavedCards();
    $savedCards->setDi($ctx->di);

    expect($savedCards->charge($ctx->invoice, $adapter, true))->toBe(['paid' => false, 'error' => 'Fixture declined'])
        ->and($ctx->invoice->getStatus())->toBe('unpaid');
})->with(['Stripe', 'PayPalEmail']);

test('native callback renewal creates one marked invoice and leaves the other source order unbilled', function (bool $combined): void {
    $ctx = mollieNativeSubscriptionContext();
    $ctx->invoice->setStatus('paid');
    $ctx->order->setStatus('active');
    $other = $combined ? mollieExtraOrder($ctx) : null;
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    $ctx->em->flush();
    $link = mollieNativeRegisterSubscription($ctx);
    $ctx->services['email'] = Mockery::mock();
    $ctx->services['email']->shouldReceive('sendTemplate')->once()->with(Mockery::on(
        static fn (array $mail): bool => $mail['code'] === 'mod_invoice_created' && $mail['invoice']['issued']
    ));
    $ctx->di['event_dispatcher']->addListener(AfterAdminInvoiceIssueEvent::class, $ctx->invoiceService->sendIssuedInvoiceEmail(...));

    $renewal = $ctx->invoiceService->generateRenewalInvoiceForSubscriptionPayment(
        $link->getSid(), $ctx->client->getId(), $ctx->gateway->getId(), $ctx->invoice->getId()
    );
    expect($renewal)->toBeInstanceOf(Invoice::class)
        ->and($renewal->isIssued())->toBeTrue()
        ->and($renewal->isSubscriptionPaymentDraft())->toBeTrue()
        ->and($ctx->invoiceService->getOrderIdFromInvoice($renewal->getId()))->toBe($ctx->order->getId());
    if ($other !== null) {
        expect($ctx->subscriptions->hasActiveSubscriptionForOrder($other))->toBeTrue()
            ->and($other->getUnpaidInvoiceId())->toBeNull();
    }
})->with([false, true]);

test('native order update exposes price and period changes without rewriting authorization', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $scope = RecurringEligibility::scope($ctx->em, $ctx->invoice);
    $seen = [];
    $ctx->di['event_dispatcher']->addListener(BeforeAdminOrderUpdateEvent::class, function (BeforeAdminOrderUpdateEvent $event) use (&$seen): void {
        $seen[] = [$event->orderId, $event->input['price'], $event->input['period']];
    });
    $ctx->di['event_dispatcher']->addListener(AfterAdminOrderUpdateEvent::class, function (AfterAdminOrderUpdateEvent $event) use ($ctx, &$seen): void {
        $seen[] = [$event->orderId, $ctx->order->getPrice(), $ctx->order->getPeriod()];
    });

    expect($ctx->services['order']->updateOrder($ctx->order, ['price' => '25.00', 'period' => '1Y']))->toBeTrue();
    expect($seen)->toBe([[$ctx->order->getId(), '25.00', '1Y'], [$ctx->order->getId(), '25', '1Y']])
        ->and($ctx->invoiceService->resolveRenewalLine($ctx->order)['price'])->toBe('25')
        ->and(RecurringEligibility::applicability($ctx->em, $scope['recurring_orders'], $ctx->client->getId(), 'EUR')['applicable_orders'])->toBe([]);
});

test('native credit settlement sends one paid confirmation when replayed', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $ctx->di['event_dispatcher']->addListener(AfterAdminInvoicePaymentReceivedEvent::class, $ctx->invoiceService->sendPaidInvoiceEmail(...));
    $ctx->services['email'] = Mockery::mock();
    $ctx->services['email']->shouldReceive('sendTemplate')->once()->with(Mockery::on(
        static fn (array $mail): bool => $mail['code'] === 'mod_invoice_paid' && $mail['invoice']['status'] === 'paid'
    ));
    mollieCredit($ctx, '20.00');

    expect($ctx->invoiceService->payInvoiceWithCredits($ctx->invoice))->toBeTrue()
        ->and($ctx->invoiceService->payInvoiceWithCredits($ctx->invoice))->toBeFalse();
});

test('marked subscription renewal also rejects explicit partial account credit', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $ctx->invoice->setSubscriptionPaymentDraft();
    $ctx->em->flush();
    mollieCredit($ctx, '20.00');

    expect(fn () => $ctx->invoiceService->applyCredit($ctx->invoice, 1.0))
        ->toThrow(InformationException::class, 'Account credit cannot pay an invoice awaiting a subscription payment');
    expect(mollieBalance($ctx))->toBe(2000);
});

test('staff offline receipt can settle an invoice that is still marked for subscription payment', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieNativeRegisterSubscription($ctx);
    $ctx->invoice->setGateway($ctx->gateway)->setSubscriptionPaymentDraft();
    $offline = new PayGateway();
    $offline->setGateway('Custom')->setName('Disposable offline method')->setEnabled(true)->setAllowSingle(true);
    $ctx->em->persist($offline);
    $ctx->em->flush();

    expect($ctx->invoiceService->markAsPaidByAdmin($ctx->invoice, [
        'gateway_id' => $offline->getId(),
        'transactionId' => 'offline_fixture_receipt',
    ]))->toBeTrue()
        ->and($ctx->invoice->getStatus())->toBe('paid')
        ->and($ctx->subscriptions->hasUncanceledSubscriptionForOrder($ctx->order))->toBeTrue();
});

test('combined checkout authorization remains bound to the verified profile and mandate', function (string $mismatch): void {
    $ctx = mollieOnboarding(molliePaymentContext());
    mollieFirst($ctx);
    mollieExtraOrder($ctx);
    mollieHistoricalScope($ctx);
    $ctx->status = 'paid';
    $ctx->mutatePayment = static function (array $payment) use ($mismatch): array {
        if ($mismatch === 'profile') {
            $payment['profileId'] = 'pfl_foreign_fixture';
        } else {
            $payment['_links']['mandate']['href'] = 'https://api.mollie.com/v2/customers/cst_disposable/mandates/mdt_conflicting';
        }

        return $payment;
    };
    if ($mismatch === 'profile') {
        expect(fn () => mollieWebhook($ctx))->toThrow(Payment_Exception::class, 'authorization verification failed');
    } else {
        mollieWebhook($ctx);
    }

    expect(mollieAttempt($ctx)['onboarding_status'])->not->toBe('ready')
        ->and($ctx->invoice->getStatus())->toBe($mismatch === 'profile' ? 'unpaid' : 'paid');
})->with(['profile', 'mandate']);

test('accepted coverage excludes a canceled member or changed currency without widening to a new order', function (string $change): void {
    $ctx = mollieNativeSubscriptionContext();
    $member = mollieExtraOrder($ctx);
    $scope = RecurringEligibility::scope($ctx->em, $ctx->invoice);
    if ($change === 'cancellation') {
        $member->setStatus('canceled');
    } else {
        $member->setCurrency('USD');
    }
    mollieExtraOrder($ctx);
    $coverage = RecurringEligibility::applicability($ctx->em, $scope['recurring_orders'], $ctx->client->getId(), 'EUR');

    expect(array_column($coverage['applicable_orders'], 'order_id'))->toBe([(string) $ctx->order->getId()])
        ->and(array_column($coverage['excluded_orders'], 'exclusion_reason'))->toBe([$change === 'cancellation' ? 'order_unavailable' : 'currency_changed']);
})->with(['cancellation', 'currency']);

test('native editable templates render localized subscription notices and queue once per event', function (string $case): void {
    $ctx = mollieNativeSubscriptionContext();
    if ($case === 'unallocated') {
        mollieFirst($ctx);
        $ctx->status = 'paid';
        mollieWebhook($ctx);
    }
    (new SchemaTool($ctx->em))->createSchema([$ctx->em->getClassMetadata(QueuedEmail::class)]);
    $ctx->client->setBillingEmail('billing@example.invalid');
    $ctx->em->flush();
    $ctx->di['api_guest'] = Mockery::mock()->shouldReceive('system_company')->andReturn([])->getMock();
    $ctx->di['mod'] = $ctx->di->protect(static fn (string $module) => Mockery::mock()->shouldReceive('getConfig')->andReturn([])->getMock());
    $ctx->di['twig_factory'] = new TwigFactory($ctx->di);
    $system = Mockery::mock(Box\Mod\System\Service::class)->makePartial();
    $system->setDi($ctx->di);
    $system->shouldReceive('getCompany')->andReturn(['name' => 'Example Hosting']);
    $system->shouldReceive('getParamValue')->byDefault()->andReturnNull();
    $system->shouldReceive('getParamValue')->with('company_email')->andReturn('hosting@example.invalid');
    $system->shouldReceive('getParamValue')->with('company_name')->andReturn('Example Hosting');
    $system->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $system->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    $ctx->services['system'] = $system;
    $email = new EmailService();
    $email->setDi($ctx->di);

    $template = $email->templateCreate('mod_molliepayments_fixture', 'Payment notice', 'Automatic collection', 1);
    expect($email->updateTemplate($template, subject: 'Next collection'))->toBeTrue();
    expect($email->sendTemplate([
        'code' => $template->getActionCode(),
        'to_client' => $ctx->client->getId(),
        'client_billing_email' => $ctx->client->getBillingEmail(),
        'attachment' => ['name' => 'invoice.pdf', 'content' => '%PDF-fixture', 'mime' => 'application/pdf'],
    ]))->toBeTrue();

    $queued = $ctx->em->getRepository(QueuedEmail::class)->findOneBy([]);
    expect($queued->getRecipient())->toBe('billing@example.invalid')
        ->and($queued->getSubject())->toBe('Next collection')
        ->and($queued->getAttachmentName())->toBe('invoice.pdf')
        ->and($queued->getAttachmentMime())->toBe('application/pdf')
        ->and($queued->getAttachmentContent())->toBe('%PDF-fixture');

    $ctx->services['email'] = $email;
    $ctx->services['currency'] = new Box\Mod\Currency\Service();
    $ctx->services['currency']->setDi($ctx->di);
    $notice = new Box\Mod\Molliepayments\SubscriptionNotice($ctx->di);
    $failure = new Mollie\Api\Resources\Payment(Mollie\Api\MollieApiClient::fake([]));
    $failure->details = (object) ['failureReason' => 'insufficient_funds'];
    $failure->amount = new Mollie\Api\Http\Data\Money('EUR', '12.34');
    $failure->createdAt = '2025-01-15T10:00:00+00:00';
    $ctx->invoice->setDueAt(new DateTimeImmutable('2025-01-20'));
    if ($case === 'paid') {
        $ctx->invoice->setStatus('paid');
    }
    $ctx->em->flush();
    $subscription = mollieNativeRegisterSubscription($ctx);
    $notice->failed($ctx->invoice, $subscription->getSid(), $failure, $ctx->order);
    $notice->failed($ctx->invoice, $subscription->getSid(), $failure, $ctx->order);
    if ($case !== 'paid') {
        $ctx->invoice->setStatus('paid');
        $ctx->order->setStatus('active');
        $ctx->em->flush();
        $renewal = $ctx->invoiceService->generateForOrder($ctx->order);
        $ctx->invoiceService->issueInvoice($renewal, ['use_credits' => false]);
        $renewal->setDueAt(new DateTimeImmutable($case === 'overdue' ? 'yesterday' : 'tomorrow'));
        $ctx->em->flush();
        if ($case === 'unallocated') {
            mollieRenewalAttempt($ctx, date('Y-m-d'));
            $receipt = mollieRenewalCallback($ctx, 'tr_shortBeforeTermination', date('Y-m-d'), '10.00');
            $ctx->transactionService->preProcessTransaction($receipt);
            expect($receipt->getInvoice())->toBeNull()->and(mollieBalance($ctx))->toBe(1000)
                ->and($ctx->invoiceService->getBalanceDue($renewal))->toBe(12.34);
        } elseif ($case === 'pending') {
            $ctx->em->persist((new Box\Mod\Invoice\Entity\Transaction())->setInvoice($ctx->invoice)->setGateway($ctx->gateway)
                ->setSId($subscription->getSid())->setStatus('received')->setTxnId('tr_clearing')->setTxnStatus('pending'));
        } elseif ($case === 'unavailable') {
            $ctx->gateway->setAllowSingle(false);
        }
        $ctx->em->flush();
    }
    $notice->terminated($subscription, ['subscription_order_id' => $ctx->order->getId()], $failure);
    $notice->terminated($subscription, ['subscription_order_id' => $ctx->order->getId()], $failure);
    $messages = $ctx->em->getRepository(QueuedEmail::class)->findBy([], ['id' => 'ASC']);
    expect($messages)->toHaveCount(3)
        ->and($messages[1]->getSubject())->toBe('An automatic renewal payment failed')
        ->and($messages[1]->getContent())->toContain('insufficient funds', 'Invoice due date', $ctx->order->getTitle(), $ctx->invoice->getHash())
        ->and($messages[2]->getSubject())->toBe('Automatic renewal payments have ended')
        ->and($messages[2]->getContent())->toContain($ctx->order->getTitle(), 'cannot resume automatic collection', 'Future renewal invoices must be paid manually')
        ->and($messages[2]->getContent())->not->toContain($subscription->getSid(), 'may retry');
    if ($case === 'paid') {
        expect($messages[1]->getContent())->toContain('No payment is due')->not->toContain('may retry')
            ->and($messages[2]->getContent())->toContain('no outstanding renewal invoice');
    } elseif ($case === 'unallocated') {
        expect($messages[2]->getContent())->toContain($renewal->getHash(), 'Invoice balance before reconciliation', 'Contact support now to reconcile it before making another payment')
            ->not->toContain('pay the remaining balance');
    } else {
        expect($messages[1]->getContent())->toContain('avoid paying twice', 'up to five additional times', 'cannot confirm a retry date')
            ->and($messages[2]->getContent())->toContain($renewal->getHash(), match ($case) {
                'pending' => 'A payment is still in progress',
                'overdue' => 'pay the remaining balance as soon as possible',
                'unavailable' => 'Contact support before the due date for manual payment instructions',
                default => 'using an available one-time payment method',
            });
    }
})->with(['outstanding', 'paid', 'pending', 'unavailable', 'overdue', 'unallocated']);

test('authenticated subscription callback uses native renewal accounting and records each receipt once', function (string $case): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieFirst($ctx);
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    $ctx->order->setStatus('active')->setExpiresAt(new DateTimeImmutable(match ($case) {
        'early' => '+3 days',
        'delayed' => '-3 days',
        default => 'today',
    }));
    // Keep downstream service provisioning outside this native accounting fixture.
    $items = Mockery::mock(Box\Mod\Invoice\ServiceInvoiceItem::class)->makePartial();
    $items->setDi($ctx->di);
    $items->shouldReceive('executeTask')->andReturn(true);
    $ctx->services['invoice/invoiceitem'] = $items;
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    $ctx->em->flush();
    mollieNativeRegisterSubscription($ctx);
    $attempt = mollieAttempt($ctx);
    $ctx->db->update('molliepayments_attempt', [
        'subscription_id' => 'sub_disposable',
        'subscription_order_id' => $ctx->order->getId(),
        'subscription_request' => json_encode(['customer' => 'cst_disposable', 'profile' => 'pfl_disposable',
            'mandate' => 'mdt_disposable', 'date' => date('Y-m-d', strtotime('-1 month'))], JSON_THROW_ON_ERROR),
    ], ['id' => $attempt['id']]);
    $providerPayment = [
        'resource' => 'payment', 'id' => 'tr_renewal', 'status' => $case === 'pending' ? 'pending' : 'paid', 'mode' => $case === 'environment' ? 'live' : 'test', 'sequenceType' => 'recurring',
        'subscriptionId' => $case === 'subscription' ? 'sub_other' : 'sub_disposable',
        'profileId' => $case === 'profile' ? 'pfl_other' : 'pfl_disposable',
        'customerId' => $case === 'customer' ? 'cst_other' : 'cst_disposable',
        'mandateId' => 'mdt_disposable', 'createdAt' => date(DATE_ATOM), 'paidAt' => date(DATE_ATOM),
        'amount' => ['currency' => 'EUR', 'value' => match ($case) {
            'short', 'short-credit', 'partial', 'partial-credit' => '10.00',
            'over', 'over-credit' => '15.00',
            default => '12.34',
        }],
    ];
    $ctx->responses[Mollie\Api\Http\Requests\GetPaymentRequest::class] = Mollie\Api\Fake\MockResponse::ok($providerPayment);
    $tx = (new Box\Mod\Invoice\Entity\Transaction())->setInvoice($ctx->invoice)->setGateway($ctx->gateway)->setStatus('processing');
    $ctx->em->persist($tx);
    $ctx->em->flush();
    $data = ['post' => ['id' => 'tr_renewal']];
    if (in_array($case, ['independent', 'advanced', 'existing', 'interrupted', 'partial', 'partial-credit'], true)) {
        $prior = $ctx->invoiceService->generateForOrder($ctx->order);
        $ctx->invoiceService->issueInvoice($prior, ['use_credits' => false]);
        if (in_array($case, ['independent', 'advanced'], true)) {
            $ctx->invoiceService->markAsPaid($prior, false);
            if ($case === 'advanced') {
                $ctx->order->setExpiresAt(new DateTimeImmutable('+1 month'))->setUnpaidInvoiceId(null);
                $ctx->invoiceService->getInvoiceItemRepository()->findByInvoiceId($prior->getId())[0]->setStatus(InvoiceItem::STATUS_EXECUTED);
                $ctx->em->flush();
            }
        } elseif ($case === 'interrupted') {
            $tx->setOriginalInvoiceId($ctx->invoice->getId())->setSId('sub_disposable')->setTxnId('tr_renewal')->setInvoice($prior);
            $ctx->order->setExpiresAt(new DateTimeImmutable('+1 month'));
            $ctx->em->flush();
        }
    }
    if (in_array($case, ['short-credit', 'over-credit'], true)) {
        $ctx->em->persist((new Box\Mod\Client\Entity\ClientBalance())->setClient($ctx->client)->setAmount('25.00')->setType('deposit'));
        $ctx->em->flush();
    }
    if ($case === 'partial-credit') {
        mollieCredit($ctx, '3.00');
        $ctx->em->persist((new InvoiceCredit())->setInvoice($prior)->setClient($ctx->client)->setAmount('3.00'));
        $ctx->em->flush();
    }
    if ($case === 'partial') {
        $ctx->em->persist((new Box\Mod\Invoice\Entity\Transaction())->setInvoice($prior)
            ->setStatus('processed')->setType(Payment_Transaction::TXTYPE_PAYMENT)->setAmount('3.00')->setCurrency('EUR'));
        $ctx->em->flush();
    }
    if (in_array($case, ['subscription', 'profile', 'customer', 'environment'], true)) {
        expect(fn () => $ctx->payments->processTransaction($tx->getId(), $data, $ctx->gateway->getId()))->toThrow(Payment_Exception::class)
            ->and($ctx->em->getRepository(Box\Mod\Client\Entity\ClientBalance::class)->count(['type' => 'transaction']))->toBe(1);

        return;
    }
    $paidEvents = 0;
    $interruptCompletion = $case === 'completion';
    $ctx->di['event_dispatcher']->addListener(AfterAdminInvoicePaymentReceivedEvent::class, static function () use (&$paidEvents, &$interruptCompletion): void {
        if ($interruptCompletion) {
            $interruptCompletion = false;
            throw new RuntimeException('fixture interrupted native receipt completion');
        }
        ++$paidEvents;
    });
    $tx->setStatus('received')->setIpn($data);
    $ctx->em->flush();
    if ($case === 'competing') {
        $invoiceService = $ctx->invoiceService;
        $interleaved = Mockery::mock(InvoiceService::class)->makePartial();
        $interleaved->setDi($ctx->di);
        $interleaved->shouldReceive('recordGatewayPayment')->once()->andReturnUsing(
            static function ($transaction, ...$args) use ($invoiceService): bool {
                $invoiceService->markAsPaid($transaction->getInvoice(), false);

                return $invoiceService->recordGatewayPayment($transaction, ...$args);
            },
        );
        $ctx->services['invoice'] = $interleaved;
        $id = $tx->getId();
        expect(fn () => $ctx->transactionService->preProcessTransaction($tx))->toThrow(Box\Mod\Invoice\Exception\RetryableCallbackException::class, 'changed before settlement');
        expect((int) $ctx->db->fetchOne("SELECT COUNT(*) FROM client_balance WHERE type = 'transaction'"))->toBe(1);
        $ctx->em = new Doctrine\ORM\EntityManager($ctx->db, $ctx->em->getConfiguration());
        unset($ctx->di['em']);
        $ctx->di['em'] = $ctx->em;
        $ctx->services['invoice'] = $invoiceService;
        $tx = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $id);
        $ctx->transactionService->preProcessTransaction($tx);
        expect($tx->getInvoice())->toBeNull()->and(mollieBalance($ctx))->toBe(1234)
            ->and($paidEvents)->toBe(1);
        $ctx->transactionService->preProcessTransaction($tx);
        expect((int) $ctx->db->fetchOne("SELECT COUNT(*) FROM client_balance WHERE type = 'transaction'"))->toBe(2);

        return;
    }
    if ($case === 'completion') {
        expect(fn () => $ctx->transactionService->preProcessTransaction($tx))->toThrow(RuntimeException::class, 'fixture interrupted native receipt completion')
            ->and($ctx->em->getRepository(Box\Mod\Client\Entity\ClientBalance::class)->count(['type' => 'transaction']))->toBe(2);
        $ctx->em = new Doctrine\ORM\EntityManager($ctx->db, $ctx->em->getConfiguration());
        unset($ctx->di['em']);
        $ctx->di['em'] = $ctx->em;
        $ctx->invoiceService = new InvoiceService();
        $ctx->invoiceService->setDi($ctx->di);
        $ctx->services['invoice'] = $ctx->invoiceService;
        $tx = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $tx->getId());
        $ctx->invoice = $ctx->em->find(Invoice::class, $ctx->invoice->getId());
        $ctx->gateway = $ctx->em->find(PayGateway::class, $ctx->gateway->getId());
    } else {
        $ctx->transactionService->preProcessTransaction($tx);
    }
    if ($case === 'pending') {
        expect($tx->getStatus())->toBe('received')
            ->and($ctx->em->getRepository(Box\Mod\Client\Entity\ClientBalance::class)->count(['type' => 'transaction']))->toBe(1);

        $ctx->responses[Mollie\Api\Http\Requests\GetPaymentRequest::class] = new Mollie\Api\Fake\MockResponse(['title' => 'Rate limited', 'status' => 429, 'detail' => 'Fixture rate limit'], 429);
        expect(fn () => $ctx->transactionService->preProcessTransaction($tx))->toThrow(Box\Mod\Invoice\Exception\RetryableCallbackException::class);
        $tx = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $tx->getId());
        $ctx->invoice = $ctx->em->find(Invoice::class, $ctx->invoice->getId());
        $ctx->gateway = $ctx->em->find(PayGateway::class, $ctx->gateway->getId());
        expect($tx->getStatus())->toBe('received')
            ->and(mollieBalance($ctx))->toBe(0);

        $providerPayment['status'] = 'paid';
        $ctx->responses[Mollie\Api\Http\Requests\GetPaymentRequest::class] = Mollie\Api\Fake\MockResponse::ok($providerPayment);
        $ctx->transactionService->processReceivedATransactions();
        $ctx->em->refresh($tx);
        expect($tx->getStatus())->toBe('processed');
    }
    if (in_array($case, ['matching', 'early', 'delayed', 'short', 'short-credit', 'over', 'over-credit', 'partial', 'partial-credit', 'completion', 'pending'], true)) {
        $duplicate = (new Box\Mod\Invoice\Entity\Transaction())->setInvoice($ctx->invoice)->setGateway($ctx->gateway)->setStatus('received')->setIpn($data);
        $ctx->em->persist($duplicate);
        $ctx->em->flush();
        $ctx->transactionService->preProcessTransaction($duplicate);
        expect($duplicate->getStatus())->toBe('processed')
            ->and($duplicate->getGatewayCompletionState())->toBe(Box\Mod\Invoice\Entity\Transaction::GATEWAY_COMPLETION_DONE)
            ->and($duplicate->getInvoice())->toBeNull();
    }
    $ctx->transactionService->preProcessTransaction($tx);

    $allocated = in_array($case, ['matching', 'early', 'delayed', 'existing', 'interrupted', 'completion', 'over', 'over-credit', 'partial', 'partial-credit', 'pending'], true);
    expect($tx->getOriginalInvoiceId())->toBe($ctx->invoice->getId())
        ->and(mollieBalance($ctx))->toBe(match ($case) {
            'over' => 266, 'over-credit' => 2766, 'partial', 'partial-credit' => 66, 'short' => 1000, 'short-credit' => 3500,
            default => $allocated ? 0 : 1234,
        })
        ->and($ctx->em->getRepository(Box\Mod\Client\Entity\ClientBalance::class)->count(['type' => 'transaction']))->toBe(2)
        ->and($tx->getInvoice()?->getStatus())->toBe($allocated ? 'paid' : null)
        ->and($paidEvents)->toBe($allocated ? 1 : 0)
        ->and($ctx->em->getRepository(Invoice::class)->count([]))->toBe(2);
})->with(['matching', 'early', 'delayed', 'short', 'short-credit', 'over', 'over-credit', 'partial', 'partial-credit', 'pending', 'existing', 'independent', 'advanced', 'interrupted', 'completion', 'competing', 'subscription', 'profile', 'customer', 'environment']);

function mollieSubscriptionNoticeMail(object $ctx): EmailService
{
    $adminClass = Box\Mod\Staff\Entity\Admin::class;
    (new SchemaTool($ctx->em))->createSchema(array_map($ctx->em->getClassMetadata(...), [QueuedEmail::class, $adminClass]));
    $reader = (new $adminClass())->setEmail('invoice-reader@example.invalid');
    $second = (new $adminClass())->setEmail('second-reader@example.invalid');
    $other = (new $adminClass())->setEmail('unrelated-staff@example.invalid');
    $ctx->em->persist($reader);
    $ctx->em->persist($second);
    $ctx->em->persist($other);
    $ctx->em->flush();
    $ctx->services['staff'] = Mockery::mock(Box\Mod\Staff\Service::class);
    $allowed = [$reader->getId(), $second->getId()];
    $ctx->services['staff']->shouldReceive('hasPermission')->with(Mockery::type($adminClass), 'invoice', 'view')
        ->andReturnUsing(static fn ($admin): bool => in_array($admin->getId(), $allowed, true));
    $ctx->di['api_guest'] = Mockery::mock()->shouldReceive('system_company')->andReturn([])->getMock();
    $ctx->di['mod'] = $ctx->di->protect(static fn (string $module) => Mockery::mock()->shouldReceive('getConfig')->andReturn([])->getMock());
    $ctx->di['twig_factory'] = new TwigFactory($ctx->di);
    $system = Mockery::mock(Box\Mod\System\Service::class)->makePartial();
    $system->setDi($ctx->di);
    $system->shouldReceive('getParamValue')->byDefault()->andReturnNull();
    $system->shouldReceive('getParamValue')->with('invoice_number_padding')->andReturn(5);
    $system->shouldReceive('getParamValue')->with('company_email')->andReturn('hosting@example.invalid');
    $system->shouldReceive('getParamValue')->with('company_name')->andReturn('Example Hosting');
    $system->shouldReceive('getCompany')->andReturn([]);
    $ctx->services['system'] = $system;
    $email = new EmailService();
    $email->setDi($ctx->di);
    $ctx->services['email'] = $email;

    return $email;
}

test('subscription discrepancies queue only for authorized staff through the native editable template', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $email = mollieSubscriptionNoticeMail($ctx);
    $notice = new Box\Mod\Molliepayments\SubscriptionNotice($ctx->di);
    $args = [$ctx->invoice, $ctx->order, $ctx->client, 'sub_disposable'];
    $notice->compare(...[...$args, 1234, 'EUR', null]);
    expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(0);
    $notice->compare(...[...$args, 1200, 'EUR', '2030-01-15']);
    $notice->compare(...[...$args, 1200, 'EUR', null]); // Same discrepancy at payment.
    $notice->compare(...[...$args, 1200, 'USD', null]);
    $queued = $ctx->em->getRepository(QueuedEmail::class)->findAll();
    expect($queued)->toHaveCount(4)
        ->and(array_count_values(array_map(fn ($mail) => $mail->getRecipient(), $queued)))->toEqual(['invoice-reader@example.invalid' => 2, 'second-reader@example.invalid' => 2])
        ->and($queued[0]->getSubject())->toContain('Mollie subscription amount mismatch');
    $ctx->services['email'] = Mockery::mock(EmailService::class);
    $ctx->services['email']->shouldReceive('sendTemplate')->once()->ordered()->andReturnUsing($email->sendTemplate(...));
    $ctx->services['email']->shouldReceive('sendTemplate')->once()->ordered()->andThrow(new RuntimeException('fixture queue unavailable'));
    $notice->compare(...[...$args, 1300, 'EUR', null]);
    expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(5)
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM molliepayments_subscription_discrepancy'))->toBe(5);
    $ctx->services['email'] = $email;
    $notice->compare(...[...$args, 1300, 'EUR', null]);
    expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(6)
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM molliepayments_subscription_discrepancy'))->toBe(6);
});

test('native issuance compares a shifted Mollie schedule and handles a provider outage without a false discrepancy', function (string $schedule): void {
    $ctx = mollieNativeSubscriptionContext();
    $expectedMail = $schedule === 'active' ? 2 : 0;
    $ctx->invoice->setStatus('paid');
    $ctx->order->setStatus('active');
    $ctx->em->flush();
    mollieNativeRegisterSubscription($ctx);
    $id = str_repeat('c', 32);
    $ctx->db->insert('molliepayments_attempt', [
        'id' => $id, 'invoice_id' => $ctx->invoice->getId(),
        'gateway_id' => $ctx->gateway->getId(), 'client_id' => $ctx->client->getId(),
        'status' => 'paid', 'environment' => 'test', 'amount' => '12.34', 'currency' => 'EUR',
        'subscription_id' => 'sub_disposable', 'subscription_order_id' => $ctx->order->getId(),
        'subscription_request' => '{"customer":"cst_disposable","profile":"pfl_disposable","mandate":"mdt_disposable","interval":"1 month"}',
        'request' => '{}', 'credential_fingerprint' => hash_hmac('sha256', $id, $ctx->key),
        'idempotency_key' => str_repeat('d', 32), 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-01-01 00:00:00',
    ]);
    $requests = 0;
    $notice = new Box\Mod\Molliepayments\SubscriptionNotice($ctx->di, static function (string $key) use ($ctx, $id, $schedule, &$requests) {
        expect($key)->toBe($ctx->key);

        return Mollie\Api\MollieApiClient::fake([
            Mollie\Api\Http\Requests\GetSubscriptionRequest::class => static function ($pending) use ($ctx, $id, $schedule, &$requests) {
                ++$requests;
                expect($pending->createPsrRequest()->getUri()->getPath())->toEndWith('/customers/cst_disposable/subscriptions/sub_disposable');
                if ($schedule === 'outage') {
                    throw new RuntimeException('fixture provider unavailable');
                }

                return Mollie\Api\Fake\MockResponse::ok([
                    'resource' => 'subscription', 'id' => 'sub_disposable', 'status' => $schedule, 'mode' => 'test',
                    'customerId' => 'cst_disposable', 'mandateId' => 'mdt_disposable', 'interval' => '1 month',
                    '_links' => ['profile' => ['href' => 'https://api.mollie.com/v2/profiles/pfl_disposable']],
                    'metadata' => ['subscription_attempt' => $id], 'nextPaymentDate' => $ctx->order->getExpiresAt()->modify('+4 days')->format('Y-m-d'),
                    'amount' => ['currency' => 'EUR', 'value' => '12.00'],
                ]);
            },
        ])->setApiKey($key);
    });
    $ctx->di['event_dispatcher']->addListener(AfterAdminInvoiceIssueEvent::class, static fn ($event) => $notice->issued($event->invoiceId));
    $renewal = $ctx->invoiceService->generateForOrder($ctx->order);
    mollieSubscriptionNoticeMail($ctx);
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    expect($ctx->invoiceService->issueInvoice($renewal, ['use_credits' => false]))->toBeTrue()
        ->and($requests)->toBe(1)
        ->and($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe($expectedMail)
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM molliepayments_subscription_discrepancy'))->toBe($expectedMail)
        ->and(mollieAttempt($ctx)['error'])->toBe($schedule === 'canceled' ? 'subscription_status_pending' : null);
    $notice->issued($renewal->getId());
    expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe($expectedMail);
})->with(['active', 'outage', 'canceled']);

function mollieRenewalCallback(object $ctx, string $id, string $date, string $amount = '12.34', string $status = 'paid'): Box\Mod\Invoice\Entity\Transaction
{
    $ctx->responses[Mollie\Api\Http\Requests\GetPaymentRequest::class] = Mollie\Api\Fake\MockResponse::ok([
        'resource' => 'payment', 'id' => $id, 'status' => $status, 'mode' => 'test', 'sequenceType' => 'recurring',
        'subscriptionId' => 'sub_disposable', 'profileId' => 'pfl_disposable', 'customerId' => 'cst_disposable',
        'mandateId' => 'mdt_disposable', 'createdAt' => $date . 'T00:00:00+00:00', 'paidAt' => $date . 'T00:05:00+00:00',
        'amount' => ['currency' => 'EUR', 'value' => $amount],
        'metadata' => ['subscription_attempt' => mollieAttempt($ctx)['id']],
    ]);
    $tx = (new Box\Mod\Invoice\Entity\Transaction())->setInvoice($ctx->invoice)->setGateway($ctx->gateway)
        ->setStatus('received')->setIpn(['post' => ['id' => $id]]);
    $ctx->em->persist($tx);
    $ctx->em->flush();

    return $tx;
}

function mollieRenewalAttempt(object $ctx, string $firstDate, ?string $sid = 'sub_disposable'): void
{
    $attempt = mollieAttempt($ctx);
    $ctx->db->update('molliepayments_attempt', [
        'subscription_id' => $sid, 'subscription_order_id' => $ctx->order->getId(),
        'subscription_request' => json_encode([
            'customer' => 'cst_disposable', 'profile' => 'pfl_disposable', 'mandate' => 'mdt_disposable',
            'date' => $firstDate, 'period' => '1M', 'interval' => '1 month', 'amount' => '12.34', 'currency' => 'EUR',
            'description' => 'Fixture renewal', 'webhook' => 'https://example.invalid/ipn',
            'metadata' => ['subscription_attempt' => $attempt['id']],
        ], JSON_THROW_ON_ERROR),
        'updated_at' => '2025-01-01 00:00:00',
    ], ['id' => $attempt['id']]);
}

test('three successive Mollie receipts advance native expiry and a later discrepancy retries on a native reminder', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieFirst($ctx);
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    $ctx->order->setStatus('active')->setExpiresAt(new DateTimeImmutable('2025-01-15'));
    $ctx->em->flush();
    mollieNativeRegisterSubscription($ctx);
    mollieRenewalAttempt($ctx, '2025-01-15');
    $orderService = Mockery::mock(Box\Mod\Order\Service::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $orderService->setDi($ctx->di);
    $orderService->shouldReceive('_callOnService')->with($ctx->order, Box\Mod\Order\Entity\Order::ACTION_RENEW)->times(3)->andReturnTrue();
    $orderService->shouldReceive('saveStatusChange')->with($ctx->order, 'Order renewed')->times(3);
    $ctx->services['order'] = $orderService;
    unset($ctx->di['mod_config']);
    $ctx->di['mod_config'] = $ctx->di->protect(static fn () => []);
    $mail = mollieSubscriptionNoticeMail($ctx);
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43, 44, 45, 46);
    $paid = [];
    $ctx->di['event_dispatcher']->addListener(AfterAdminInvoicePaymentReceivedEvent::class, static function ($event) use (&$paid): void {
        $paid[] = $event->invoiceId;
    });
    foreach ([
        ['2025-01-13', '2025-01-15', '2025-02-15'],
        ['2025-02-17', '2025-02-15', '2025-03-15'],
        ['2025-03-15', '2025-03-15', '2025-04-15'],
    ] as [$created, $term, $next]) {
        $tx = mollieRenewalCallback($ctx, 'tr_term' . substr($term, 5, 2), $created);
        $ctx->transactionService->preProcessTransaction($tx);
        $ctx->em->refresh($ctx->order);
        expect($tx->getInvoice()?->getDueAt()?->format('Y-m-d'))->toBe($term)
            ->and($tx->getInvoice()?->getStatus())->toBe('paid')
            ->and($ctx->order->getExpiresAt()?->format('Y-m-d'))->toBe($next);
    }
    expect(array_unique($paid))->toHaveCount(3);
    foreach (['2025-03-14', '2025-03-15'] as $date) {
        $late = mollieRenewalCallback($ctx, 'tr_unmatched' . substr($date, 5, 2) . substr($date, 8), $date);
        $ctx->transactionService->preProcessTransaction($late);
        expect($late->getInvoice())->toBeNull();
    }
    expect($ctx->em->getRepository(Invoice::class)->count([]))->toBe(4)
        ->and($ctx->order->getExpiresAt()?->format('Y-m-d'))->toBe('2025-04-15');

    $notice = new Box\Mod\Molliepayments\SubscriptionNotice($ctx->di, static fn ($key) => Mollie\Api\MollieApiClient::fake([
        Mollie\Api\Http\Requests\GetSubscriptionRequest::class => Mollie\Api\Fake\MockResponse::ok([
            'resource' => 'subscription', 'id' => 'sub_disposable', 'status' => 'active', 'mode' => 'test',
            'customerId' => 'cst_disposable', 'mandateId' => 'mdt_disposable', 'interval' => '1 month', 'nextPaymentDate' => '2025-04-15',
            'amount' => ['currency' => 'EUR', 'value' => '12.00'],
            '_links' => ['profile' => ['href' => 'https://api.mollie.com/v2/profiles/pfl_disposable']],
            'metadata' => ['subscription_attempt' => mollieAttempt($ctx)['id']],
        ]),
    ])->setApiKey($key));
    $ctx->di['event_dispatcher']->addListener(AfterAdminInvoiceIssueEvent::class, static fn ($event) => $notice->issued($event->invoiceId));
    $ctx->di['event_dispatcher']->addListener(BeforeAdminInvoiceSendReminderEvent::class, static fn ($event) => $notice->issued($event->invoiceId));
    $failingMail = Mockery::mock(EmailService::class);
    $failingMail->shouldReceive('sendTemplate')->once()->ordered()->andReturnUsing($mail->sendTemplate(...));
    $failingMail->shouldReceive('sendTemplate')->once()->ordered()->andThrow(new RuntimeException('fixture queue unavailable'));
    $ctx->services['email'] = $failingMail;
    $invoice = $ctx->invoiceService->generateForOrder($ctx->order);
    $ctx->invoiceService->issueInvoice($invoice, ['use_credits' => false]);
    expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(1);
    $ctx->services['email'] = $mail;
    $ctx->invoiceService->sendInvoiceReminder($invoice);
    $ctx->invoiceService->sendInvoiceReminder($invoice);
    $tx = mollieRenewalCallback($ctx, 'tr_shortfourth', '2025-04-15', '12.00');
    $ctx->transactionService->preProcessTransaction($tx);
    expect($tx->getInvoice())->toBeNull()
        ->and($invoice->getStatus())->toBe('unpaid')
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM molliepayments_subscription_discrepancy'))->toBe(2);
    $adminMail = array_filter($ctx->em->getRepository(QueuedEmail::class)->findAll(), static fn ($mail) => str_contains($mail->getSubject(), 'Mollie subscription amount mismatch'));
    expect(array_column(array_map(static fn ($mail) => [$mail->getRecipient()], $adminMail), 0))->toEqualCanonicalizing(['invoice-reader@example.invalid', 'second-reader@example.invalid']);
});

test('a callback arriving before native registration is retried after frozen request recovery', function (bool $lostId): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieFirst($ctx);
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    $ctx->order->setStatus('active')->setExpiresAt(new DateTimeImmutable('2025-01-15'));
    $ctx->em->flush();
    mollieRenewalAttempt($ctx, '2025-01-15', $lostId ? null : 'sub_disposable');
    $tx = mollieRenewalCallback($ctx, 'tr_beforeRegistration', '2025-01-15');
    $id = $tx->getId();
    expect(fn () => $ctx->transactionService->preProcessTransaction($tx))->toThrow(Box\Mod\Invoice\Exception\RetryableCallbackException::class)
        ->and($ctx->em->getRepository(Box\Mod\Client\Entity\ClientBalance::class)->count(['type' => 'transaction']))->toBe(1);
    $tx = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $id);
    expect($tx->getStatus())->toBe('received');
    $remote = [
        'resource' => 'subscription', 'id' => 'sub_disposable', 'status' => 'active', 'mode' => 'test',
        'customerId' => 'cst_disposable', 'mandateId' => 'mdt_disposable', 'method' => 'creditcard', 'interval' => '1 month',
        'startDate' => '2025-01-15', 'nextPaymentDate' => '2025-02-15', 'webhookUrl' => 'https://example.invalid/ipn',
        'amount' => ['currency' => 'EUR', 'value' => '12.34'],
        '_links' => ['profile' => ['href' => 'https://api.mollie.com/v2/profiles/pfl_disposable']],
        'metadata' => ['subscription_attempt' => mollieAttempt($ctx)['id']],
    ];
    $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = Mollie\Api\Fake\MockResponse::ok($remote);
    $ctx->responses[Mollie\Api\Http\Requests\GetPaginatedSubscriptionsRequest::class] = static fn ($pending) => Mollie\Api\Fake\MockResponse::ok([
        'count' => 1, '_embedded' => ['subscriptions' => [$remote]],
        '_links' => ['self' => ['href' => (string) $pending->createPsrRequest()->getUri()]],
    ]);
    $ctx->payments->retrySubscriptionCreation();
    expect($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1);
    $items = Mockery::mock(Box\Mod\Invoice\ServiceInvoiceItem::class)->makePartial();
    $items->setDi($ctx->di);
    $items->shouldReceive('executeTask')->andReturn(true);
    $ctx->services['invoice/invoiceitem'] = $items;
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    $ctx->transactionService->preProcessTransaction($tx);
    $ctx->transactionService->preProcessTransaction($tx);
    expect($tx->getInvoice()?->getStatus())->toBe('paid')
        ->and($ctx->em->getRepository(Subscription::class)->count([]))->toBe(1)
        ->and($ctx->em->getRepository(Box\Mod\Client\Entity\ClientBalance::class)->count(['type' => 'transaction']))->toBe(2);
})->with([false, true]);

test('failed subscription payments retain the native renewal and reconcile through verified Mollie reads', function (string $case): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieFirst($ctx);
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    $ctx->order->setStatus('active')->setExpiresAt(new DateTimeImmutable('2025-01-15'));
    $ctx->em->flush();
    $subscription = mollieNativeRegisterSubscription($ctx);
    mollieRenewalAttempt($ctx, '2025-01-15');
    $items = Mockery::mock(Box\Mod\Invoice\ServiceInvoiceItem::class)->makePartial();
    $items->setDi($ctx->di);
    $items->shouldReceive('executeTask')->andReturn(true);
    $ctx->services['invoice/invoiceitem'] = $items;
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);

    $email = Mockery::mock(EmailService::class);
    $ctx->services['email'] = $email;
    $email->shouldReceive('sendTemplate')->with(Mockery::on(static fn (array $data): bool => $data['code'] === 'mod_molliepayments_subscriptionfailed'
        && isset($data['invoice_hash']) && $data['to_client'] === $ctx->client->getId()))->times(match ($case) {
            'out-of-order' => 2,
            'terminated', 'shared' => 0,
            default => 1,
        })->andReturn(true);
    if (in_array($case, ['terminated', 'shared'], true)) {
        $email->shouldReceive('sendTemplate')->with(Mockery::on(static fn (array $data): bool => $data['code'] === 'mod_molliepayments_subscriptionterminated'))->times($case === 'shared' ? 2 : 1)->andReturn(true);
    }
    $remote = [
        'resource' => 'subscription', 'id' => 'sub_disposable', 'status' => in_array($case, ['terminated', 'shared'], true) ? 'canceled' : 'active',
        'mode' => 'test', 'customerId' => 'cst_disposable', 'mandateId' => 'mdt_disposable',
        'metadata' => ['subscription_attempt' => mollieAttempt($ctx)['id']],
        '_links' => ['profile' => ['href' => 'https://api.mollie.com/v2/profiles/pfl_disposable']],
        'nextPaymentDate' => '2025-02-19',
    ];
    $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = $case === 'outage'
        ? static fn () => throw new RuntimeException('fixture provider unavailable') : Mollie\Api\Fake\MockResponse::ok($remote);
    if ($case === 'shared') {
        $ctx->mandateStatus = 'invalid';
        $siblingId = $ctx->subscriptions->create($ctx->client, $ctx->gateway, [
            'sid' => 'sub_shared', 'status' => 'active', 'period' => '1M', 'amount' => '12.34',
            'currency' => 'EUR', 'rel_type' => 'invoice', 'rel_id' => $ctx->invoice->getId(),
        ]);
        $sibling = mollieAttempt($ctx);
        $sibling['id'] = $sibling['idempotency_key'] = str_repeat('b', 32);
        $sibling['active_invoice'] = $sibling['payment_id'] = $sibling['subscription_order_id'] = null;
        $sibling['subscription_id'] = 'sub_shared';
        $sibling['credential_fingerprint'] = hash_hmac('sha256', $sibling['id'], $ctx->key);
        $request = json_decode($sibling['subscription_request'], true, 512, JSON_THROW_ON_ERROR);
        $request['metadata']['subscription_attempt'] = $sibling['id'];
        $sibling['subscription_request'] = json_encode($request, JSON_THROW_ON_ERROR);
        $row = $ctx->db->fetchAssociative('SELECT * FROM molliepayments_attempt');
        $ctx->db->insert('molliepayments_attempt', array_replace($row, array_intersect_key($sibling, array_flip([
            'id', 'idempotency_key', 'active_invoice', 'payment_id', 'subscription_order_id', 'subscription_id', 'credential_fingerprint', 'subscription_request',
        ]))));
        $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = static function ($pending) use ($remote, $request) {
            $response = str_ends_with($pending->createPsrRequest()->getUri()->getPath(), '/sub_shared')
                ? array_replace($remote, ['id' => 'sub_shared', 'metadata' => $request['metadata']])
                : $remote;

            return Mollie\Api\Fake\MockResponse::ok($response);
        };
    }
    $first = mollieRenewalCallback($ctx, 'tr_firstFailure', '2025-01-15', status: 'failed');
    if ($case === 'outage') {
        $id = $first->getId();
        expect(fn () => $ctx->transactionService->preProcessTransaction($first))->toThrow(Box\Mod\Invoice\Exception\RetryableCallbackException::class);
        $subscription = $ctx->em->find(Subscription::class, $subscription->getId());
        $ctx->order = $ctx->em->find(Box\Mod\Order\Entity\Order::class, $ctx->order->getId());
        $ctx->invoice = $ctx->em->find(Invoice::class, $ctx->invoice->getId());
        $ctx->gateway = $ctx->em->find(PayGateway::class, $ctx->gateway->getId());
        $first = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $id);
        expect($first->getStatus())->toBe('received')->and($first->getTxnStatus())->toBe('failed');
        $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = Mollie\Api\Fake\MockResponse::ok($remote);
    }
    $ctx->transactionService->preProcessTransaction($first);
    $renewal = $first->getInvoice();
    expect($first->getStatus())->toBe('processed')
        ->and($first->getSId())->toBe('sub_disposable')
        ->and($renewal?->getStatus())->toBe('unpaid')
        ->and(mollieBalance($ctx))->toBe(0);
    $ctx->em->refresh($subscription);
    expect($subscription->getStatus())->toBe($remote['status']);
    $ctx->em->refresh($ctx->order);
    expect($ctx->order->getExpiresAt()->format('Y-m-d'))->toBe('2025-01-15');

    foreach (['tr_firstFailure', 'tr_distinctFailure'] as $id) {
        $duplicate = mollieRenewalCallback($ctx, $id, '2025-01-16', status: 'failed');
        $ctx->transactionService->preProcessTransaction($duplicate);
        expect($duplicate->getInvoice()?->getId())->toBe($renewal->getId());
    }
    if (in_array($case, ['terminated', 'shared'], true)) {
        expect($ctx->db->fetchOne('SELECT subscription_terminated_at FROM molliepayments_attempt WHERE subscription_id = ?', ['sub_disposable']))->not->toBeNull()
            ->and($ctx->db->fetchOne('SELECT status FROM molliepayments_mandate'))->toBe($case === 'shared' ? 'invalid' : 'valid');
        $ctx->em->refresh($renewal);
        expect($renewal->isSubscriptionPaymentDraft())->toBeTrue();
        $late = mollieRenewalCallback($ctx, 'tr_paidAfterTermination', '2025-01-17');
        $ctx->transactionService->preProcessTransaction($late);
        $ctx->em->refresh($ctx->order);
        expect($late->getInvoice())->toBeNull()
            ->and($renewal->getStatus())->toBe('unpaid')
            ->and($ctx->order->getExpiresAt()->format('Y-m-d'))->toBe('2025-01-15')
            ->and(mollieBalance($ctx))->toBe(1234);
        if ($case === 'shared') {
            expect($ctx->em->find(Subscription::class, $siblingId)->getStatus())->toBe('canceled');
        }

        return;
    }
    if ($case === 'out-of-order') {
        $januaryReceipt = mollieRenewalCallback($ctx, 'tr_januaryReceipt', '2025-01-17');
        $januaryReceipt->setCreatedAt(new DateTimeImmutable('2025-01-17T01:00:00+00:00'));
        $ctx->em->flush();
        $ctx->transactionService->preProcessTransaction($januaryReceipt);
        expect($januaryReceipt->getInvoice()?->getId())->toBe($renewal->getId());
        $ctx->order->setExpiresAt(new DateTimeImmutable('2025-02-15'))->setUnpaidInvoiceId(null);
        $ctx->invoiceService->getInvoiceItemRepository()->findByInvoiceId($renewal->getId())[0]->setStatus(InvoiceItem::STATUS_EXECUTED);
        $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(44);
        $ctx->em->flush();

        $february = mollieRenewalCallback($ctx, 'tr_februaryFailure', '2025-02-15', status: 'failed');
        $ctx->transactionService->preProcessTransaction($february);
        expect($february->getInvoice()?->getDueAt()->format('Y-m-d'))->toBe('2025-02-15');

        $historical = mollieRenewalCallback($ctx, 'tr_firstFailure', '2025-01-15', status: 'failed');
        $ctx->transactionService->preProcessTransaction($historical);
        expect($historical->getInvoice()?->getId())->toBe($renewal->getId());
        $unseen = mollieRenewalCallback($ctx, 'tr_unseenJanuaryFailure', '2025-01-16', status: 'failed');
        $ctx->transactionService->preProcessTransaction($unseen);
        expect($unseen->getInvoice())->toBeNull();

        $retryFailure = mollieRenewalCallback($ctx, 'tr_februaryRetryFailure', '2025-02-16', status: 'failed');
        $ctx->transactionService->preProcessTransaction($retryFailure);
        expect($retryFailure->getInvoice()?->getId())->toBe($february->getInvoice()->getId());

        $ctx->invoiceService->markAsPaid($february->getInvoice(), false);
        $ctx->order->setExpiresAt(new DateTimeImmutable('2025-03-15'))->setUnpaidInvoiceId(null);
        $ctx->invoiceService->getInvoiceItemRepository()->findByInvoiceId($february->getInvoice()->getId())[0]->setStatus(InvoiceItem::STATUS_EXECUTED);
        $ctx->em->flush();
        $replay = mollieRenewalCallback($ctx, 'tr_firstFailure', '2025-01-15', status: 'failed');
        $ctx->transactionService->preProcessTransaction($replay);
        $late = mollieRenewalCallback($ctx, 'tr_delayedFebruaryReceipt', '2025-03-16');
        $ctx->transactionService->preProcessTransaction($late);
        expect($late->getInvoice())->toBeNull()
            ->and(mollieBalance($ctx))->toBe(1234)
            ->and($ctx->em->getRepository(Invoice::class)->count([]))->toBe(3);

        return;
    }
    if ($case === 'late') {
        $ctx->invoiceService->markAsPaid($renewal, false);
        $ctx->order->setExpiresAt(new DateTimeImmutable('2025-02-15'))->setUnpaidInvoiceId(null);
        $ctx->invoiceService->getInvoiceItemRepository()->findByInvoiceId($renewal->getId())[0]->setStatus(InvoiceItem::STATUS_EXECUTED);
        $ctx->em->flush();
    }
    foreach (range(1, 2) as $delivery) {
        $retry = mollieRenewalCallback($ctx, 'tr_verifiedRetry', $case === 'late' ? '2025-02-16' : '2025-01-17');
        $ctx->transactionService->preProcessTransaction($retry);
        expect($retry->getInvoice()?->getId())->toBe($case === 'late' || $delivery === 2 ? null : $renewal->getId());
    }
    if ($case === 'overlap') {
        $ctx->order->setExpiresAt(new DateTimeImmutable('2025-02-15'))->setUnpaidInvoiceId(null);
        $ctx->invoiceService->getInvoiceItemRepository()->findByInvoiceId($renewal->getId())[0]->setStatus(InvoiceItem::STATUS_EXECUTED);
        $ctx->em->flush();
        $later = mollieRenewalCallback($ctx, 'tr_overlappingReceipt', '2025-01-19');
        $ctx->transactionService->preProcessTransaction($later);
        expect($later->getInvoice())->toBeNull()->and(mollieBalance($ctx))->toBe(1234);

        return;
    }
    expect($ctx->em->getRepository(Invoice::class)->count([]))->toBe(2)
        ->and(mollieBalance($ctx))->toBe($case === 'late' ? 1234 : 0)
        ->and($ctx->em->getRepository(Box\Mod\Client\Entity\ClientBalance::class)->count(['type' => 'transaction']))->toBe(2);
})->with(['retry', 'late', 'overlap', 'out-of-order', 'outage', 'terminated', 'shared']);

function mollieChargebackPage(object $ctx, string $paymentId, array $chargebacks, ?string $next = null): void
{
    $ctx->responses[Mollie\Api\Http\Requests\GetPaginatedPaymentChargebacksRequest::class] = static function ($pending) use ($paymentId, $chargebacks, $next) {
        $uri = $pending->createPsrRequest()->getUri();
        expect($uri->getPath())->toEndWith('/payments/' . $paymentId . '/chargebacks')
            ->and($uri->getQuery())->not->toContain('testmode');

        return Mollie\Api\Fake\MockResponse::ok([
            '_embedded' => ['chargebacks' => array_map(static fn (array $chargeback) => $chargeback + [
                'resource' => 'chargeback', 'paymentId' => $paymentId,
                'amount' => ['currency' => 'EUR', 'value' => '2.00'], 'createdAt' => '2025-01-30T00:00:00+00:00',
            ], $chargebacks)],
            '_links' => ['next' => $next === null ? null : ['href' => $next]],
        ]);
    };
}

test('later native callbacks and reconciliation detect each partial chargeback and reversal once', function (): void {
    $retryable = class_exists(Box\Mod\Invoice\Exception\RetryableCallbackException::class)
        ? Box\Mod\Invoice\Exception\RetryableCallbackException::class
        : InformationException::class;
    $ctx = molliePaymentContext();
    $ctx->payments->checkout($ctx->invoice->getId(), $ctx->gateway->getId());
    $ctx->status = 'paid';
    $id = 'tr_disposable123';
    $attempt = mollieAttempt($ctx);
    $delivery = [
        'invoice_id' => $ctx->invoice->getId(), 'gateway_id' => $ctx->gateway->getId(),
        'get' => ['invoice_id' => $ctx->invoice->getId(), 'attempt_id' => $attempt['id']],
        'post' => ['id' => $id], 'server' => ['REQUEST_TIME_FLOAT' => 999.1],
    ];
    $receiptId = $ctx->transactionService->createAndProcess($delivery);
    $receipt = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $receiptId);
    $email = mollieSubscriptionNoticeMail($ctx);
    $ctx->mutatePayment = static function (array $payment): array {
        $payment['_links']['chargebacks'] = ['href' => 'https://api.mollie.com/v2/payments/tr_disposable123/chargebacks'];

        return $payment;
    };
    $chargebacks = [['id' => 'chb_partial'], ['id' => 'chb_second', 'amount' => ['currency' => 'EUR', 'value' => '3.50']]];
    mollieChargebackPage($ctx, $id, $chargebacks);
    $delivery['server']['REQUEST_TIME_FLOAT'] = 1000.1;
    $failingMail = Mockery::mock(EmailService::class);
    $failingMail->shouldReceive('sendTemplate')->once()->ordered()->andReturnUsing($email->sendTemplate(...));
    $failingMail->shouldReceive('sendTemplate')->once()->ordered()->andThrow(new RuntimeException('fixture queue unavailable'));
    $ctx->services['email'] = $failingMail;
    expect(fn () => $ctx->transactionService->createAndProcess($delivery))->toThrow($retryable, 'Mollie chargebacks could not be verified or queued for staff review.')
        ->and($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(1)
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM molliepayments_subscription_discrepancy'))->toBe(1);
    $ctx->services['email'] = $email;
    $deliveryId = $ctx->transactionService->createAndProcess($delivery);
    expect($deliveryId)->not->toBe($receiptId)
        ->and($ctx->transactionService->createAndProcess($delivery))->toBe($deliveryId)
        ->and($ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $deliveryId)->getTxnStatus())->toBe('chargeback_review');
    $ctx->payments->reconcile($attempt['id'], $id);
    expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(4);
    $chargebacks[0]['reversedAt'] = '2025-02-01T00:00:00+00:00';
    mollieChargebackPage($ctx, $id, $chargebacks);
    $delivery['server']['REQUEST_TIME_FLOAT'] = 1001.1;
    $template = $ctx->em->getRepository(EmailTemplate::class)->findOneBy(['actionCode' => 'mod_molliepayments_chargeback']);
    $template->setEnabled(false);
    $ctx->em->flush();
    expect(fn () => $ctx->transactionService->createAndProcess($delivery))->toThrow($retryable, 'Mollie chargebacks could not be verified or queued for staff review.')
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM molliepayments_subscription_discrepancy'))->toBe(4);
    $template = $ctx->em->find(EmailTemplate::class, $template->getId());
    $template->setEnabled(true);
    $ctx->em->flush();
    $ctx->payments->reconcile($attempt['id'], $id);
    $ctx->transactionService->createAndProcess($delivery);
    $messages = $ctx->em->getRepository(QueuedEmail::class)->findBy([], ['id' => 'ASC']);
    $receipt = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $receiptId);
    expect($messages)->toHaveCount(6)
        ->and($messages[4]->getSubject())->toContain('Mollie chargeback reversed', 'chb_partial')
        ->and($messages[4]->getContent())->toContain('2.00 EUR', 'Reconcile it manually', $id)
        ->and($ctx->invoice->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($receipt->getTxnStatus())->toBe('paid')
        ->and($receipt->getAmount())->toBe('12.34')
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe(2);
});

test('chargeback review fails closed for an unrecorded or mismatched receipt and retries a provider outage', function (string $case): void {
    $retryable = class_exists(Box\Mod\Invoice\Exception\RetryableCallbackException::class)
        ? Box\Mod\Invoice\Exception\RetryableCallbackException::class
        : InformationException::class;
    $ctx = molliePaymentContext();
    $ctx->payments->checkout($ctx->invoice->getId(), $ctx->gateway->getId());
    $ctx->status = 'paid';
    if ($case !== 'unsettled') {
        mollieWebhook($ctx);
    }
    mollieSubscriptionNoticeMail($ctx);
    $ctx->mutatePayment = static function (array $payment) use ($case): array {
        $payment['amountChargedBack'] = ['currency' => 'EUR', 'value' => '2.00'];
        if ($case === 'environment') {
            $payment['mode'] = 'live';
        }

        return $payment;
    };
    mollieChargebackPage($ctx, 'tr_disposable123', [
        ['id' => 'chb_partial', 'paymentId' => $case === 'unrelated' ? 'tr_unrelated' : 'tr_disposable123'],
    ], match ($case) {
        'foreign page' => 'https://other.invalid/v2/payments/tr_disposable123/chargebacks?from=chb_partial',
        'different payment page' => 'https://api.mollie.com/v2/payments/tr_unrelated/chargebacks?from=chb_partial',
        'repeated cursor' => 'https://api.mollie.com/v2/payments/tr_disposable123/chargebacks?from=chb_partial',
        default => null,
    });
    if ($case === 'provider') {
        $ctx->responses[Mollie\Api\Http\Requests\GetPaginatedPaymentChargebacksRequest::class] = Mollie\Api\Fake\MockResponse::error(503, 'Private provider failure', $ctx->key);
    }
    if ($case === 'repeated cursor') {
        $requestClass = Mollie\Api\Http\Requests\GetPaginatedPaymentChargebacksRequest::class;
        $page = $ctx->responses[$requestClass];
        $ctx->responses[$requestClass] = new Mollie\Api\Fake\SequenceMockResponse($page, $page, static function () use ($ctx): never {
            $ctx->unexpectedThirdPage = true;
            throw new RuntimeException('Unexpected third page');
        });
    }
    $expected = in_array($case, ['unsettled', 'environment'], true) ? Payment_Exception::class : $retryable;
    $dynamicRequest = false;
    $ctx->responses[Mollie\Api\Http\Requests\DynamicGetRequest::class] = static function () use (&$dynamicRequest): never {
        $dynamicRequest = true;
        throw new RuntimeException('Unexpected dynamic request');
    };
    expect(fn () => mollieWebhook($ctx))->toThrow($expected)
        ->and($dynamicRequest)->toBeFalse()
        ->and($ctx->unexpectedThirdPage ?? false)->toBeFalse()
        ->and($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(0)
        ->and((int) $ctx->db->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe($case === 'unsettled' ? 0 : 2);
    if ($case === 'provider') {
        mollieChargebackPage($ctx, 'tr_disposable123', [['id' => 'chb_partial']]);
        mollieWebhook($ctx);
        expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(2);
    }
})->with(['unsettled', 'environment', 'unrelated', 'provider', 'foreign page', 'different payment page', 'repeated cursor']);

test('subscription chargebacks preserve the renewal receipt and reconcile only its verified subscription and mandate', function (string $mandateStatus): void {
    $ctx = mollieNativeSubscriptionContext();
    mollieFirst($ctx);
    $ctx->status = 'paid';
    mollieWebhook($ctx);
    $ctx->order->setStatus('active')->setExpiresAt(new DateTimeImmutable('2025-01-15'));
    $ctx->em->flush();
    $subscription = mollieNativeRegisterSubscription($ctx);
    mollieRenewalAttempt($ctx, '2025-01-15');
    $items = Mockery::mock(Box\Mod\Invoice\ServiceInvoiceItem::class)->makePartial();
    $items->setDi($ctx->di);
    $items->shouldReceive('executeTask')->andReturn(true);
    $ctx->services['invoice/invoiceitem'] = $items;
    mollieSubscriptionNoticeMail($ctx);
    $ctx->services['system']->shouldReceive('reserveNextNumericParamValue')->with('invoice_starting_number')->andReturn(43);
    $receipt = mollieRenewalCallback($ctx, 'tr_disputedRenewal', '2025-01-15');
    $ctx->transactionService->processAndCatchErrors($receipt->getId());
    expect($receipt->getTxnStatus())->toBe('paid');
    $balanceCount = $ctx->db->fetchOne('SELECT COUNT(*) FROM client_balance');
    $expiry = $ctx->order->getExpiresAt();
    $ctx->mandateStatus = $mandateStatus;
    $ctx->responses[Mollie\Api\Http\Requests\GetSubscriptionRequest::class] = static function ($pending) use ($ctx) {
        expect($pending->createPsrRequest()->getUri()->getPath())->toEndWith('/subscriptions/sub_disposable');

        return Mollie\Api\Fake\MockResponse::ok([
            'resource' => 'subscription', 'id' => 'sub_disposable', 'status' => 'active', 'mode' => 'test',
            'customerId' => 'cst_disposable', 'mandateId' => 'mdt_disposable',
            'metadata' => ['subscription_attempt' => mollieAttempt($ctx)['id']],
            '_links' => ['profile' => ['href' => 'https://api.mollie.com/v2/profiles/pfl_disposable']],
        ]);
    };
    $attempt = mollieAttempt($ctx);
    expect(fn () => $ctx->payments->reconcile($attempt['id'], 'tr_unrelatedRenewal'))->toThrow(Payment_Exception::class);
    for ($i = 0; $i < 2; ++$i) {
        $delivery = mollieRenewalCallback($ctx, 'tr_disputedRenewal', '2025-01-15');
        $ctx->responses[Mollie\Api\Http\Requests\GetPaymentRequest::class] = Mollie\Api\Fake\MockResponse::ok([
            'resource' => 'payment', 'id' => $receipt->getTxnId(), 'status' => 'paid', 'mode' => 'test', 'sequenceType' => 'recurring',
            'subscriptionId' => 'sub_disposable', 'profileId' => 'pfl_disposable', 'customerId' => 'cst_disposable', 'mandateId' => 'mdt_disposable',
            'amount' => ['currency' => 'EUR', 'value' => '12.34'], 'amountChargedBack' => ['currency' => 'EUR', 'value' => '2.00'],
            'paidAt' => '2025-01-15T00:05:00+00:00',
        ]);
        mollieChargebackPage($ctx, $receipt->getTxnId(), [['id' => 'chb_renewal']]);
        if ($i === 0) {
            $ctx->transactionService->processAndCatchErrors($delivery->getId());
        } else {
            $deliveryId = $ctx->payments->reconcile($attempt['id'], $receipt->getTxnId());
            $delivery = $ctx->em->find(Box\Mod\Invoice\Entity\Transaction::class, $deliveryId);
        }
        expect($delivery->getTxnStatus())->toBe('chargeback_review');
    }
    $messages = $ctx->em->getRepository(QueuedEmail::class)->findAll();
    expect($messages)->toHaveCount(2)
        ->and($messages[0]->getContent())->toContain('sub_disposable', '#' . $receipt->getId())
        ->and($ctx->db->fetchOne('SELECT status FROM molliepayments_mandate'))->toBe($mandateStatus)
        ->and($subscription->getStatus())->toBe('active')
        ->and($ctx->order->getExpiresAt())->toEqual($expiry)
        ->and($receipt->getInvoice()?->getStatus())->toBe(Invoice::STATUS_PAID)
        ->and($ctx->db->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe($balanceCount);
})->with(['valid', 'invalid']);

test('recovery staff notices retry a failed native email queue and deduplicate successful delivery', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $email = mollieSubscriptionNoticeMail($ctx);
    $ctx->services['staff']->shouldReceive('hasPermission')->with(Mockery::type(Box\Mod\Staff\Entity\Admin::class), 'molliepayments', 'view_recovery')->andReturn(true);
    $notice = new Box\Mod\Molliepayments\SubscriptionNotice($ctx->di);
    $id = str_repeat('a', 32);
    $record = ['record_type' => 'payment', 'id' => $id, 'problem' => 'settlement', 'transaction_id' => null,
        'reason_text' => 'Verified payment needs native reconciliation.', 'next_action' => 'Reconcile the original payment.',
        'invoice_id' => 42, 'payment_id' => 'tr_disposable', 'environment' => 'test', 'renewal_payment_id' => null,
        'subscription_id' => null, 'customer_id' => null, 'mandate_id' => null];
    $unavailable = Mockery::mock(EmailService::class);
    $unavailable->shouldReceive('sendTemplate')->once()->andThrow(new RuntimeException('fixture queue unavailable'));
    $ctx->services['email'] = $unavailable;
    expect(fn () => $notice->recovery($record, 'incident-1'))->toThrow(RuntimeException::class)
        ->and($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(0);
    $ctx->services['email'] = $email;
    $notice->recovery($record, 'incident-1');
    $notice->recovery($record, 'incident-1');
    expect($ctx->em->getRepository(QueuedEmail::class)->count([]))->toBe(2);
});

test('scheduled cancellation escalates once and a later same-type incident can notify again', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $email = mollieSubscriptionNoticeMail($ctx);
    $ctx->services['staff']->shouldReceive('hasPermission')->with(Mockery::type(Box\Mod\Staff\Entity\Admin::class), 'molliepayments', 'view_recovery')->andReturn(true);
    $ctx->payments->checkout($ctx->invoice->getId(), $ctx->gateway->getId());
    $id = mollieAttempt($ctx)['id'];
    $old = Box\Mod\Molliepayments\Support\Timestamps::now(-360);
    $ctx->db->update('molliepayments_attempt', ['updated_at' => $old, 'error' => 'subscription_cancellation_pending'], ['id' => $id]);
    $service = new Box\Mod\Molliepayments\RecoveryService($ctx->db);
    $notice = new Box\Mod\Molliepayments\SubscriptionNotice($ctx->di);
    $run = fn () => $service->notify($notice, new Psr\Log\NullLogger());
    $queue = $ctx->em->getRepository(QueuedEmail::class);
    $run();
    expect($queue->count([]))->toBe(0);
    $ctx->db->update('molliepayments_attempt', ['error' => 'subscription_cancel_expired'], ['id' => $id]);
    $failure = Mockery::mock(EmailService::class);
    $failure->shouldReceive('sendTemplate')->once()->andThrow(new RuntimeException('fixture queue unavailable'));
    $ctx->services['email'] = $failure;
    $run();
    expect($queue->count([]))->toBe(0);
    $ctx->services['email'] = $email;
    $ctx->db->executeStatement('UPDATE molliepayments_subscription_discrepancy SET recovery_retry_at = ? WHERE recovery_incident IS NOT NULL', [$old]);
    $run();
    $run();
    expect($queue->count([]))->toBe(2)
        ->and($queue->findOneBy([])->getContent())->toContain('automatic recovery window has expired', 'retry cancellation', $id);
    $ctx->db->update('molliepayments_attempt', ['error' => 'subscription_cancellation_pending'], ['id' => $id]);
    $run();
    $ctx->db->update('molliepayments_attempt', ['error' => 'subscription_cancel_expired'], ['id' => $id]);
    $run();
    expect($queue->count([]))->toBe(2);

    $ctx->db->update('molliepayments_attempt', ['error' => null], ['id' => $id]);
    $run();
    $ctx->db->update('molliepayments_attempt', ['error' => 'subscription_cancel_expired'], ['id' => $id]);
    $run();
    expect($queue->count([]))->toBe(4);

    $ctx->db->update('molliepayments_attempt', ['error' => null], ['id' => $id]);
    Box\Mod\Molliepayments\RecoveryService::resolve($ctx->db, 'payment', $id, 'cancellation');
    $ctx->db->update('molliepayments_attempt', ['error' => 'subscription_cancel_expired'], ['id' => $id]);
    $run();
    expect($queue->count([]))->toBe(6);
});

test('recovery template upgrade replaces the previous default and preserves a staff override', function (): void {
    $ctx = mollieNativeSubscriptionContext();
    $email = mollieSubscriptionNoticeMail($ctx);
    $code = 'mod_molliepayments_recovery';
    $email->resetTemplateByCode($code);
    $saved = $email->getTemplateRepository()->findOneByActionCode($code);
    $saved->setSubject("{{ 'MolliePayments recovery needs attention'|trans }}")
        ->setContent(<<<'TWIG'
            <p>{{ 'A MolliePayments operation needs staff review. Open the recovery record for the saved references and reconciliation instructions.'|trans }}</p>
            <p><a href="{{ recovery_url }}">{{ 'Review recovery record'|trans }}</a></p>
            TWIG)
        ->setEnabled(false);
    $ctx->em->flush();
    $ctx->services['molliepayments']->update();
    expect($saved->getSubject())->toContain('recovery.problem_title')->and($saved->isEnabled())->toBeFalse();
    $saved->setContent('Staff customization')->setIsOverridden(true);
    $ctx->em->flush();
    $ctx->services['molliepayments']->update();
    expect($saved->getContent())->toBe('Staff customization')->and($saved->isEnabled())->toBeFalse();
});
