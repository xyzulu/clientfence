<?php

declare(strict_types=1);

use ClientFence\Mod\Invoice\Entity\PayGatewayCustomer;
use ClientFence\Mod\Invoice\Entity\PayGatewayProduct;
use ClientFence\Mod\Invoice\Repository\PayGatewayCustomerRepository;
use ClientFence\Mod\Invoice\Repository\PayGatewayProductRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Payment_Adapter_Stripe;
use Stripe\StripeClient;
use Tests\Helpers\DummyBean;

use function Tests\Helpers\container;
use function Tests\Helpers\createEntity;

const TEST_WEBHOOK_SECRET = 'whsec_test_dummy';

beforeEach(function (): void {
    $this->adapter = new Payment_Adapter_Stripe([
        'test_mode' => true,
        'test_api_key' => 'sk_test_dummy',
        'test_pub_key' => 'pk_test_dummy',
        'test_webhook_secret' => TEST_WEBHOOK_SECRET,
        'gateway_id' => 1,
    ]);

    // cacheGatewayCustomer()/cacheGatewayProduct() open their own isolated
    // EntityManager rather than using $di['em'] - default that to a no-op
    // stub so tests don't hit a real database; tests that care about the
    // cache write override this.
    setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => noOpEntityManagerMock());
});

function noOpEntityManagerMock(): Mockery\MockInterface
{
    $em = Mockery::mock(EntityManagerInterface::class);
    $em->shouldReceive('persist')->byDefault();
    $em->shouldReceive('flush')->byDefault();
    $em->shouldReceive('isOpen')->byDefault()->andReturn(true);

    return $em;
}

function uniqueConstraintViolationException(): UniqueConstraintViolationException
{
    $driverException = new class extends Exception implements Doctrine\DBAL\Driver\Exception {
        public function getSQLState(): ?string
        {
            return '23000';
        }
    };

    return new UniqueConstraintViolationException($driverException, null);
}

test('cancels a Stripe subscription', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => 'active']);
    $subscriptionsMock->shouldReceive('cancel')
        ->once()
        ->with('sub_123', []);

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMock->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscription('sub_123');
});

test('does not cancel an already canceled Stripe subscription again', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => Stripe\Subscription::STATUS_CANCELED]);
    $subscriptionsMock->shouldReceive('cancel')->never();

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMock->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscription('sub_123');
});

test('schedules a Stripe subscription cancellation at period end', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => 'active', 'cancel_at_period_end' => false]);
    $subscriptionsMock->shouldReceive('update')
        ->once()
        ->with('sub_123', ['cancel_at_period_end' => true]);

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMock->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscriptionAtPeriodEnd('sub_123');
});

test('does not reschedule a Stripe subscription already ending at period end', function (): void {
    $subscriptionsMock = Mockery::mock();
    $subscriptionsMock->shouldReceive('retrieve')
        ->once()
        ->with('sub_123', [])
        ->andReturn((object) ['status' => 'active', 'cancel_at_period_end' => true]);
    $subscriptionsMock->shouldReceive('update')->never();

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMock->subscriptions = $subscriptionsMock;
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $this->adapter->cancelSubscriptionAtPeriodEnd('sub_123');
});

function setPrivateProperty(object $obj, string $property, mixed $value): void
{
    $reflection = new ReflectionClass($obj);
    $prop = $reflection->getProperty($property);
    $prop->setValue($obj, $value);
}

function expectPaymentIntentLock(Mockery\MockInterface $dbalMock, string $paymentIntentId, int $gatewayId): void
{
    $lockName = 'fb:stripe:' . substr(hash('sha256', $gatewayId . ':' . $paymentIntentId), 0, 54);
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT GET_LOCK(:lock_name, 10)', ['lock_name' => $lockName])
        ->andReturn(1);
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName])
        ->andReturn(1);
}

function signStripeWebhookPayload(string $payload, string $secret = TEST_WEBHOOK_SECRET): string
{
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);

    return "t={$timestamp},v1={$signature}";
}

function invokePrivateMethod(object $obj, string $method, array $args = []): mixed
{
    $reflection = new ReflectionClass($obj);
    $methodObj = $reflection->getMethod($method);

    return $methodObj->invokeArgs($obj, $args);
}

function buildTransaction(): Model_Transaction
{
    $tx = new Model_Transaction();
    $tx->loadBean(new DummyBean());

    return $tx;
}

describe('isStripeWebhook', function (): void {
    test('identifies customer.subscription.created webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'customer.subscription.created'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice.paid webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice.paid'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice.payment_succeeded webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice.payment_succeeded'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice_payment.paid webhook (API 2026-06-24+)', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice_payment.paid'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies invoice_payment.failed webhook (API 2026-06-24+)', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'invoice_payment.failed'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies all Stripe webhook events for dispatch', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'payment_intent.created'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        // All JSON payloads with a type field are recognized as webhooks.
        // Unhandled types are deleted in processWebhookEvent to prevent noise.
        expect($result)->toBeTrue();
    });

    test('identifies payment_intent.succeeded webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'payment_intent.succeeded'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('identifies setup_intent.succeeded webhook', function (): void {
        $data = ['http_raw_post_data' => json_encode(['type' => 'setup_intent.succeeded'])];

        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [$data]);

        expect($result)->toBeTrue();
    });

    test('returns false for empty raw post data', function (): void {
        $result = invokePrivateMethod($this->adapter, 'isStripeWebhook', [['http_raw_post_data' => null]]);

        expect($result)->toBeFalse();
    });
});

describe('handleSubscriptionCreated', function (): void {
    test('creates subscription via createOrUpdateSubscription helper', function (): void {
        $tx = buildTransaction();
        $gatewayId = 1;

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_123';
        $stripeSubscription->currency = 'usd';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '5',
            'client_id' => '10',
        ];

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeSubscription];

        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 5;
        $invoiceModel->client_id = 10;
        $invoiceModel->currency = 'USD';

        $capturedSubscriptionData = null;

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')
            ->once()
            ->withArgs(function ($data) use (&$capturedSubscriptionData): bool {
                $capturedSubscriptionData = $data;

                return true;
            })
            ->andReturn(1);

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('findOne')
            ->with('Subscription', 'sid = :sid', Mockery::any())
            ->andReturn(null);
        $dbMock->shouldReceive('getExistingModelById')
            ->with('Invoice', 5)
            ->andReturn($invoiceModel);
        $dbMock->shouldReceive('getCell')->andReturn('1M');
        $dbMock->shouldReceive('getAll')->andReturn([['title' => 'Test Product']]);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->andReturn(10.00);
        $invoiceService->shouldReceive('getBalanceDue')->andReturn(10.00);

        $subscriptionService = Mockery::mock();
        $subscriptionService->shouldReceive('getSubscriptionPeriod')->andReturn('1M');

        $di = container();
        $di['db'] = $dbMock;
        $di['mod_service'] = $di->protect(function ($name, $sub = '') use ($invoiceService, $subscriptionService) {
            if ($name === 'Invoice' && $sub === 'Subscription') {
                return $subscriptionService;
            }
            if ($name === 'Invoice') {
                return $invoiceService;
            }

            return Mockery::mock();
        });

        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handleSubscriptionCreated', [
            $apiAdmin,
            $tx,
            $event,
            $gatewayId,
        ]);

        expect($result)->toBeFalse()
            ->and($capturedSubscriptionData)->not->toBeNull()
            ->and($capturedSubscriptionData['currency'])->toBe('USD')
            ->and($capturedSubscriptionData['sid'])->toBe('sub_123')
            ->and($tx->invoice_id)->toBe(5);
    });

    test('returns false when metadata is missing', function (): void {
        $tx = buildTransaction();

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_no_meta';
        $stripeSubscription->metadata = new stdClass();

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeSubscription];

        $di = container();
        $di['db'] = Mockery::mock('ClientFence\Database');
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'handleSubscriptionCreated', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($result)->toBeFalse();
    });

    test('skips creation when metadata is missing', function (): void {
        $tx = buildTransaction();

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_789';
        $stripeSubscription->metadata = (object) [];

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeSubscription];

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_create');

        $this->adapter->setDi(container());

        invokePrivateMethod($this->adapter, 'handleSubscriptionCreated', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        // Asserting no exception and no API call is sufficient
        expect(true)->toBeTrue();
    });
});

test('keeps a subscription active after an invoice payment failure, and keeps the failed attempt (WHMCS gateway log)', function (): void {
    $subscription = new Model_Subscription();
    $subscription->loadBean(new DummyBean());
    $subscription->status = 'active';

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldReceive('invoice_subscription_get')->with(['sid' => 'sub_retry'])->andReturn(['id' => 42]);
    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('updateStatusFromGateway')->with(42, Mockery::type('string'))
        ->andReturnUsing(function (int $id, string $status) use ($subscription): bool {
            $subscription->status = $status;

            return true;
        });

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);
    $rawBody = json_encode([
        'id' => 'evt_failed_renewal',
        'type' => 'invoice.payment_failed',
        'data' => ['object' => [
            'id' => 'in_retry', 'object' => 'invoice', 'subscription' => 'sub_retry', 'attempt_count' => 2,
            'metadata' => ['gateway_id' => '1'],
        ]],
    ]);
    $tx = buildTransaction();
    $di['db']->shouldReceive('store')->once()->with($tx);
    $di['db']->shouldNotReceive('trash');

    invokePrivateMethod($this->adapter, 'processWebhookEvent', [$apiAdmin, $tx, [
        'http_raw_post_data' => $rawBody,
        'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
    ], 1]);

    expect($subscription->status)->toBe('active')
        ->and($tx->status)->toBe(Model_Transaction::STATUS_ERROR)
        ->and($tx->error)->toBe('Stripe subscription payment failed (Stripe invoice in_retry, attempt 2); Stripe retries it.');
});

test('a Stripe dispute takes its payment back on the invoice once; won funds only leave a note', function (string $type, bool $resent, int $chargebacks): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, gateway_id INTEGER, txn_id TEXT, status TEXT, amount TEXT)');
    $dbal->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, type TEXT, rel_id INTEGER)');
    $dbal->insert('`transaction`', ['id' => 5, 'invoice_id' => 26, 'gateway_id' => 1, 'txn_id' => 'pi_paid', 'status' => Model_Transaction::STATUS_PROCESSED, 'amount' => '120.00']);
    if ($resent) {
        $dbal->insert('`transaction`', ['id' => 6, 'gateway_id' => 1, 'txn_id' => 'evt_dispute', 'status' => Model_Transaction::STATUS_PROCESSED]);
    }
    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 26;
    $invoice->currency = 'USD';
    $invoices = Mockery::mock();
    $invoices->shouldReceive('chargeback')->times($chargebacks)->with($invoice, 50.0, 'Stripe dispute dp_1 of payment ch_paid.')->andReturn('refunded');
    $invoices->shouldReceive('addNote')->times($type === 'charge.dispute.funds_reinstated' && !$resent ? 1 : 0);
    $di = container();
    $di['dbal'] = $dbal;
    $di['mod_service'] = $di->protect(fn () => $invoices);
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 26, 'Invoice not found')->andReturn($invoice);
    $this->adapter->setDi($di);
    $rawBody = json_encode([
        'id' => 'evt_dispute',
        'type' => $type,
        'data' => ['object' => ['id' => 'dp_1', 'object' => 'dispute', 'charge' => 'ch_paid', 'payment_intent' => 'pi_paid', 'amount' => 5000, 'currency' => 'usd', 'metadata' => []]],
    ]);
    $tx = buildTransaction();
    $di['db']->shouldReceive('store')->times($resent ? 0 : 1)->with($tx);
    $di['db']->shouldReceive('trash')->times($resent ? 1 : 0)->with($tx);

    invokePrivateMethod($this->adapter, 'processWebhookEvent', [Mockery::mock(), $tx, [
        'http_raw_post_data' => $rawBody,
        'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
    ], 1]);
})->with([
    'funds withdrawn' => ['charge.dispute.funds_withdrawn', false, 1],
    'resent event' => ['charge.dispute.funds_withdrawn', true, 0],
    'funds reinstated' => ['charge.dispute.funds_reinstated', false, 0],
]);

test('keeps a failed one-time Stripe payment on its invoice with Stripe\'s answer; a subscription\'s own one is left to its invoice event', function (array $metadata, bool $kept): void {
    $tx = buildTransaction();
    $event = (object) ['data' => (object) ['object' => (object) [
        'id' => 'pi_declined', 'status' => 'requires_payment_method', 'metadata' => (object) $metadata,
        'last_payment_error' => (object) ['message' => 'Your card was declined.'],
    ]]];

    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->allows('executeStatement')->andReturn(0);
    $di = container();
    $di['dbal'] = $dbal;
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handlePaymentIntentFailedWebhook', [Mockery::mock(), $tx, $event]))->toBe($kept);
    if ($kept) {
        expect($tx->invoice_id)->toBe(31)
            ->and($tx->status)->toBe(Model_Transaction::STATUS_ERROR)
            ->and($tx->error)->toBe('Stripe payment failed: Your card was declined.');
    }
})->with(['one-time payment' => [['invoice_id' => '31', 'client_id' => '5'], true], 'subscription payment' => [[], false]]);

test('a saved bank debit that was clearing and fails ends the wait and emails the client; a one-off payment emails nobody', function (array $metadata, int $emails): void {
    $tx = buildTransaction();
    $tx->id = 5;
    $tx->gateway_id = 1;
    $event = (object) ['data' => (object) ['object' => (object) [
        'id' => 'pi_debit', 'status' => 'requires_payment_method', 'metadata' => (object) $metadata,
        'last_payment_error' => (object) ['message' => 'The account has insufficient funds.', 'payment_method' => (object) ['type' => 'sepa_debit', 'sepa_debit' => (object) ['last4' => '3000', 'country' => 'DE']]],
    ]]];
    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 31;
    $invoice->client_id = 5;
    $dbal = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbal->shouldReceive('executeStatement')->once()
        ->with(Mockery::pattern("/txn_status = 'processing'/"), Mockery::on(fn (array $p): bool => $p[0] === 'requires_payment_method' && $p[2] === 'pi_debit' && $p[3] === 1 && $p[4] === 5))
        ->andReturn(1);
    $db = Mockery::mock();
    $db->allows('load')->with('Invoice', 31)->andReturn($invoice);
    $sent = [];
    $service = Mockery::mock();
    $service->allows('toApiArray')->andReturn([]);
    $service->allows('withBillingRecipient')->andReturnArg(0);
    $service->allows('getConfig')->andReturn([]);
    $service->allows('sendTemplate')->andReturnUsing(function (array $email) use (&$sent): bool {
        $sent[] = $email;

        return true;
    });
    $di = container();
    $di['dbal'] = $dbal;
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn (): object => $service);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handlePaymentIntentFailedWebhook', [Mockery::mock(), $tx, $event]))->toBeTrue()
        ->and($tx->status)->toBe(Model_Transaction::STATUS_ERROR)
        ->and($sent)->toHaveCount($emails);
    if ($emails) {
        expect($sent[0])->toMatchArray(['code' => 'mod_invoice_card_failed', 'card' => 'SEPA Direct Debit •••• 3000 (DE)', 'retry_at' => '']);
    }
})->with([
    'automatic payment' => [['invoice_id' => '31', 'client_id' => '5', 'auto_pay' => '1'], 1],
    'paid by the client' => [['invoice_id' => '31', 'client_id' => '5'], 0],
]);

test('syncs subscription webhook status through the internal service path', function (): void {
    $stripeSubscription = (object) [
        'id' => 'sub_123',
        'status' => 'canceled',
    ];
    $event = (object) ['data' => (object) ['object' => $stripeSubscription]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldReceive('invoice_subscription_get')
        ->once()
        ->with(['sid' => 'sub_123'])
        ->andReturn(['id' => 42]);
    $apiAdmin->shouldNotReceive('invoice_subscription_update');

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('updateStatusFromGateway')
        ->once()
        ->with(42, 'canceled');

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('syncs end-of-period cancellation state from Stripe', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) [
        'id' => 'sub_123',
        'status' => 'active',
        'cancel_at_period_end' => true,
    ]]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldReceive('invoice_subscription_get')->once()->andReturn(['id' => 42]);

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('updateStatusFromGateway')
        ->once()
        ->with(42, ClientFence\Mod\Invoice\ServiceSubscription::STATUS_PENDING_CANCELLATION);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('finalizes local cancellation when Stripe deletes a subscription', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_123']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_123')->andReturn(42);
    $subscriptionService->shouldReceive('finalizeCancellationFromGateway')->once()->with(42);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('propagates local cancellation failures so Stripe retries the webhook', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_123']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_123')->andReturn(42);
    $subscriptionService->shouldReceive('finalizeCancellationFromGateway')
        ->once()
        ->with(42)
        ->andThrow(new RuntimeException('Service cancellation failed'));

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toThrow(RuntimeException::class, 'Service cancellation failed');
});

test('propagates subscription lookup failures so Stripe retries the webhook', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_123']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')
        ->once()
        ->with('sub_123')
        ->andThrow(new RuntimeException('Database unavailable'));

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toThrow(RuntimeException::class, 'Database unavailable');
});

test('ignores deleted Stripe subscriptions without a local record', function (): void {
    $event = (object) ['data' => (object) ['object' => (object) ['id' => 'sub_missing']]];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('invoice_subscription_get');

    $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
    $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_missing')->andReturn(null);

    $di = container();
    $di['mod_service'] = $di->protect(fn () => $subscriptionService);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionDeleted', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('skips subscription update webhooks without a local subscription', function (): void {
    $event = (object) [
        'data' => (object) [
            'object' => (object) [
                'id' => 'sub_missing',
                'status' => 'active',
            ],
        ],
    ];

    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldReceive('invoice_subscription_get')
        ->once()
        ->with(['sid' => 'sub_missing'])
        ->andThrow(new Exception('Subscription not found'));

    expect(invokePrivateMethod($this->adapter, 'handleSubscriptionUpdated', [
        $apiAdmin,
        buildTransaction(),
        $event,
    ]))->toBeFalse();
});

test('an unpaid first subscription charge records no payment on the setup transaction', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 96;
    $invoice->client_id = 5;
    $tx = buildTransaction();
    $tx->id = 800;
    $tx->txn_id = 'seti_first';
    $di = container();
    $di['db']->shouldNotReceive('store');
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldNotReceive('client_balance_add_funds');
    // A declined or 3DS first charge leaves the subscription incomplete with an open Stripe invoice.
    $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_first', 'latest_invoice' => ['id' => 'in_open', 'status' => 'open', 'amount_paid' => 0, 'currency' => 'usd']]);

    invokePrivateMethod($this->adapter, 'processInitialSubscriptionPayment', [$api, $tx, $invoice, $subscription]);

    expect($tx->amount)->toBeNull();
});

test('credits a subscription first charge once without repaying a settled invoice', function (bool $redirect, bool $alreadyPaid, string $billingReason): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 96;
    $invoice->client_id = 5;
    $invoice->approved = 0;
    $invoice->status = $alreadyPaid ? Model_Invoice::STATUS_PAID : Model_Invoice::STATUS_UNPAID;
    $stripeInvoice = [
        'id' => 'in_first', 'object' => 'invoice', 'subscription' => 'sub_first',
        'billing_reason' => $billingReason, 'status' => 'paid', 'amount_paid' => 1000,
        'currency' => 'usd', 'metadata' => ['gateway_id' => '1'],
    ];
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->subscriptions = Mockery::mock();
    $stripe->subscriptions->shouldReceive('retrieve')->times($redirect ? 0 : 1)->with('sub_first', [])->andReturn((object) [
        'id' => 'sub_first', 'metadata' => (object) ['invoice_id' => '96', 'client_id' => '5'],
    ]);
    setPrivateProperty($this->adapter, 'stripe', $stripe);

    $payments = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $payments->executeStatement('CREATE TABLE payment (id INTEGER PRIMARY KEY, txn_id TEXT, status TEXT, updated_at TEXT)');
    $di = container();
    $di['db']->shouldReceive('findOne')->with('Transaction', Mockery::any(), Mockery::any())->andReturnUsing(function ($table, string $where, array $bindings) use ($payments): ?Model_Transaction {
        $row = $payments->fetchAssociative('SELECT * FROM payment WHERE ' . $where, array_combine(array_map(static fn (string $key): string => ltrim($key, ':'), array_keys($bindings)), $bindings));
        if ($row === false) {
            return null;
        }
        $tx = buildTransaction();
        foreach ($row as $key => $value) {
            $tx->$key = $value;
        }

        return $tx;
    });
    $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 96])->andReturn($invoice);
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 96)->andReturn($invoice);
    $di['db']->shouldReceive('store')->andReturnUsing(function (Model_Transaction $tx) use ($payments): int {
        $payments->executeStatement('INSERT OR REPLACE INTO payment (id, txn_id, status, updated_at) VALUES (?, ?, ?, ?)', [$tx->id, $tx->txn_id, $tx->status, $tx->updated_at]);

        return $tx->id;
    });
    $di['db']->shouldReceive('trash')->andReturnUsing(fn (Model_Transaction $tx) => $payments->delete('payment', ['id' => $tx->id]));
    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->times($redirect ? 0 : 1)->andReturnTrue();
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('isInvoiceTypeDeposit')->andReturnFalse();
    $invoiceService->shouldReceive('approveInvoice')->times($alreadyPaid ? 0 : 1)->with($invoice, ['use_credits' => false]);
    $invoiceService->shouldReceive('payInvoiceWithCredits')->times($alreadyPaid ? 0 : 1)->with($invoice)->andReturnUsing(function () use ($invoice): void {
        $invoice->status = Model_Invoice::STATUS_PAID;
    });
    $invoiceService->shouldNotReceive('generateRenewalInvoiceForSubscriptionPayment');
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => $service === 'Transaction' ? $transactionService : $invoiceService);
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->once()->with([
        'id' => $redirect ? 5 : '5', 'amount' => 10.0,
        'description' => 'Stripe subscription initial payment in_first',
        'type' => 'transaction', 'rel_id' => $redirect ? 800 : 801,
    ]);
    $api->shouldNotReceive('invoice_batch_pay_with_credits');

    if ($redirect) {
        $tx = buildTransaction();
        $tx->id = 800;
        $tx->gateway_id = 1;
        $tx->txn_id = 'seti_first';
        $tx->status = Model_Transaction::STATUS_RECEIVED;
        $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_first', 'latest_invoice' => $stripeInvoice]);
        expectPaymentIntentLock($di['dbal'], 'in_first', 1);

        invokePrivateMethod($this->adapter, 'processInitialSubscriptionPayment', [$api, $tx, $invoice, $subscription]);

        expect($payments->fetchOne('SELECT txn_id FROM payment WHERE id = 800'))->toBe('in_first')
            ->and($tx->amount)->toBe(10.0);
    }
    foreach ([801, 802] as $id) {
        $tx = buildTransaction();
        $tx->id = $id;
        $tx->status = Model_Transaction::STATUS_RECEIVED;
        $rawBody = json_encode(['id' => 'evt_first_' . $id, 'type' => 'invoice.paid', 'data' => ['object' => $stripeInvoice]]);
        expectPaymentIntentLock($di['dbal'], 'in_first', 1);

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [$api, $tx, [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
        ], 1]);
    }
})->with([
    'redirect before webhook' => [true, false, 'subscription_create'],
    'another payment before redirect' => [true, true, 'subscription_create'],
    'another payment before webhook' => [false, true, 'subscription_create'],
    'another payment before webhook without billing reason' => [false, true, ''],
]);

describe('handleInvoicePaymentSucceeded invoice linking', function (): void {
    test('does not credit an initial invoice payment after a local refund', function (): void {
        $tx = buildTransaction();
        $tx->id = 706;

        $stripeInvoice = (object) [
            'id' => 'in_refunded',
            'subscription' => 'sub_refunded',
            'billing_reason' => 'subscription_create',
            'amount_paid' => 1000,
            'currency' => 'usd',
        ];
        $event = (object) ['data' => (object) ['object' => $stripeInvoice]];

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->subscriptions = Mockery::mock();
        $stripeMock->subscriptions->shouldReceive('retrieve')->once()->with('sub_refunded', [])->andReturn((object) [
            'id' => 'sub_refunded',
            'metadata' => (object) ['invoice_id' => '96', 'client_id' => '5'],
        ]);
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 96;
        $invoice->status = Model_Invoice::STATUS_REFUNDED;

        $di = container();
        $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 96])->andReturn($invoice);
        $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 96)->andReturn($invoice);
        expectPaymentIntentLock($di['dbal'], 'in_refunded', 1);
        $serviceMock = Mockery::mock()->shouldIgnoreMissing();
        $serviceMock->shouldReceive('claimForProcessing')->andReturn(true);
        $di['mod_service'] = $di->protect(fn () => $serviceMock);
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$apiAdmin, $tx, $event, 1]))->toBeFalse();
    });

    test('links transaction to invoice before claim attempt', function (): void {
        $tx = buildTransaction();
        $tx->id = 42;
        $tx->invoice_id = null;

        $stripeInvoice = new stdClass();
        $stripeInvoice->id = 'in_123';
        $stripeInvoice->subscription = 'sub_abc';
        $stripeInvoice->billing_reason = 'subscription_create';
        $stripeInvoice->amount_paid = 1500;

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeInvoice];

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_abc';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '99',
            'client_id' => '5',
        ];

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')
            ->with('sub_abc', [])
            ->andReturn($stripeSubscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $storeCalled = false;
        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('store')
            ->withArgs(function ($txArg) use (&$storeCalled): bool {
                // Verify invoice_id is set when store is called
                if ($txArg->invoice_id === 99) {
                    $storeCalled = true;
                }

                return true;
            })
            ->andReturn(42);
        $dbMock->shouldReceive('findOne')->andReturn(null);

        $transactionService = Mockery::mock();
        $transactionService->shouldReceive('claimForProcessing')
            ->andReturn(false);

        $dbalMock = Mockery::mock();
        expectPaymentIntentLock($dbalMock, 'in_123', 1);

        $di = container();
        $di['db'] = $dbMock;
        $di['dbal'] = $dbalMock;
        $di['mod_service'] = $di->protect(function ($module, $service = null) use ($transactionService) {
            if ($service === 'Transaction') {
                return $transactionService;
            }

            return Mockery::mock();
        });

        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        // Even though claimForProcessing returned false (causing early return),
        // the invoice_id should have been persisted.
        expect($storeCalled)->toBeTrue()
            ->and($tx->invoice_id)->toBe(99);
    });

    test('falls back to treating unpaid original invoice as initial payment', function (): void {
        $tx = buildTransaction();
        $tx->id = 50;

        $stripeInvoice = new stdClass();
        $stripeInvoice->id = 'in_456';
        $stripeInvoice->subscription = 'sub_def';
        // billing_reason is NOT subscription_create - tests the fallback
        $stripeInvoice->billing_reason = 'cycle';
        $stripeInvoice->amount_paid = 2500;

        $event = new stdClass();
        $event->data = (object) ['object' => $stripeInvoice];

        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_def';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '77',
            'client_id' => '8',
        ];

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')
            ->andReturn($stripeSubscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $originalInvoice = new Model_Invoice();
        $originalInvoice->loadBean(new DummyBean());
        $originalInvoice->id = 77;
        $originalInvoice->status = Model_Invoice::STATUS_UNPAID;

        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 77;
        $invoiceModel->status = Model_Invoice::STATUS_UNPAID;
        $invoiceModel->approved = 0;

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('store')->andReturn($tx->id);
        // Duplicate-event check — no prior transaction processed this Stripe invoice.
        $dbMock->shouldReceive('findOne')
            ->with('Transaction', Mockery::any(), Mockery::any())
            ->andReturn(null);
        // findOne for the already-paid guard and the billing_reason fallback.
        $dbMock->shouldReceive('findOne')
            ->with('Invoice', 'id = :id', [':id' => 77])
            ->andReturn($originalInvoice);
        $dbMock->shouldReceive('getExistingModelById')
            ->with('Invoice', 77)
            ->andReturn($invoiceModel);

        $transactionService = Mockery::mock();
        $transactionService->shouldReceive('claimForProcessing')
            ->andReturn(true);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')
            ->with($invoiceModel)
            ->andReturn(false);
        $invoiceService->shouldReceive('approveInvoice')
            ->with($invoiceModel, ['use_credits' => false])
            ->andReturn(true);
        $invoiceService->shouldReceive('payInvoiceWithCredits')
            ->with($invoiceModel)
            ->andReturn(true);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('client_balance_add_funds')->once();

        $dbalMock = Mockery::mock();
        expectPaymentIntentLock($dbalMock, 'in_456', 1);
        $dbalMock->shouldReceive('fetchOne')->once()->with(Mockery::pattern('/FROM client_balance b JOIN `transaction` t/'), Mockery::any())->andReturnFalse();

        $di = container();
        $di['db'] = $dbMock;
        $di['dbal'] = $dbalMock;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => match ($service) {
            'Transaction' => $transactionService,
            default => $invoiceService,
        });

        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        // The unpaid original invoice should be approved and paid via the fallback
        expect($tx->invoice_id)->toBe(77);
    });
});

describe('resolveStripeInvoice', function (): void {
    test('passes through legacy invoice objects unchanged', function (): void {
        $invoice = new stdClass();
        $invoice->object = 'invoice';
        $invoice->id = 'in_123';
        $invoice->subscription = 'sub_abc';

        $result = invokePrivateMethod($this->adapter, 'resolveStripeInvoice', [$invoice]);

        expect($result)->toBe($invoice);
    });

    test('retrieves full invoice for invoice_payment objects', function (): void {
        $paymentObject = new stdClass();
        $paymentObject->object = 'invoice_payment';
        $paymentObject->id = 'inpay_123';
        $paymentObject->invoice = 'in_456';

        $fullInvoice = new stdClass();
        $fullInvoice->object = 'invoice';
        $fullInvoice->id = 'in_456';
        $fullInvoice->subscription = 'sub_def';

        $invoicesMock = Mockery::mock();
        $invoicesMock->shouldReceive('retrieve')
            ->with('in_456', [])
            ->andReturn($fullInvoice);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->invoices = $invoicesMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $result = invokePrivateMethod($this->adapter, 'resolveStripeInvoice', [$paymentObject]);

        expect($result)->toBe($fullInvoice)
            ->and($result->subscription)->toBe('sub_def');
    });

    test('returns null when invoice_payment has no invoice reference', function (): void {
        $paymentObject = new stdClass();
        $paymentObject->object = 'invoice_payment';
        $paymentObject->id = 'inpay_789';

        $result = invokePrivateMethod($this->adapter, 'resolveStripeInvoice', [$paymentObject]);

        expect($result)->toBeNull();
    });
});

describe('extractSubscriptionId', function (): void {
    test('reads top-level subscription from legacy API invoices', function (): void {
        $invoice = new stdClass();
        $invoice->subscription = 'sub_legacy_123';

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBe('sub_legacy_123');
    });

    test('reads nested subscription from new API (2026-06-24+) invoices', function (): void {
        $invoice = new stdClass();
        $invoice->parent = (object) [
            'type' => 'subscription_details',
            'subscription_details' => (object) [
                'subscription' => 'sub_new_456',
                'metadata' => ['client_id' => '1', 'invoice_id' => '95'],
            ],
        ];

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBe('sub_new_456');
    });

    test('reads subscription from line items as fallback', function (): void {
        $invoice = new stdClass();
        $invoice->lines = (object) [
            'data' => [
                (object) [
                    'parent' => (object) [
                        'type' => 'subscription_item_details',
                        'subscription_item_details' => (object) [
                            'subscription' => 'sub_line_789',
                        ],
                    ],
                ],
            ],
        ];

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBe('sub_line_789');
    });

    test('returns null when no subscription reference exists', function (): void {
        $invoice = new stdClass();

        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [$invoice]);

        expect($result)->toBeNull();
    });

    test('returns null for null input', function (): void {
        $result = invokePrivateMethod($this->adapter, 'extractSubscriptionId', [null]);

        expect($result)->toBeNull();
    });
});

describe('handleInvoicePaymentSucceeded with invoice_payment event (API 2026-06-24+)', function (): void {
    test('processes invoice_payment.paid by retrieving full invoice and subscription', function (): void {
        $tx = buildTransaction();
        $tx->id = 101;

        // This mirrors the actual webhook payload from API 2026-06-24
        $invoicePayment = new stdClass();
        $invoicePayment->object = 'invoice_payment';
        $invoicePayment->id = 'inpay_1TnBdD';
        $invoicePayment->invoice = 'in_1TnBdC';
        $invoicePayment->amount_paid = 7194;

        $event = new stdClass();
        $event->data = (object) ['object' => $invoicePayment];

        // Full invoice returned by invoices->retrieve (API 2026-06-24 format)
        $fullInvoice = new stdClass();
        $fullInvoice->object = 'invoice';
        $fullInvoice->id = 'in_1TnBdC';
        // New API: subscription is nested under parent.subscription_details
        $fullInvoice->parent = (object) [
            'type' => 'subscription_details',
            'subscription_details' => (object) [
                'subscription' => 'sub_abc',
                'metadata' => ['client_id' => '5', 'invoice_id' => '42'],
            ],
        ];
        $fullInvoice->billing_reason = 'subscription_create';
        $fullInvoice->amount_paid = 7194;

        // Subscription returned by subscriptions->retrieve
        $stripeSubscription = new stdClass();
        $stripeSubscription->id = 'sub_abc';
        $stripeSubscription->metadata = (object) [
            'invoice_id' => '42',
            'client_id' => '7',
        ];

        $invoicesMock = Mockery::mock();
        $invoicesMock->shouldReceive('retrieve')
            ->with('in_1TnBdC', [])
            ->andReturn($fullInvoice);

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('retrieve')
            ->with('sub_abc', [])
            ->andReturn($stripeSubscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->invoices = $invoicesMock;
        $stripeMock->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 42;
        $invoiceModel->status = Model_Invoice::STATUS_UNPAID;
        $invoiceModel->approved = 0;

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('store')->andReturn($tx->id);
        $dbMock->shouldReceive('findOne')->andReturn(null);
        $dbMock->shouldReceive('getExistingModelById')
            ->with('Invoice', 42)
            ->andReturn($invoiceModel);

        $transactionService = Mockery::mock();
        $transactionService->shouldReceive('claimForProcessing')
            ->andReturn(true);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')
            ->andReturn(false);
        $invoiceService->shouldReceive('approveInvoice')
            ->andReturn(true);
        $invoiceService->shouldReceive('payInvoiceWithCredits')
            ->andReturn(true);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('client_balance_add_funds')->once();

        $dbalMock = Mockery::mock();
        expectPaymentIntentLock($dbalMock, 'in_1TnBdC', 4);
        $dbalMock->shouldReceive('fetchOne')->once()->with(Mockery::pattern('/FROM client_balance b JOIN `transaction` t/'), Mockery::any())->andReturnFalse();

        $di = container();
        $di['db'] = $dbMock;
        $di['dbal'] = $dbalMock;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => match ($service) {
            'Transaction' => $transactionService,
            default => $invoiceService,
        });

        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [
            $apiAdmin,
            $tx,
            $event,
            4,
        ]);

        expect($tx->invoice_id)->toBe(42);
    });
});

describe('handlePaymentIntentSucceededWebhook', function (): void {
    test('skips processing when payment already handled via redirect flow', function (): void {
        $tx = buildTransaction();
        $tx->id = 200;

        $paymentIntent = new stdClass();
        $paymentIntent->id = 'pi_existing';
        $paymentIntent->object = 'payment_intent';
        $paymentIntent->status = 'succeeded';
        $paymentIntent->amount = 1500;
        $paymentIntent->currency = 'usd';
        $paymentIntent->metadata = (object) ['invoice_id' => '10', 'client_id' => '3'];

        $event = new stdClass();
        $event->data = (object) ['object' => $paymentIntent];

        // Simulate an already-processed transaction from the redirect flow
        $existingTx = buildTransaction();
        $existingTx->id = 199;
        $existingTx->status = Model_Transaction::STATUS_PROCESSED;
        $existingTx->invoice_id = 10;

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        expectPaymentIntentLock($dbalMock, 'pi_existing', 1);
        $dbMock->shouldReceive('findOne')
            ->with(
                'Transaction',
                'txn_id = :txn_id AND gateway_id = :gateway_id AND id != :id AND status IN (:s1, :s2)',
                Mockery::on(fn (array $params): bool => $params[':txn_id'] === 'pi_existing'
                    && $params[':gateway_id'] === 1
                    && $params[':id'] === 200)
            )
            ->andReturn($existingTx);
        $dbMock->shouldReceive('store')->andReturn($tx->id);

        $di = container();
        $di['db'] = $dbMock;
        $di['dbal'] = $dbalMock;
        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handlePaymentIntentSucceededWebhook', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($tx->invoice_id)->toBe(10)
            ->and($tx->txn_id)->toBe('pi_existing');
    });

    test('processes one-time payment when not already handled', function (): void {
        $tx = buildTransaction();
        $tx->id = 201;
        $tx->gateway_id = 1;

        $paymentIntent = new stdClass();
        $paymentIntent->id = 'pi_new';
        $paymentIntent->object = 'payment_intent';
        $paymentIntent->status = 'succeeded';
        $paymentIntent->amount = 2999;
        $paymentIntent->currency = 'usd';
        $paymentIntent->metadata = (object) ['invoice_id' => '15', 'client_id' => '7'];

        $event = new stdClass();
        $event->data = (object) ['object' => $paymentIntent];

        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 15;
        $invoiceModel->approved = 1;
        $invoiceModel->client_id = 7;

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        expectPaymentIntentLock($dbalMock, 'pi_new', 1);
        // A bank debit of the same PaymentIntent that was clearing is marked cleared.
        $dbalMock->shouldReceive('executeStatement')->once()
            ->with(Mockery::pattern("/txn_status = 'processing'/"), Mockery::on(fn (array $p): bool => $p[0] === 'succeeded' && $p[2] === 'pi_new' && $p[3] === 1 && $p[4] === 201))
            ->andReturn(1);
        $dbalMock->shouldReceive('fetchOne')->once()
            ->with(Mockery::pattern('/FROM client_balance b JOIN `transaction` t/'), Mockery::on(fn (array $p): bool => $p[0] === 201 && $p[1] === 'pi_new'))->andReturnFalse();
        $dbMock->shouldReceive('findOne')
            ->andReturn(null);
        $dbMock->shouldReceive('store')->andReturn($tx->id);
        $dbMock->shouldReceive('getExistingModelById')
            ->with('Invoice', 15)
            ->andReturn($invoiceModel);

        $transactionService = Mockery::mock();
        $transactionService->shouldReceive('claimForProcessing')
            ->andReturn(true);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->andReturn(29.99);
        $invoiceService->shouldReceive('getBalanceDue')->andReturn(29.99);
        $invoiceService->shouldReceive('validatePaymentAmount')
            ->once()
            ->with(Mockery::on(fn (mixed $amount): bool => is_float($amount) && $amount === 29.99), 29.99, Mockery::type(Model_Invoice::class))
            ->andReturn(null);
        $invoiceService->shouldReceive('isInvoiceTypeDeposit')->andReturn(false);
        $invoiceService->shouldReceive('payInvoiceWithCredits')->andReturn(true);

        $clientService = Mockery::mock();
        $clientService->shouldReceive('addFunds')->once();

        $clientModel = new Model_Client();
        $clientModel->loadBean(new DummyBean());
        $clientModel->id = 7;

        $dbMock->shouldReceive('getExistingModelById')
            ->with('Client', 7)
            ->andReturn($clientModel);

        $di = container();
        $di['db'] = $dbMock;
        $di['dbal'] = $dbalMock;
        $di['mod_service'] = $di->protect(fn ($module, $service = null) => match (true) {
            $service === 'Transaction' => $transactionService,
            $module === 'client' => $clientService,
            default => $invoiceService,
        });

        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handlePaymentIntentSucceededWebhook', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($tx->invoice_id)->toBe(15)
            ->and($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED);
    });
});

describe('processPaymentIntent', function (): void {
    test('deletes the redirect transaction when the webhook already recorded the PaymentIntent, but keeps a row that added the credit', function (bool $credited): void {
        $tx = buildTransaction();
        $tx->id = 401;
        $tx->gateway_id = 4;

        $existingTx = buildTransaction();

        $paymentIntent = Stripe\PaymentIntent::constructFrom([
            'id' => 'pi_webhook_first',
            'status' => 'succeeded',
            'amount' => 2500,
            'currency' => 'usd',
            'metadata' => ['gateway_id' => '4'],
        ]);

        $paymentIntentsMock = Mockery::mock();
        $paymentIntentsMock->shouldReceive('retrieve')
            ->once()
            ->with('pi_webhook_first', [])
            ->andReturn($paymentIntent);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->paymentIntents = $paymentIntentsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        expectPaymentIntentLock($dbalMock, 'pi_webhook_first', 4);
        $dbMock->shouldReceive('findOne')
            ->once()
            ->with('Transaction', 'txn_id = :txn_id AND gateway_id = :gateway_id AND id != :id AND status IN (:s1, :s2, :s3)', Mockery::on(fn (array $params): bool => $params[':txn_id'] === 'pi_webhook_first'
                && $params[':gateway_id'] === 4
                && $params[':id'] === 401))
            ->andReturn($existingTx);
        // A retried notice: the failed first row added the account credit, so Process on it keeps it.
        $dbalMock->shouldReceive('fetchOne')->once()->with("SELECT id FROM client_balance WHERE type = 'transaction' AND rel_id = ? LIMIT 1", [401])->andReturn($credited ? 9 : false);
        $dbMock->shouldReceive('trash')->times($credited ? 0 : 1)->with($tx);
        $dbMock->shouldNotReceive('store');
        $dbalMock->shouldReceive('update')->times($credited ? 1 : 0)->with('`transaction`', Mockery::on(fn (array $row): bool => $row['error'] === 'Payment recorded again by transaction #' . $existingTx->id . '; its account credit was added with this one.'), ['id' => 401]);

        $di = container();
        $di['db'] = $dbMock;
        $di['dbal'] = $dbalMock;
        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'processPaymentIntent', [
            $tx,
            null,
            ['get' => ['payment_intent' => 'pi_webhook_first']],
        ]);

        expect($tx->txn_id)->toBe('pi_webhook_first');
    })->with(['a duplicate' => [false], 'the row that added the credit' => [true]]);

    test('rejects redirect PaymentIntents that are not bound to the invoice', function (array $paymentIntent): void {
        $tx = buildTransaction();
        $tx->gateway_id = 4;

        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 15;
        $invoice->currency = 'USD';

        $paymentIntentsMock = Mockery::mock();
        $paymentIntentsMock->shouldReceive('retrieve')
            ->once()
            ->with('pi_unbound', [])
            ->andReturn(Stripe\PaymentIntent::constructFrom($paymentIntent));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->paymentIntents = $paymentIntentsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $this->adapter->setDi(container());

        expect(fn (): mixed => invokePrivateMethod($this->adapter, 'processPaymentIntent', [
            $tx,
            $invoice,
            ['get' => ['payment_intent' => 'pi_unbound']],
        ]))->toThrow(ClientFence\Exception::class);
    })->with([
        'wrong invoice' => [[
            'id' => 'pi_unbound',
            'currency' => 'usd',
            'metadata' => ['invoice_id' => '99', 'gateway_id' => '4'],
        ]],
        'wrong gateway' => [[
            'id' => 'pi_unbound',
            'currency' => 'usd',
            'metadata' => ['invoice_id' => '15', 'gateway_id' => '8'],
        ]],
        'wrong currency' => [[
            'id' => 'pi_unbound',
            'currency' => 'jpy',
            'metadata' => ['invoice_id' => '15', 'gateway_id' => '4'],
        ]],
    ]);
});

test('releases the PaymentIntent lock when processing fails', function (): void {
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    expectPaymentIntentLock($dbalMock, 'pi_failure', 2);

    $di = container();
    $di['dbal'] = $dbalMock;
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'withStripeObjectLock', [
        'pi_failure',
        2,
        fn () => throw new RuntimeException('Processing failed'),
    ]))->toThrow(RuntimeException::class, 'Processing failed');
});

test('logs PaymentIntent lock timeouts with lock context', function (): void {
    $lockName = 'fb:stripe:' . substr(hash('sha256', '2:pi_timeout'), 0, 54);
    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchOne')
        ->once()
        ->with('SELECT GET_LOCK(:lock_name, 10)', ['lock_name' => $lockName])
        ->andReturn(0);

    $logger = new Tests\Helpers\TestLogger();
    $di = container();
    $di['dbal'] = $dbalMock;
    $di['logger'] = $logger;
    $this->adapter->setDi($di);

    expect(fn (): mixed => invokePrivateMethod($this->adapter, 'withStripeObjectLock', [
        'pi_timeout',
        2,
        fn (): null => null,
    ]))->toThrow(ClientFence\Exception::class, 'Timed out waiting to process this Stripe payment')
        ->and($logger->calls)->toHaveCount(1)
        ->and($logger->calls[0]['method'])->toBe('warning')
        ->and($logger->calls[0]['params'][0])->toContain('Timed out after')
        ->and($logger->calls[0]['params'][2])->toBe($lockName);
});

test('a payment_intent.succeeded webhook that times out on the lock is dropped when the return path already holds the payment', function (bool $recorded): void {
    $tx = buildTransaction();
    $tx->id = 300;
    $paymentIntent = (object) ['id' => 'pi_slow', 'status' => 'succeeded', 'metadata' => (object) ['invoice_id' => '10', 'client_id' => '3']];
    $event = (object) ['data' => (object) ['object' => $paymentIntent]];
    $existing = buildTransaction();
    $existing->id = 299;
    $existing->status = Model_Transaction::STATUS_PROCESSING;

    $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
    $dbalMock->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(:lock_name, 10)', Mockery::any())->andReturn(0);
    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('findOne')->once()
        ->with('Transaction', Mockery::pattern('/status IN \(:s1, :s2, :s3\)/'), Mockery::on(fn (array $p): bool => $p[':txn_id'] === 'pi_slow' && $p[':gateway_id'] === 1 && $p[':id'] === 300))
        ->andReturn($recorded ? $existing : null);
    $di = container();
    $di['db'] = $dbMock;
    $di['dbal'] = $dbalMock;
    $di['logger'] = new Tests\Helpers\TestLogger();
    $this->adapter->setDi($di);

    $handle = fn (): mixed => invokePrivateMethod($this->adapter, 'handlePaymentIntentSucceededWebhook', [Mockery::mock(), $tx, $event, 1]);
    if ($recorded) {
        // processWebhookEvent() trashes the transaction of a handler that returns false.
        expect($handle())->toBeFalse();
    } else {
        expect($handle)->toThrow(ClientFence\Exception::class, 'Timed out waiting to process this Stripe payment');
    }
})->with(['already recorded' => true, 'not recorded' => false]);

describe('handleSetupIntentSucceededWebhook', function (): void {
    test('does not credit when the Stripe invoice is already claimed', function (): void {
        $tx = buildTransaction();
        $tx->id = 302;
        $tx->gateway_id = 1;

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_claimed',
            'status' => 'succeeded',
            'payment_method' => 'pm_claimed',
            'customer' => 'cus_claimed',
            'metadata' => ['invoice_id' => '26', 'price_id' => 'price_claimed'],
        ]);
        $event = (object) ['data' => (object) ['object' => $setupIntent]];
        $subscription = Stripe\Subscription::constructFrom([
            'id' => 'sub_claimed',
            'latest_invoice' => ['id' => 'in_claimed', 'status' => 'paid', 'amount_paid' => 1000, 'currency' => 'usd'],
        ]);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->subscriptions = Mockery::mock();
        $stripeMock->subscriptions->shouldReceive('create')->once()->andReturn($subscription);
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 26;
        $invoice->client_id = 5;
        $invoice->currency = 'USD';
        $invoice->status = Model_Invoice::STATUS_UNPAID;
        $existingTx = buildTransaction();
        $existingTx->id = 301;
        $existingTx->txn_id = 'in_claimed';
        $existingTx->status = Model_Transaction::STATUS_PROCESSED;

        $di = container();
        $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 26)->andReturn($invoice);
        $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 26])->andReturn($invoice);
        $di['db']->shouldReceive('findOne')
            ->with('Transaction', 'txn_id IN (:txn_id, :setup_intent_id) AND status IN (:s1, :s2)', [
                ':txn_id' => 'in_claimed',
                ':setup_intent_id' => 'seti_claimed',
                ':s1' => Model_Transaction::STATUS_PROCESSING,
                ':s2' => Model_Transaction::STATUS_PROCESSED,
            ])
            ->andReturn($existingTx);
        expectPaymentIntentLock($di['dbal'], 'in_claimed', 1);
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'handleSetupIntentSucceededWebhook', [$apiAdmin, $tx, $event, 1]);
    });

    test('skips processing when setup already handled via redirect flow', function (): void {
        $tx = buildTransaction();
        $tx->id = 300;

        $setupIntent = new stdClass();
        $setupIntent->id = 'seti_existing';
        $setupIntent->object = 'setup_intent';
        $setupIntent->status = 'succeeded';
        $setupIntent->payment_method = 'pm_123';
        $setupIntent->metadata = (object) ['invoice_id' => '20'];

        $event = new stdClass();
        $event->data = (object) ['object' => $setupIntent];

        $existingTx = buildTransaction();
        $existingTx->id = 299;
        $existingTx->status = Model_Transaction::STATUS_PROCESSED;
        $existingTx->invoice_id = 20;

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('findOne')
            ->with('Transaction', 'txn_id = :txn_id AND status IN (:s1, :s2)', Mockery::any())
            ->andReturn($existingTx);

        $di = container();
        $di['db'] = $dbMock;
        $this->adapter->setDi($di);

        invokePrivateMethod($this->adapter, 'handleSetupIntentSucceededWebhook', [
            Mockery::mock(),
            $tx,
            $event,
            1,
        ]);

        expect($tx->invoice_id)->toBe(20);
    });

    test('creates subscription when not already handled', function (): void {
        $tx = buildTransaction();
        $tx->id = 301;

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_new',
            'object' => 'setup_intent',
            'status' => 'succeeded',
            'payment_method' => 'pm_456',
            'metadata' => ['invoice_id' => '25'],
        ]);

        $event = new stdClass();
        $event->data = (object) ['object' => $setupIntent];

        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 25;
        $invoiceModel->currency = 'USD';
        $invoiceModel->buyer_email = 'test@example.com';
        $invoiceModel->buyer_first_name = 'Test';
        $invoiceModel->buyer_last_name = 'User';

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('findOne')
            ->andReturn(null);
        $dbMock->shouldReceive('store')->andReturn($tx->id);
        $dbMock->shouldReceive('getExistingModelById')
            ->with('Invoice', 25)
            ->andReturn($invoiceModel);
        $dbMock->shouldReceive('getCell')->andReturn('1M');
        $dbMock->shouldReceive('getAll')->andReturn([['title' => 'Test Product']]);

        // Mock the Stripe client for customer/subscription creation
        $customer = Stripe\Customer::constructFrom(['id' => 'cus_test']);

        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->andReturn(
            Stripe\SearchResult::constructFrom(['data' => [$customer]])
        );

        $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_new_123']);

        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('create')->with(Mockery::any(), Mockery::any())->andReturn($subscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->customers = $customersMock;
        $stripeMock->subscriptions = $subscriptionsMock;
        $product = Stripe\Product::constructFrom(['id' => 'prod_1']);
        $stripeMock->products = Mockery::mock();
        $stripeMock->products->shouldReceive('search')->andReturn(Stripe\SearchResult::constructFrom(['data' => [$product]]));
        $price = Stripe\Price::constructFrom(['id' => 'price_1']);
        $stripeMock->prices = Mockery::mock();
        $stripeMock->prices->shouldReceive('all')->andReturn(Stripe\Collection::constructFrom(['data' => [$price]]));
        $stripeMock->prices->shouldReceive('create')->andReturn($price);

        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['db'] = $dbMock;
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);

        invokePrivateMethod($this->adapter, 'handleSetupIntentSucceededWebhook', [
            $apiAdmin,
            $tx,
            $event,
            1,
        ]);

        expect($tx->invoice_id)->toBe(25)
            ->and($tx->s_id)->toBe('sub_new_123');
    });
});

describe('processSetupIntent', function (): void {
    test('does not create a subscription when the invoice was paid during checkout', function (bool $webhook): void {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 96;
        $invoice->status = Model_Invoice::STATUS_UNPAID;

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_paid',
            'status' => 'succeeded',
            'payment_method' => 'pm_paid',
            'customer' => 'cus_paid',
            'metadata' => ['invoice_id' => '96', 'gateway_id' => '1', 'price_id' => 'price_paid'],
        ]);
        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->setupIntents = Mockery::mock();
        if (!$webhook) {
            $stripeMock->setupIntents->shouldReceive('retrieve')->once()->with('seti_paid', [])->andReturn($setupIntent);
        }
        $stripeMock->subscriptions = Mockery::mock();
        $stripeMock->subscriptions->shouldNotReceive('create');
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 708;
        $tx->status = Model_Transaction::STATUS_RECEIVED;
        $di = container();
        $di['db']->shouldReceive('findOne')->once()
            ->with('Transaction', 'txn_id = :txn_id AND status IN (:s1, :s2)', Mockery::any())->andReturn(null);
        $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 96)->andReturn($invoice);
        $di['dbal']->shouldReceive('fetchOne')->once()->with('SELECT status FROM invoice WHERE id = ?', [96])->andReturn(Model_Invoice::STATUS_PAID);
        $di['db']->shouldReceive('store')->times($webhook ? 2 : 1)->with($tx)->andReturn(708);
        $this->adapter->setDi($di);
        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds', 'invoice_subscription_create');

        if ($webhook) {
            $result = invokePrivateMethod($this->adapter, 'handleSetupIntentSucceededWebhook', [
                $apiAdmin, $tx, (object) ['data' => (object) ['object' => $setupIntent]], 1,
            ]);
        } else {
            $result = invokePrivateMethod($this->adapter, 'processSetupIntent', [$apiAdmin, $tx, $invoice, ['get' => ['setup_intent' => 'seti_paid']], 1]);
        }

        expect($result)->toBe($webhook ? true : null)
            ->and($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED)
            ->and($tx->error)->toBe('The invoice was already paid; no subscription was started.');
    })->with(['redirect' => false, 'webhook' => true]);

    test('does not create a subscription or credit an already processed setup intent', function (): void {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 95;
        $invoice->currency = 'USD';
        $invoice->status = Model_Invoice::STATUS_PAID;
        $invoice->serie = 'PAID';

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_handled',
            'status' => 'succeeded',
            'payment_method' => 'pm_handled',
            'customer' => 'cus_handled',
            'metadata' => ['invoice_id' => '95', 'gateway_id' => '1', 'price_id' => 'price_handled'],
        ]);
        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->setupIntents = Mockery::mock();
        $stripeMock->setupIntents->shouldReceive('retrieve')->once()->with('seti_handled', [])->andReturn($setupIntent);
        $stripeMock->subscriptions = Mockery::mock();
        $stripeMock->subscriptions->shouldReceive('create')->never()->andReturn(Stripe\Subscription::constructFrom(['id' => 'sub_duplicate']));
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 705;
        $tx->gateway_id = 1;
        $tx->status = Model_Transaction::STATUS_RECEIVED;
        $existingTx = buildTransaction();
        $existingTx->id = 704;
        $existingTx->txn_id = 'seti_handled';
        $existingTx->status = Model_Transaction::STATUS_PROCESSED;

        $di = container();
        $di['db']->shouldReceive('findOne')
            ->with('Transaction', 'txn_id = :txn_id AND status IN (:s1, :s2)', [
                ':txn_id' => 'seti_handled',
                ':s1' => Model_Transaction::STATUS_PROCESSING,
                ':s2' => Model_Transaction::STATUS_PROCESSED,
            ])
            ->andReturn($existingTx);
        $di['db']->shouldReceive('store')->once()->with($tx)->andReturn(705);
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock()->shouldIgnoreMissing();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [$apiAdmin, $tx, $invoice, ['get' => ['setup_intent' => 'seti_handled']], 1]);

        expect($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED);
    });

    test('does not credit its own processed setup intent after a local refund', function (): void {
        $tx = buildTransaction();
        $tx->id = 704;
        $tx->gateway_id = 1;
        $tx->txn_id = 'seti_processed';
        $tx->status = Model_Transaction::STATUS_PROCESSED;

        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 94;
        $invoice->status = Model_Invoice::STATUS_REFUNDED;
        $subscription = Stripe\Subscription::constructFrom([
            'id' => 'sub_processed',
            'latest_invoice' => ['id' => 'in_processed', 'status' => 'paid', 'amount_paid' => 1000, 'currency' => 'usd'],
        ]);

        $di = container();
        $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 94])->andReturn($invoice);
        $di['db']->shouldReceive('findOne')
            ->with('Transaction', 'txn_id IN (:txn_id, :setup_intent_id) AND status IN (:s1, :s2)', [
                ':txn_id' => 'in_processed',
                ':setup_intent_id' => 'seti_processed',
                ':s1' => Model_Transaction::STATUS_PROCESSING,
                ':s2' => Model_Transaction::STATUS_PROCESSED,
            ])
            ->andReturn($tx);
        expectPaymentIntentLock($di['dbal'], 'in_processed', 1);
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processInitialSubscriptionPayment', [$apiAdmin, $tx, $invoice, $subscription]);

        expect($tx->txn_id)->toBe('seti_processed');
    });

    test('does not credit a replayed Stripe invoice after a local refund', function (): void {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 93;
        $invoice->client_id = 5;
        $invoice->currency = 'USD';
        $invoice->status = Model_Invoice::STATUS_REFUNDED;

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_replayed',
            'status' => 'succeeded',
            'payment_method' => 'pm_replayed',
            'customer' => 'cus_replayed',
            'metadata' => ['invoice_id' => '93', 'gateway_id' => '1', 'price_id' => 'price_replayed'],
        ]);
        $subscription = Stripe\Subscription::constructFrom([
            'id' => 'sub_replayed',
            'latest_invoice' => ['id' => 'in_replayed', 'status' => 'paid', 'amount_paid' => 1000, 'currency' => 'usd'],
        ]);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->setupIntents = Mockery::mock();
        $stripeMock->setupIntents->shouldReceive('retrieve')->once()->with('seti_replayed', [])->andReturn($setupIntent);
        $stripeMock->subscriptions = Mockery::mock();
        $stripeMock->subscriptions->shouldReceive('create')->once()->andReturn($subscription);
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 703;
        $tx->gateway_id = 1;
        $existingTx = buildTransaction();
        $existingTx->id = 702;
        $existingTx->txn_id = 'in_replayed';
        $existingTx->status = Model_Transaction::STATUS_PROCESSED;

        $di = container();
        $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 93])->andReturn($invoice);
        $di['db']->shouldReceive('findOne')
            ->with('Transaction', 'txn_id IN (:txn_id, :setup_intent_id) AND status IN (:s1, :s2)', [
                ':txn_id' => 'in_replayed',
                ':setup_intent_id' => 'seti_replayed',
                ':s1' => Model_Transaction::STATUS_PROCESSING,
                ':s2' => Model_Transaction::STATUS_PROCESSED,
            ])
            ->andReturn($existingTx);
        expectPaymentIntentLock($di['dbal'], 'in_replayed', 1);
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $invoice,
            ['get' => ['setup_intent' => 'seti_replayed']],
            1,
        ]);

        expect($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED);
    });

    test('rejects a setup intent whose metadata invoice_id does not match the resolved invoice', function (): void {
        // Regression coverage: unlike the webhook flow (which derives the invoice from the setup
        // intent's own metadata), the redirect flow resolves $invoice and $setupIntent
        // independently, from separate query parameters on the redirect URL (see
        // resolveInvoice()). Without this check, a request naming a victim's invoice_id alongside
        // the requester's own completed setup intent would subscribe/charge the requester but
        // credit and mark paid whatever invoice_id was supplied.
        $victimInvoice = new Model_Invoice();
        $victimInvoice->loadBean(new DummyBean());
        $victimInvoice->id = 90;
        $victimInvoice->client_id = 5;

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_attacker',
            'status' => 'succeeded',
            'payment_method' => 'pm_attacker',
            'customer' => 'cus_attacker',
            'metadata' => ['invoice_id' => '999', 'gateway_id' => '1', 'price_id' => 'price_attacker'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_attacker', [])->andReturn($setupIntent);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->setupIntents = $setupIntentsMock;
        $stripeMock->subscriptions = Mockery::mock(); // no expectations - must not be touched
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 700;
        $this->adapter->setDi(container());

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_create');
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $victimInvoice,
            ['get' => ['setup_intent' => 'seti_attacker']],
            1,
        ]);

        expect($tx->status)->toBe(Model_Transaction::STATUS_ERROR);
    });

    test('rejects a setup intent whose metadata gateway_id does not match the current gateway', function (): void {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 91;
        $invoice->client_id = 5;

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_wrong_gateway',
            'status' => 'succeeded',
            'payment_method' => 'pm_x',
            'customer' => 'cus_x',
            'metadata' => ['invoice_id' => '91', 'gateway_id' => '2', 'price_id' => 'price_x'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_wrong_gateway', [])->andReturn($setupIntent);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->setupIntents = $setupIntentsMock;
        $stripeMock->subscriptions = Mockery::mock();
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 701;
        $this->adapter->setDi(container());

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_create');

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $invoice,
            ['get' => ['setup_intent' => 'seti_wrong_gateway']],
            1,
        ]);

        expect($tx->status)->toBe(Model_Transaction::STATUS_ERROR);
    });

    test('proceeds when the setup intent metadata matches the resolved invoice and gateway', function (): void {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 92;
        $invoice->client_id = 5;
        $invoice->currency = 'USD';

        $setupIntent = Stripe\SetupIntent::constructFrom([
            'id' => 'seti_matching',
            'status' => 'succeeded',
            'payment_method' => 'pm_match',
            'customer' => 'cus_match',
            'metadata' => ['invoice_id' => '92', 'gateway_id' => '1', 'price_id' => 'price_match'],
        ]);

        $setupIntentsMock = Mockery::mock();
        $setupIntentsMock->shouldReceive('retrieve')->once()->with('seti_matching', [])->andReturn($setupIntent);

        $subscription = Stripe\Subscription::constructFrom(['id' => 'sub_match', 'latest_invoice' => null]);
        $subscriptionsMock = Mockery::mock();
        $subscriptionsMock->shouldReceive('create')->once()->andReturn($subscription);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->setupIntents = $setupIntentsMock;
        $stripeMock->subscriptions = $subscriptionsMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $tx = buildTransaction();
        $tx->id = 702;
        $this->adapter->setDi(container());

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldReceive('invoice_subscription_create')->once()->andReturn(1);

        invokePrivateMethod($this->adapter, 'processSetupIntent', [
            $apiAdmin,
            $tx,
            $invoice,
            ['get' => ['setup_intent' => 'seti_matching']],
            1,
        ]);

        expect($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED)
            ->and($tx->s_id)->toBe('sub_match');
    });
});

describe('getOrCreateCustomer', function (): void {
    test('returns the cached customer ID without touching Stripe', function (): void {
        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 50;
        $invoiceModel->client_id = 9;

        $cached = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_cached']);
        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 9, true)->andReturn($cached);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->customers = Mockery::mock(); // no expectations - must not be called
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreateCustomer', [$invoiceModel]);

        expect($result)->toBe('cus_cached');
    });

    test('resolves and caches a new customer on a cache miss', function (): void {
        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 51;
        $invoiceModel->client_id = 10;
        $invoiceModel->buyer_email = 'newcustomer@example.com';
        $invoiceModel->buyer_first_name = 'New';
        $invoiceModel->buyer_last_name = 'Customer';

        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 10, true)->andReturn(null);

        $customer = Stripe\Customer::constructFrom(['id' => 'cus_fresh']);
        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $customersMock->shouldReceive('create')->once()->andReturn($customer);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->customers = $customersMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('persist')->once()->with(Mockery::type(PayGatewayCustomer::class));
        $isolatedEm->shouldReceive('flush')->once();
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreateCustomer', [$invoiceModel]);

        expect($result)->toBe('cus_fresh');
    });

    test('returns the winning row instead of its own resolved ID when a concurrent request caches first', function (): void {
        // Two requests for the same (gateway, client) can both miss the cache read in
        // getOrCreateCustomer() and each resolve their own Stripe customer before either persists.
        // The unique constraint stops both rows from existing; cacheGatewayCustomer() must then
        // re-read and return the winner's ID rather than the one this request resolved, so every
        // caller converges on one customer.
        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 52;
        $invoiceModel->client_id = 11;
        $invoiceModel->buyer_email = 'raced@example.com';
        $invoiceModel->buyer_first_name = 'Raced';
        $invoiceModel->buyer_last_name = 'Customer';

        $customerRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $customerRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 11, true)->andReturn(null);

        $customer = Stripe\Customer::constructFrom(['id' => 'cus_this_request']);
        $customersMock = Mockery::mock();
        $customersMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $customersMock->shouldReceive('create')->once()->andReturn($customer);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->customers = $customersMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $winningRow = createEntity(PayGatewayCustomer::class, ['external_customer_id' => 'cus_other_request_won']);
        $isolatedEmRepo = Mockery::mock(PayGatewayCustomerRepository::class);
        $isolatedEmRepo->shouldReceive('findOneByGatewayAndClient')->once()->with(1, 11, true)->andReturn($winningRow);
        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('flush')->once()->andThrow(uniqueConstraintViolationException());
        $isolatedEm->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($isolatedEmRepo);
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $di = container();
        $di['em']->shouldReceive('getRepository')->with(PayGatewayCustomer::class)->andReturn($customerRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreateCustomer', [$invoiceModel]);

        expect($result)->toBe('cus_other_request_won');
    });
});

describe('getOrCreatePriceId', function (): void {
    test('returns the cached price ID without touching Stripe', function (): void {
        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 60;
        $invoiceModel->currency = 'USD';

        $cacheKey = hash('sha256', implode('|', ['Test Product', 'usd', 0, 'month', 1, '1']));
        $cached = createEntity(PayGatewayProduct::class, ['external_price_id' => 'price_cached']);
        $productRepo = Mockery::mock(PayGatewayProductRepository::class);
        $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn($cached);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->products = Mockery::mock(); // no expectations - must not be called
        $stripeMock->prices = Mockery::mock(); // no expectations - must not be called
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('getAll')->andReturn([['title' => 'Test Product']]);

        $di = container();
        $di['db'] = $dbMock;
        $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoiceModel]);

        expect($result)->toBe('price_cached');
    });

    test('resolves and caches a new product/price on a cache miss', function (): void {
        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 61;
        $invoiceModel->currency = 'USD';

        $cacheKey = hash('sha256', implode('|', ['Test Product', 'usd', 0, 'month', 1, '1']));
        $productRepo = Mockery::mock(PayGatewayProductRepository::class);
        $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn(null);

        $product = Stripe\Product::constructFrom(['id' => 'prod_fresh']);
        $productsMock = Mockery::mock();
        $productsMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $productsMock->shouldReceive('create')->once()->andReturn($product);

        $price = Stripe\Price::constructFrom(['id' => 'price_fresh', 'unit_amount' => null]);
        $pricesMock = Mockery::mock();
        $pricesMock->shouldReceive('all')->once()->andReturn(Stripe\Collection::constructFrom(['data' => []]));
        $pricesMock->shouldReceive('create')->once()->andReturn($price);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->products = $productsMock;
        $stripeMock->prices = $pricesMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('persist')->once()->with(Mockery::type(PayGatewayProduct::class));
        $isolatedEm->shouldReceive('flush')->once();
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('getAll')->andReturn([['title' => 'Test Product']]);

        $di = container();
        $di['db'] = $dbMock;
        $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoiceModel]);

        expect($result)->toBe('price_fresh');
    });

    test('returns the winning row instead of its own resolved ID when a concurrent request caches first', function (): void {
        // Mirrors getOrCreateCustomer's equivalent case: the unique constraint stops two
        // product/price rows existing for the same (gateway, cache key), so the loser here must
        // re-read and return the winner's price ID rather than the one it just resolved.
        $invoiceModel = new Model_Invoice();
        $invoiceModel->loadBean(new DummyBean());
        $invoiceModel->id = 62;
        $invoiceModel->currency = 'USD';

        $cacheKey = hash('sha256', implode('|', ['Test Product', 'usd', 0, 'month', 1, '1']));
        $productRepo = Mockery::mock(PayGatewayProductRepository::class);
        $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn(null);

        $product = Stripe\Product::constructFrom(['id' => 'prod_this_request']);
        $productsMock = Mockery::mock();
        $productsMock->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom(['data' => []]));
        $productsMock->shouldReceive('create')->once()->andReturn($product);

        $price = Stripe\Price::constructFrom(['id' => 'price_this_request', 'unit_amount' => null]);
        $pricesMock = Mockery::mock();
        $pricesMock->shouldReceive('all')->once()->andReturn(Stripe\Collection::constructFrom(['data' => []]));
        $pricesMock->shouldReceive('create')->once()->andReturn($price);

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->products = $productsMock;
        $stripeMock->prices = $pricesMock;
        setPrivateProperty($this->adapter, 'stripe', $stripeMock);

        $winningRow = createEntity(PayGatewayProduct::class, ['external_price_id' => 'price_other_request_won']);
        $isolatedEmRepo = Mockery::mock(PayGatewayProductRepository::class);
        $isolatedEmRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn($winningRow);
        $isolatedEm = noOpEntityManagerMock();
        $isolatedEm->shouldReceive('flush')->once()->andThrow(uniqueConstraintViolationException());
        $isolatedEm->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($isolatedEmRepo);
        setPrivateProperty($this->adapter, 'entityManagerFactory', fn (): object => $isolatedEm);

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('getAll')->andReturn([['title' => 'Test Product']]);

        $di = container();
        $di['db'] = $dbMock;
        $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
        $this->adapter->setDi($di);

        $result = invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoiceModel]);

        expect($result)->toBe('price_other_request_won');
    });
});

test('creates a three-month price instead of reusing a monthly price', function (): void {
    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 63;
    $invoice->currency = 'USD';

    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('getTotalWithTax')->once()->with($invoice)->andReturn(30);
    $subscriptionService = Mockery::mock();
    $subscriptionService->shouldReceive('getSubscriptionPeriod')->once()->with($invoice)->andReturn('3M');

    $dbMock = Mockery::mock('ClientFence\Database');
    $dbMock->shouldReceive('getAll')->once()->andReturn([['title' => 'Test Product']]);
    $cacheKey = hash('sha256', implode('|', ['Test Product', 'usd', 3000, 'month', 3, '1']));
    $productRepo = Mockery::mock(PayGatewayProductRepository::class);
    $productRepo->shouldReceive('findOneByGatewayAndCacheKey')->once()->with(1, $cacheKey)->andReturn(null);

    $stripeMock = Mockery::mock(StripeClient::class);
    $stripeMock->products = Mockery::mock();
    $stripeMock->products->shouldReceive('search')->once()->andReturn(Stripe\SearchResult::constructFrom([
        'data' => [['id' => 'prod_1']],
    ]));
    $stripeMock->prices = Mockery::mock();
    $stripeMock->prices->shouldReceive('all')->once()->with([
        'product' => 'prod_1',
        'recurring' => ['interval' => 'month'],
        'currency' => 'usd',
        'limit' => 100,
    ])->andReturn(Stripe\Collection::constructFrom(['data' => [[
        'id' => 'price_monthly',
        'unit_amount' => 3000,
        'recurring' => ['interval' => 'month', 'interval_count' => 1],
    ]]]));
    $stripeMock->prices->shouldReceive('create')->once()->with([
        'product' => 'prod_1',
        'unit_amount' => 3000,
        'currency' => 'usd',
        'recurring' => ['interval' => 'month', 'interval_count' => 3],
    ])->andReturn(Stripe\Price::constructFrom(['id' => 'price_quarterly']));
    setPrivateProperty($this->adapter, 'stripe', $stripeMock);

    $di = container();
    $di['db'] = $dbMock;
    $di['mod_service'] = $di->protect(fn ($name, $sub = '') => $sub === 'Subscription' ? $subscriptionService : $invoiceService);
    $di['em']->shouldReceive('getRepository')->with(PayGatewayProduct::class)->andReturn($productRepo);
    $this->adapter->setDi($di);

    expect(invokePrivateMethod($this->adapter, 'getOrCreatePriceId', [$invoice]))->toBe('price_quarterly');
});

describe('newIsolatedEntityManager', function (): void {
    test('memoizes the isolated EntityManager while it stays open', function (): void {
        // Resolving a customer and a product/price on the same checkout - the common case for a
        // client's first invoice - must not pay for a fresh EntityManagerFactory::create() twice.
        $callCount = 0;
        $em = noOpEntityManagerMock();
        setPrivateProperty($this->adapter, 'entityManagerFactory', function () use (&$callCount, $em): object {
            ++$callCount;

            return $em;
        });

        $first = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');
        $second = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');

        expect($first)->toBe($em)
            ->and($second)->toBe($em)
            ->and($callCount)->toBe(1);
    });

    test('rebuilds once the memoized EntityManager reports itself closed', function (): void {
        // Mirrors Doctrine's own behavior: a flush() that hits a unique constraint violation
        // leaves the EntityManager closed, regardless of what the caller does (see
        // cacheGatewayCustomer()'s docblock) - so the stale instance must not be reused.
        $closedEm = noOpEntityManagerMock();
        $closedEm->shouldReceive('isOpen')->andReturn(false);

        $freshEm = noOpEntityManagerMock();

        $queue = [$closedEm, $freshEm];
        setPrivateProperty($this->adapter, 'entityManagerFactory', function () use (&$queue): object {
            return array_shift($queue);
        });

        $first = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');
        $second = invokePrivateMethod($this->adapter, 'newIsolatedEntityManager');

        expect($first)->toBe($closedEm)
            ->and($second)->toBe($freshEm);
    });
});

describe('processWebhookEvent signature verification', function (): void {
    test('rejects webhook events missing the Stripe-Signature header', function (): void {
        $tx = buildTransaction();
        $tx->id = 502;

        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_unsigned']);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => [],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);
    })->throws(ClientFence\Exception::class, 'Missing Stripe-Signature header');

    test('rejects webhook events with an invalid signature', function (): void {
        $tx = buildTransaction();
        $tx->id = 503;

        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_bad_sig']);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody, 'whsec_wrong_secret')],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);
    })->throws(ClientFence\Exception::class, 'Invalid Stripe webhook signature');

    test('rejects webhook events when no webhook secret is configured', function (): void {
        $adapter = new Payment_Adapter_Stripe([
            'test_mode' => true,
            'test_api_key' => 'sk_test_dummy',
            'test_pub_key' => 'pk_test_dummy',
        ]);

        $tx = buildTransaction();
        $tx->id = 504;

        $rawBody = json_encode(['type' => 'payment_intent.succeeded', 'id' => 'evt_no_secret']);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);
    })->throws(ClientFence\Exception::class, 'Stripe webhook signing secret is not configured');
});

describe('processWebhookEvent noise filtering', function (): void {
    test('does not delete or credit an already processed webhook transaction', function (): void {
        $tx = buildTransaction();
        $tx->id = 707;
        $tx->txn_id = 'seti_processed_webhook';
        $tx->status = Model_Transaction::STATUS_PROCESSED;

        $rawBody = json_encode([
            'type' => 'setup_intent.succeeded',
            'id' => 'evt_processed_webhook',
            'data' => ['object' => [
                'id' => 'seti_processed_webhook',
                'status' => 'succeeded',
                'metadata' => ['gateway_id' => '1'],
            ]],
        ]);

        $di = container();
        $di['db']->shouldReceive('findOne')->with('Transaction', 'txn_id = :txn_id AND status IN (:s1, :s2)', Mockery::any())->andReturn($tx);
        $di['db']->shouldNotReceive('trash');
        $di['db']->shouldNotReceive('store');
        $this->adapter->setDi($di);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('client_balance_add_funds');

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [$apiAdmin, $tx, [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
        ], 1]);
    });

    test('deletes transaction for unhandled event types', function (): void {
        $tx = buildTransaction();
        $tx->id = 500;

        $event = new stdClass();
        $event->id = 'evt_noise_1';
        $event->type = 'charge.succeeded';
        $event->data = (object) ['object' => new stdClass()];

        $rawBody = json_encode(['type' => 'charge.succeeded', 'id' => 'evt_noise_1']);

        $trashCalled = false;

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('trash')
            ->withArgs(function ($txArg) use (&$trashCalled): bool {
                $trashCalled = true;

                return true;
            });
        $dbMock->shouldReceive('store')->andReturn($tx->id);

        $di = container();
        $di['db'] = $dbMock;
        $this->adapter->setDi($di);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            1,
        ]);

        expect($trashCalled)->toBeTrue();
    });

    test('deletes transaction for subscription lifecycle events', function (): void {
        $tx = buildTransaction();
        $tx->id = 501;

        $rawBody = json_encode([
            'type' => 'customer.subscription.deleted',
            'id' => 'evt_life_1',
            'data' => ['object' => [
                'id' => 'sub_nonexistent',
                'metadata' => ['gateway_id' => '1'],
            ]],
        ]);

        $trashCalled = false;

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('trash')
            ->andReturnUsing(function () use (&$trashCalled): void {
                $trashCalled = true;
            });
        $dbMock->shouldReceive('store')->andReturn($tx->id);

        $apiAdmin = Mockery::mock();
        $apiAdmin->shouldNotReceive('invoice_subscription_get');

        $subscriptionService = Mockery::mock(ClientFence\Mod\Invoice\ServiceSubscription::class);
        $subscriptionService->shouldReceive('findIdBySid')->once()->with('sub_nonexistent')->andReturn(null);

        $di = container();
        $di['db'] = $dbMock;
        $di['mod_service'] = $di->protect(fn () => $subscriptionService);
        $this->adapter->setDi($di);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            $apiAdmin,
            $tx,
            $data,
            1,
        ]);

        // Subscription lifecycle events don't represent payments — their
        // transactions should be deleted to keep the list clean.
        expect($trashCalled)->toBeTrue();
    });
});

describe('Stripe webhook gateway ownership', function (): void {
    test('tags one-time payments and uses the selected gateway callback', function (): void {
        $adapter = new Payment_Adapter_Stripe([
            'test_mode' => true,
            'test_api_key' => 'sk_test_dummy',
            'test_pub_key' => 'pk_test_dummy',
            'test_webhook_secret' => TEST_WEBHOOK_SECRET,
            'gateway_id' => 3,
            'notify_url' => 'https://billing.example/ipn.php?gateway_id=3&invoice_id=15',
        ]);

        $paymentIntentsMock = Mockery::mock();
        $paymentIntentsMock->shouldReceive('create')
            ->once()
            ->withArgs(fn (array $params, array $options): bool => $params['metadata']['gateway_id'] === '3'
                && $params['metadata']['invoice_id'] === '15'
                && $params['currency'] === 'usd'
                && $options['idempotency_key'] === sprintf(
                    'one_time_invoice_15_gateway_3_%s',
                    hash('sha256', json_encode($params, JSON_THROW_ON_ERROR))
                ))
            ->andReturn(Stripe\PaymentIntent::constructFrom([
                'id' => 'pi_gateway_3',
                'client_secret' => 'pi_gateway_3_secret',
            ]));

        $stripeMock = Mockery::mock(StripeClient::class);
        $stripeMock->paymentIntents = $paymentIntentsMock;
        setPrivateProperty($adapter, 'stripe', $stripeMock);

        $invoice = new Model_Invoice();
        $invoice->loadBean(new DummyBean());
        $invoice->id = 15;
        $invoice->client_id = 7;
        $invoice->currency = 'USD';
        $invoice->buyer_email = 'client@example.com';
        $invoice->buyer_first_name = 'Test';
        $invoice->buyer_last_name = 'Client';
        $invoice->hash = 'invoice-hash';
        $invoice->nr = 15;
        $invoice->serie = 'INV';

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('getAll')->once()->andReturn([['title' => 'Hosting']]);

        $invoiceService = Mockery::mock();
        $invoiceService->shouldReceive('getTotalWithTax')->andReturn(15.00);
        $invoiceService->shouldReceive('getBalanceDue')->once()->andReturn(15.00);

        $di = container();
        $di['db'] = $dbMock;
        $di['mod_service'] = $di->protect(fn () => $invoiceService);
        $adapter->setDi($di);

        $form = invokePrivateMethod($adapter, '_generateForm', [$invoice]);

        expect($form)->toContain('https://billing.example/ipn.php?gateway_id=3&invoice_id=15');
    });

    test('ignores an event created by another ClientFence Stripe gateway', function (): void {
        $tx = buildTransaction();
        $tx->id = 550;

        $rawBody = json_encode([
            'type' => 'payment_intent.succeeded',
            'id' => 'evt_wrong_gateway',
            'data' => ['object' => [
                'id' => 'pi_gateway_3',
                'status' => 'succeeded',
                'amount' => 1500,
                'currency' => 'usd',
                'metadata' => [
                    'invoice_id' => '10',
                    'client_id' => '3',
                    'gateway_id' => '3',
                ],
            ]],
        ]);

        $dbMock = Mockery::mock('ClientFence\Database');
        $dbMock->shouldReceive('trash')->once()->with($tx);
        $dbMock->shouldNotReceive('findOne');
        $dbMock->shouldNotReceive('store');

        $di = container();
        $di['db'] = $dbMock;
        $this->adapter->setDi($di);

        $data = [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
            'get' => [],
            'post' => [],
        ];

        invokePrivateMethod($this->adapter, 'processWebhookEvent', [
            Mockery::mock(),
            $tx,
            $data,
            10,
        ]);
    });

    test('reads copied subscription metadata from recurring invoices', function (): void {
        $event = (object) [
            'type' => 'invoice.paid',
            'data' => (object) ['object' => (object) [
                'parent' => (object) [
                    'subscription_details' => (object) [
                        'metadata' => (object) ['gateway_id' => '3'],
                    ],
                ],
            ]],
        ];

        expect(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 3]))->toBeTrue()
            ->and(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 10]))->toBeFalse();
    });

    test('resolves gateway ownership from the invoice for legacy Stripe objects', function (): void {
        $event = (object) [
            'type' => 'payment_intent.succeeded',
            'data' => (object) ['object' => (object) [
                'metadata' => (object) ['invoice_id' => '10'],
            ]],
        ];

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchOne')
            ->twice()
            ->with('SELECT gateway_id FROM invoice WHERE id = :id', ['id' => 10])
            ->andReturn('3');

        $di = container();
        $di['dbal'] = $dbalMock;
        $this->adapter->setDi($di);

        expect(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 3]))->toBeTrue()
            ->and(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 10]))->toBeFalse();
    });

    test('resolves gateway ownership from a legacy local subscription', function (): void {
        $event = (object) [
            'type' => 'customer.subscription.updated',
            'data' => (object) ['object' => (object) [
                'id' => 'sub_legacy',
            ]],
        ];

        $dbalMock = Mockery::mock(Doctrine\DBAL\Connection::class);
        $dbalMock->shouldReceive('fetchOne')
            ->twice()
            ->with('SELECT pay_gateway_id FROM subscription WHERE sid = :sid', ['sid' => 'sub_legacy'])
            ->andReturn('3');

        $di = container();
        $di['dbal'] = $dbalMock;
        $this->adapter->setDi($di);

        expect(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 3]))->toBeTrue()
            ->and(invokePrivateMethod($this->adapter, 'eventBelongsToGateway', [$event, 10]))->toBeFalse();
    });
});

test('credits a distinct payment for an already paid invoice once', function (string $method): void {
    $tx = buildTransaction();
    $tx->id = 600;
    $tx->gateway_id = 1;
    $tx->invoice_id = 42;
    $tx->amount = 50.0;
    $tx->status = Model_Transaction::STATUS_RECEIVED;

    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 42;
    $invoice->client_id = 7;
    $invoice->status = Model_Invoice::STATUS_PAID;
    $client = new Model_Client();
    $client->loadBean(new DummyBean());
    $client->id = 7;
    $charge = (object) ['id' => 'pi_second', 'amount' => 5000, 'currency' => 'usd', 'status' => 'succeeded'];

    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 42])->andReturn($invoice);
    $db->shouldReceive('findOne')->with('Transaction', Mockery::any(), Mockery::any())->andReturnNull();
    $db->shouldReceive('getExistingModelById')->once()->with('Client', 7)->andReturn($client);
    $db->shouldReceive('store')->with($tx)->andReturn(600);

    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->with(600)
        ->times($method === 'applyOneTimePayment' ? 2 : 1)->andReturn(true, false);
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(50.0);
    $invoiceService->shouldReceive('getBalanceDue')->once()->andReturn(50.0);
    $invoiceService->shouldReceive('validatePaymentAmount')->once()->with(50.0, 50.0, $invoice);
    $invoiceService->shouldNotReceive('payInvoiceWithCredits', 'markAsPaid', 'approveInvoice');
    $clientService = Mockery::mock();
    $clientService->shouldReceive('addFunds')->once()->with($client, 50.0, 'Stripe transaction pi_second (invoice already paid)', [
        'amount' => 50.0, 'description' => 'Stripe transaction pi_second (invoice already paid)', 'type' => 'transaction', 'rel_id' => 600,
    ]);
    $di = container();
    $di['db'] = $db;
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => match (true) {
        $service === 'Transaction' => $transactionService,
        $module === 'client' => $clientService,
        default => $invoiceService,
    });
    $this->adapter->setDi($di);

    invokePrivateMethod($this->adapter, $method, [$tx, $invoice, $charge]);
    invokePrivateMethod($this->adapter, $method, [$tx, $invoice, $charge]);

    expect($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED);
})->with(['processPaymentIntentUnderLock', 'applyOneTimePayment']);

test('a transaction retried after paying its invoice reuses its balance credit', function (string $method, string $retryStatus): void {
    $tx = buildTransaction();
    $tx->id = 600;
    $tx->gateway_id = 1;
    $tx->invoice_id = 42;
    $tx->amount = 50.0;
    $tx->status = Model_Transaction::STATUS_RECEIVED;
    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 42;
    $invoice->client_id = 7;
    $invoice->approved = 1;
    $invoice->status = Model_Invoice::STATUS_UNPAID;
    $client = new Model_Client();
    $client->loadBean(new DummyBean());
    $charge = (object) ['id' => 'pi_retry', 'amount' => 5000, 'currency' => 'usd', 'status' => 'succeeded'];

    $balanceDb = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $balanceDb->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, type TEXT, rel_id TEXT, amount REAL)');
    $balanceDb->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, txn_id TEXT, gateway_id INTEGER)');
    $balanceDb->insert('`transaction`', ['id' => 600, 'txn_id' => 'pi_retry', 'gateway_id' => 1]);
    $clientService = Mockery::mock();
    $clientService->shouldReceive('addFunds')->once()->with($client, 50.0, Mockery::any(), Mockery::any())
        ->andReturnUsing(function ($client, $amount, $description, array $data) use ($balanceDb): void {
            $balanceDb->insert('client_balance', ['type' => $data['type'], 'rel_id' => $data['rel_id'], 'amount' => $amount]);
        });
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('getTotalWithTax')->with($invoice)->andReturn(50.0);
    $invoiceService->shouldReceive('getBalanceDue')->twice()->andReturn(50.0);
    $invoiceService->shouldReceive('validatePaymentAmount')->twice()->with(50.0, 50.0, $invoice);
    $invoiceService->shouldReceive('isInvoiceTypeDeposit')->once()->with($invoice)->andReturnFalse();
    $stores = 0;
    $interrupted = false;
    $invoiceService->shouldReceive('payInvoiceWithCredits')->once()->with($invoice)
        ->andReturnUsing(function () use ($invoice, $method, &$stores): void {
            // The return path saves the PaymentIntent ID before paying, for a webhook that times out on the lock.
            expect($stores)->toBe($method === 'processPaymentIntentUnderLock' ? 1 : 0);
            $invoice->status = Model_Invoice::STATUS_PAID;
        });
    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->twice()->with(600)->andReturnTrue();
    $db = Mockery::mock(ClientFence\Database::class);
    $db->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 42])->andReturn($invoice);
    $db->shouldReceive('findOne')->with('Transaction', Mockery::any(), Mockery::any())->andReturnNull();
    $db->shouldReceive('getExistingModelById')->twice()->with('Client', 7)->andReturn($client);
    // The save after paying the invoice is the one interrupted.
    $db->shouldReceive('store')->with($tx)->andReturnUsing(function () use (&$stores, &$interrupted, $invoice): int {
        ++$stores;
        if (!$interrupted && $invoice->status === Model_Invoice::STATUS_PAID) {
            $interrupted = true;

            throw new RuntimeException('Transaction save interrupted');
        }

        return 600;
    });
    $di = container();
    $di['db'] = $db;
    $di['dbal'] = $balanceDb;
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => match (true) {
        $service === 'Transaction' => $transactionService,
        $module === 'client' => $clientService,
        default => $invoiceService,
    });
    $this->adapter->setDi($di);

    expect(fn () => invokePrivateMethod($this->adapter, $method, [$tx, $invoice, $charge]))
        ->toThrow(RuntimeException::class, 'Transaction save interrupted');
    $tx->status = $retryStatus;
    $tx->error = 'Transaction save interrupted';
    invokePrivateMethod($this->adapter, $method, [$tx, $invoice, $charge]);

    expect((int) $balanceDb->fetchOne('SELECT COUNT(*) FROM client_balance'))->toBe(1)
        ->and($invoice->status)->toBe(Model_Invoice::STATUS_PAID)
        ->and($tx->status)->toBe(Model_Transaction::STATUS_PROCESSED);
})->with(['processPaymentIntentUnderLock', 'applyOneTimePayment'])
    ->with([Model_Transaction::STATUS_ERROR, Model_Transaction::STATUS_PROCESSING]);

test('a payment credited by a transaction that failed later is not credited again by a retry of its notice', function (): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, type TEXT, rel_id TEXT, amount REAL)');
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, txn_id TEXT, gateway_id INTEGER)');
    // Transaction 600 credited pi_1 and then failed; 601 is the next notice of pi_1, 602 another payment, 603 has no id yet.
    $db->insert('`transaction`', ['id' => 600, 'txn_id' => 'pi_1', 'gateway_id' => 1]);
    $db->insert('`transaction`', ['id' => 604, 'txn_id' => '', 'gateway_id' => 1]);
    $db->insert('client_balance', ['type' => 'transaction', 'rel_id' => '600', 'amount' => 50]);
    $db->insert('client_balance', ['type' => 'transaction', 'rel_id' => '604', 'amount' => 50]);
    $di = container();
    $di['dbal'] = $db;
    $this->adapter->setDi($di);
    $credited = function (int $id, string $txnId, int $gatewayId = 1): bool {
        $tx = buildTransaction();
        $tx->id = $id;
        $tx->txn_id = $txnId;
        $tx->gateway_id = $gatewayId;

        return invokePrivateMethod($this->adapter, 'credited', [$tx]);
    };

    expect($credited(601, 'pi_1'))->toBeTrue()
        ->and($credited(600, 'pi_1'))->toBeTrue()
        ->and($credited(602, 'pi_2'))->toBeFalse()
        ->and($credited(605, 'pi_1', 2))->toBeFalse()
        ->and($credited(603, ''))->toBeFalse();
});

test('a failed setup transaction whose credit paid the invoice stays failed when processed again', function (bool $webhook): void {
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, txn_id TEXT, gateway_id INTEGER, invoice_id INTEGER, status TEXT, error TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, type TEXT, rel_id INTEGER)');
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    // Transaction 700 credited the first charge in_first and then failed; the invoice.paid of in_first paid the invoice from that credit.
    $db->insert('`transaction`', ['id' => 700, 'txn_id' => 'in_first', 'gateway_id' => 1, 'invoice_id' => 96, 'status' => Model_Transaction::STATUS_ERROR]);
    // The later row that paid the invoice from row 700's credit.
    $db->insert('`transaction`', ['id' => 701, 'txn_id' => 'in_first', 'gateway_id' => 1, 'invoice_id' => 96, 'status' => Model_Transaction::STATUS_PROCESSED]);
    $db->insert('client_balance', ['type' => 'transaction', 'rel_id' => 700]);
    $db->insert('invoice', ['id' => 96, 'status' => Model_Invoice::STATUS_PAID]);
    $invoice = new Model_Invoice();
    $invoice->loadBean(new DummyBean());
    $invoice->id = 96;
    $invoice->status = Model_Invoice::STATUS_PAID;
    $setupIntent = [
        'id' => 'seti_first', 'object' => 'setup_intent', 'status' => 'succeeded', 'customer' => 'cus_first',
        'metadata' => ['invoice_id' => '96', 'gateway_id' => '1', 'price_id' => 'price_first'],
    ];
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->setupIntents = Mockery::mock();
    $stripe->setupIntents->shouldReceive('retrieve')->times($webhook ? 0 : 1)->with('seti_first', [])->andReturn(Stripe\SetupIntent::constructFrom($setupIntent));
    $stripe->subscriptions = Mockery::mock();
    $stripe->subscriptions->shouldNotReceive('create');
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $tx = buildTransaction();
    $tx->id = 700;
    $tx->gateway_id = 1;
    $tx->invoice_id = 96;
    $tx->txn_id = 'in_first';
    $tx->status = Model_Transaction::STATUS_ERROR;
    $di = container();
    $di['dbal'] = $db;
    // The setup webhook row already processed with the setup intent id: the redirect duplicate check must not record T1 again.
    $setupRow = new Model_Transaction();
    $setupRow->loadBean(new Tests\Helpers\DummyBean());
    $setupRow->status = Model_Transaction::STATUS_PROCESSED;
    $di['db']->shouldReceive('findOne')->with('Transaction', 'txn_id = :txn_id AND status IN (:s1, :s2)', Mockery::any())->andReturn($setupRow);
    $di['db']->shouldReceive('getExistingModelById')->with('Invoice', 96)->andReturn($invoice);
    $di['db']->shouldReceive('store')->with($tx)->andReturnUsing(function (Model_Transaction $tx) use ($db): int {
        $db->update('`transaction`', ['txn_id' => $tx->txn_id, 'status' => $tx->status], ['id' => $tx->id]);

        return 700;
    });
    $di['db']->shouldNotReceive('trash');
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldNotReceive('client_balance_add_funds', 'invoice_subscription_create');

    if ($webhook) {
        // Staff click Process: the stored setup_intent.succeeded notice is handled again.
        $rawBody = json_encode(['id' => 'evt_setup', 'type' => 'setup_intent.succeeded', 'data' => ['object' => $setupIntent]]);
        invokePrivateMethod($this->adapter, 'processWebhookEvent', [$api, $tx, [
            'http_raw_post_data' => $rawBody,
            'server' => ['HTTP_STRIPE_SIGNATURE' => signStripeWebhookPayload($rawBody)],
        ], 1]);
    } else {
        invokePrivateMethod($this->adapter, 'processSetupIntent', [$api, $tx, $invoice, ['get' => ['setup_intent' => 'seti_first']], 1]);
    }

    // Not a second payment of the invoice, and it keeps in_first so a later notice of in_first still finds its credit.
    expect($db->fetchAssociative('SELECT txn_id, status, error FROM `transaction` WHERE id = 700'))->toBe([
        'txn_id' => 'in_first',
        'status' => Model_Transaction::STATUS_ERROR,
        'error' => 'Payment recorded again by another transaction; its account credit was added with this one.',
    ]);
})->with(['redirect' => false, 'webhook' => true]);

test('checkout buyer details are encoded as JS string literals', function (): void {
    // HTML entities are never decoded inside <script>, so HTML-escaping would
    // corrupt the data sent to Stripe.
    $encoded = invokePrivateMethod($this->adapter, 'encodeJsString', ["O'Brien & <Sons>"]);

    expect($encoded)->toBe('"O\u0027Brien \u0026 \u003CSons\u003E"')
        ->and(json_decode($encoded))->toBe("O'Brien & <Sons>")
        ->and($encoded)->not->toContain('</script>');
});

test('records a renewal against its renewal invoice when the subscription original is paid', function (bool $paymentShape): void {
    $tx = buildTransaction();
    $tx->id = 101;
    $original = new Model_Invoice();
    $original->loadBean(new DummyBean());
    $original->id = 42;
    $original->status = Model_Invoice::STATUS_PAID;
    $renewal = new Model_Invoice();
    $renewal->loadBean(new DummyBean());
    $renewal->id = 43;
    $invoice = (object) ['id' => 'in_renewal', 'subscription' => 'sub_abc', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1000, 'currency' => 'usd'];
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->subscriptions = Mockery::mock();
    $stripe->subscriptions->shouldReceive('retrieve')->once()->with('sub_abc', [])->andReturn((object) [
        'id' => 'sub_abc', 'metadata' => (object) ['invoice_id' => '42', 'client_id' => '7'],
    ]);
    $payload = $invoice;
    if ($paymentShape) {
        $payload = (object) ['object' => 'invoice_payment', 'invoice' => 'in_renewal'];
        $stripe->invoices = Mockery::mock();
        $stripe->invoices->shouldReceive('retrieve')->once()->with('in_renewal', [])->andReturn($invoice);
    }
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $di = container();
    $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 42])->andReturn($original);
    expectPaymentIntentLock($di['dbal'], 'in_renewal', 1);
    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->once()->with(101)->andReturnTrue();
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')->once()->with('sub_abc', 7)->andReturn($renewal);
    $invoiceService->shouldReceive('isInvoiceTypeDeposit')->with($renewal)->andReturnFalse();
    $invoiceService->shouldReceive('payInvoiceWithCredits')->once()->with($renewal);
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => $service === 'Transaction' ? $transactionService : $invoiceService);
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->once()->with(Mockery::on(fn ($data) => $data['amount'] === 10.0));
    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$api, $tx, (object) ['data' => (object) ['object' => $payload]], 1]))->toBeTrue()
        ->and($tx->invoice_id)->toBe(43);
})->with([false, true]);

// CF-291: the row keeps its claim when stored, and is processed before the Stripe invoice's lock is released, so a second
// event for that invoice (invoice.paid after invoice.payment_succeeded) finds the payment done.
test('a subscription payment is stored as claimed and processed before its Stripe invoice lock is released', function (): void {
    $tx = buildTransaction();
    $tx->id = 101;
    $tx->status = Model_Transaction::STATUS_RECEIVED;
    $original = new Model_Invoice();
    $original->loadBean(new DummyBean());
    $original->id = 42;
    $original->status = Model_Invoice::STATUS_PAID;
    $renewal = new Model_Invoice();
    $renewal->loadBean(new DummyBean());
    $renewal->id = 43;
    $invoice = (object) ['id' => 'in_renewal', 'subscription' => 'sub_abc', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1000, 'currency' => 'usd'];
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->subscriptions = Mockery::mock();
    $stripe->subscriptions->shouldReceive('retrieve')->once()->with('sub_abc', [])->andReturn((object) [
        'id' => 'sub_abc', 'metadata' => (object) ['invoice_id' => '42', 'client_id' => '7'],
    ]);
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $steps = [];
    $di = container();
    $lockName = 'fb:stripe:' . substr(hash('sha256', '1:in_renewal'), 0, 54);
    $di['dbal']->shouldReceive('fetchOne')->once()->with('SELECT GET_LOCK(:lock_name, 10)', ['lock_name' => $lockName])->andReturn(1);
    $di['dbal']->shouldReceive('fetchOne')->once()->with('SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName])->andReturnUsing(function () use (&$steps): int {
        $steps[] = 'lock released';

        return 1;
    });
    $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 42])->andReturn($original);
    $di['db']->shouldReceive('store')->with($tx)->andReturnUsing(function (Model_Transaction $stored) use (&$steps): int {
        $steps[] = $stored->status;

        return 101;
    });
    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->once()->with(101)->andReturnTrue();
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')->once()->with('sub_abc', 7)->andReturn($renewal);
    $invoiceService->shouldReceive('isInvoiceTypeDeposit')->with($renewal)->andReturnFalse();
    $invoiceService->shouldReceive('payInvoiceWithCredits')->once()->with($renewal);
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => $service === 'Transaction' ? $transactionService : $invoiceService);
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->once();

    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$api, $tx, (object) ['data' => (object) ['object' => $invoice]], 1]))->toBeTrue()
        // Received, claimed, linked to its renewal invoice before paying it, then processed.
        ->and($steps)->toBe([Model_Transaction::STATUS_RECEIVED, Model_Transaction::STATUS_PROCESSING, Model_Transaction::STATUS_PROCESSING, Model_Transaction::STATUS_PROCESSED, 'lock released']);
});

// CF-291: a processing claim older than claimForProcessing() allows is a stopped worker's: a fresh delivery of the Stripe
// invoice's payment records it; a recent claim still drops the fresh delivery as a duplicate.
test('a stale processing claim on a Stripe invoice does not block a fresh delivery; a recent one does', function (int $age, bool $recorded): void {
    $payments = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $payments->executeStatement('CREATE TABLE payment (id INTEGER PRIMARY KEY, txn_id TEXT, status TEXT, updated_at TEXT)');
    $payments->insert('payment', ['id' => 100, 'txn_id' => 'in_renewal', 'status' => Model_Transaction::STATUS_PROCESSING, 'updated_at' => date('Y-m-d H:i:s', time() - $age)]);
    $tx = buildTransaction();
    $tx->id = 101;
    $tx->status = Model_Transaction::STATUS_RECEIVED;
    $original = new Model_Invoice();
    $original->loadBean(new DummyBean());
    $original->id = 42;
    $original->status = Model_Invoice::STATUS_PAID;
    $renewal = new Model_Invoice();
    $renewal->loadBean(new DummyBean());
    $renewal->id = 43;
    $invoice = (object) ['id' => 'in_renewal', 'subscription' => 'sub_abc', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1000, 'currency' => 'usd'];
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->subscriptions = Mockery::mock();
    $stripe->subscriptions->shouldReceive('retrieve')->times($recorded ? 1 : 0)->with('sub_abc', [])->andReturn((object) [
        'id' => 'sub_abc', 'metadata' => (object) ['invoice_id' => '42', 'client_id' => '7'],
    ]);
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $di = container();
    $di['db']->shouldReceive('findOne')->with('Transaction', Mockery::any(), Mockery::any())->andReturnUsing(function ($table, string $where, array $bindings) use ($payments): ?Model_Transaction {
        $row = $payments->fetchAssociative('SELECT * FROM payment WHERE ' . $where, array_combine(array_map(static fn (string $key): string => ltrim($key, ':'), array_keys($bindings)), $bindings));

        return $row === false ? null : buildTransaction();
    });
    $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 42])->andReturn($original);
    expectPaymentIntentLock($di['dbal'], 'in_renewal', 1);
    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->times($recorded ? 1 : 0)->with(101)->andReturnTrue();
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')->times($recorded ? 1 : 0)->with('sub_abc', 7)->andReturn($renewal);
    $invoiceService->shouldReceive('isInvoiceTypeDeposit')->with($renewal)->andReturnFalse();
    $invoiceService->shouldReceive('payInvoiceWithCredits')->times($recorded ? 1 : 0)->with($renewal);
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => $service === 'Transaction' ? $transactionService : $invoiceService);
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->times($recorded ? 1 : 0);

    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$api, $tx, (object) ['data' => (object) ['object' => $invoice]], 1]))->toBe($recorded);
})->with([
    'a stopped worker\'s claim' => [600, true],
    'a claim in progress' => [60, false],
]);

// CF-291: a run that stopped after paying the renewal invoice (its row linked to it, its claim now stale) is finished by the
// next delivery: no second credit, no second renewal invoice, and the payment is processed.
test('a recovered stale claim whose renewal invoice is already paid makes no second invoice and stores processed', function (): void {
    $dbal = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $dbal->getNativeConnection()->sqliteCreateFunction('GET_LOCK', fn (): int => 1, 2);
    $dbal->getNativeConnection()->sqliteCreateFunction('RELEASE_LOCK', fn (): int => 1, 1);
    $dbal->executeStatement('CREATE TABLE "transaction" (id INTEGER PRIMARY KEY, txn_id TEXT, gateway_id INTEGER, invoice_id INTEGER, status TEXT, updated_at TEXT)');
    $dbal->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, status TEXT)');
    $dbal->executeStatement('CREATE TABLE client_balance (id INTEGER PRIMARY KEY, type TEXT, rel_id TEXT, amount REAL)');
    $dbal->insert('invoice', ['id' => 42, 'status' => Model_Invoice::STATUS_PAID]);
    $dbal->insert('invoice', ['id' => 43, 'status' => Model_Invoice::STATUS_PAID]);
    // Row 100 credited the payment and paid renewal invoice 43, then its worker stopped ten minutes ago.
    $dbal->insert('"transaction"', ['id' => 100, 'txn_id' => 'in_renewal', 'gateway_id' => 1, 'invoice_id' => 43, 'status' => Model_Transaction::STATUS_PROCESSING, 'updated_at' => date('Y-m-d H:i:s', time() - 600)]);
    $dbal->insert('client_balance', ['type' => 'transaction', 'rel_id' => '100', 'amount' => 10]);
    $tx = buildTransaction();
    $tx->id = 101;
    $tx->gateway_id = 1;
    $tx->status = Model_Transaction::STATUS_RECEIVED;
    $original = new Model_Invoice();
    $original->loadBean(new DummyBean());
    $original->id = 42;
    $original->status = Model_Invoice::STATUS_PAID;
    $invoice = (object) ['id' => 'in_renewal', 'subscription' => 'sub_abc', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1000, 'currency' => 'usd'];
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->subscriptions = Mockery::mock();
    $stripe->subscriptions->shouldReceive('retrieve')->once()->with('sub_abc', [])->andReturn((object) [
        'id' => 'sub_abc', 'metadata' => (object) ['invoice_id' => '42', 'client_id' => '7'],
    ]);
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $di = container();
    $di['dbal'] = $dbal;
    $di['db']->shouldReceive('findOne')->with('Transaction', Mockery::any(), Mockery::any())->andReturnUsing(function ($table, string $where, array $bindings) use ($dbal): ?Model_Transaction {
        $row = $dbal->fetchAssociative('SELECT * FROM "transaction" WHERE ' . $where, array_combine(array_map(static fn (string $key): string => ltrim($key, ':'), array_keys($bindings)), $bindings));

        return $row === false ? null : buildTransaction();
    });
    $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 42])->andReturn($original);
    $di['db']->shouldReceive('store')->with($tx)->andReturnUsing(function (Model_Transaction $stored) use ($dbal): int {
        $dbal->executeStatement('INSERT OR REPLACE INTO "transaction" (id, txn_id, gateway_id, invoice_id, status, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$stored->id, $stored->txn_id, $stored->gateway_id, $stored->invoice_id, $stored->status, $stored->updated_at]);

        return 101;
    });
    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->once()->with(101)->andReturnTrue();
    $invoiceService = Mockery::mock();
    $invoiceService->shouldNotReceive('generateRenewalInvoiceForSubscriptionPayment');
    $invoiceService->shouldNotReceive('payInvoiceWithCredits');
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => $service === 'Transaction' ? $transactionService : $invoiceService);
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldNotReceive('client_balance_add_funds');
    $api->shouldNotReceive('invoice_batch_pay_with_credits');

    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$api, $tx, (object) ['data' => (object) ['object' => $invoice]], 1]))->toBeTrue()
        ->and($tx->invoice_id)->toBe(43)
        ->and($dbal->fetchAssociative('SELECT invoice_id, status FROM "transaction" WHERE id = 101'))->toBe(['invoice_id' => 43, 'status' => Model_Transaction::STATUS_PROCESSED])
        ->and((int) $dbal->fetchOne('SELECT COUNT(*) FROM invoice'))->toBe(2);
});

test('a renewal payment for an order whose site cannot serve now stays as account credit: no invoice is made or paid', function (): void {
    $tx = buildTransaction();
    $tx->id = 101;
    $original = new Model_Invoice();
    $original->loadBean(new DummyBean());
    $original->id = 42;
    $original->status = Model_Invoice::STATUS_PAID;
    $invoice = (object) ['id' => 'in_renewal', 'subscription' => 'sub_abc', 'billing_reason' => 'subscription_cycle', 'amount_paid' => 1000, 'currency' => 'usd'];
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->subscriptions = Mockery::mock();
    $stripe->subscriptions->shouldReceive('retrieve')->once()->with('sub_abc', [])->andReturn((object) [
        'id' => 'sub_abc', 'metadata' => (object) ['invoice_id' => '42', 'client_id' => '7'],
    ]);
    setPrivateProperty($this->adapter, 'stripe', $stripe);
    $di = container();
    $di['logger'] = new Tests\Helpers\TestLogger();
    $di['db']->shouldReceive('findOne')->with('Invoice', 'id = :id', [':id' => 42])->andReturn($original);
    expectPaymentIntentLock($di['dbal'], 'in_renewal', 1);
    $transactionService = Mockery::mock();
    $transactionService->shouldReceive('claimForProcessing')->once()->with(101)->andReturnTrue();
    $invoiceService = Mockery::mock();
    $invoiceService->shouldReceive('generateRenewalInvoiceForSubscriptionPayment')->once()->with('sub_abc', 7)->andThrow(new ClientFence\SiteUnavailableException('Order #5 is not renewed while its site cannot serve'));
    $invoiceService->shouldNotReceive('payInvoiceWithCredits');
    $di['mod_service'] = $di->protect(fn ($module, $service = null) => $service === 'Transaction' ? $transactionService : $invoiceService);
    $this->adapter->setDi($di);
    $api = Mockery::mock();
    $api->shouldReceive('client_balance_add_funds')->once()->with(Mockery::on(fn ($data) => $data['amount'] === 10.0));
    // The payment stays on the paid first invoice; the other unpaid invoices stay unpaid until that order renews.
    $api->shouldNotReceive('invoice_batch_pay_with_credits');

    expect(invokePrivateMethod($this->adapter, 'handleInvoicePaymentSucceeded', [$api, $tx, (object) ['data' => (object) ['object' => $invoice]], 1]))->toBeTrue()
        ->and($tx->invoice_id)->toBe(42)
        ->and(array_column($di['logger']->calls, 'method'))->toContain('warning');
});

describe('saved cards', function (): void {
    beforeEach(function (): void {
        $this->cards = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->cards->executeStatement('CREATE TABLE pay_gateway_customer (id INTEGER PRIMARY KEY, pay_gateway_id INTEGER, client_id INTEGER, test_mode INTEGER, external_customer_id TEXT, saved_cards INTEGER DEFAULT 0, default_payment_method TEXT, default_card TEXT, auto_pay_at TEXT)');
        $this->cards->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 9, 'test_mode' => 1, 'external_customer_id' => 'cus_9', 'saved_cards' => 1]);
        $this->cards->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, currency TEXT)');
        $this->cards->insert('client', ['id' => 9, 'currency' => 'EUR']);
        $invoiceService = Mockery::mock();
        $invoiceService->allows('getBalanceDue')->andReturn(25.50);
        $di = container();
        $di['dbal'] = $this->cards;
        $di['mod_service'] = $di->protect(fn (): object => $invoiceService);
        $this->adapter->setDi($di);
        $this->stripe = Mockery::mock(StripeClient::class);
        $this->stripe->paymentMethods = Mockery::mock();
        $this->stripe->paymentMethods->allows('retrieve')->andReturnUsing(fn (string $id): object => (object) ['id' => $id, 'type' => 'card', 'customer' => $id === 'pm_unattached' ? null : 'cus_9', 'card' => (object) ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 3, 'exp_year' => 2030]]);
        setPrivateProperty($this->adapter, 'stripe', $this->stripe);
        $this->invoice = new Model_Invoice();
        $this->invoice->loadBean(new DummyBean());
        $this->invoice->id = 70;
        $this->invoice->client_id = 9;
        $this->invoice->currency = 'USD';
        $this->invoice->buyer_email = 'client@example.com';
    });

    test('an imported Stripe card must belong to the supplied customer', function (): void {
        $this->stripe->customers = Mockery::mock();
        $this->stripe->customers->allows('retrieve')->with('cus_9', [])->andReturn((object) ['id' => 'cus_9']);
        expect($this->adapter->importedCard('cus_9', 'pm_1'))->toMatchArray(['payment_method' => 'pm_1', 'card' => 'Visa •••• 4242 (03/2030)'])
            ->and(fn () => $this->adapter->importedCard('cus_9', 'pm_unattached'))->toThrow(ClientFence\InformationException::class);
    });

    test('a Stripe customer without an explicit token uses its default or newest card', function (bool $hasDefault): void {
        $this->stripe->customers = Mockery::mock();
        $this->stripe->customers->allows('retrieve')->with('cus_9', [])->andReturn((object) [
            'id' => 'cus_9', 'invoice_settings' => (object) ['default_payment_method' => $hasDefault ? 'pm_default' : null],
        ]);
        if (!$hasDefault) {
            $this->stripe->customers->allows('allPaymentMethods')->with('cus_9', ['type' => 'card', 'limit' => 1])->andReturn((object) ['data' => [(object) ['id' => 'pm_newest']]]);
        }
        expect($this->adapter->importedCard('cus_9', '')['payment_method'])->toBe($hasDefault ? 'pm_default' : 'pm_newest');
    })->with([true, false]);

    test('checking for existing Stripe methods includes disabled bank debit types', function (): void {
        $this->stripe->customers = Mockery::mock();
        $this->stripe->customers->allows('allPaymentMethods')->with('cus_9', ['limit' => 1])
            ->andReturn((object) ['data' => [(object) ['type' => 'sepa_debit']]]);
        expect($this->adapter->hasSavedMethod(9))->toBeTrue();
    });

    test('a card is kept only when the client chose to save it, and stays the default until changed', function (): void {
        $paid = ['status' => 'succeeded', 'customer' => 'cus_9', 'payment_method' => 'pm_1'];
        invokePrivateMethod($this->adapter, 'rememberPaidCard', [(object) $paid, 9]);
        expect($this->adapter->savedCard(9))->toBeNull();

        // Saved on the card only (GitHub #7): another way to pay is not attached to the customer, so not kept.
        $cardOnly = ['payment_method_options' => (object) ['card' => (object) ['setup_future_usage' => 'off_session']]];
        invokePrivateMethod($this->adapter, 'rememberPaidCard', [(object) (['payment_method' => 'pm_unattached'] + $cardOnly + $paid), 9]);
        expect($this->adapter->savedCard(9))->toBeNull();

        invokePrivateMethod($this->adapter, 'rememberPaidCard', [(object) ($cardOnly + $paid), 9]);
        invokePrivateMethod($this->adapter, 'rememberPaidCard', [(object) (['payment_method' => 'pm_2', 'setup_future_usage' => 'off_session'] + $paid), 9]);
        expect($this->adapter->savedCard(9))->toMatchArray(['payment_method' => 'pm_1', 'card' => 'Visa •••• 4242 (03/2030)'])
            ->and($this->adapter->savedCard(9)['auto_pay_at'])->not->toBe('');

        $this->adapter->cardDefault(9, 'pm_2');
        expect($this->adapter->savedCard(9)['payment_method'])->toBe('pm_2');

        // A customer only cached for a subscription (it may have been found by email) holds no saved cards.
        $this->cards->update('pay_gateway_customer', ['saved_cards' => 0], ['client_id' => 9]);
        expect($this->adapter->savedCard(9))->toBeNull()
            ->and($this->adapter->cards(9))->toBe([])
            ->and(fn () => $this->adapter->cardDefault(9, 'pm_2'))->toThrow(ClientFence\InformationException::class, 'Payment method not found.');
    });

    test('the payment form lists every saved card of the client (GitHub #6) and saves the card unless unticked; staff tick it themselves (GitHub #7)', function (?array $admin, ?string $usage, string $box, ?string $autoCard = null): void {
        if ($autoCard !== null) {
            $this->cards->update('pay_gateway_customer', ['default_payment_method' => 'pm_1', 'default_card' => $autoCard], ['client_id' => 9]);
        }
        $this->adapter->getDi()['session']->shouldReceive('get')->with('client_id')->andReturn(9);
        $this->adapter->getDi()['session']->shouldReceive('get')->with('admin')->andReturn($admin);
        $this->stripe->customerSessions = Mockery::mock();
        $this->stripe->customerSessions->shouldReceive('create')->once()
            ->withArgs(fn (array $params): bool => $params['customer'] === 'cus_9'
                && $params['components']['payment_element']['features']['payment_method_allow_redisplay_filters'] === ['always', 'limited', 'unspecified']
                && $params['components']['payment_element']['features']['payment_method_save'] === 'disabled')
            ->andReturn((object) ['client_secret' => 'cuss_secret']);
        $this->stripe->paymentIntents = Mockery::mock();
        $this->stripe->paymentIntents->shouldReceive('create')->once()
            ->withArgs(fn (array $params): bool => $params['customer'] === 'cus_9' && !isset($params['setup_future_usage'])
                && ($params['payment_method_options']['card']['setup_future_usage'] ?? null) === $usage)
            ->andReturn((object) ['id' => 'pi_70', 'client_secret' => 'pi_secret']);

        expect(invokePrivateMethod($this->adapter, '_generateForm', [$this->invoice]))->toContain('cuss_secret')->toContain($box)->toContain("intent: 'pi_70'");
    })->with([
        'the client' => [null, 'off_session', 'id="cf-save-card" checked>'],
        'staff signed in as the client' => [['id' => 1], null, 'id="cf-save-card">'],
        'no automatic card: this card will pay (GitHub #11)' => [null, 'off_session', 'This card will pay this account&#039;s invoices automatically.'],
        'an automatic card: the client may replace it (GitHub #11)' => [null, 'off_session', '<div class="form-check" id="cf-card-default-box"><input class="form-check-input" type="checkbox" id="cf-card-default"><label class="form-check-label" for="cf-card-default">Use this card for automatic payments instead of Visa •••• 4242 (03/2030)</label>', 'Visa •••• 4242 (03/2030)'],
    ]);

    test('a card paid with "Use this card for automatic payments" replaces the automatic card; without it the automatic card stays (GitHub #11)', function (): void {
        $this->cards->update('pay_gateway_customer', ['default_payment_method' => 'pm_1', 'default_card' => 'Visa'], ['client_id' => 9]);
        $paid = ['status' => 'succeeded', 'customer' => 'cus_9', 'payment_method_options' => (object) ['card' => (object) ['setup_future_usage' => 'off_session']]];
        invokePrivateMethod($this->adapter, 'rememberPaidCard', [(object) (['payment_method' => 'pm_2', 'metadata' => (object) ['make_default' => '']] + $paid), 9]);
        expect($this->adapter->savedCard(9)['payment_method'])->toBe('pm_1');

        $this->cards->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, txn_id TEXT, status TEXT)');
        invokePrivateMethod($this->adapter, 'rememberPaidCard', [(object) (['id' => 'pi_3', 'payment_method' => 'pm_3', 'metadata' => (object) ['make_default' => '1']] + $paid), 9]);
        expect($this->adapter->savedCard(9)['payment_method'])->toBe('pm_3');

        // The client chose pm_1 again; a replay of the recorded pi_3 (webhook retry, old return link) leaves it.
        $this->cards->update('pay_gateway_customer', ['default_payment_method' => 'pm_1', 'default_card' => 'Visa'], ['client_id' => 9]);
        $this->cards->executeStatement("INSERT INTO `transaction` (txn_id, status) VALUES ('pi_3', 'processed')");
        invokePrivateMethod($this->adapter, 'rememberPaidCard', [(object) (['id' => 'pi_3', 'payment_method' => 'pm_3', 'metadata' => (object) ['make_default' => '1']] + $paid), 9]);
        expect($this->adapter->savedCard(9)['payment_method'])->toBe('pm_1');
    });

    test('the Save this card choice is set on the client\'s own unconfirmed payment only (GitHub #7)', function (array $intent, ?string $usage, string $makeDefault = ''): void {
        $this->stripe->paymentIntents = Mockery::mock();
        $this->stripe->paymentIntents->shouldReceive('retrieve')->once()->with('pi_70', [])
            ->andReturn((object) ($intent + ['metadata' => ['invoice_id' => '70', 'gateway_id' => '1'], 'customer' => 'cus_9', 'status' => 'requires_payment_method']));
        $usage === null
            ? $this->stripe->paymentIntents->shouldNotReceive('update')
            : $this->stripe->paymentIntents->shouldReceive('update')->once()->with('pi_70', ['payment_method_options' => ['card' => ['setup_future_usage' => $usage]], 'metadata' => ['make_default' => $makeDefault]]);

        $choice = fn () => $this->adapter->cardSaveChoice(9, 70, 'pi_70', $usage !== '', $makeDefault === '1');
        $usage === null ? expect($choice)->toThrow(ClientFence\InformationException::class, 'This payment cannot be changed.') : $choice();
    })->with([
        'save' => [[], 'off_session'],
        'save as the automatic card (GitHub #11)' => [[], 'off_session', '1'],
        'do not save' => [[], ''],
        'back from a bank page' => [['status' => 'requires_action'], ''],
        'another invoice' => [['metadata' => ['invoice_id' => '71', 'gateway_id' => '1']], null],
        'another customer' => [['customer' => 'cus_8'], null],
        'already confirmed' => [['status' => 'succeeded'], null],
    ]);

    test('the saved card is charged off session for the balance; a card that needs the client fails', function (string $status, ?string $error): void {
        $this->cards->update('pay_gateway_customer', ['default_payment_method' => 'pm_1', 'default_card' => 'Visa'], ['client_id' => 9]);
        $this->stripe->paymentIntents = Mockery::mock();
        $this->stripe->paymentIntents->shouldReceive('create')->once()
            ->withArgs(fn (array $params, array $options): bool => $params['amount'] === 2550 && $params['customer'] === 'cus_9' && $params['payment_method'] === 'pm_1'
                && $params['off_session'] === true && $params['confirm'] === true && $params['metadata']['invoice_id'] === '70' && $params['metadata']['auto_pay'] === '1'
                && $params['automatic_payment_methods'] === ['enabled' => true, 'allow_redirects' => 'never']
                && str_starts_with($options['idempotency_key'], 'saved_card_invoice_70_attempt_2_'))
            ->andReturn((object) ['id' => 'pi_70', 'status' => $status]);

        $charge = fn (): string => $this->adapter->chargeSavedCard($this->invoice, 'attempt_2');
        $error === null ? expect($charge())->toBe('pi_70') : expect($charge)->toThrow(ClientFence\InformationException::class, $error);
    })->with([
        'charged' => ['succeeded', null],
        'a bank debit started' => ['processing', null],
        'needs the client' => ['requires_action', 'The card needs the client to confirm the payment.'],
    ]);

    test('bank accounts are listed with their bank details', function (object $method, string $label): void {
        expect(invokePrivateMethod($this->adapter, 'cardLabel', [$method]))->toBe($label);
    })->with([
        'BECS' => [(object) ['type' => 'au_becs_debit', 'au_becs_debit' => (object) ['last4' => '3456', 'bsb_number' => '000000']], 'BECS Direct Debit •••• 3456 (000-000)'],
        'SEPA' => [(object) ['type' => 'sepa_debit', 'sepa_debit' => (object) ['last4' => '3000', 'country' => 'DE']], 'SEPA Direct Debit •••• 3000 (DE)'],
        'Bacs' => [(object) ['type' => 'bacs_debit', 'bacs_debit' => (object) ['last4' => '2345', 'sort_code' => '108800']], 'Bacs Direct Debit •••• 2345 (10-88-00)'],
    ]);

    test('with Saved bank accounts on, a client can save the bank debit of their currency besides cards', function (string $setting, string $currency, array $types): void {
        setPrivateProperty($this->adapter, 'config', ['test_mode' => true, 'test_pub_key' => 'pk_test_dummy', 'gateway_id' => 1, 'bank_debits' => $setting]);
        $this->cards->update('client', ['currency' => $currency], ['id' => 9]);

        expect(invokePrivateMethod($this->adapter, 'methodTypes', [9]))->toBe($types)
            ->and($this->adapter->bankDebit(9))->toBe(count($types) > 1);
    })->with([
        'off' => ['0', 'EUR', ['card']],
        'AUD' => ['1', 'AUD', ['card', 'au_becs_debit']],
        'EUR' => ['1', 'EUR', ['card', 'sepa_debit']],
        'GBP' => ['1', 'GBP', ['card', 'bacs_debit']],
        'USD has none' => ['1', 'USD', ['card']],
    ]);

    test('a bank account saved before Saved bank accounts was turned off stays listed, so the client can remove it', function (): void {
        $this->cards->update('pay_gateway_customer', ['default_payment_method' => 'pm_sepa', 'default_card' => 'SEPA'], ['client_id' => 9]);
        $this->stripe->customers = Mockery::mock();
        $this->stripe->customers->shouldReceive('allPaymentMethods')->once()->with('cus_9', ['type' => 'card', 'limit' => 20])
            ->andReturn((object) ['data' => [(object) ['id' => 'pm_card', 'type' => 'card', 'card' => (object) ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 3, 'exp_year' => 2030]]]]);
        $this->stripe->paymentMethods = Mockery::mock();
        $this->stripe->paymentMethods->shouldReceive('retrieve')->once()->with('pm_sepa', [])
            ->andReturn((object) ['id' => 'pm_sepa', 'type' => 'sepa_debit', 'customer' => 'cus_9', 'sepa_debit' => (object) ['last4' => '3000', 'country' => 'DE']]);

        expect($this->adapter->cards(9))->toBe([
            ['id' => 'pm_card', 'card' => 'Visa •••• 4242 (03/2030)', 'default' => false],
            ['id' => 'pm_sepa', 'card' => 'SEPA Direct Debit •••• 3000 (DE)', 'default' => true],
        ]);
    });

    test('a bank debit not turned on in Stripe falls back to cards only', function (): void {
        setPrivateProperty($this->adapter, 'config', ['test_mode' => true, 'test_pub_key' => 'pk_test_dummy', 'gateway_id' => 1, 'bank_debits' => '1']);
        $this->adapter->getDi()['logger'] = new class {
            public function __call(string $name, array $arguments): mixed
            {
                return $this;
            }
        };
        $this->stripe->setupIntents = Mockery::mock();
        $this->stripe->setupIntents->shouldReceive('create')->once()->with(Mockery::on(fn (array $p): bool => $p['payment_method_types'] === ['card', 'sepa_debit']))
            ->andThrow(new Stripe\Exception\InvalidRequestException('The payment method type "sepa_debit" is invalid.'));
        $this->stripe->setupIntents->shouldReceive('create')->once()->with(Mockery::on(fn (array $p): bool => $p['payment_method_types'] === ['card'] && $p['customer'] === 'cus_9'))
            ->andReturn((object) ['client_secret' => 'seti_secret']);

        expect($this->adapter->cardSetup(9))->toBe(['client_secret' => 'seti_secret', 'pub_key' => 'pk_test_dummy']);
    });
});
