<?php

declare(strict_types=1);

/**
 * ClientFence: saved cards (Invoice/SavedCards.php): the days of the tries, which invoices the cron
 * charges, and what a failed try does. In-memory SQLite and a fake Stripe adapter.
 */

use ClientFence\InformationException;
use ClientFence\Mod\Invoice\SavedCards;

function savedCardsWorld(): object
{
    $world = new stdClass();
    $world->charged = [];
    $world->recorded = [];
    $world->emails = [];
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, approved INTEGER, due_at TEXT, gateway_id INTEGER, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE invoice_item (id INTEGER PRIMARY KEY, invoice_id INTEGER, type TEXT, rel_id INTEGER, task TEXT, unit TEXT, price REAL, quantity REAL)');
    $db->executeStatement('CREATE TABLE subscription (id INTEGER PRIMARY KEY, client_id INTEGER, pay_gateway_id INTEGER, sid TEXT, rel_type TEXT, rel_id INTEGER, status TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE pay_gateway (id INTEGER PRIMARY KEY, gateway TEXT, enabled INTEGER)');
    $db->insert('pay_gateway', ['id' => 1, 'gateway' => 'Stripe', 'enabled' => 1]);
    $db->executeStatement('CREATE TABLE pay_gateway_customer (id INTEGER PRIMARY KEY, pay_gateway_id INTEGER, client_id INTEGER, test_mode INTEGER, external_customer_id TEXT, saved_cards INTEGER DEFAULT 0, default_payment_method TEXT, default_card TEXT, auto_pay_at TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE invoice_card_charge (invoice_id INTEGER PRIMARY KEY, attempts INTEGER NOT NULL DEFAULT 0, last_attempt_at TEXT, last_error TEXT)');
    $db->executeStatement('CREATE TABLE `transaction` (id INTEGER PRIMARY KEY, invoice_id INTEGER, status TEXT, txn_status TEXT, amount TEXT, currency TEXT, created_at TEXT)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, auto_charge INTEGER NOT NULL DEFAULT 1)');
    foreach ([7, 8, 11, 12] as $client) {
        $db->insert('client', ['id' => $client]);
    }
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'cus_7', 'saved_cards' => 1, 'default_payment_method' => 'pm_7', 'default_card' => 'Visa •••• 4242 (12/2030)']);
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 8, 'test_mode' => 0, 'external_customer_id' => 'cus_8', 'saved_cards' => 1]);
    // A subscription customer found by email: its card is not used.
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'client_id' => 11, 'test_mode' => 0, 'external_customer_id' => 'cus_11', 'default_payment_method' => 'pm_11']);
    $world->db = $db;

    $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
    $adapter->allows('gatewayId')->andReturn(1);
    $adapter->allows('testMode')->andReturn(false);
    $adapter->allows('savedCard')->andReturn(['payment_method' => 'pm_7', 'card' => 'Visa •••• 4242 (12/2030)'])->byDefault();
    $adapter->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice, string $attempt) use ($world): string {
        $world->charged[] = [(int) $invoice->id, $attempt];

        return (int) $invoice->id === 7 ? throw new InformationException('The card was declined: insufficient funds') : 'pi_' . $invoice->id;
    })->byDefault();
    $di = Tests\Helpers\container();
    $di['dbal'] = $db;
    $di['logger'] = new class {
        public function __call(string $name, array $arguments): mixed
        {
            return $this;
        }
    };
    $gateway = new Model_PayGateway();
    $gateway->loadBean(new Tests\Helpers\DummyBean());
    $redbean = Mockery::mock();
    // Gateway lookups read the pay_gateway table; any other lookup keeps the one dummy model it always had.
    $redbean->allows('find')->andReturnUsing(fn (string $type, string $where, array $values = []): array => $type !== 'PayGateway' ? [] : array_map(
        fn (array $row): Model_PayGateway => Tests\Helpers\model(Model_PayGateway::class, $row),
        $db->fetchAllAssociative('SELECT * FROM pay_gateway WHERE ' . $where, $values),
    ));
    $redbean->allows('findOne')->andReturnUsing(fn (string $type, string $where, array $values): ?Model_PayGateway => $type !== 'PayGateway' ? $gateway : ($redbean->find($type, $where, $values)[0] ?? null))->byDefault();
    $redbean->allows('load')->with('PayGateway', Mockery::any())->andReturnUsing(fn (string $type, int $id): ?Model_PayGateway => $redbean->findOne($type, 'id = ?', [$id]));
    $redbean->allows('load')->andReturnUsing(function (string $type, int $id) use ($db): Model_Invoice {
        $invoice = new Model_Invoice();
        $invoice->loadBean(new Tests\Helpers\DummyBean());
        foreach ($db->fetchAssociative('SELECT * FROM invoice WHERE id = ?', [$id]) as $key => $value) {
            $invoice->{$key} = $value;
        }

        return $invoice;
    })->byDefault();
    $di['db'] = $redbean;
    $payGateway = Mockery::mock();
    // A new adapter per lookup, as ServicePayGateway::getPaymentAdapter() builds one.
    $payGateway->allows('getPaymentAdapter')->andReturnUsing(fn (): object => clone $adapter)->byDefault();
    $transactions = Mockery::mock();
    $transactions->allows('createAndProcess')->andReturnUsing(function (array $data) use ($world, $db): int {
        $world->recorded[] = $data;
        if (!str_starts_with((string) current($data['get']), 'pending')) {
            $db->update('invoice', ['status' => 'paid'], ['id' => $data['invoice_id']]);
        }

        return 1;
    });
    $invoices = Mockery::mock();
    $invoices->allows('toApiArray')->andReturn([]);
    // The gateway fee (GatewayFees::apply()): the gateways here have none.
    $invoices->allows('isInvoiceTypeDeposit')->andReturn(false);
    $invoices->allows('withBillingRecipient')->andReturnUsing(fn (array $email): array => $email);
    $email = Mockery::mock();
    $email->allows('sendTemplate')->andReturnUsing(function (array $data) use ($world): bool {
        $world->emails[] = $data;

        return true;
    });
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn([]);
    $di['mod_service'] = $di->protect(fn (string $mod, string $sub = '') => match (strtolower($mod) . $sub) {
        'invoicePayGateway' => $payGateway,
        'invoiceTransaction' => $transactions,
        'invoice' => $invoices,
        'email' => $email,
        'extension' => $extension,
    });
    $world->di = $di;

    return $world;
}

test('a saved method is tried on the due date less the days before, then every set number of days', function (): void {
    $default = ['days_before' => 0, 'every' => 7, 'retries' => 2];
    expect(SavedCards::tryDate('2026-11-10 00:00:00', 0, $default))->toBe('2026-11-10')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 1, $default))->toBe('2026-11-17')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 2, $default))->toBe('2026-11-24')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 0, ['days_before' => 3] + $default))->toBe('2026-11-07')
        ->and(SavedCards::tryDate('2026-11-10 00:00:00', 2, ['every' => 3] + $default))->toBe('2026-11-16');
});

test('the retry settings default to two retries a week apart, and the old on/off switch still counts', function (?array $config, array $settings): void {
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn($config ?? []);
    $di = Tests\Helpers\container();
    $di['mod_service'] = $di->protect(fn () => $extension);

    expect(SavedCards::settings($di))->toBe($settings);
})->with([
    'nothing set' => [null, ['days_before' => 0, 'every' => 7, 'retries' => 2]],
    'retries switched off before the count' => [['card_retries' => '0'], ['days_before' => 0, 'every' => 7, 'retries' => 0]],
    'the new fields' => [['card_days_before' => '2', 'card_retry_every' => '3', 'card_retry_count' => '4', 'card_retries' => '0'], ['days_before' => 2, 'every' => 3, 'retries' => 4]],
    'out of range' => [['card_retry_every' => '0', 'card_retry_count' => '9'], ['days_before' => 0, 'every' => 1, 'retries' => 5]],
]);

test('the retry settings refuse values out of range', function (array $data, string $error): void {
    $di = Tests\Helpers\container();
    expect(fn () => SavedCards::saveSettings($di, $data))->toThrow(InformationException::class, $error);
})->with([
    [['card_days_before' => 0, 'card_retry_every' => 0, 'card_retry_count' => 2], 'Days between retries'],
    [['card_days_before' => 0, 'card_retry_every' => 7, 'card_retry_count' => 6], 'Retries must be'],
]);

test('the cron charges due invoices without a payment method or with Stripe, never a subscription\'s, and retries a declined card', function (): void {
    $world = savedCardsWorld();
    $day = fn (int $days): string => date('Y-m-d 00:00:00', strtotime("{$days} days"));
    $invoice = fn (int $id, int $client, string $due, ?int $gateway = null, string $status = 'unpaid') => $world->db->insert('invoice', ['id' => $id, 'client_id' => $client, 'status' => $status, 'approved' => 1, 'due_at' => $due, 'gateway_id' => $gateway]);
    $invoice(1, 7, $day(0));          // due today, no payment method: charged
    $invoice(2, 7, $day(0), 2);       // the client chose another payment method
    $invoice(3, 8, $day(0));          // a Stripe customer without a saved card
    $invoice(4, 7, $day(1));          // not due yet
    $invoice(5, 7, $day(0), 1);       // paid by a Stripe subscription (its order's first invoice started it)
    $world->db->insert('invoice_item', ['invoice_id' => 5, 'type' => 'order', 'rel_id' => 50]);
    $world->db->insert('invoice_item', ['invoice_id' => 90, 'type' => 'order', 'rel_id' => 50]);
    $world->db->insert('subscription', ['rel_type' => 'invoice', 'rel_id' => 90, 'status' => 'active']);
    $invoice(6, 7, $day(-3));         // tried once; the next try is 7 days after the due date
    $world->db->insert('invoice_card_charge', ['invoice_id' => 6, 'attempts' => 1]);
    $invoice(7, 7, $day(-8));         // tried once 8 days ago: tried again, and declined
    $world->db->insert('invoice_card_charge', ['invoice_id' => 7, 'attempts' => 1]);
    $invoice(8, 7, $day(-20));        // long overdue, tried today: the next try waits 7 days, not one cron run
    $world->db->insert('invoice_card_charge', ['invoice_id' => 8, 'attempts' => 1, 'last_attempt_at' => date('Y-m-d H:i:s')]);
    $invoice(9, 7, $day(-20), null, 'paid');
    $invoice(11, 11, $day(0));

    SavedCards::runDue($world->di);

    expect($world->charged)->toBe([[1, 'attempt_1'], [7, 'attempt_2']])
        ->and($world->recorded)->toHaveCount(1)
        ->and($world->recorded[0])->toMatchArray(['invoice_id' => 1, 'gateway_id' => 1, 'get' => ['payment_intent' => 'pi_1', 'invoice_id' => 1]])
        // 99 on the paid invoice: once a payment is taken it is never tried again.
        ->and($world->db->fetchAllKeyValue('SELECT invoice_id, attempts FROM invoice_card_charge ORDER BY invoice_id'))->toBe([1 => 99, 6 => 1, 7 => 2, 8 => 1])
        ->and($world->emails)->toHaveCount(1)
        ->and($world->emails[0])->toMatchArray(['code' => 'mod_invoice_card_failed', 'to_client' => 7, 'card' => 'Visa •••• 4242 (12/2030)', 'retry_at' => substr($day(7), 0, 10)]);

    // A second cron run the same day tries nothing again.
    SavedCards::runDue($world->di);
    expect($world->charged)->toHaveCount(2);
});

test('with Disable CC Processing the cron charges nothing and keeps the PayPal subscriptions, staff can still charge', function (): void {
    $world = savedCardsWorld();
    savedCardsPaypal($world);
    $world->db->update('client', ['auto_charge' => 0], ['id' => 7]);
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00')]);
    $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'paypal-customer', 'saved_cards' => 1, 'default_payment_method' => 'vault-token', 'default_card' => 'PayPal buyer@example.com']);
    $world->db->insert('subscription', ['id' => 1, 'client_id' => 7, 'pay_gateway_id' => 2, 'sid' => 'I-KEPT', 'status' => 'active']);
    $subscriptions = Mockery::mock();
    $subscriptions->expects('cancel')->never();
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoiceSubscription' ? $subscriptions : $services($mod, $sub));

    SavedCards::runDue($world->di);
    expect($world->charged)->toBe([]);

    SavedCards::charge($world->di, $world->di['db']->load('Invoice', 1), SavedCards::stripe($world->di), true);
    expect($world->charged)->toHaveCount(1);
});

test('a staff charge does not count as a try and emails nobody', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 7, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $invoice = $world->di['db']->load('Invoice', 7);

    $result = SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true);

    expect($result)->toBe(['paid' => false, 'error' => 'The card was declined: insufficient funds'])
        ->and($world->charged[0][1])->toStartWith('staff_')
        ->and($world->db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 7'))->toBeFalse()
        ->and($world->emails)->toBe([]);
});

test('cron leaves an invoice on a second gateway copy unpaid when no site offers that copy for saved methods', function (): void {
    $world = savedCardsWorld();
    $di = $world->di;
    $db = $world->db;
    $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Stripe', 'enabled' => 1]);
    $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_second']);
    $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d'), 'gateway_id' => 2]);
    $second = Mockery::mock(Payment_Adapter_Stripe::class);
    $second->allows(['gatewayId' => 2, 'testMode' => false, 'savedCard' => ['card' => 'Second card'], 'chargeSavedCard' => 'pi_second']);
    $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')
        ->with(Mockery::on(fn (Model_PayGateway $gateway): bool => (int) $gateway->id === 2))->andReturn($second);

    SavedCards::runDue($di);

    expect($db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 10'))->toBeFalse();
});

describe('saved methods on sites with separate gateways', function (): void {
    beforeEach(function (): void {
        $this->world = savedCardsWorld();
        $di = $this->world->di;
        $this->world->db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
        $shop = new class {
            public function siteByKey(string $key): ClientFence\Site
            {
                return new ClientFence\Site("https://{$key}.example.test/", "{$key}.example.test", $key);
            }

            public function siteNames(): array
            {
                return ['b' => 'Brand'];
            }

            public function visibility(string $resource, ClientFence\Site $site): array
            {
                return $site->key === null ? [1, 2] : [2];
            }
        };
        $module = Mockery::mock(ClientFence\Module::class);
        $module->allows(['hasManifest' => true, 'getManifest' => ['sites' => true], 'cannotRun' => null]);
        $di['mod'] = $di->protect(fn () => $module);
        $services = $di['mod_service'];
        $services('extension')->allows('getCoreAndActiveModules')->andReturn(['shop']);
        $di['mod_service'] = $di->protect(fn (string $name, string $sub = '') => $name === 'shop' ? $shop : $services($name, $sub));
        $di['site'] = ClientFence\Site::byKey($di, 'shop/b');
    });

    test('a site uses its own gateway copy for its saved card and a due invoice without a gateway', function (string $invoiceSite, ?int $invoiceGateway, array $charged): void {
        $world = $this->world;
        $di = $world->di;
        $db = $world->db;
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Stripe', 'enabled' => 1]);
        $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'saved_cards' => 1, 'default_payment_method' => 'pm_second', 'default_card' => 'Second card']);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d'), 'site' => $invoiceSite, 'gateway_id' => $invoiceGateway]);

        $second = Mockery::mock(Payment_Adapter_Stripe::class);
        $second->allows(['gatewayId' => 2, 'testMode' => false]);
        $second->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($di, 2, false, $clientId));
        $second->expects('chargeSavedCard')->times(count($charged))->andReturn('pi_10');
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')
            ->with(Mockery::on(fn (Model_PayGateway $gateway): bool => (int) $gateway->id === 2))->andReturn($second);
        $site = $di['site'];
        unset($di['site']);
        $di['request'] = Symfony\Component\HttpFoundation\Request::create(SYSTEM_URL . 'api/admin/invoice/card_get');

        expect(SavedCards::stripe($di, $site)?->gatewayId())->toBe(2)
            ->and(SavedCards::method($di, 7, $site)['card'])->toBe('Second card');

        SavedCards::runDue($di);

        expect(array_column($world->recorded, 'gateway_id'))->toBe($charged);
    })->with([
        'the brand\'s invoice without a gateway' => ['shop/b', null, [2]],
        // The main site saves cards on gateway 1 only: its Payment methods page would not show the card on 2.
        'a main-site invoice on the copy the brand uses' => ['', 2, []],
    ]);

    test('a client on the brand pays a main-site invoice with the main-site account', function (): void {
        $di = $this->world->di;
        $db = $this->world->db;
        $db->update('pay_gateway', ['gateway' => 'PayPalEmail'], ['id' => 1]);
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'gateway_id' => 1, 'site' => '']);
        $di['db']->allows('findOne')->with('Invoice', Mockery::any(), ['main-invoice', 7, 'unpaid'])->andReturn($di['db']->load('Invoice', 10));
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway): Payment_Adapter_PayPalEmail {
            $adapter = Mockery::mock(Payment_Adapter_PayPalEmail::class);
            $adapter->allows(['gatewayId' => (int) $gateway->id, 'canVault' => true, 'savedCard' => ['card' => 'Saved account'], 'chargeSavedCard' => 'capture-10']);

            return $adapter;
        });
        $api = new ClientFence\Mod\Invoice\Api\Client();
        $api->setDi($di);
        $api->setIdentity(Tests\Helpers\client(['id' => 7]));

        expect($api->paypal_pay(['hash' => 'main-invoice'])['paid'])->toBeTrue()
            ->and(array_column($this->world->recorded, 'gateway_id'))->toBe([1]);
    });

    test('checkout from the brand starts and captures a main-site invoice on the main gateway', function (): void {
        $di = $this->world->di;
        $db = $this->world->db;
        $db->update('pay_gateway', ['gateway' => 'PayPalEmail'], ['id' => 1]);
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
        $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
        $db->insert('invoice', ['id' => 10, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'gateway_id' => 1, 'site' => '']);
        $invoice = $di['db']->load('Invoice', 10);
        $invoice->hash = 'maininvoice';
        $di['db']->allows('findOne')->with('Invoice', Mockery::any(), ['maininvoice', 7, 'unpaid'])->andReturn($invoice);
        $di['db']->allows('getExistingModelById')->with('Invoice', 10, 'Invoice not found')->andReturn($invoice);
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturnUsing(function (Model_PayGateway $gateway): Payment_Adapter_PayPalEmail {
            $adapter = Mockery::mock(Payment_Adapter_PayPalEmail::class);
            $adapter->allows(['gatewayId' => (int) $gateway->id, 'canVault' => true,
                'vaultOrder' => ['id' => 'order-10', 'url' => 'https://payments.example.test/' . $gateway->id], 'vaultCapture' => 'capture-' . $gateway->id]);

            return $adapter;
        });
        $di['request'] = Symfony\Component\HttpFoundation\Request::create($di['site']->url, cookies: [session_name() => 'owner']);
        $di['is_client_logged'] = true;
        $di['session']->allows('get')->with('client_id')->andReturn(7);
        $di['cache'] = new Symfony\Component\Cache\Adapter\ArrayAdapter();
        $di['url'] = new ClientFence\Url();
        $di['url']->setDi($di);
        $controller = new ClientFence\Mod\Invoice\Controller\Client();
        $controller->setDi($di);
        $app = new ClientFence\App();
        $app->setDi($di);

        $start = $controller->get_invoice_paypal_save($app, $invoice->hash);
        expect($start->headers->get('Location'))->toBe('https://payments.example.test/1');
        $di['cookie_queue']->applyToResponse($start);
        $cookie = $start->headers->getCookies()[0];
        $di['request']->cookies->set($cookie->getName(), $cookie->getValue());
        $di['request']->query->set('token', 'order-10');
        $controller->get_invoice_paypal_paid($app);

        expect($this->world->recorded[0])->toMatchArray(['gateway_id' => 1, 'get' => ['paypal_capture' => 'capture-1', 'invoice_id' => 10]]);
    });

    test('finding cards on the brand links a shared email only to the client on that site', function (bool $linkedOnMain, array $saved): void {
        $di = $this->world->di;
        $db = $this->world->db;
        $db->insert('pay_gateway', ['id' => 2, 'gateway' => 'Stripe', 'enabled' => 1]);
        $db->executeStatement('ALTER TABLE client ADD COLUMN email TEXT');
        foreach ([19 => null, 20 => 'shop/b'] as $clientId => $site) {
            $db->insert('client', ['id' => $clientId, 'site' => $site, 'email' => 'shared@example.test']);
            $db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'test_mode' => 1, 'client_id' => $clientId, 'external_customer_id' => 'old_' . $clientId]);
        }
        if ($linkedOnMain) {
            $db->insert('pay_gateway_customer', ['pay_gateway_id' => 1, 'test_mode' => 1, 'client_id' => 19, 'external_customer_id' => 'cus_brand']);
        }
        $brand = new Payment_Adapter_Stripe(['gateway_id' => 2, 'test_mode' => true, 'test_api_key' => 'sk_test_dummy', 'test_pub_key' => 'pk_test_dummy']);
        $brand->setDi($di);
        $di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')
            ->with(Mockery::on(fn (Model_PayGateway $gateway): bool => (int) $gateway->id === 2))->andReturn($brand);
        $remote = Mockery::mock(Stripe\StripeClient::class);
        $remote->customers = Mockery::mock();
        $remote->customers->allows('search')->with(['query' => "email:'shared@example.test'", 'limit' => 1])->andReturn((object) ['data' => [(object) ['id' => 'cus_brand']]]);
        $remote->customers->allows('retrieve')->with('cus_brand', [])->andReturn((object) ['invoice_settings' => (object) ['default_payment_method' => 'pm_brand']]);
        $remote->paymentMethods = Mockery::mock();
        $remote->paymentMethods->allows('retrieve')->with('pm_brand', [])->andReturn((object) ['id' => 'pm_brand', 'customer' => 'cus_brand', 'type' => 'card']);
        Tests\Helpers\accessPrivate($brand, 'stripe', $remote);

        $page = $brand->findCards(12, 1);
        expect($page)->toBe(['checked' => 1, 'found' => 0, 'next' => 19]);
        $brand->findCards($page['next'], 1);
        expect($db->fetchAllKeyValue('SELECT client_id, default_payment_method FROM pay_gateway_customer WHERE pay_gateway_id = 2 AND saved_cards = 1'))->toBe($saved);
    })->with([
        'a customer no client here uses' => [false, [20 => 'pm_brand']],
        // A copy that kept the main account's keys: the customer is the main-site client's.
        'a customer the main-site client uses on another gateway' => [true, []],
    ]);
});

test('a saved method charged by cron or staff is on the invoice\'s site; the client\'s own Pay now stays where the client is', function (): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
    $db->update('client', ['site' => 'shop/a'], ['id' => 7]);
    $db->insert('invoice', ['id' => 20, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    $db->insert('invoice', ['id' => 21, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    $db->insert('invoice', ['id' => 22, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    $di = $world->di;
    // The module "shop" serves sites A and B.
    $sites = new class {
        public function siteByKey(string $key): ?ClientFence\Site
        {
            return new ClientFence\Site("https://{$key}.example.test/", "{$key}.example.test", $key);
        }
    };
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn([]);
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $mod, string $sub = ''): object => match (strtolower($mod)) {
        'extension' => $extension,
        'shop' => $sites,
        default => $services($mod, $sub),
    });
    $modules = $di['mod'];
    $shop = Mockery::mock(ClientFence\Module::class);
    $shop->allows('hasManifest')->andReturn(true);
    $shop->allows('getManifest')->andReturn(['sites' => true]);
    $shop->allows('cannotRun')->andReturn(null);
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'shop' ? $shop : $modules($name));
    $charged = [];
    $stripe = Mockery::mock(Payment_Adapter_Stripe::class);
    $stripe->allows('gatewayId')->andReturn(1);
    $stripe->allows('savedCard')->andReturn(['card' => 'Visa •••• 4242 (12/2030)']);
    $stripe->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice) use ($di, &$charged): string {
        $charged[] = ClientFence\Site::current($di)->url;

        return 'pi_' . $invoice->id;
    });

    // Cron (the primary site); then, in a request on A, staff charging and the client's own Pay now.
    SavedCards::charge($di, $di['db']->load('Invoice', 20), $stripe, false);
    $di['site'] = new ClientFence\Site('https://a.example.test/', 'a.example.test', 'shop/a');
    SavedCards::charge($di, $di['db']->load('Invoice', 21), $stripe, true);
    SavedCards::charge($di, $di['db']->load('Invoice', 22), $stripe, true, true);

    expect($charged)->toBe(['https://b.example.test/', 'https://b.example.test/', 'https://a.example.test/'])
        ->and(ClientFence\Site::current($di)->key)->toBe('shop/a');
});

test('a lapsed or retired brand\'s invoice is left untried by cron and staff: no attempt counted, not held, nothing charged', function (): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
    $db->insert('invoice', ['id' => 20, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/c']);
    $di = $world->di;
    // The module "shop" is switched on but no longer serves site C.
    $sites = new class {
        public function siteByKey(string $key): ?ClientFence\Site
        {
            return null;
        }
    };
    $extension = Mockery::mock();
    $extension->allows('getConfig')->andReturn([]);
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $services = $di['mod_service'];
    $di['mod_service'] = $di->protect(fn (string $mod, string $sub = ''): object => match (strtolower($mod)) {
        'extension' => $extension,
        'shop' => $sites,
        default => $services($mod, $sub),
    });
    $modules = $di['mod'];
    $shop = Mockery::mock(ClientFence\Module::class);
    $shop->allows('hasManifest')->andReturn(true);
    $shop->allows('getManifest')->andReturn(['sites' => true]);
    $shop->allows('cannotRun')->andReturn(null);
    $di['mod'] = $di->protect(fn (string $name): object => $name === 'shop' ? $shop : $modules($name));
    $stripe = Mockery::mock(Payment_Adapter_Stripe::class);
    $stripe->allows('gatewayId')->andReturn(1);
    $stripe->shouldNotReceive('chargeSavedCard');

    expect(SavedCards::charge($di, $di['db']->load('Invoice', 20), $stripe, false)['paid'])->toBeFalse()
        ->and(SavedCards::charge($di, $di['db']->load('Invoice', 20), $stripe, true)['paid'])->toBeFalse()
        ->and($db->fetchAllAssociative('SELECT * FROM invoice_card_charge'))->toBe([]);
});

test('a draft invoice is never charged, by staff either', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 7, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 0, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $invoice = $world->di['db']->load('Invoice', 7);

    expect(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true))->toBe(['paid' => false, 'error' => 'This invoice is a draft. Approve it before charging it.'])
        ->and($world->charged)->toBe([]);
});

test('a cron try skips an invoice set to another payment method after the cron read it, staff can still charge it', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $invoice = $world->di['db']->load('Invoice', 1);
    // The client sends a transfer receipt while the cron is on its way to this invoice.
    $world->db->executeStatement('UPDATE invoice SET gateway_id = 2 WHERE id = 1');

    expect(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), false))->toBe(['paid' => false, 'error' => null])
        ->and($world->charged)->toBe([])
        ->and($world->db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 1'))->toBeFalse()
        ->and(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true)['paid'])->toBeTrue()
        ->and($world->charged)->toHaveCount(1);
});

test('the method a client saved or chose last pays: a saved PayPal account over an older card', function (): void {
    $world = savedCardsWorld();
    $world->db->update('pay_gateway_customer', ['auto_pay_at' => '2026-11-01 10:00:00'], ['client_id' => 7]);
    $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'paypal-customer', 'saved_cards' => 1, 'default_payment_method' => 'vault-token', 'default_card' => 'PayPal buyer@example.com', 'auto_pay_at' => '2026-11-05 10:00:00']);
    $paypal = savedCardsPaypal($world);
    $stripe = SavedCards::stripe($world->di);
    // No payment method on the invoice: the client's newest saved method pays.
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);

    expect(SavedCards::method($world->di, 7))->toMatchArray(['payment_method' => 'vault-token', 'card' => 'PayPal buyer@example.com', 'adapter' => $paypal]);

    SavedCards::runDue($world->di);

    expect($world->charged)->toBe([['paypal', 1, 'attempt_1']])
        ->and($world->recorded[0])->toMatchArray(['gateway_id' => 2, 'get' => ['paypal_capture' => 'capture-1', 'invoice_id' => 1]]);

    // Choosing the card again makes it pay.
    SavedCards::choose($world->di, 1, false, 7);
    expect(SavedCards::method($world->di, 7)['adapter'])->toBe($stripe);
});

test('an invoice with a payment method is charged only with the client\'s saved method on that gateway, as WHMCS', function (): void {
    $world = savedCardsWorld();
    // Client 7 saved a card and, later, a PayPal account; client 8 only a PayPal account (its Stripe customer has no card).
    $world->db->update('pay_gateway_customer', ['auto_pay_at' => '2026-11-01 10:00:00'], ['client_id' => 7]);
    foreach ([7, 8] as $client) {
        $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => $client, 'test_mode' => 0, 'external_customer_id' => 'paypal-' . $client, 'saved_cards' => 1, 'default_payment_method' => 'vault-' . $client, 'default_card' => 'PayPal', 'auto_pay_at' => '2026-11-05 10:00:00']);
    }
    $paypal = savedCardsPaypal($world);
    // Both invoices have Stripe as their payment method (the service's).
    foreach ([1 => 7, 2 => 8] as $id => $client) {
        $world->db->insert('invoice', ['id' => $id, 'client_id' => $client, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => 1]);
    }

    SavedCards::runDue($world->di);

    // The card pays #1 over the newer PayPal account; #2 is left for the client to pay.
    expect($world->charged)->toBe([[1, 'attempt_1']])
        ->and($world->recorded[0])->toMatchArray(['invoice_id' => 1, 'gateway_id' => 1])
        // Checked again under the charge's lock: a cron try never takes #2 with PayPal.
        ->and(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 2), $paypal, false))->toBe(['paid' => false, 'error' => null])
        ->and($world->charged)->toHaveCount(1);
});

test('a payment taken but not completed, or maybe taken without an answer, is never charged again automatically', function (bool $byStaff, Closure $charge): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 12, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $stripe = SavedCards::stripe($world->di);
    $stripe->allows('chargeSavedCard')->andReturnUsing($charge);

    expect(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 12), $stripe, $byStaff))->toMatchArray(['paid' => false])
        ->and((int) $world->db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = 12'))->toBe(99)
        ->and($world->emails)->toBe([]);

    // Days later the cron leaves it alone.
    $world->db->update('invoice_card_charge', ['last_attempt_at' => '2000-01-01 00:00:00'], ['invoice_id' => 12]);
    $world->charged = [];
    SavedCards::runDue($world->di);
    expect($world->charged)->toBe([]);
})->with([
    'held by the payment service, cron try' => [false, fn (): string => 'pending-12'],
    'held by the payment service, staff try' => [true, fn (): string => 'pending-12'],
    'no answer, cron try' => [false, fn (): string => throw new RuntimeException('Operation timed out')],
]);

test('a bank debit still clearing is neither charged again nor tried by the cron; a debit that starts says so', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $world->db->insert('invoice', ['id' => 2, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $world->db->insert('`transaction`', ['invoice_id' => 1, 'status' => 'received', 'txn_status' => 'processing', 'amount' => '25.50', 'currency' => 'EUR', 'created_at' => date('Y-m-d H:i:s')]);
    // One Stripe never answered for stops counting after 21 days.
    $world->db->insert('`transaction`', ['invoice_id' => 2, 'status' => 'received', 'txn_status' => 'processing', 'amount' => '25.50', 'currency' => 'EUR', 'created_at' => date('Y-m-d H:i:s', strtotime('-22 days'))]);

    SavedCards::runDue($world->di);
    expect($world->charged)->toBe([[2, 'attempt_1']])
        ->and(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 1), SavedCards::stripe($world->di), true))
        ->toBe(['paid' => false, 'error' => 'A payment for this invoice is still clearing.']);

    $world->db->insert('invoice', ['id' => 3, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    $stripe = SavedCards::stripe($world->di);
    $stripe->allows('chargeSavedCard')->andReturnUsing(function () use ($world): string {
        // Recording the processing PaymentIntent leaves a received, processing transaction.
        $world->db->insert('`transaction`', ['invoice_id' => 3, 'status' => 'received', 'txn_status' => 'processing', 'amount' => '25.50', 'currency' => 'EUR', 'created_at' => date('Y-m-d H:i:s')]);

        return 'pending-3';
    });
    expect(SavedCards::charge($world->di, $world->di['db']->load('Invoice', 3), $stripe, false))
        ->toBe(['paid' => false, 'error' => 'The bank debit has started. The invoice is marked paid when it clears.'])
        ->and($world->emails)->toBe([]);
});

test('a failed bank debit emails the client without a retry date', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);

    SavedCards::emailDebitFailure($world->di, $world->di['db']->load('Invoice', 1), 'SEPA Direct Debit •••• 3000 (DE)', 'Stripe payment failed: insufficient funds');

    expect($world->emails)->toHaveCount(1)
        ->and($world->emails[0])->toMatchArray(['code' => 'mod_invoice_card_failed', 'to_client' => 7, 'card' => 'SEPA Direct Debit •••• 3000 (DE)', 'retry_at' => '']);
});

test('a cron try or the client\'s Pay now leaves an invoice held after runDue read it, staff can still charge it', function (): void {
    $world = savedCardsWorld();
    $world->db->insert('invoice', ['id' => 1, 'client_id' => 7, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'gateway_id' => null]);
    // A staff charge PayPal holds while the cron is on its way to this invoice.
    SavedCards::hold($world->di, 1, 'Payment held-1 is not completed yet.');
    $invoice = $world->di['db']->load('Invoice', 1);

    expect(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), false))->toBe(['paid' => false, 'error' => null])
        ->and(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true, true))->toBe(['paid' => false, 'error' => 'A payment for this invoice is still clearing.'])
        ->and($world->charged)->toBe([])
        ->and(SavedCards::charge($world->di, $invoice, SavedCards::stripe($world->di), true)['paid'])->toBeTrue();
});

/** Adds an enabled PayPal gateway (2) with saved accounts on to the world: its adapter mock. */
function savedCardsPaypal(object $world): Mockery\MockInterface
{
    $paypal = Mockery::mock(Payment_Adapter_PayPalEmail::class);
    $paypal->allows('canVault')->andReturnTrue();
    $paypal->allows('gatewayId')->andReturn(2);
    $paypal->allows('testMode')->andReturnFalse();
    $paypal->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($world->di, 2, false, $clientId));
    $paypal->allows('chargeSavedCard')->andReturnUsing(function (Model_Invoice $invoice, string $attempt) use ($world): string {
        $world->charged[] = ['paypal', (int) $invoice->id, $attempt];

        return 'capture-' . $invoice->id;
    });
    $stripe = SavedCards::stripe($world->di);
    $stripe->allows('savedCard')->andReturnUsing(fn (int $clientId): ?array => SavedCards::saved($world->di, 1, false, $clientId));
    $world->db->insert('pay_gateway', ['id' => 2, 'gateway' => 'PayPalEmail', 'enabled' => 1]);
    $payGateway = Mockery::mock();
    $payGateway->allows('getPaymentAdapter')->andReturnUsing(fn (Model_PayGateway $gateway): object => (int) $gateway->id === 2 ? $paypal : $stripe);
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoicePayGateway' ? $payGateway : $services($mod, $sub));

    return $paypal;
}

test('a client who saved their PayPal account has their PayPal subscriptions cancelled, a refused one once a day', function (): void {
    $world = savedCardsWorld();
    savedCardsPaypal($world);
    $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 7, 'test_mode' => 0, 'external_customer_id' => 'paypal-customer', 'saved_cards' => 1, 'default_payment_method' => 'vault-token', 'default_card' => 'PayPal buyer@example.com']);
    $world->db->insert('subscription', ['id' => 1, 'client_id' => 7, 'pay_gateway_id' => 2, 'sid' => 'I-SAVED', 'status' => 'active']);
    $world->db->insert('subscription', ['id' => 2, 'client_id' => 8, 'pay_gateway_id' => 2, 'sid' => 'I-OTHER', 'status' => 'active']);
    $world->db->insert('subscription', ['id' => 3, 'client_id' => 7, 'pay_gateway_id' => 2, 'sid' => 'I-REFUSED', 'status' => 'active']);
    $world->di['db']->allows('load')->with('Subscription', Mockery::any())->andReturnUsing(function (string $type, int $id) use ($world): Model_Subscription {
        $subscription = new Model_Subscription();
        $subscription->loadBean(new Tests\Helpers\DummyBean());
        foreach ($world->db->fetchAssociative('SELECT * FROM subscription WHERE id = ?', [$id]) as $key => $value) {
            $subscription->{$key} = $value;
        }

        return $subscription;
    });
    $cancelled = [];
    $subscriptions = Mockery::mock();
    $subscriptions->allows('cancel')->andReturnUsing(function (Model_Subscription $subscription) use (&$cancelled, $world): void {
        $cancelled[] = $subscription->sid;
        if ($subscription->sid === 'I-REFUSED') {
            throw new InformationException('PayPal did not cancel subscription I-REFUSED');
        }
        $world->db->update('subscription', ['status' => 'canceled'], ['id' => $subscription->id]);
    });
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoiceSubscription' ? $subscriptions : $services($mod, $sub));

    SavedCards::runDue($world->di);
    SavedCards::runDue($world->di);

    expect($cancelled)->toBe(['I-SAVED', 'I-REFUSED']);
});

test('an imported PayPal card is charged without cancelling PayPal subscriptions', function (): void {
    $world = savedCardsWorld();
    savedCardsPaypal($world);
    $world->db->insert('pay_gateway_customer', ['pay_gateway_id' => 2, 'client_id' => 8, 'test_mode' => 0, 'external_customer_id' => 'paypal-customer', 'saved_cards' => 1, 'default_payment_method' => 'card:CARD-8', 'default_card' => 'PayPal Visa •••• 4242']);
    $world->db->insert('subscription', ['id' => 1, 'client_id' => 8, 'pay_gateway_id' => 2, 'sid' => 'I-SAVED', 'status' => 'active']);
    $world->db->insert('invoice', ['id' => 20, 'client_id' => 8, 'gateway_id' => 2, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00')]);
    $subscriptions = Mockery::mock();
    $subscriptions->shouldNotReceive('cancel');
    $services = $world->di['mod_service'];
    $world->di['mod_service'] = $world->di->protect(fn (string $mod, string $sub = '') => strtolower($mod) . $sub === 'invoiceSubscription' ? $subscriptions : $services($mod, $sub));

    SavedCards::runDue($world->di);

    expect($world->charged)->toContain(['paypal', 20, 'attempt_1'])
        ->and($world->db->fetchOne('SELECT status FROM subscription WHERE id = 1'))->toBe('active');
});

test('the client\'s own Pay now needs a gateway the invoice\'s site offers; a cron charge keeps the saved method\'s gateway', function (): void {
    $world = savedCardsWorld();
    $db = $world->db;
    $db->executeStatement('ALTER TABLE invoice ADD COLUMN site TEXT');
    $db->executeStatement('ALTER TABLE client ADD COLUMN site TEXT');
    foreach ([30, 31] as $id) {
        $db->insert('invoice', ['id' => $id, 'client_id' => 8, 'status' => 'unpaid', 'approved' => 1, 'due_at' => date('Y-m-d 00:00:00'), 'site' => 'shop/b']);
    }
    // ClientFence\Site: site B offers gateway 2 only; the saved card is on gateway 1.
    Tests\Helpers\offeringSite($world->di, ['gateway' => [2]]);
    $adapter = $world->di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter();

    $refused = SavedCards::charge($world->di, $world->di['db']->load('Invoice', 30), $adapter, true, true);
    SavedCards::charge($world->di, $world->di['db']->load('Invoice', 31), $adapter, false);

    expect($refused)->toBe(['paid' => false, 'error' => 'Payment method not found'])
        ->and(array_column($world->charged, 0))->toBe([31]);
});

test('CSV import matches unique emails automatically and name-only matches require staff selection', function (): void {
    $world = savedCardsWorld();
    foreach (['first_name', 'last_name', 'email'] as $column) {
        $world->db->executeStatement("ALTER TABLE client ADD COLUMN $column TEXT");
    }
    $world->db->update('client', ['first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.test'], ['id' => 8]);
    $world->db->update('client', ['first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane2@example.test'], ['id' => 11]);
    $path = tempnam(sys_get_temp_dir(), 'cf-payment-csv-');
    file_put_contents($path, "\xEF\xBB\xBFgateway_id,name,email,customer_id,token\n1,Jane Doe,JANE@example.test,cus_8,pm_8\n1,Jane Doe,old@example.test,cus_11,pm_11\n");
    try {
        $file = new Symfony\Component\HttpFoundation\File\UploadedFile($path, 'methods.csv', 'text/csv', null, true);
        $rows = ClientFence\Mod\Invoice\SavedMethodImport::preview($world->di, $file);
        expect($rows[0]['client_id'])->toBe(8)
            ->and($rows[1]['client_id'])->toBeNull()
            ->and(array_column($rows[1]['candidates'], 'id'))->toBe([8, 11]);
        $world->db->update('client', ['email' => 'jane@example.test'], ['id' => 11]);
        $duplicate = ClientFence\Mod\Invoice\SavedMethodImport::matches($world->di, 'jane@example.test', 'Jane Doe');
        expect($duplicate['client_id'])->toBeNull()->and(array_column($duplicate['candidates'], 'id'))->toBe([8, 11]);
    } finally {
        unlink($path);
    }
});

test('CSV import validates the client, preserves saved methods and prevents customer reuse', function (): void {
    $world = savedCardsWorld();
    foreach (['first_name', 'last_name', 'email'] as $column) {
        $world->db->executeStatement("ALTER TABLE client ADD COLUMN $column TEXT");
    }
    $world->db->update('client', ['first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@example.test'], ['id' => 8]);
    $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
    $adapter->allows(['gatewayId' => 1, 'testMode' => false]);
    $adapter->allows('hasSavedMethod')->andReturn(true, false, false);
    $adapter->allows('importedCard')->with('cus_import', 'pm_import')->andReturn(['payment_method' => 'pm_import', 'card' => 'Visa •••• 4242']);
    $world->di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturn($adapter);
    $row = ['client_id' => 8, 'gateway_id' => 1, 'name' => 'Jane Doe', 'email' => 'jane@example.test', 'customer_reference' => 'cus_import', 'payment_token' => 'pm_import'];
    expect(fn () => ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, $row))->toThrow(InformationException::class, 'already has a saved payment method');
    ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, $row);
    expect($world->db->fetchAssociative('SELECT external_customer_id, default_payment_method FROM pay_gateway_customer WHERE client_id = 8 AND pay_gateway_id = 1'))
        ->toBe(['external_customer_id' => 'cus_import', 'default_payment_method' => 'pm_import'])
        ->and(fn () => ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, $row))->toThrow(InformationException::class, 'already has a saved payment method');
    $world->db->update('client', ['first_name' => 'Another', 'last_name' => 'Person', 'email' => 'other@example.test'], ['id' => 12]);
    $other = array_replace($row, ['client_id' => 12, 'name' => 'Another Person', 'email' => 'other@example.test']);
    expect(fn () => ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, $other))->toThrow(InformationException::class, 'already linked to another client')
        ->and(fn () => ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, array_replace($row, ['client_id' => 12])))->toThrow(InformationException::class, 'no longer matches');
});

test('CSV import accepts a reviewed name match but refuses raw card numbers and unrelated clients', function (): void {
    $world = savedCardsWorld();
    foreach (['first_name', 'last_name', 'email'] as $column) {
        $world->db->executeStatement("ALTER TABLE client ADD COLUMN $column TEXT");
    }
    $world->db->update('client', ['first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'new@example.test'], ['id' => 8]);
    $world->db->update('client', ['first_name' => 'Other', 'last_name' => 'Client', 'email' => 'other@example.test'], ['id' => 12]);
    $adapter = Mockery::mock(Payment_Adapter_Stripe::class);
    $adapter->allows(['gatewayId' => 1, 'testMode' => false]);
    $adapter->allows('hasSavedMethod')->andReturnFalse();
    $adapter->allows('importedCard')->with('cus_8', 'pm_8')->andReturn(['payment_method' => 'pm_8', 'card' => 'Visa']);
    $world->di['mod_service']('Invoice', 'PayGateway')->allows('getPaymentAdapter')->andReturn($adapter);
    $row = ['client_id' => 8, 'gateway_id' => 1, 'name' => 'Jane Doe', 'email' => 'old@example.test', 'customer_reference' => 'cus_8', 'payment_token' => 'pm_8'];
    expect(fn () => ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, array_replace($row, ['client_id' => 12])))->toThrow(InformationException::class, 'no longer matches')
        ->and(fn () => ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, array_replace($row, ['payment_token' => '4111-1111-1111-1111'])))->toThrow(InformationException::class, 'Invalid payment import row');
    ClientFence\Mod\Invoice\SavedMethodImport::apply($world->di, $row);
    expect($world->db->fetchOne('SELECT default_payment_method FROM pay_gateway_customer WHERE client_id = 8 AND pay_gateway_id = 1'))->toBe('pm_8');
});
