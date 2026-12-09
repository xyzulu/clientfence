<?php

declare(strict_types=1);

/**
 * ClientFence: automatic payments with saved cards and saved PayPal accounts, as WHMCS charges a payment method on
 * file (owner decisions 2026-11-06 and 2026-11-07). A client saves a Stripe card or their PayPal account (PayPal
 * Email with its REST API keys and "Saved PayPal accounts" on), agrees to a PayPal billing agreement (PayPal Auto-Pay),
 * or saves a card on PayTabs' or eWAY's payment page (PayTabs, eWAY) or a card or bank account at Mollie (Mollie) or sets up a Direct Debit on GoCardless' page, when paying an invoice or on the client area's Payment methods page (/payment-methods). Each gateway keeps the saved method in pay_gateway_customer
 * (default_payment_method); the one the client saved or chose last (auto_pay_at) pays. The cron charges it for unpaid
 * invoices without a payment method; an invoice with one of these gateways is charged only with the client's saved method on
 * that gateway (WHMCS), else left for the client to pay. Both the set number of days before the due date, then
 * every set number of days up to the set number of retries (invoice_card_charge counts the tries). A failed charge
 * emails the client (mod_invoice_card_failed). Invoices of orders that a gateway subscription pays are left to it.
 * Staff can charge the saved method from the invoice page. A client with Disable CC Processing on (client.auto_charge 0,
 * WHMCS) is never charged by the cron, and their PayPal subscriptions are kept.
 */

namespace ClientFence\Mod\Invoice;

use ClientFence\InformationException;
use ClientFence\Site;

final class SavedCards
{
    /** invoice_card_charge.attempts of an invoice that is never charged automatically again (hold()). */
    private const HELD = 99;

    /** {days_before, every, retries} from the Invoices settings page. */
    public static function settings(\Pimple\Container $di): array
    {
        $config = $di['mod_service']('extension')->getConfig('mod_invoice');
        // Before the retry count, card_retries switched the two retries on or off.
        $retries = $config['card_retry_count'] ?? ((string) ($config['card_retries'] ?? '1') === '0' ? 0 : 2);

        return [
            'days_before' => max(0, min(30, (int) ($config['card_days_before'] ?? 0))),
            'every' => max(1, min(30, (int) ($config['card_retry_every'] ?? 7))),
            'retries' => max(0, min(5, (int) $retries)),
        ];
    }

    public static function saveSettings(\Pimple\Container $di, array $data): void
    {
        $days = filter_var($data['card_days_before'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 30]]);
        if ($days === false) {
            throw new InformationException('Days before the due date must be a whole number from 0 to 30.');
        }
        $every = filter_var($data['card_retry_every'] ?? 7, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
        if ($every === false) {
            throw new InformationException('Days between retries must be a whole number from 1 to 30.');
        }
        $retries = filter_var($data['card_retry_count'] ?? 2, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5]]);
        if ($retries === false) {
            throw new InformationException('Retries must be a whole number from 0 to 5.');
        }
        $extension = $di['mod_service']('extension');
        $extension->setConfig(array_merge($extension->getConfig('mod_invoice'), [
            'card_days_before' => (string) $days,
            'card_retry_every' => (string) $every,
            'card_retry_count' => (string) $retries,
            'ext' => 'mod_invoice',
        ]));
        $di['logger']->info('Invoice: saved payment methods are charged %s days before the due date, retried %s times every %s days', $days, $retries, $every);
    }

    /** The enabled Stripe payment gateway's adapter, or null. */
    public static function stripe(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_Stripe
    {
        $adapter = self::adapter($di, 'Stripe', $site);

        return $adapter instanceof \Payment_Adapter_Stripe ? $adapter : null;
    }

    /** The enabled PayPal Auto-Pay gateway's adapter (billing agreements), or null. */
    public static function autopay(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_PayPalAutoPay
    {
        $adapter = self::adapter($di, 'PayPalAutoPay', $site);

        return $adapter instanceof \Payment_Adapter_PayPalAutoPay ? $adapter : null;
    }

    /** The enabled PayTabs gateway's adapter (cards saved on PayTabs' page), or null. */
    public static function paytabs(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_PayTabs
    {
        $adapter = self::adapter($di, 'PayTabs', $site);

        return $adapter instanceof \Payment_Adapter_PayTabs ? $adapter : null;
    }

    /** The enabled eWAY gateway's adapter (cards saved on eWAY's page), or null. */
    public static function eway(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_Eway
    {
        $adapter = self::adapter($di, 'Eway', $site);

        return $adapter instanceof \Payment_Adapter_Eway ? $adapter : null;
    }

    /** The enabled GoCardless gateway's adapter (Direct Debits set up on GoCardless' page), or null. */
    public static function gocardless(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_GoCardless
    {
        $adapter = self::adapter($di, 'GoCardless', $site);

        return $adapter instanceof \Payment_Adapter_GoCardless ? $adapter : null;
    }

    /**
     * The enabled Mollie gateway's adapter (methods saved at Mollie), or null; with $saving (charging, saving, the Payment
     * methods page) also null when its "Saved payment methods" are off.
     */
    public static function mollie(\Pimple\Container $di, bool $saving = true, ?Site $site = null): ?\Payment_Adapter_Mollie
    {
        $adapter = self::adapter($di, 'Mollie', $site);

        return $adapter instanceof \Payment_Adapter_Mollie && (!$saving || $adapter->option('saved_methods')) ? $adapter : null;
    }

    /** The enabled PayPal Email gateway's adapter when clients can save their PayPal account, or null. */
    public static function paypal(\Pimple\Container $di, ?Site $site = null): ?\Payment_Adapter_PayPalEmail
    {
        $adapter = self::adapter($di, 'PayPalEmail', $site);

        return $adapter instanceof \Payment_Adapter_PayPalEmail && $adapter->canVault() ? $adapter : null;
    }

    private static function adapter(\Pimple\Container $di, string $code, ?Site $site = null): ?object
    {
        // Staff and cron need the site's own gateways even when staff can see every gateway.
        $visible = Site::visible($di, 'gateway', $site, true);
        if ($visible === []) {
            return null;
        }
        $offered = $visible === null ? '' : ' AND id IN (' . implode(',', $visible) . ')';
        $gateway = $di['db']->findOne('PayGateway', 'gateway = ? AND enabled = 1' . $offered . ' ORDER BY id', [$code]);

        return $gateway instanceof \Model_PayGateway ? $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway) : null;
    }

    /** @return list<\Payment_Adapter_Stripe|\Payment_Adapter_PayPalEmail|\Payment_Adapter_PayPalAutoPay|\Payment_Adapter_PayTabs|\Payment_Adapter_Eway|\Payment_Adapter_Mollie|\Payment_Adapter_GoCardless> the gateways that charge saved methods */
    public static function adapters(\Pimple\Container $di, ?Site $site = null): array
    {
        return array_values(array_filter([self::stripe($di, $site), self::paypal($di, $site), self::autopay($di, $site), self::paytabs($di, $site), self::eway($di, $site), self::mollie($di, true, $site), self::gocardless($di, $site)]));
    }

    /** @return list<\Payment_Adapter_Stripe|\Payment_Adapter_PayPalEmail|\Payment_Adapter_PayPalAutoPay|\Payment_Adapter_PayTabs|\Payment_Adapter_Eway|\Payment_Adapter_Mollie|\Payment_Adapter_GoCardless> */
    public static function all(\Pimple\Container $di): array
    {
        $adapters = [];
        foreach ($di['db']->find('PayGateway', "enabled = 1 AND gateway IN ('Stripe', 'PayPalEmail', 'PayPalAutoPay', 'PayTabs', 'Eway', 'Mollie', 'GoCardless') ORDER BY id") as $gateway) {
            $adapter = $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
            if (($adapter instanceof \Payment_Adapter_PayPalEmail && !$adapter->canVault()) || ($adapter instanceof \Payment_Adapter_Mollie && !$adapter->option('saved_methods'))) {
                continue;
            }
            $adapters[] = $adapter;
        }

        return $adapters;
    }

    /**
     * The method that pays the client's invoices: the saved one the client saved or chose last.
     * {adapter, payment_method, card (its label)}, or null.
     */
    public static function method(\Pimple\Container $di, int $clientId, ?Site $site = null): ?array
    {
        $method = null;
        foreach (self::adapters($di, $site) as $adapter) {
            $saved = $adapter->savedCard($clientId);
            if ($saved !== null && ($method === null || (string) ($saved['auto_pay_at'] ?? '') > (string) ($method['auto_pay_at'] ?? ''))) {
                $method = $saved + ['adapter' => $adapter];
            }
        }

        return $method;
    }

    /** The client's method for automatic charges: {adapter, payment_method, card}, or null. */
    public static function card(\Pimple\Container $di, int $clientId, ?Site $site = null): ?array
    {
        return self::method($di, $clientId, $site);
    }

    /** The saved method of a gateway's client ({payment_method, card, auto_pay_at}), or null (the adapters' savedCard()). */
    public static function saved(\Pimple\Container $di, int $gatewayId, bool $testMode, int $clientId): ?array
    {
        $row = $di['dbal']->fetchAssociative(
            'SELECT default_payment_method, default_card, auto_pay_at FROM pay_gateway_customer WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND saved_cards = 1',
            [$gatewayId, $clientId, (int) $testMode]
        );

        return is_array($row) && (string) $row['default_payment_method'] !== ''
            ? ['payment_method' => (string) $row['default_payment_method'], 'card' => (string) $row['default_card'], 'auto_pay_at' => (string) $row['auto_pay_at']]
            : null;
    }

    /** Keeps a saved PayPal account (one per client and gateway) as the method that pays the client's invoices. */
    public static function remember(\Pimple\Container $di, int $gatewayId, bool $testMode, int $clientId, string $customerId, string $paymentMethod, string $label): void
    {
        $key = [$gatewayId, $clientId, (int) $testMode];
        $now = date('Y-m-d H:i:s');
        if ($di['dbal']->executeStatement(
            'UPDATE pay_gateway_customer SET external_customer_id = ?, saved_cards = 1, default_payment_method = ?, default_card = ?, auto_pay_at = ?, updated_at = ? WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ?',
            [$customerId, $paymentMethod, mb_substr($label, 0, 100), $now, $now, ...$key]
        ) === 0) {
            $di['dbal']->insert('pay_gateway_customer', [
                'pay_gateway_id' => $gatewayId, 'client_id' => $clientId, 'test_mode' => (int) $testMode, 'external_customer_id' => $customerId, 'saved_cards' => 1,
                'default_payment_method' => $paymentMethod, 'default_card' => mb_substr($label, 0, 100), 'auto_pay_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** Makes a gateway's saved method the one that pays the client's invoices. */
    public static function choose(\Pimple\Container $di, int $gatewayId, bool $testMode, int $clientId): void
    {
        $di['dbal']->executeStatement('UPDATE pay_gateway_customer SET auto_pay_at = ? WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ?', [date('Y-m-d H:i:s'), $gatewayId, $clientId, (int) $testMode]);
    }

    /** From the cron: charges the saved method of every invoice whose next try is due today (clients with auto_charge on). */
    public static function runDue(\Pimple\Container $di): void
    {
        $adapters = [];
        foreach ([null, ...array_keys(Site::names($di))] as $key) {
            foreach (self::adapters($di, Site::byKey($di, $key)) as $adapter) {
                $adapters[$adapter->gatewayId()] = $adapter;
            }
        }
        if ($adapters === []) {
            return;
        }
        $gatewayIds = array_keys($adapters);
        foreach ($adapters as $adapter) {
            if ($adapter instanceof \Payment_Adapter_PayPalEmail) {
                self::endPaypalSubscriptions($di, $adapter);
            }
        }
        $settings = self::settings($di);
        $siteGateways = [];
        foreach ($adapters as $adapter) {
            $rows = $di['dbal']->fetchAllAssociative(
                "SELECT i.id, i.client_id, i.due_at, i.gateway_id, COALESCE(c.attempts, 0) AS attempts FROM invoice i
                   JOIN pay_gateway_customer g ON g.client_id = i.client_id AND g.pay_gateway_id = ? AND g.test_mode = ? AND g.saved_cards = 1
                        AND g.default_payment_method IS NOT NULL AND g.default_payment_method <> ''
                   JOIN client cl ON cl.id = i.client_id AND cl.auto_charge = 1
                   LEFT JOIN invoice_card_charge c ON c.invoice_id = i.id
                  WHERE i.status = 'unpaid' AND i.approved = 1 AND i.due_at IS NOT NULL
                    AND (i.gateway_id IS NULL OR i.gateway_id IN (" . implode(',', $gatewayIds) . ')) AND COALESCE(c.attempts, 0) < ?
                    AND (c.last_attempt_at IS NULL OR c.last_attempt_at < ?)
                    AND NOT ' . PendingPayments::sql('i.id') . '
                    AND NOT ' . MassPay::sql('i.id') . '
                    AND NOT EXISTS (SELECT 1 FROM invoice_item ii
                          JOIN invoice_item si ON si.type = ii.type AND si.rel_id = ii.rel_id
                          JOIN subscription s ON s.rel_type = \'invoice\' AND s.rel_id = si.invoice_id AND s.status = \'active\'
                         WHERE ii.invoice_id = i.id AND ii.type = \'order\')
                  ORDER BY i.id',
                // Tries at least the retry gap apart, also for an invoice long overdue when the method was saved.
                [$adapter->gatewayId(), (int) $adapter->testMode(), 1 + $settings['retries'], date('Y-m-d', strtotime('-' . ($settings['every'] - 1) . ' days'))]
            );
            $today = date('Y-m-d');
            foreach ($rows as $row) {
                // An invoice with a payment method (the service's, as WHMCS) is charged only with the client's saved method on
                // that gateway (the join above); one without, with the method that pays the client's invoices.
                if (self::tryDate((string) $row['due_at'], (int) $row['attempts'], $settings) > $today) {
                    continue;
                }
                $site = Site::forRecord($di, 'invoice', (int) $row['id']);
                $gatewayId = $row['gateway_id'] !== null
                    ? (int) $row['gateway_id']
                    : (self::method($di, (int) $row['client_id'], $site)['adapter'] ?? null)?->gatewayId();
                // Only a gateway the invoice's site saves methods on: the client sees and removes that card on its Payment methods page.
                $siteGateways[(string) $site->key] ??= array_map(static fn (object $siteAdapter): int => $siteAdapter->gatewayId(), self::adapters($di, $site));
                if ($gatewayId !== $adapter->gatewayId() || !in_array($gatewayId, $siteGateways[(string) $site->key], true)) {
                    continue;
                }
                $invoice = $di['db']->load('Invoice', (int) $row['id']);
                if ($invoice instanceof \Model_Invoice) {
                    self::charge($di, $invoice, $adapter, false);
                }
            }
        }
    }

    /**
     * As WHMCS, a client who saved their PayPal account no longer needs their PayPal subscriptions: they are cancelled
     * (PayPal emails the client) and the saved account pays the renewal invoices.
     */
    private static function endPaypalSubscriptions(\Pimple\Container $di, \Payment_Adapter_PayPalEmail $paypal): void
    {
        $ids = $di['dbal']->fetchFirstColumn(
            "SELECT s.id FROM subscription s JOIN pay_gateway_customer g ON g.client_id = s.client_id AND g.pay_gateway_id = s.pay_gateway_id AND g.test_mode = ?
               JOIN client cl ON cl.id = s.client_id AND cl.auto_charge = 1
              WHERE s.pay_gateway_id = ? AND s.status = 'active' AND s.sid IS NOT NULL AND s.sid <> '' AND g.saved_cards = 1
                AND g.default_payment_method IS NOT NULL AND g.default_payment_method <> '' AND g.default_payment_method NOT LIKE 'card:%'
                AND (s.updated_at IS NULL OR s.updated_at < ?)",
            // A subscription PayPal refused to cancel is tried again a day later, not every cron run.
            [(int) $paypal->testMode(), $paypal->gatewayId(), date('Y-m-d H:i:s', strtotime('-1 day'))]
        );
        foreach ($ids as $id) {
            $subscription = $di['db']->load('Subscription', (int) $id);
            try {
                $di['mod_service']('Invoice', 'Subscription')->cancel($subscription);
                $di['logger']->info('Subscription #%s (%s): cancelled at PayPal, the saved PayPal account pays from now on', $id, $subscription->sid);
            } catch (\Throwable $e) {
                $di['dbal']->executeStatement('UPDATE subscription SET updated_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), (int) $id]);
                $di['logger']->warning('Subscription #%s (%s): not cancelled at PayPal: %s', $id, $subscription->sid, $e->getMessage());
            }
        }
    }

    /** The day of a try (0 = the first) for an invoice due on $dueAt. */
    public static function tryDate(string $dueAt, int $try, array $settings): string
    {
        return date('Y-m-d', strtotime(substr($dueAt, 0, 10) . ' ' . ($try * $settings['every'] - $settings['days_before']) . ' days'));
    }

    /**
     * Charges the saved method for the invoice's balance and records the payment: {paid, error}. A try of the cron
     * counts towards the retries and a failure emails the client; staff tries do neither.
     */
    public static function charge(\Pimple\Container $di, \Model_Invoice $invoice, \Payment_Adapter_Stripe|\Payment_Adapter_PayPalEmail|\Payment_Adapter_PayPalAutoPay|\Payment_Adapter_PayTabs|\Payment_Adapter_Eway|\Payment_Adapter_Mollie|\Payment_Adapter_GoCardless $adapter, bool $byStaff, bool $byClient = false): array
    {
        return \ClientFence\Tools::withLock($di, 'cf:card-charge:' . (int) $invoice->id, static function () use ($di, $invoice, $adapter, $byStaff, $byClient): array {
            $db = $di['dbal'];
            $row = $db->fetchAssociative('SELECT status, approved, gateway_id FROM invoice WHERE id = ?', [(int) $invoice->id]) ?: [];
            if (($row['status'] ?? null) !== \Model_Invoice::STATUS_UNPAID) {
                return ['paid' => false, 'error' => __trans('This invoice is already paid or cancelled.')];
            }
            if (!$row['approved']) {
                return ['paid' => false, 'error' => __trans('This invoice is a draft. Approve it before charging it.')];
            }
            if (PendingPayments::forInvoice($di, (int) $invoice->id) !== null) {
                return ['paid' => false, 'error' => __trans('A payment for this invoice is still clearing.')];
            }
            // The client's own Pay now is a new payment: only with a gateway the invoice's site offers (ClientFence\Site::visible()).
            if ($byClient && !\ClientFence\Site::shows($di, 'gateway', $adapter->gatewayId(), \ClientFence\Site::forRecord($di, 'invoice', (int) $invoice->id))) {
                return ['paid' => false, 'error' => __trans('Payment method not found')];
            }
            // A cron try charges only the invoice's own gateway: it leaves an invoice the client chose to pay another way after
            // runDue read it (a receipt sent meanwhile), and one whose payment method is another gateway.
            if (!$byStaff && $row['gateway_id'] !== null && (int) $row['gateway_id'] !== $adapter->gatewayId()) {
                return ['paid' => false, 'error' => null];
            }
            $allowed = ServicePayGateway::invoiceCategoryGateways($di, $invoice);
            if ($allowed !== null && !in_array($adapter->gatewayId(), $allowed, true)) {
                $di['logger']->info(sprintf('Invoice #%s: skipped saved payment method #%s excluded by product categories.', $invoice->id, $adapter->gatewayId()));

                return ['paid' => false, 'error' => __trans('Payment method not found')];
            }
            $attempt = (int) $db->fetchOne('SELECT attempts FROM invoice_card_charge WHERE invoice_id = ?', [(int) $invoice->id]);
            // Held after runDue read it (a staff charge PayPal holds): a cron try would charge twice.
            if (!$byStaff && $attempt >= self::HELD) {
                return ['paid' => false, 'error' => null];
            }
            // The client's own "Pay now" never charges again while a payment may be taken (staff may, on purpose).
            if ($byClient && $attempt >= self::HELD) {
                return ['paid' => false, 'error' => __trans('A payment for this invoice is still clearing.')];
            }
            // A lapsed or retired brand's invoice waits untried (Site::on() below refuses it): no attempt counted, not held.
            if (!$byClient) {
                try {
                    \ClientFence\Site::byKeyStrict($di, \ClientFence\Site::storedKey($di, 'invoice', (int) $invoice->id, preservePrimary: true));
                } catch (\ClientFence\SiteUnavailableException $e) {
                    return ['paid' => false, 'error' => $e->getMessage()];
                }
            }
            if (!$byStaff && $db->executeStatement('UPDATE invoice_card_charge SET attempts = attempts + 1, last_attempt_at = ? WHERE invoice_id = ?', [date('Y-m-d H:i:s'), (int) $invoice->id]) === 0) {
                $db->insert('invoice_card_charge', ['invoice_id' => (int) $invoice->id, 'attempts' => 1, 'last_attempt_at' => date('Y-m-d H:i:s')]);
            }
            // The saved method's gateway takes the payment, with its fee (GatewayFees.php).
            GatewayFees::apply($di, $invoice, $adapter->gatewayId());
            $card = (string) ($adapter->savedCard((int) $invoice->client_id)['card'] ?? '');

            try {
                $charge = static fn (): string => $adapter instanceof \Payment_Adapter_PayPalEmail
                    ? $adapter->chargeSavedCard($invoice, $byStaff ? 'staff_' . time() : 'attempt_' . ($attempt + 1), $byClient)
                    : $adapter->chargeSavedCard($invoice, $byStaff ? 'staff_' . time() : 'attempt_' . ($attempt + 1));
                // The client's own Pay now stays where the payer is; cron and staff charge on the invoice's site (ClientFence\Site::on()).
                $paymentId = $byClient ? $charge() : \ClientFence\Site::on($di, 'invoice', (int) $invoice->id, $charge);
            } catch (\Throwable $e) {
                $error = $e instanceof InformationException ? $e->getMessage() : __trans('The payment service did not answer. Please try again later.');
                $db->executeStatement('UPDATE invoice_card_charge SET last_error = ? WHERE invoice_id = ?', [mb_substr($error, 0, 255), (int) $invoice->id]);
                if (!$e instanceof InformationException) {
                    // Maybe taken without an answer (a timeout): a new try could charge twice (owner decision 2026-11-07).
                    self::hold($di, (int) $invoice->id, 'No answer: ' . $e->getMessage());
                }
                $di['logger']->warning('Invoice #%s: charging the saved method %s failed: %s', $invoice->id, $card, $e->getMessage());
                if (!$byStaff && $e instanceof InformationException) {
                    self::emailFailure($di, $invoice, $card, $error, $attempt + 1);
                }

                return ['paid' => false, 'error' => $error];
            }
            // Taken: until it is recorded as paid (PayPal may hold it, or reading it back may fail), never charged again.
            self::hold($di, (int) $invoice->id, 'Payment ' . $paymentId . ' is not completed yet.');
            $di['mod_service']('Invoice', 'Transaction')->createAndProcess([
                'invoice_id' => (int) $invoice->id,
                'gateway_id' => $adapter->gatewayId(),
                'source' => 'saved_card',
                'get' => [match (true) {
                    $adapter instanceof \Payment_Adapter_Stripe => 'payment_intent',
                    $adapter instanceof \Payment_Adapter_PayPalAutoPay => 'paypal_txn',
                    $adapter instanceof \Payment_Adapter_PayTabs => 'paytabs_tran',
                    $adapter instanceof \Payment_Adapter_Eway => 'eway_tran',
                    $adapter instanceof \Payment_Adapter_GoCardless => 'gocardless_payment',
                    $adapter instanceof \Payment_Adapter_Mollie => 'mollie_payment',
                    default => 'paypal_capture',
                } => $paymentId, 'invoice_id' => (int) $invoice->id],
            ]);
            $di['logger']->info('Invoice #%s: charged the saved method %s (%s)', $invoice->id, $card, $paymentId);
            if ($db->fetchOne('SELECT status FROM invoice WHERE id = ?', [(int) $invoice->id]) !== \Model_Invoice::STATUS_PAID) {
                return ['paid' => false, 'error' => PendingPayments::forInvoice($di, (int) $invoice->id) !== null
                    ? __trans('The bank debit has started. The invoice is marked paid when it clears.')
                    : __trans('The payment was taken but is not completed yet. Check it with the payment service.')];
            }

            return ['paid' => true, 'error' => null];
        });
    }

    /** Stops automatic tries for an invoice whose payment may have been taken already (staff can still charge it). */
    public static function hold(\Pimple\Container $di, int $invoiceId, string $note): void
    {
        $db = $di['dbal'];
        $values = ['attempts' => self::HELD, 'last_attempt_at' => date('Y-m-d H:i:s'), 'last_error' => mb_substr($note, 0, 255)];
        $db->fetchOne('SELECT 1 FROM invoice_card_charge WHERE invoice_id = ?', [$invoiceId]) === false
            ? $db->insert('invoice_card_charge', ['invoice_id' => $invoiceId] + $values)
            : $db->update('invoice_card_charge', $values, ['invoice_id' => $invoiceId]);
    }

    /** A saved bank debit that was clearing failed (Payment_Adapter_Stripe): the client is told, with no automatic retry. */
    public static function emailDebitFailure(\Pimple\Container $di, \Model_Invoice $invoice, string $method, string $reason): void
    {
        self::emailFailure($di, $invoice, $method, $reason, self::HELD);
    }

    /**
     * A saved bank debit that was clearing failed (Payment_Adapter_GoCardless): one failed try ($reference attempt_N),
     * retried as set and emailed as a declined card; a staff one is not retried, and the client can pay again.
     */
    public static function debitFailedTry(\Pimple\Container $di, \Model_Invoice $invoice, string $method, string $reason, string $reference): void
    {
        $tries = preg_match('/^attempt_(\d+)$/', $reference, $match) === 1 ? (int) $match[1] : 1 + self::settings($di)['retries'];
        $di['dbal']->update('invoice_card_charge', ['attempts' => $tries, 'last_error' => mb_substr($reason, 0, 255)], ['invoice_id' => (int) $invoice->id]);
        if ($match !== []) {
            self::emailFailure($di, $invoice, $method, $reason, $tries);
        }
    }

    private static function emailFailure(\Pimple\Container $di, \Model_Invoice $invoice, string $card, string $reason, int $tries): void
    {
        $settings = self::settings($di);
        $retryAt = $tries <= $settings['retries']
            ? max(self::tryDate((string) $invoice->due_at, $tries, $settings), date('Y-m-d', strtotime('+' . $settings['every'] . ' days')))
            : '';
        try {
            $service = $di['mod_service']('Invoice');
            $data = $service->toApiArray($invoice, true, null, true);
            $email = $service->withBillingRecipient([
                'to_client' => (int) $invoice->client_id,
                'code' => 'mod_invoice_card_failed',
                'invoice' => $data,
                'card' => $card,
                'reason' => $reason,
                'retry_at' => $retryAt,
            ], $data);
            $di['mod_service']('email')->sendTemplate($email);
        } catch (\Throwable $e) {
            $di['logger']->error('Invoice #%s: the failed payment email was not sent: %s', $invoice->id, $e->getMessage());
        }
    }
}
