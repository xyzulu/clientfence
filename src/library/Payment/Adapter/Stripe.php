<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

use ClientFence\Mod\Invoice\Entity\PayGatewayCustomer;
use ClientFence\Mod\Invoice\Entity\PayGatewayProduct;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use ClientFence\Doctrine\EntityManagerFactory;
use Stripe\StripeClient;
use Symfony\Component\Intl\Currencies;

class Payment_Adapter_Stripe implements ClientFence\InjectionAwareInterface
{
    protected ?Pimple\Container $di = null;

    private StripeClient $stripe;

    /**
     * Overrides how newIsolatedEntityManager() obtains its EntityManager -
     * null in production. Tests substitute a mock via reflection instead of
     * exercising the real factory.
     */
    /** @phpstan-ignore property.unusedType (only ever set via reflection, from tests) */
    private ?Closure $entityManagerFactory = null;

    /**
     * Memoized isolated EntityManager - see newIsolatedEntityManager().
     */
    private ?Doctrine\ORM\EntityManagerInterface $isolatedEntityManager = null;

    /**
     * Stripe webhook event types that this adapter processes.
     * Events not in this list are silently acknowledged and their
     * transaction records are deleted to keep the transactions list clean.
     */
    public const HANDLED_EVENT_TYPES = [
        'customer.subscription.created',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'invoice.payment_succeeded',
        'invoice.paid',
        'invoice.payment_failed',
        'invoice_payment.paid',
        'invoice_payment.failed',
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'setup_intent.succeeded',
        'setup_intent.setup_failed',
        'charge.dispute.funds_withdrawn',
        'charge.dispute.funds_reinstated',
    ];

    /** ClientFence: the bank debit clients can save for each currency, besides cards (Stripe needs it on in the dashboard). */
    private const BANK_DEBITS = ['aud' => 'au_becs_debit', 'eur' => 'sepa_debit', 'gbp' => 'bacs_debit'];

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    /**
     * Building this opens a genuinely separate database connection - see
     * cacheGatewayCustomer() for why isolation from $this->di['em'] is
     * needed. EntityManagerFactory::create() opens a fresh connection on
     * every call (no shared/memoized connection on this branch), so simply
     * calling it again here - rather than reusing $this->di['em'] - is
     * already enough to get one.
     *
     * Memoized per adapter instance (one request each) so that resolving
     * both a customer and a product/price on the same checkout - the common
     * case for a client's first invoice - doesn't pay for that connection,
     * and EntityManagerFactory::create()'s metadata/cache bootstrap, twice.
     * A flush() that hits a unique constraint violation leaves Doctrine's
     * EntityManager closed (it does this itself, regardless of what callers
     * do), so the memoized instance is discarded and rebuilt once that
     * happens rather than reused into an unusable state.
     */
    private function newIsolatedEntityManager(): Doctrine\ORM\EntityManagerInterface
    {
        if ($this->isolatedEntityManager !== null && $this->isolatedEntityManager->isOpen()) {
            return $this->isolatedEntityManager;
        }

        return $this->isolatedEntityManager = $this->entityManagerFactory !== null
            ? ($this->entityManagerFactory)()
            : EntityManagerFactory::create();
    }

    public function __construct(private $config)
    {
        if ($this->config['test_mode']) {
            if (!isset($this->config['test_api_key'])) {
                throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'Test API Key'], 4001);
            }
            if (!isset($this->config['test_pub_key'])) {
                throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'Test publishable key'], 4001);
            }

            $this->stripe = new StripeClient($this->config['test_api_key']);
        } else {
            if (!isset($this->config['api_key'])) {
                throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'API key'], 4001);
            }
            if (!isset($this->config['pub_key'])) {
                throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'Stripe', ':missing' => 'Publishable key'], 4001);
            }

            $this->stripe = new StripeClient($this->config['api_key']);
        }
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => true,
            'description' => __trans('You authenticate to the Stripe API by providing one of your API keys in the request. You can manage your API keys from your account.'),
            'logo' => [
                'logo' => 'stripe.png',
                'height' => '30px',
                'width' => '65px',
            ],
            'form' => [
                'pub_key' => [
                    'text', [
                        'label' => __trans('Live Publishable Key:'),
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                    ],
                ],
                'api_key' => [
                    'password', [
                        'label' => __trans('Live Secret Key:'),
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                        'secret' => true,
                    ],
                ],
                'webhook_secret' => [
                    'password', [
                        'label' => __trans('Live Webhook signing secret:'),
                        'required_when' => ['enabled' => true, 'test_mode' => false],
                        'secret' => true,
                    ],
                ],
                'test_pub_key' => [
                    'text', [
                        'label' => __trans('Test Publishable Key:'),
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                    ],
                ],
                'test_api_key' => [
                    'password', [
                        'label' => __trans('Test Secret Key:'),
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                        'secret' => true,
                    ],
                ],
                'test_webhook_secret' => [
                    'password', [
                        'label' => __trans('Test Webhook signing secret:'),
                        'required_when' => ['enabled' => true, 'test_mode' => true],
                        'secret' => true,
                    ],
                ],
                // ClientFence core patch: saved bank accounts (BECS, SEPA and Bacs Direct Debit) for automatic payments.
                'bank_debits' => [
                    'radio', [
                        'label' => __trans('Saved bank accounts:'),
                        'description' => __trans('Besides cards, clients can save a bank account for automatic payments: BECS Direct Debit for AUD, SEPA Direct Debit for EUR and Bacs Direct Debit for GBP. Turn the method on in your Stripe dashboard first. A bank payment takes a few days to clear: meanwhile the invoice shows "Payment pending".'),
                        'multiOptions' => ['1' => __trans('On'), '0' => __trans('Off')],
                        'default' => '0',
                    ],
                ],
            ],
        ];
    }

    public function getHtml(ClientFence\Api\Proxy $api_admin, int $invoice_id, bool $subscription): string
    {
        $invoiceModel = $this->di['db']->load('Invoice', $invoice_id);

        if ($subscription) {
            return $this->_generateSubscriptionForm($invoiceModel);
        }

        return $this->_generateForm($invoiceModel);
    }

    public function cancelSubscription(string $subscriptionId): void
    {
        $subscription = $this->stripe->subscriptions->retrieve($subscriptionId, []);
        if ($subscription->status === Stripe\Subscription::STATUS_CANCELED) {
            return;
        }

        $this->stripe->subscriptions->cancel($subscriptionId, []);
    }

    /**
     * Encode a value as a JS string literal for the inline checkout forms.
     * The HEX flags keep it safe inside a <script> block (including
     * `</script>` breakouts) while preserving the exact value.
     */
    private static function encodeJsString(string $value): string
    {
        $encoded = json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : "''";
    }

    public function cancelSubscriptionAtPeriodEnd(string $subscriptionId): void
    {
        $subscription = $this->stripe->subscriptions->retrieve($subscriptionId, []);
        if ($subscription->status === Stripe\Subscription::STATUS_CANCELED || ($subscription->cancel_at_period_end ?? false)) {
            return;
        }

        $this->stripe->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true]);
    }

    // The subscription price: the full invoice total.
    public function getAmountInCents(Model_Invoice $invoice): int
    {
        return (int) round($this->di['mod_service']('Invoice')->getTotalWithTax($invoice) * 10 ** $this->getCurrencyFractionDigits($invoice->currency));
    }

    // ClientFence core patch: a one-time payment charges the balance due (part payments are already on the invoice).
    public function getAmountInMinorUnits(Model_Invoice $invoice): int
    {
        return (int) round($this->di['mod_service']('Invoice')->getBalanceDue($invoice) * 10 ** $this->getCurrencyFractionDigits($invoice->currency));
    }

    private function getAmountFromMinorUnits(int $amount, string $currency): float
    {
        $divisor = 10 ** $this->getCurrencyFractionDigits($currency);

        return $amount / $divisor;
    }

    private function getCurrencyFractionDigits(string $currency): int
    {
        $currency = strtoupper($currency);

        return Currencies::exists($currency) ? Currencies::getFractionDigits($currency) : 2;
    }

    public function getInvoiceTitle(Model_Invoice $invoice): string
    {
        $invoiceItems = $this->di['db']->getAll('SELECT title FROM invoice_item WHERE invoice_id = :invoice_id', [':invoice_id' => $invoice->id]);

        $params = [
            ':id' => sprintf('%05s', $invoice->nr),
            ':serie' => $invoice->serie,
            ':title' => $invoiceItems[0]['title'] ?? '',
        ];
        $title = __trans('Payment for invoice :serie:id [:title]', $params);
        if (ClientFence\Tools::safeCount($invoiceItems) > 1) {
            $title = __trans('Payment for invoice :serie:id', $params);
        }

        return $title;
    }

    public function logError($e, Model_Transaction $tx): void
    {
        $body = $e->getJsonBody();
        $err = $body['error'];
        $tx->txn_status = $err['type'];
        $tx->error = $err['message'];
        $tx->status = Model_Transaction::STATUS_ERROR;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);

        // @phpstan-ignore if.alwaysFalse (DEBUG is a runtime constant that may be true during debugging)
        if (DEBUG) {
            error_log(json_encode($e->getJsonBody()));
        }

        throw new Exception($tx->error);
    }

    public function processTransaction(ClientFence\Api\Proxy $api_admin, int $id, array $data, int $gateway_id): void
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);

        if ($this->isStripeWebhook($data)) {
            $this->processWebhookEvent($api_admin, $tx, $data, $gateway_id);

            return;
        }

        $invoice = $this->resolveInvoice($tx, $data);

        try {
            if (isset($data['get']['payment_intent'])) {
                $this->processPaymentIntent($tx, $invoice, $data);
            } elseif (isset($data['get']['setup_intent'])) {
                $this->processSetupIntent($api_admin, $tx, $invoice, $data, $gateway_id);
            }
        } catch (Stripe\Exception\CardException|Stripe\Exception\InvalidRequestException|Stripe\Exception\AuthenticationException|Stripe\Exception\ApiConnectionException|Stripe\Exception\ApiErrorException $e) {
            $this->logError($e, $tx);

            throw new ClientFence\Exception('There was an error when processing the transaction');
        }
    }

    private function resolveInvoice(Model_Transaction $tx, array $data): ?Model_Invoice
    {
        if ($tx->invoice_id) {
            return $this->di['db']->getExistingModelById('Invoice', $tx->invoice_id);
        }
        if (isset($data['get']['invoice_id']) && $data['get']['invoice_id']) {
            $invoice = $this->di['db']->getExistingModelById('Invoice', $data['get']['invoice_id']);
            $tx->invoice_id = $invoice->id;

            return $invoice;
        }

        return null;
    }

    private function isStripeWebhook(array $data): bool
    {
        $rawBody = $data['http_raw_post_data'] ?? null;
        if (empty($rawBody)) {
            return false;
        }

        $payload = json_decode((string) $rawBody, true);

        return is_array($payload) && isset($payload['type']);
    }

    private function processPaymentIntent(Model_Transaction $tx, ?Model_Invoice $invoice, array $data): void
    {
        $charge = $this->stripe->paymentIntents->retrieve($data['get']['payment_intent'], []);
        $this->validateRedirectPaymentIntent($tx, $invoice, $charge);
        $this->rememberPaidCard($charge, (int) ($invoice->client_id ?? 0));

        $this->withStripeObjectLock(
            $charge->id,
            (int) $tx->gateway_id,
            fn () => $this->processPaymentIntentUnderLock($tx, $invoice, $charge)
        );
    }

    private function validateRedirectPaymentIntent(Model_Transaction $tx, ?Model_Invoice $invoice, object $paymentIntent): void
    {
        $gatewayId = $paymentIntent->metadata->gateway_id ?? null;
        if (!is_numeric($gatewayId) || (int) $gatewayId !== (int) $tx->gateway_id) {
            throw new ClientFence\Exception('PaymentIntent does not belong to this payment gateway');
        }

        if (!$invoice instanceof Model_Invoice) {
            return;
        }

        $invoiceId = $paymentIntent->metadata->invoice_id ?? null;
        if (!is_numeric($invoiceId) || (int) $invoiceId !== (int) $invoice->id) {
            throw new ClientFence\Exception('PaymentIntent does not belong to this invoice');
        }

        if (strcasecmp((string) ($paymentIntent->currency ?? ''), (string) $invoice->currency) !== 0) {
            throw new ClientFence\Exception('PaymentIntent currency does not match invoice currency');
        }
    }

    private function processPaymentIntentUnderLock(Model_Transaction $tx, ?Model_Invoice $invoice, object $charge): void
    {
        $invoiceService = $this->di['mod_service']('Invoice');

        $tx->txn_status = $charge->status;
        $tx->txn_id = $charge->id;
        $tx->amount = $this->getAmountFromMinorUnits($charge->amount, $charge->currency);
        $tx->currency = $charge->currency;
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;

        // Stripe may deliver the webhook before redirecting the customer.
        // Keep that transaction instead of recording the PaymentIntent twice.
        $existing = $this->di['db']->findOne(
            'Transaction',
            'txn_id = :txn_id AND gateway_id = :gateway_id AND id != :id AND status IN (:s1, :s2, :s3)',
            [
                ':txn_id' => $charge->id,
                ':gateway_id' => $tx->gateway_id,
                ':id' => $tx->id,
                ':s1' => Model_Transaction::STATUS_RECEIVED,
                ':s2' => Model_Transaction::STATUS_PROCESSING,
                ':s3' => Model_Transaction::STATUS_PROCESSED,
            ]
        );
        if ($existing instanceof Model_Transaction) {
            $this->trashUnlessCredited($tx, 'Payment recorded again by transaction #' . $existing->id . '; its account credit was added with this one.');

            return;
        }

        if ($charge->status === 'succeeded') {
            if ($tx->status === Model_Transaction::STATUS_PROCESSED && empty($tx->error)) {
                $tx->updated_at = date('Y-m-d H:i:s');
                $this->di['db']->store($tx);

                return;
            }

            if ($invoice instanceof Model_Invoice) {
                $fresh = $this->di['db']->findOne('Invoice', 'id = :id', [':id' => $invoice->id]);
                if ($fresh instanceof Model_Invoice) {
                    $invoice = $fresh;
                }
            }

            $transactionService = $this->di['mod_service']('Invoice', 'Transaction');
            if (!$transactionService->claimForProcessing((int) $tx->id)) {
                return;
            }

            $tx->status = Model_Transaction::STATUS_PROCESSING;
            // ClientFence core patch: the PaymentIntent ID is saved before paying, so a webhook that times out on the lock finds this payment.
            $this->di['db']->store($tx);
        }

        // ClientFence core patch: a distinct payment for a paid invoice belongs in the client's balance.
        $alreadyPaid = $invoice instanceof Model_Invoice && $invoice->status === Model_Invoice::STATUS_PAID;
        $bd = [
            'amount' => $tx->amount,
            'description' => 'Stripe transaction ' . $charge->id . ($alreadyPaid ? ' (invoice already paid)' : ''),
            'type' => 'transaction',
            'rel_id' => $tx->id,
        ];

        if ($charge->status == 'succeeded' && $tx->status === Model_Transaction::STATUS_PROCESSING) {
            $clientService = $this->di['mod_service']('client');
            $client = $invoice
                ? $this->di['db']->getExistingModelById('Client', $invoice->client_id)
                : $this->getClientFromTransaction($tx, $charge);

            if ($invoice) {
                $expected = $invoiceService->getBalanceDue($invoice);

                try {
                    $invoiceService->validatePaymentAmount((float) $tx->amount, $expected, $invoice);
                } catch (ClientFence\Exception $e) {
                    $tx->status = Model_Transaction::STATUS_ERROR;
                    $tx->error = $e->getMessage();
                    $tx->updated_at = date('Y-m-d H:i:s');
                    $this->di['db']->store($tx);

                    throw $e;
                }
            }

            // ClientFence core patch: transaction retries must reuse their existing balance credit.
            if (!$this->credited($tx)) {
                $clientService->addFunds($client, $bd['amount'], $bd['description'], $bd);
            }

            if (!$alreadyPaid) {
                if ($tx->invoice_id && $invoice instanceof Model_Invoice && !$invoiceService->isInvoiceTypeDeposit($invoice)) {
                    if (!$invoice->approved) {
                        $invoiceService->approveInvoice($invoice, ['use_credits' => false]);
                    }
                    $invoiceService->payInvoiceWithCredits($invoice);
                } elseif ($tx->invoice_id && $invoice instanceof Model_Invoice && $invoiceService->isInvoiceTypeDeposit($invoice)) {
                    $invoiceService->markAsPaid($invoice);
                } elseif (!$tx->invoice_id) {
                    $invoiceService->doBatchPayWithCredits(['client_id' => $client->id]);
                }
            }
        }

        $paymentStatus = match ($charge->status) {
            'succeeded' => Model_Transaction::STATUS_PROCESSED,
            'requires_action' => Model_Transaction::STATUS_RECEIVED,
            'requires_confirmation' => Model_Transaction::STATUS_RECEIVED,
            'requires_capture' => Model_Transaction::STATUS_RECEIVED,
            'processing' => Model_Transaction::STATUS_RECEIVED,
            'pending' => Model_Transaction::STATUS_RECEIVED,
            'requires_payment_method' => Model_Transaction::STATUS_ERROR,
            'canceled' => Model_Transaction::STATUS_ERROR,
            'failed' => Model_Transaction::STATUS_ERROR,
            default => Model_Transaction::STATUS_ERROR,
        };

        $tx->status = $paymentStatus;
        if ($paymentStatus === Model_Transaction::STATUS_ERROR) {
            $tx->error = $this->failureReason($charge);
        }
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    /** ClientFence core patch: as WHMCS's gateway log, a failed attempt keeps Stripe's answer. */
    private function failureReason(object $paymentIntent): string
    {
        return 'Stripe payment failed: ' . ($paymentIntent->last_payment_error->message ?? $paymentIntent->status ?? 'unknown');
    }

    private function processSetupIntent($api_admin, Model_Transaction $tx, ?Model_Invoice $invoice, array $data, int $gateway_id): void
    {
        $setupIntent = $this->stripe->setupIntents->retrieve($data['get']['setup_intent'], []);

        $tx->txn_status = $setupIntent->status;
        // ClientFence core patch: a row that credited the first charge keeps that charge's id, so a retry of the charge finds the credit.
        if (!$this->credited($tx)) {
            $tx->txn_id = $setupIntent->id;
        }

        // $invoice and $setupIntent are resolved independently, from separate
        // query parameters on the redirect URL (see resolveInvoice()) - unlike
        // the webhook flow, which derives the invoice from the setup intent's
        // own metadata and so can't have this mismatch. Without this check, a
        // request naming a victim's invoice alongside the requester's own
        // completed setup intent would subscribe/charge the requester but
        // credit and mark paid whatever invoice_id was supplied.
        if ($setupIntent->status === 'succeeded' && $invoice instanceof Model_Invoice && $this->setupIntentBelongsToInvoice($setupIntent, $invoice, $gateway_id)) {
            // ClientFence core patch: a failed row whose credit paid the invoice stays failed when another row is the payment.
            if ($this->credited($tx) && $this->paidByAnother($tx, (int) $invoice->id) && $this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoice->id]) === Model_Invoice::STATUS_PAID) {
                $this->trashUnlessCredited($tx, 'Payment recorded again by another transaction; its account credit was added with this one.');

                return;
            }
            // ClientFence core patch (security S-1): Stripe's subscription idempotency key can change or expire.
            $existing = $this->di['db']->findOne(
                'Transaction',
                'txn_id = :txn_id AND status IN (:s1, :s2)',
                [':txn_id' => $setupIntent->id, ':s1' => Model_Transaction::STATUS_PROCESSING, ':s2' => Model_Transaction::STATUS_PROCESSED]
            );
            if ($existing instanceof Model_Transaction) {
                $tx->status = Model_Transaction::STATUS_PROCESSED;
                $tx->updated_at = date('Y-m-d H:i:s');
                $this->di['db']->store($tx);

                return;
            }

            $customerId = $this->resolveSubscriptionCustomerId($setupIntent, $invoice);
            $priceId = $this->resolveSubscriptionPriceId($setupIntent, $invoice);

            // ClientFence core patch: subscription creation charges immediately, so recheck the invoice first.
            if ($this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoice->id]) === Model_Invoice::STATUS_PAID) {
                $tx->status = Model_Transaction::STATUS_PROCESSED;
                $tx->error = 'The invoice was already paid; no subscription was started.';
                $tx->updated_at = date('Y-m-d H:i:s');
                $this->di['db']->store($tx);

                return;
            }

            try {
                $subscription = $this->createStripeSubscription($customerId, $priceId, $setupIntent, $invoice);
            } catch (Stripe\Exception\ApiErrorException $e) {
                // Only handle the expected race where the setup_intent.succeeded
                // webhook created the subscription concurrently with the same
                // idempotency key. All other API errors (card declined, auth
                // failures, network issues) must propagate so the caller sees them.
                if ($e->getStripeCode() !== 'idempotency_key_in_use') {
                    throw $e;
                }

                // Webhook beat us here — find the subscription it created.
                $subscriptions = $this->stripe->subscriptions->all([
                    'customer' => $customerId,
                    'limit' => 1,
                ]);
                $subscription = count($subscriptions->data) > 0 ? $subscriptions->data[0] : null;

                if ($subscription === null) {
                    $tx->status = Model_Transaction::STATUS_PROCESSED;
                    $tx->updated_at = date('Y-m-d H:i:s');
                    $this->di['db']->store($tx);

                    return;
                }
            }

            $tx->s_id = $subscription->id;
            $tx->s_period = $this->getSubscriptionPeriodForInvoice($invoice);
            $tx->currency = $invoice->currency;
            $tx->type = Payment_Transaction::TXTYPE_PAYMENT;

            // Create the FOSSBilling subscription record immediately so it
            // shows up in the subscriptions list without depending on the
            // customer.subscription.created webhook event.
            $this->createOrUpdateSubscription($api_admin, $invoice, $subscription, $gateway_id);

            // Process the initial subscription payment immediately so the user
            // sees a paid invoice on redirect. Stripe charges the first invoice
            // synchronously during subscription creation when using
            // charge_automatically with a default_payment_method.
            $this->processInitialSubscriptionPayment($api_admin, $tx, $invoice, $subscription);
            $tx->status = Model_Transaction::STATUS_PROCESSED;
        } else {
            $tx->status = Model_Transaction::STATUS_ERROR;
        }

        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    /**
     * Verify a setup intent was actually created for this invoice on this
     * gateway, per the metadata _generateSubscriptionForm() stamped onto it
     * when creating it - see processSetupIntent()'s call site for why this
     * check exists.
     */
    private function setupIntentBelongsToInvoice(Stripe\SetupIntent $setupIntent, Model_Invoice $invoice, int $gatewayId): bool
    {
        $metadataInvoiceId = $setupIntent->metadata->invoice_id ?? null;
        $metadataGatewayId = $setupIntent->metadata->gateway_id ?? null;

        return $metadataInvoiceId !== null
            && (int) $metadataInvoiceId === (int) $invoice->id
            && $metadataGatewayId !== null
            && (int) $metadataGatewayId === $gatewayId;
    }

    /**
     * Process the initial subscription payment immediately after subscription
     * creation so the user sees a paid invoice when redirected back.
     *
     * Stripe charges the first invoice synchronously during subscription
     * creation (charge_automatically + default_payment_method). This method
     * retrieves that invoice and applies the payment to FOSSBilling right
     * away, rather than waiting for the invoice.paid webhook to arrive.
     */
    private function processInitialSubscriptionPayment($api_admin, Model_Transaction $tx, Model_Invoice $invoice, Stripe\Subscription $subscription): void
    {
        $latestInvoiceId = $subscription->latest_invoice ?? null;
        if (empty($latestInvoiceId)) {
            return;
        }

        $latestInvoice = is_string($latestInvoiceId)
            ? $this->stripe->invoices->retrieve($latestInvoiceId, [])
            : $latestInvoiceId;

        if (($latestInvoice->status ?? '') !== 'paid') {
            return;
        }

        // ClientFence core patch (security S-1): the claim covers the setup intent and the Stripe invoice, including retries of this row.
        $this->withStripeObjectLock($latestInvoice->id, (int) $tx->gateway_id, function () use ($api_admin, $tx, $invoice, $latestInvoice): void {
            $existing = $this->di['db']->findOne(
                'Transaction',
                'txn_id IN (:txn_id, :setup_intent_id) AND status IN (:s1, :s2)',
                [':txn_id' => $latestInvoice->id, ':setup_intent_id' => $tx->txn_id, ':s1' => Model_Transaction::STATUS_PROCESSING, ':s2' => Model_Transaction::STATUS_PROCESSED]
            );
            if ($existing instanceof Model_Transaction) {
                return;
            }

            $fresh = $this->di['db']->findOne('Invoice', 'id = :id', [':id' => $invoice->id]);
            $alreadyPaid = $fresh instanceof Model_Invoice && $fresh->status === Model_Invoice::STATUS_PAID;

            // ClientFence core patch: the redirect and invoice webhook must claim the same first charge.
            $tx->txn_id = $latestInvoice->id;
            $tx->status = Model_Transaction::STATUS_PROCESSING;
            // ClientFence core patch (CF-291): the claim's time, which the invoice webhook's duplicate check reads.
            $tx->updated_at = date('Y-m-d H:i:s');
            // ClientFence core patch: the transaction records the first charge, so an unpaid first charge records
            // nothing (the invoice counts processed transactions as payments).
            $tx->amount = $this->getAmountFromMinorUnits((int) ($latestInvoice->amount_paid ?? 0), (string) ($latestInvoice->currency ?? ''));
            $this->di['db']->store($tx);

            $bd = [
                'id' => $invoice->client_id,
                'amount' => $tx->amount,
                'description' => 'Stripe subscription initial payment ' . $latestInvoice->id,
                'type' => 'transaction',
                'rel_id' => $tx->id,
            ];

            if (!$this->credited($tx)) {
                $api_admin->client_balance_add_funds($bd);
            }

            $invoiceService = $this->di['mod_service']('Invoice');
            if (!$alreadyPaid && !$invoiceService->isInvoiceTypeDeposit($invoice)) {
                if (!$invoice->approved) {
                    $invoiceService->approveInvoice($invoice, ['use_credits' => false]);
                }
                $invoiceService->payInvoiceWithCredits($invoice);
            }
        });
    }

    private function processWebhookEvent($api_admin, Model_Transaction $tx, array $data, int $gateway_id): void
    {
        // ClientFence core patch (security S-4): reprocessing must preserve the webhook's recorded payment.
        if ($tx->status === Model_Transaction::STATUS_PROCESSED) {
            return;
        }

        $rawBody = $data['http_raw_post_data'] ?? '';
        $sigHeader = $data['server']['HTTP_STRIPE_SIGNATURE'] ?? '';
        $webhookSecret = $this->config['test_mode']
            ? ($this->config['test_webhook_secret'] ?? '')
            : ($this->config['webhook_secret'] ?? '');

        // Webhook events credit funds and mark invoices paid based on their
        // contents, so a verified signature is mandatory. Without a signing
        // secret configured there is no way to distinguish a genuine Stripe
        // event from a forged one, so refuse to process the event at all
        // rather than trusting an unsigned payload.
        if (empty($webhookSecret)) {
            throw new ClientFence\Exception('Stripe webhook signing secret is not configured');
        }
        if (empty($sigHeader)) {
            throw new ClientFence\Exception('Missing Stripe-Signature header');
        }

        try {
            $event = Stripe\Webhook::constructEvent($rawBody, $sigHeader, $webhookSecret);
        } catch (UnexpectedValueException) {
            throw new ClientFence\Exception('Invalid Stripe webhook payload');
        } catch (Stripe\Exception\SignatureVerificationException) {
            throw new ClientFence\Exception('Invalid Stripe webhook signature');
        }

        $tx->txn_id = $event->id;
        $tx->txn_status = $event->type;

        // Delete transactions for events we don't handle to keep the
        // transactions list clean. Stripe sends many webhook events per
        // payment cycle (e.g. invoice.created, charge.succeeded) that are
        // not relevant to FOSSBilling.
        if (!in_array($event->type, self::HANDLED_EVENT_TYPES, true)) {
            $this->di['db']->trash($tx);

            return;
        }

        // Each handler returns true to keep the transaction (actual payment
        // processed) or false to delete it (informational event, dedup, or
        // subscription lifecycle change that doesn't represent a payment).
        $keepTransaction = false;

        try {
            // A Stripe account can deliver the same event to multiple webhook
            // endpoints. Only the FOSSBilling gateway which created the Stripe
            // object may process it; otherwise two gateway records configured
            // for one Stripe account can both credit the same payment.
            if (!$this->eventBelongsToGateway($event, $gateway_id)) {
                $this->di['db']->trash($tx);

                return;
            }

            $keepTransaction = match ($event->type) {
                'customer.subscription.created' => $this->handleSubscriptionCreated($api_admin, $tx, $event, $gateway_id),
                'customer.subscription.updated' => $this->handleSubscriptionUpdated($api_admin, $tx, $event),
                'customer.subscription.deleted' => $this->handleSubscriptionDeleted($api_admin, $tx, $event),
                'invoice.payment_succeeded' => $this->handleInvoicePaymentSucceeded($api_admin, $tx, $event, $gateway_id),
                'invoice.paid' => $this->handleInvoicePaymentSucceeded($api_admin, $tx, $event, $gateway_id),
                'invoice.payment_failed' => $this->handleInvoicePaymentFailed($api_admin, $tx, $event),
                'invoice_payment.paid' => $this->handleInvoicePaymentSucceeded($api_admin, $tx, $event, $gateway_id),
                'invoice_payment.failed' => $this->handleInvoicePaymentFailed($api_admin, $tx, $event),
                'payment_intent.succeeded' => $this->handlePaymentIntentSucceededWebhook($api_admin, $tx, $event, $gateway_id),
                'payment_intent.payment_failed' => $this->handlePaymentIntentFailedWebhook($api_admin, $tx, $event),
                'setup_intent.succeeded' => $this->handleSetupIntentSucceededWebhook($api_admin, $tx, $event, $gateway_id),
                'setup_intent.setup_failed' => $this->handleSetupIntentFailedWebhook($api_admin, $tx, $event),
                'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated' => $this->handleDispute($tx, $event, $gateway_id),
            };
        } catch (Stripe\Exception\CardException|Stripe\Exception\InvalidRequestException|Stripe\Exception\AuthenticationException|Stripe\Exception\ApiConnectionException|Stripe\Exception\ApiErrorException $e) {
            $this->logError($e, $tx);

            throw new ClientFence\Exception('There was an error when processing the Stripe webhook');
        }

        if ($keepTransaction) {
            if ($tx->status !== Model_Transaction::STATUS_ERROR) {
                $tx->status = Model_Transaction::STATUS_PROCESSED;
            }
        } else {
            $this->trashUnlessCredited($tx, 'Payment recorded again by another transaction; its account credit was added with this one.');

            return;
        }

        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    /** A duplicate row is removed, unless it added the account credit (a retried payment keeps the credit on its first row). */
    private function trashUnlessCredited(Model_Transaction $tx, string $error): void
    {
        // ClientFence core patch: a row whose try added the account credit stays, so the credit keeps its payment.
        if ($this->di['dbal']->fetchOne("SELECT id FROM client_balance WHERE type = 'transaction' AND rel_id = ? LIMIT 1", [$tx->id])) {
            // Only the note: the row keeps its stored payment ID, which finds the credit (the webhook set the event's on $tx).
            $this->di['dbal']->update('`transaction`', ['error' => $error, 'updated_at' => date('Y-m-d H:i:s')], ['id' => $tx->id]);

            return;
        }
        $this->di['db']->trash($tx);
    }

    /** ClientFence core patch: the payment recorded here that a Stripe dispute takes back (by its charge or PaymentIntent). */
    private function disputedPayment(object $dispute, int $gatewayId): ?array
    {
        $charge = is_string($dispute->charge ?? null) ? $dispute->charge : '';
        $intent = is_string($dispute->payment_intent ?? null) ? $dispute->payment_intent : '';
        if ($charge === '' && $intent === '') {
            return null;
        }
        $row = $this->di['dbal']->fetchAssociative(
            'SELECT invoice_id, amount FROM `transaction` WHERE txn_id IN (?, ?) AND gateway_id = ? AND status = ? AND invoice_id IS NOT NULL ORDER BY id LIMIT 1',
            [$charge, $intent, $gatewayId, Model_Transaction::STATUS_PROCESSED]
        );

        return $row === false ? null : $row;
    }

    /**
     * ClientFence core patch: a chargeback, as with PayPal: when Stripe takes the disputed funds, the payment is refunded
     * on its invoice and the services it renewed go back by their period; funds returned (a won dispute) leave a note.
     */
    private function handleDispute(object $tx, object $event, int $gatewayId): bool
    {
        // Stripe resends an event until it is answered: it counts once.
        if ($this->di['dbal']->fetchOne('SELECT id FROM `transaction` WHERE txn_id = ? AND gateway_id = ? AND status = ? AND id != ?', [$event->id, $gatewayId, Model_Transaction::STATUS_PROCESSED, (int) $tx->id]) !== false) {
            return false;
        }
        $dispute = $event->data->object;
        $payment = $this->disputedPayment($dispute, $gatewayId) ?? throw new ClientFence\Exception('Disputed Stripe payment not found');
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $payment['invoice_id'], 'Invoice not found');
        $service = $this->di['mod_service']('Invoice');
        $tx->invoice_id = $invoice->id;
        if ($event->type === 'charge.dispute.funds_reinstated') {
            $tx->note = sprintf('Stripe returned the funds of dispute %s (the dispute was won): check invoice #%d.', $dispute->id, $invoice->id);
            $service->addNote($invoice, $tx->note);
        } elseif (strtoupper((string) $dispute->currency) !== strtoupper((string) $invoice->currency)) {
            $tx->note = sprintf('Stripe dispute %s must be settled by hand: it is not in the invoice currency.', $dispute->id);
            $service->addNote($invoice, $tx->note);
        } else {
            $amount = min($this->getAmountFromMinorUnits((int) $dispute->amount, (string) $dispute->currency), (float) $payment['amount']);
            $tx->note = $service->chargeback($invoice, $amount, sprintf('Stripe dispute %s of payment %s.', $dispute->id, $dispute->charge));
        }

        return true;
    }

    private function eventBelongsToGateway(object $event, int $gatewayId): bool
    {
        $stripeObject = $event->data->object ?? null;
        if (!is_object($stripeObject)) {
            return false;
        }
        if (str_starts_with((string) ($event->type ?? ''), 'charge.dispute.')) {
            return $this->disputedPayment($stripeObject, $gatewayId) !== null;
        }

        $eventGatewayId = $this->getGatewayIdFromStripeObject($stripeObject);

        // Older Stripe objects predate gateway_id metadata. Resolve them via
        // their local invoice/subscription association so upgrades do not
        // break in-flight payments or existing recurring subscriptions.
        $eventGatewayId ??= $this->getInvoiceGatewayId($stripeObject->metadata->invoice_id ?? null);

        if ($eventGatewayId === null && str_starts_with((string) ($event->type ?? ''), 'customer.subscription.')) {
            $eventGatewayId = $this->getLocalSubscriptionGatewayId($stripeObject->id ?? null);
        }

        if ($eventGatewayId === null && str_starts_with((string) ($event->type ?? ''), 'invoice')) {
            $stripeInvoice = $this->resolveStripeInvoice($stripeObject);
            $subscriptionId = $this->extractSubscriptionId($stripeInvoice);
            if ($subscriptionId !== null) {
                $eventGatewayId = $this->getLocalSubscriptionGatewayId($subscriptionId);
                if ($eventGatewayId === null) {
                    $stripeSubscription = $this->stripe->subscriptions->retrieve($subscriptionId, []);
                    $eventGatewayId = $this->getGatewayIdFromStripeObject($stripeSubscription)
                        ?? $this->getInvoiceGatewayId($stripeSubscription->metadata->invoice_id ?? null);
                }
            }
        }

        return $eventGatewayId === $gatewayId;
    }

    private function getGatewayIdFromStripeObject(object $stripeObject): ?int
    {
        $gatewayId = $stripeObject->metadata->gateway_id
            ?? $stripeObject->parent->subscription_details->metadata->gateway_id
            ?? $stripeObject->subscription_details->metadata->gateway_id
            ?? $stripeObject->lines->data[0]->metadata->gateway_id
            ?? null;

        return is_numeric($gatewayId) && (int) $gatewayId > 0 ? (int) $gatewayId : null;
    }

    private function getInvoiceGatewayId(mixed $invoiceId): ?int
    {
        if (!is_numeric($invoiceId) || (int) $invoiceId <= 0) {
            return null;
        }

        $gatewayId = $this->di['dbal']->fetchOne(
            'SELECT gateway_id FROM invoice WHERE id = :id',
            ['id' => (int) $invoiceId]
        );

        return is_numeric($gatewayId) && (int) $gatewayId > 0 ? (int) $gatewayId : null;
    }

    private function getLocalSubscriptionGatewayId(mixed $subscriptionId): ?int
    {
        if (!is_string($subscriptionId) || $subscriptionId === '') {
            return null;
        }

        $gatewayId = $this->di['dbal']->fetchOne(
            'SELECT pay_gateway_id FROM subscription WHERE sid = :sid',
            ['sid' => $subscriptionId]
        );

        return is_numeric($gatewayId) && (int) $gatewayId > 0 ? (int) $gatewayId : null;
    }

    private function handleSubscriptionCreated($api_admin, Model_Transaction $tx, object $event, int $gateway_id): bool
    {
        $stripeSubscription = $event->data->object;
        $invoiceId = $stripeSubscription->metadata->invoice_id ?? null;
        $clientId = $stripeSubscription->metadata->client_id ?? null;

        if (!$invoiceId || !$clientId) {
            return false;
        }

        $tx->invoice_id = (int) $invoiceId;

        // Subscription record is now created inline by processSetupIntent and
        // handleSetupIntentSucceededWebhook. This handler only serves as a
        // fallback if those flows didn't run (e.g. subscription created outside
        // FOSSBilling). Use the shared helper to avoid duplication.
        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $invoiceId);
        $this->createOrUpdateSubscription($api_admin, $invoice, $stripeSubscription, $gateway_id);

        return false;
    }

    private function handleSubscriptionUpdated($api_admin, Model_Transaction $tx, object $event): bool
    {
        $stripeSubscription = $event->data->object;

        $status = ($stripeSubscription->cancel_at_period_end ?? false)
            ? ClientFence\Mod\Invoice\ServiceSubscription::STATUS_PENDING_CANCELLATION
            : match ($stripeSubscription->status) {
                'active' => 'active',
                'trialing' => 'active',
                'past_due' => 'active',
                default => 'canceled',
            };

        try {
            $this->updateSubscriptionStatusFromGateway($api_admin, $stripeSubscription->id, $status);
        } catch (Exception $e) {
            if (DEBUG) {
                error_log('Stripe subscription updated webhook: ' . $e->getMessage());
            }
        }

        return false;
    }

    private function handleSubscriptionDeleted($api_admin, Model_Transaction $tx, object $event): bool
    {
        $stripeSubscription = $event->data->object;
        $subscriptionService = $this->di['mod_service']('Invoice', 'Subscription');
        $subscriptionId = $subscriptionService->findIdBySid($stripeSubscription->id);
        if ($subscriptionId === null) {
            return false;
        }

        $subscriptionService->finalizeCancellationFromGateway($subscriptionId);

        return false;
    }

    private function handleInvoicePaymentSucceeded($api_admin, Model_Transaction $tx, object $event, int $gateway_id): bool
    {
        $stripeInvoice = $this->resolveStripeInvoice($event->data->object);

        $subscriptionId = $this->extractSubscriptionId($stripeInvoice);

        if ($stripeInvoice === null || $subscriptionId === null) {
            return false;
        }

        // Those events can arrive concurrently, so the dedup below has to be held under a lock.
        return $this->withStripeObjectLock(
            $stripeInvoice->id,
            $gateway_id,
            function () use ($api_admin, $tx, $stripeInvoice, $subscriptionId): bool {
                if (!$this->handleInvoicePaymentSucceededUnderLock($api_admin, $tx, $stripeInvoice, $subscriptionId)) {
                    return false;
                }
                // ClientFence core patch (CF-291): processed before the lock is released, so a second event for this Stripe
                // invoice finds the payment done (it was written after, by processWebhookEvent()).
                $tx->status = Model_Transaction::STATUS_PROCESSED;
                $tx->updated_at = date('Y-m-d H:i:s');
                $this->di['db']->store($tx);

                return true;
            }
        );
    }

    private function handleInvoicePaymentSucceededUnderLock($api_admin, Model_Transaction $tx, object $stripeInvoice, string $subscriptionId): bool
    {
        // Dedup: Stripe sends both invoice.payment_succeeded and invoice.paid for
        // the same payment. Use the Stripe invoice ID as the shared natural key so
        // whichever event arrives second sees the first is already processing/done.
        $tx->txn_id = $stripeInvoice->id;
        // ClientFence core patch (CF-291): a claim older than claimForProcessing() allows is a stopped worker's: it does not
        // block a fresh delivery, which then records the payment (credited() finds a credit that row already added).
        $existing = $this->di['db']->findOne(
            'Transaction',
            'txn_id = :txn_id AND id != :id AND (status = :s2 OR (status = :s1 AND updated_at > :stale))',
            [':txn_id' => $stripeInvoice->id, ':s1' => Model_Transaction::STATUS_PROCESSING, ':s2' => Model_Transaction::STATUS_PROCESSED, ':id' => $tx->id, ':stale' => date('Y-m-d H:i:s', time() - ClientFence\Mod\Invoice\ServiceTransaction::PROCESSING_RECOVERY_TIMEOUT)]
        );
        if ($existing instanceof Model_Transaction) {
            return false;
        }

        $stripeSubscription = $this->stripe->subscriptions->retrieve($subscriptionId, []);
        $invoiceId = $stripeSubscription->metadata->invoice_id ?? null;
        $clientId = $stripeSubscription->metadata->client_id ?? null;

        if (!$clientId) {
            return false;
        }

        // Link the transaction to the invoice as early as possible so the
        // association survives any early return or failure further below.
        // ClientFence core patch (CF-291): a row run again keeps the renewal invoice it was linked to (checked below).
        if ($invoiceId && !$tx->invoice_id) {
            $tx->invoice_id = (int) $invoiceId;
            $this->di['db']->store($tx);
        }

        $billingReason = (string) ($stripeInvoice->billing_reason ?? '');
        $isInitialPayment = $billingReason === 'subscription_create';

        if ($invoiceId) {
            $existingInvoice = $this->di['db']->findOne('Invoice', 'id = :id', [':id' => (int) $invoiceId]);
            if ($existingInvoice instanceof Model_Invoice) {
                // ClientFence core patch (0.8.9 port): renewal metadata still names the paid first invoice.
                if ($existingInvoice->status === Model_Invoice::STATUS_PAID && ($isInitialPayment || $billingReason === '')) {
                    $isInitialPayment = true;
                }
                // ClientFence core patch (security S-3): the initial payment was credited before its invoice was refunded.
                if ($isInitialPayment && $existingInvoice->status === Model_Invoice::STATUS_REFUNDED) {
                    return false;
                }
                // Fallback: billing_reason inconclusive but original invoice still unpaid.
                if (!$isInitialPayment && $existingInvoice->status === Model_Invoice::STATUS_UNPAID) {
                    $isInitialPayment = true;
                }
            }
        }

        $bd = [
            'id' => $clientId,
            'amount' => $this->getAmountFromMinorUnits(
                (int) ($stripeInvoice->amount_paid ?? 0),
                (string) ($stripeInvoice->currency ?? '')
            ),
            'description' => $isInitialPayment
                ? 'Stripe subscription initial payment ' . $stripeInvoice->id
                : 'Stripe subscription recurring payment ' . $stripeInvoice->id,
            'type' => 'transaction',
            'rel_id' => $tx->id,
        ];

        $transactionService = $this->di['mod_service']('Invoice', 'Transaction');
        if (!$transactionService->claimForProcessing($tx->id)) {
            return false;
        }

        // ClientFence core patch (CF-291): the bean keeps the claim and its time; stored with its old status, it undid it.
        $tx->status = Model_Transaction::STATUS_PROCESSING;
        $tx->updated_at = date('Y-m-d H:i:s');
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;
        $tx->amount = $bd['amount'];
        $tx->currency = strtoupper((string) ($stripeInvoice->currency ?? ''));
        $this->di['db']->store($tx);

        if (!$this->credited($tx)) {
            $api_admin->client_balance_add_funds($bd);
        }

        $invoiceService = $this->di['mod_service']('Invoice');

        if ($isInitialPayment && $invoiceId) {
            $invoiceModel = $this->di['db']->getExistingModelById('Invoice', (int) $invoiceId);

            if ($invoiceModel->status !== Model_Invoice::STATUS_PAID && !$invoiceService->isInvoiceTypeDeposit($invoiceModel)) {
                if (!$invoiceModel->approved) {
                    $invoiceService->approveInvoice($invoiceModel, ['use_credits' => false]);
                }
                $invoiceService->payInvoiceWithCredits($invoiceModel);
            }
        } else {
            // ClientFence core patch (CF-291): a run of this payment that stopped after paying its renewal invoice (its row is
            // linked to it before the payment) is finished here; a second run made and paid the next period's invoice too.
            $renewed = $this->di['dbal']->fetchOne('SELECT t.invoice_id FROM `transaction` t JOIN invoice i ON i.id = t.invoice_id WHERE t.txn_id = ? AND t.invoice_id <> ? AND i.status = ? LIMIT 1', [$stripeInvoice->id, (int) $invoiceId, Model_Invoice::STATUS_PAID]);
            if ($renewed) {
                $tx->invoice_id = (int) $renewed;

                return true;
            }
            try {
                $renewalInvoice = $invoiceService->generateRenewalInvoiceForSubscriptionPayment(
                    $stripeSubscription->id,
                    (int) $clientId
                );
            } catch (\ClientFence\SiteUnavailableException $e) {
                // ClientFence core patch: the credit waits for that order's next renewal; it pays no other invoice.
                $this->di['logger']->warning('%s: Stripe subscription payment %s of %s %s kept as account credit of client #%s.', $e->getMessage(), $stripeInvoice->id, $tx->amount, $tx->currency, $clientId);

                return true;
            }

            if ($renewalInvoice instanceof Model_Invoice) {
                $tx->invoice_id = $renewalInvoice->id;
                $this->di['db']->store($tx);
                if (!$invoiceService->isInvoiceTypeDeposit($renewalInvoice)) {
                    $invoiceService->payInvoiceWithCredits($renewalInvoice);
                }
            } else {
                $api_admin->invoice_batch_pay_with_credits(['client_id' => $clientId]);
            }
        }

        return true;
    }

    private function handleInvoicePaymentFailed($api_admin, Model_Transaction $tx, object $event): bool
    {
        // ClientFence core patch: failed invoices may be retried; subscription events report the actual status. As
        // WHMCS's gateway log, each failed renewal attempt is kept (invoice_payment.failed reports the same attempt).
        $stripeInvoice = $event->data->object;
        if ($event->type !== 'invoice.payment_failed' || $this->extractSubscriptionId($stripeInvoice) === null) {
            return false;
        }
        $tx->status = Model_Transaction::STATUS_ERROR;
        $tx->error = sprintf('Stripe subscription payment failed (Stripe invoice %s, attempt %d); Stripe retries it.', $stripeInvoice->id, (int) ($stripeInvoice->attempt_count ?? 0));

        return true;
    }

    private function updateSubscriptionStatusFromGateway($api_admin, string $subscriptionId, string $status): void
    {
        $subscription = $api_admin->invoice_subscription_get(['sid' => $subscriptionId]);
        $subscriptionService = $this->di['mod_service']('Invoice', 'Subscription');
        $subscriptionService->updateStatusFromGateway((int) $subscription['id'], $status);
    }

    /**
     * Handle payment_intent.succeeded webhook for one-time payments.
     *
     * Provides reliability when the customer doesn't return via the redirect
     * flow (e.g. browser closed). Includes dedup so it's safe to receive this
     * event even if the redirect already processed the payment.
     */
    private function handlePaymentIntentSucceededWebhook($api_admin, Model_Transaction $tx, object $event, int $gateway_id): bool
    {
        $paymentIntent = $event->data->object;
        $this->rememberPaidCard($paymentIntent, (int) ($paymentIntent->metadata->client_id ?? 0));

        return $this->withStripeObjectLock(
            $paymentIntent->id,
            $gateway_id,
            fn (): bool => $this->handlePaymentIntentSucceededWebhookUnderLock($tx, $paymentIntent, $gateway_id),
            // ClientFence core patch: while the return path still pays the invoice (order activation can outlast the lock wait), its transaction is this payment, so this webhook is dropped as a duplicate.
            fn (): bool => $this->di['db']->findOne(
                'Transaction',
                'txn_id = :txn_id AND gateway_id = :gateway_id AND id != :id AND status IN (:s1, :s2, :s3)',
                [
                    ':txn_id' => $paymentIntent->id,
                    ':gateway_id' => $gateway_id,
                    ':id' => $tx->id,
                    ':s1' => Model_Transaction::STATUS_RECEIVED,
                    ':s2' => Model_Transaction::STATUS_PROCESSING,
                    ':s3' => Model_Transaction::STATUS_PROCESSED,
                ]
            ) instanceof Model_Transaction
        );
    }

    private function handlePaymentIntentSucceededWebhookUnderLock(Model_Transaction $tx, object $paymentIntent, int $gateway_id): bool
    {
        // Set transaction metadata from the PaymentIntent
        $tx->txn_id = $paymentIntent->id;
        $tx->txn_status = $paymentIntent->status;
        $tx->amount = $this->getAmountFromMinorUnits($paymentIntent->amount, $paymentIntent->currency);
        $tx->currency = $paymentIntent->currency;
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;

        // Dedup: skip if already processed or currently being processed via
        // the redirect flow. The redirect transaction stores txn_id = PaymentIntent ID.
        // We check both PROCESSING and PROCESSED to catch the race where the
        // redirect flow is mid-processing when the webhook arrives.
        $existing = $this->di['db']->findOne(
            'Transaction',
            'txn_id = :txn_id AND gateway_id = :gateway_id AND id != :id AND status IN (:s1, :s2)',
            [
                ':txn_id' => $paymentIntent->id,
                ':gateway_id' => $gateway_id,
                ':id' => $tx->id,
                ':s1' => Model_Transaction::STATUS_PROCESSING,
                ':s2' => Model_Transaction::STATUS_PROCESSED,
            ]
        );
        if ($existing instanceof Model_Transaction) {
            $tx->invoice_id = $existing->invoice_id;

            return false;
        }

        // Link transaction to the invoice from PaymentIntent metadata.
        // PaymentIntents created internally by Stripe Subscriptions don't
        // carry FOSSBilling metadata — those are handled via invoice events.
        $invoiceId = $paymentIntent->metadata->invoice_id ?? null;
        $clientId = $paymentIntent->metadata->client_id ?? null;

        if (!$invoiceId && !$clientId) {
            // This is a subscription-internal PaymentIntent, not a one-time
            // payment from FOSSBilling. Skip it — the invoice_payment.paid
            // or invoice.payment_succeeded webhook handles subscription payments.
            return false;
        }

        if ($invoiceId) {
            $tx->invoice_id = (int) $invoiceId;
        }

        // Persist the PaymentIntent ID while the lock is held so a redirect
        // waiting on the same key observes this transaction after release.
        $this->di['db']->store($tx);

        if ($paymentIntent->status !== 'succeeded') {
            return false;
        }
        // ClientFence core patch: a bank debit that was clearing has cleared (Invoice/PendingPayments.php).
        $this->settleClearing($paymentIntent, $tx);

        $invoice = $invoiceId ? $this->di['db']->getExistingModelById('Invoice', (int) $invoiceId) : null;

        // Delegate to the shared payment processing logic
        $this->applyOneTimePayment($tx, $invoice, $paymentIntent);

        return true;
    }

    private function paidByAnother(Model_Transaction $tx, int $invoiceId): bool
    {
        return $this->di['dbal']->fetchOne('SELECT 1 FROM `transaction` WHERE invoice_id = ? AND id <> ? AND status = ? LIMIT 1', [$invoiceId, $tx->id, Model_Transaction::STATUS_PROCESSED]) !== false;
    }

    /** ClientFence core patch: a Stripe payment is credited once: a retry is a new transaction, and the one that credited it may have failed after. */
    private function credited(Model_Transaction $tx): bool
    {
        return (bool) $this->di['dbal']->fetchOne("SELECT b.id FROM client_balance b JOIN `transaction` t ON t.id = b.rel_id WHERE b.type = 'transaction' AND (t.id = ? OR (t.txn_id = ? AND t.txn_id <> '' AND t.gateway_id = ?)) LIMIT 1", [$tx->id, (string) $tx->txn_id, $tx->gateway_id]);
    }

    private function withStripeObjectLock(string $objectId, int $gatewayId, callable $callback, ?callable $isDuplicate = null): mixed
    {
        $lockName = 'fb:stripe:' . substr(hash('sha256', $gatewayId . ':' . $objectId), 0, 54);
        $waitStartedAt = hrtime(true);
        $acquired = (int) $this->di['dbal']->fetchOne(
            'SELECT GET_LOCK(:lock_name, 10)',
            ['lock_name' => $lockName]
        );

        if ($acquired !== 1) {
            $waitDurationMs = (hrtime(true) - $waitStartedAt) / 1_000_000;
            // \ClientFence\Log::__call() vsprintf()s the message against the remaining arguments,
            // so pass the placeholders positionally rather than pre-formatting the string.
            $this->di['logger']->warning(
                'Timed out after %.1f ms waiting for Stripe object lock %s',
                $waitDurationMs,
                $lockName
            );

            // The handler's false drops the transaction (processWebhookEvent()).
            if ($isDuplicate !== null && $isDuplicate()) {
                return false;
            }

            throw new ClientFence\Exception('Timed out waiting to process this Stripe payment');
        }

        try {
            return $callback();
        } finally {
            $this->di['dbal']->fetchOne('SELECT RELEASE_LOCK(:lock_name)', ['lock_name' => $lockName]);
        }
    }

    private function handlePaymentIntentFailedWebhook($api_admin, Model_Transaction $tx, object $event): bool
    {
        $paymentIntent = $event->data->object;
        // ClientFence core patch: a subscription's own PaymentIntent is kept by invoice.payment_failed; a one-time
        // payment's failure is kept on its invoice with Stripe's answer, as WHMCS's gateway log.
        $invoiceId = $paymentIntent->metadata->invoice_id ?? null;
        if (!$invoiceId && !($paymentIntent->metadata->client_id ?? null)) {
            return false;
        }
        if ($invoiceId) {
            $tx->invoice_id = (int) $invoiceId;
        }
        $tx->txn_id = $paymentIntent->id;
        $tx->txn_status = $paymentIntent->status;
        $tx->status = Model_Transaction::STATUS_ERROR;
        $tx->error = $this->failureReason($paymentIntent);
        // ClientFence core patch: a bank debit that was clearing failed: the invoice is unpaid again, and an automatic one emails the client.
        if ($this->settleClearing($paymentIntent, $tx) && $invoiceId && ($paymentIntent->metadata->auto_pay ?? '') === '1') {
            $invoice = $this->di['db']->load('Invoice', (int) $invoiceId);
            $method = $paymentIntent->last_payment_error->payment_method ?? null;
            if ($invoice instanceof Model_Invoice) {
                ClientFence\Mod\Invoice\SavedCards::emailDebitFailure($this->di, $invoice, is_object($method) ? $this->cardLabel($method) : '', (string) $tx->error);
            }
        }

        return true;
    }

    /** ClientFence: Stripe answered for a payment still clearing (Invoice\PendingPayments): true when there was one. */
    private function settleClearing(object $paymentIntent, Model_Transaction $tx): bool
    {
        return $this->di['dbal']->executeStatement(
            "UPDATE `transaction` SET txn_status = ?, updated_at = ? WHERE txn_id = ? AND gateway_id = ? AND id <> ? AND status = 'received' AND txn_status = 'processing'",
            [(string) $paymentIntent->status, date('Y-m-d H:i:s'), (string) $paymentIntent->id, (int) $tx->gateway_id, (int) $tx->id]
        ) > 0;
    }

    /**
     * Handle setup_intent.succeeded webhook for subscription creation.
     *
     * Provides reliability when the customer doesn't return via the redirect
     * flow. Uses the subscription creation idempotency key to prevent
     * duplicates if the redirect also fires.
     */
    private function handleSetupIntentSucceededWebhook($api_admin, Model_Transaction $tx, object $event, int $gateway_id): bool
    {
        $setupIntent = $event->data->object;

        // ClientFence core patch: a row that credited keeps its stored charge id, not the event id, so a later notice of the charge finds the credit.
        $tx->txn_id = $this->credited($tx) ? $this->di['dbal']->fetchOne('SELECT txn_id FROM `transaction` WHERE id = ?', [$tx->id]) : $setupIntent->id;
        $tx->txn_status = $setupIntent->status;

        if ($setupIntent->status !== 'succeeded') {
            $tx->status = Model_Transaction::STATUS_ERROR;
            $tx->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($tx);

            return false;
        }

        // Dedup: skip if already processed or being processed via the redirect flow.
        $existing = $this->di['db']->findOne(
            'Transaction',
            'txn_id = :txn_id AND status IN (:s1, :s2)',
            [':txn_id' => $setupIntent->id, ':s1' => Model_Transaction::STATUS_PROCESSING, ':s2' => Model_Transaction::STATUS_PROCESSED]
        );
        if ($existing instanceof Model_Transaction) {
            $tx->invoice_id = $existing->invoice_id;

            return false;
        }

        $invoiceId = $setupIntent->metadata->invoice_id ?? null;
        if (!$invoiceId) {
            return false;
        }

        $tx->invoice_id = (int) $invoiceId;
        $this->di['db']->store($tx);

        $invoice = $this->di['db']->getExistingModelById('Invoice', (int) $invoiceId);
        $customerId = $this->resolveSubscriptionCustomerId($setupIntent, $invoice);
        $priceId = $this->resolveSubscriptionPriceId($setupIntent, $invoice);

        if ($this->di['dbal']->fetchOne('SELECT status FROM invoice WHERE id = ?', [$invoice->id]) === Model_Invoice::STATUS_PAID) {
            // ClientFence core patch: a failed webhook row whose credit paid the invoice stays failed when another row is the payment (processWebhookEvent keeps it with a note).
            if ($this->credited($tx) && $this->paidByAnother($tx, (int) $invoice->id)) {
                return false;
            }
            $tx->status = Model_Transaction::STATUS_PROCESSED;
            $tx->error = 'The invoice was already paid; no subscription was started.';
            $tx->updated_at = date('Y-m-d H:i:s');
            $this->di['db']->store($tx);

            return true;
        }

        // createStripeSubscription uses an idempotency key based on the
        // invoice ID, so this is safe even if the redirect flow races.
        // If both fire simultaneously, Stripe returns the same subscription
        // to the first and a "concurrent request" error to the second.
        try {
            $subscription = $this->createStripeSubscription($customerId, $priceId, $setupIntent, $invoice);
        } catch (Stripe\Exception\ApiErrorException $e) {
            // Only treat idempotency conflicts as the expected race with the
            // redirect flow; rethrow all other API errors (card declined, auth
            // failures, etc.) so they surface to the caller.
            if ($e->getStripeCode() !== 'idempotency_key_in_use') {
                throw $e;
            }

            if (DEBUG) {
                error_log('Stripe setup_intent webhook: subscription creation deferred to redirect flow: ' . $e->getMessage());
            }

            return false;
        }

        $tx->s_id = $subscription->id;
        $tx->s_period = $this->getSubscriptionPeriodForInvoice($invoice);
        $tx->currency = $invoice->currency;
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);

        // Create the FOSSBilling subscription record immediately.
        $this->createOrUpdateSubscription($api_admin, $invoice, $subscription, $gateway_id);

        // Process the initial payment immediately so the invoice is paid
        // even if the redirect flow hasn't completed yet.
        $this->processInitialSubscriptionPayment($api_admin, $tx, $invoice, $subscription);

        return true;
    }

    private function handleSetupIntentFailedWebhook($api_admin, Model_Transaction $tx, object $event): bool
    {
        $setupIntent = $event->data->object;
        $tx->txn_id = $setupIntent->id;
        $tx->txn_status = $setupIntent->status;
        $tx->status = Model_Transaction::STATUS_ERROR;
        $tx->error = 'Setup Intent failed via webhook';

        return true;
    }

    /**
     * Create a FOSSBilling subscription record from a Stripe subscription.
     * Called from the redirect flow and webhook handler so the subscription
     * appears immediately, without depending on the customer.subscription.created
     * webhook event.
     */
    private function createOrUpdateSubscription($api_admin, Model_Invoice $invoice, object $subscription, int $gateway_id): void
    {
        $existing = $this->di['db']->findOne('Subscription', 'sid = :sid', [':sid' => $subscription->id]);
        if ($existing instanceof Model_Subscription) {
            return;
        }

        $sd = [
            'client_id' => $invoice->client_id,
            'gateway_id' => $gateway_id,
            'currency' => strtoupper($invoice->currency),
            'sid' => $subscription->id,
            'status' => 'active',
            'period' => $this->getSubscriptionPeriodForInvoice($invoice),
            'amount' => $this->getAmountFromMinorUnits($this->getAmountInCents($invoice), $invoice->currency),
            'rel_type' => 'invoice',
            'rel_id' => $invoice->id,
        ];

        try {
            $api_admin->invoice_subscription_create($sd);
        } catch (Exception $e) {
            if (DEBUG) {
                error_log('Failed to create ClientFence subscription for ' . $subscription->id . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Shared logic for applying a one-time payment to a client balance and
     * invoice. Used by both the redirect flow (processPaymentIntent) and the
     * payment_intent.succeeded webhook handler.
     */
    private function applyOneTimePayment(Model_Transaction $tx, ?Model_Invoice $invoice, object $charge): void
    {
        // Reload the invoice from the database to get the freshest status.
        // This narrows the TOCTOU race window when the redirect flow and
        // webhook process the same payment concurrently.
        if ($invoice instanceof Model_Invoice) {
            $fresh = $this->di['db']->findOne('Invoice', 'id = :id', [':id' => $invoice->id]);
            if ($fresh instanceof Model_Invoice) {
                $invoice = $fresh;
            }
        }

        $invoiceService = $this->di['mod_service']('Invoice');

        $transactionService = $this->di['mod_service']('Invoice', 'Transaction');
        if (!$transactionService->claimForProcessing((int) $tx->id)) {
            return;
        }

        $tx->status = Model_Transaction::STATUS_PROCESSING;

        $clientService = $this->di['mod_service']('client');
        $client = $invoice
            ? $this->di['db']->getExistingModelById('Client', $invoice->client_id)
            : $this->getClientFromTransaction($tx, $charge);

        if ($invoice) {
            $expected = $invoiceService->getBalanceDue($invoice);

            try {
                $invoiceService->validatePaymentAmount((float) $tx->amount, $expected, $invoice);
            } catch (ClientFence\Exception $e) {
                $tx->status = Model_Transaction::STATUS_ERROR;
                $tx->error = $e->getMessage();
                $tx->updated_at = date('Y-m-d H:i:s');
                $this->di['db']->store($tx);

                throw $e;
            }
        }

        $alreadyPaid = $invoice instanceof Model_Invoice && $invoice->status === Model_Invoice::STATUS_PAID;
        $bd = [
            'amount' => $tx->amount,
            'description' => 'Stripe transaction ' . $charge->id . ($alreadyPaid ? ' (invoice already paid)' : ''),
            'type' => 'transaction',
            'rel_id' => $tx->id,
        ];

        if (!$this->credited($tx)) {
            $clientService->addFunds($client, $bd['amount'], $bd['description'], $bd);
        }

        if (!$alreadyPaid) {
            if ($tx->invoice_id && $invoice instanceof Model_Invoice && !$invoiceService->isInvoiceTypeDeposit($invoice)) {
                if (!$invoice->approved) {
                    $invoiceService->approveInvoice($invoice, ['use_credits' => false]);
                }
                $invoiceService->payInvoiceWithCredits($invoice);
            } elseif ($tx->invoice_id && $invoice instanceof Model_Invoice && $invoiceService->isInvoiceTypeDeposit($invoice)) {
                $invoiceService->markAsPaid($invoice);
            } elseif (!$tx->invoice_id) {
                $invoiceService->doBatchPayWithCredits(['client_id' => $client->id]);
            }
        }

        $tx->status = Model_Transaction::STATUS_PROCESSED;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    /**
     * Resolve the event payload to a Stripe invoice object.
     *
     * Handles both legacy invoice events (where data.object is already an
     * invoice) and the newer invoice_payment events introduced in API version
     * 2026-06-24, where data.object is an invoice_payment that references the
     * invoice by ID and does not embed subscription/billing_reason fields.
     *
     * @return object|null The full Stripe invoice object, or null on failure
     */
    private function resolveStripeInvoice(object $paymentObject): ?object
    {
        if (($paymentObject->object ?? '') === 'invoice_payment') {
            if (empty($paymentObject->invoice)) {
                return null;
            }

            return $this->stripe->invoices->retrieve($paymentObject->invoice, []);
        }

        return $paymentObject;
    }

    /**
     * Extract the subscription ID from a Stripe invoice object.
     *
     * Handles both the legacy API (where subscription is a top-level field)
     * and API version 2026-06-24+ (where it moved to parent.subscription_details).
     *
     * @param object|null $stripeInvoice The invoice object from Stripe
     *
     * @return string|null The subscription ID (e.g. sub_123), or null if not found
     */
    private function extractSubscriptionId(?object $stripeInvoice): ?string
    {
        if ($stripeInvoice === null) {
            return null;
        }

        // Legacy API: top-level subscription field
        if (!empty($stripeInvoice->subscription)) {
            return $stripeInvoice->subscription;
        }

        // New API (2026-06-24+): nested under parent.subscription_details
        if (!empty($stripeInvoice->parent->subscription_details->subscription)) {
            return $stripeInvoice->parent->subscription_details->subscription;
        }

        // Fallback: check line items for subscription reference
        if (!empty($stripeInvoice->lines->data[0]->parent->subscription_item_details->subscription)) {
            return $stripeInvoice->lines->data[0]->parent->subscription_item_details->subscription;
        }

        return null;
    }

    private function escapeStripeSearchValue(string $value): string
    {
        return str_replace(['\\', '\''], ['\\\\', '\\\''], $value);
    }

    /**
     * Resolve a Stripe customer ID for this invoice's client, preferring a
     * locally cached ID over asking Stripe - see the class-level fix this
     * belongs to (#4228/#4231) for why: two callers each re-deriving the
     * same customer via Stripe's Search API, which is only eventually
     * consistent, could mint duplicate customers under a race (webhook vs.
     * redirect, a reloaded checkout page, a duplicate tab), which then
     * submit mismatched parameters under the same subscription idempotency
     * key and get a hard idempotency_error.
     */
    private function getOrCreateCustomer(Model_Invoice $invoice): string
    {
        $gatewayId = (int) $this->config['gateway_id'];
        $clientId = (int) $invoice->client_id;
        $testMode = (bool) $this->config['test_mode'];

        $cached = $this->di['em']->getRepository(PayGatewayCustomer::class)
            ->findOneByGatewayAndClient($gatewayId, $clientId, $testMode);
        if ($cached instanceof PayGatewayCustomer) {
            return $cached->getExternalCustomerId();
        }

        $customerId = $this->resolveCustomerIdFromStripe($invoice);

        return $this->cacheGatewayCustomer($gatewayId, $clientId, $testMode, $customerId);
    }

    /**
     * Resolve a Stripe customer ID for an invoice that isn't cached locally
     * yet - via a one-time Search API lookup (so a buyer who already has a
     * Stripe customer from before this cache existed doesn't get a second
     * one created for them), falling back to creating a new customer. Only
     * ever reached on a cache miss, so the Search API's eventual
     * consistency isn't a steady-state concern here the way it was when
     * every checkout depended on it for dedup.
     */
    private function resolveCustomerIdFromStripe(Model_Invoice $invoice): string
    {
        $validatedEmail = filter_var($invoice->buyer_email, FILTER_VALIDATE_EMAIL);

        if ($validatedEmail !== false) {
            $customers = $this->stripe->customers->search([
                'query' => "email:'" . $this->escapeStripeSearchValue($validatedEmail) . "'",
                'limit' => 1,
            ]);

            if (count($customers->data) > 0) {
                return $customers->data[0]->id;
            }
        }

        return $this->stripe->customers->create([
            'email' => $invoice->buyer_email,
            'name' => trim($invoice->buyer_first_name . ' ' . $invoice->buyer_last_name),
            'address' => [
                'line1' => $invoice->buyer_address,
                'city' => $invoice->buyer_city,
                'state' => $invoice->buyer_state,
                'postal_code' => $invoice->buyer_zip,
                'country' => $invoice->buyer_country,
            ],
        ])->id;
    }

    /**
     * Persist a resolved customer ID so future lookups for this (gateway,
     * client) pair are a local read, and return the ID that ends up
     * cached. Uses its own isolated EntityManager (see
     * newIsolatedEntityManager()) rather than the shared $di['em'] - a
     * unique constraint violation would otherwise leave the EntityManager
     * other callers in this request rely on (e.g. to flush the
     * transaction/invoice being processed) in a closed, unusable state.
     *
     * Two requests for the same (gateway, client, mode) can both miss the
     * cache read in getOrCreateCustomer() and each resolve their own Stripe
     * customer before either persists here. The unique constraint on
     * (pay_gateway_id, client_id, test_mode) stops both rows from existing;
     * the loser re-reads and returns the winner's ID instead of its own, so
     * every caller converges on one customer - the loser's own Stripe
     * customer just ends up orphaned, unused but harmless.
     */
    private function cacheGatewayCustomer(int $gatewayId, int $clientId, bool $testMode, string $externalCustomerId): string
    {
        $em = $this->newIsolatedEntityManager();

        try {
            $record = new PayGatewayCustomer();
            $record->setPayGatewayId($gatewayId);
            $record->setClientId($clientId);
            $record->setTestMode($testMode);
            $record->setExternalCustomerId($externalCustomerId);

            $em->persist($record);
            $em->flush();

            return $externalCustomerId;
        } catch (UniqueConstraintViolationException) {
            // flush() leaves $em itself closed at this point (Doctrine's own
            // behavior on a failed commit) - reads still work fine on a
            // closed EntityManager, only further writes would need
            // newIsolatedEntityManager() to hand out a fresh one.
            /** @var ClientFence\Mod\Invoice\Repository\PayGatewayCustomerRepository $repository */
            $repository = $em->getRepository(PayGatewayCustomer::class);
            $winner = $repository->findOneByGatewayAndClient($gatewayId, $clientId, $testMode);

            return $winner instanceof PayGatewayCustomer ? $winner->getExternalCustomerId() : $externalCustomerId;
        }
    }

    private function createStripeSubscription(string $customerId, string $priceId, Stripe\SetupIntent $setupIntent, Model_Invoice $invoice): Stripe\Subscription
    {
        $subscriptionParams = [
            'customer' => $customerId,
            'items' => [[
                'price' => $priceId,
            ]],
            'default_payment_method' => $setupIntent->payment_method,
            'description' => $this->getInvoiceTitle($invoice),
            'metadata' => [
                'invoice_id' => $invoice->id,
                'client_id' => $invoice->client_id,
                'gateway_id' => (string) $this->config['gateway_id'],
            ],
        ];
        // Hashing the resolved params into the key, like _generateForm() and
        // generateSubscriptionFormUnderLock() do, covers the same invoice
        // producing setup intents with different customers/prices over time
        // (e.g. a stale setup intent's late webhook arriving after a reload
        // already completed checkout with a different one) - reusing a plain
        // invoice-id key across that would hit an idempotency_error instead
        // of the expected/handled idempotency_key_in_use race.
        $idempotencyKey = sprintf(
            'sub_invoice_%d_gateway_%d_%s',
            $invoice->id,
            $this->config['gateway_id'],
            hash('sha256', json_encode($subscriptionParams, JSON_THROW_ON_ERROR))
        );

        return $this->stripe->subscriptions->create($subscriptionParams, ['idempotency_key' => $idempotencyKey]);
    }

    /**
     * Resolve the Stripe customer to subscribe, preferring the customer
     * already attached to the setup intent (set once in
     * _generateSubscriptionForm()) over asking getOrCreateCustomer() again.
     *
     * Both the redirect flow (processSetupIntent) and the webhook flow
     * (handleSetupIntentSucceededWebhook) can run for the same invoice, and
     * createStripeSubscription() relies on both submitting identical
     * parameters under the same idempotency key. getOrCreateCustomer() is
     * safe to call from both now (see its docblock), but reading the ID
     * already sitting on the setup intent both flows already fetched skips
     * a redundant cache lookup for no behavioral difference.
     */
    private function resolveSubscriptionCustomerId(Stripe\SetupIntent $setupIntent, Model_Invoice $invoice): string
    {
        if (!empty($setupIntent->customer)) {
            return is_string($setupIntent->customer) ? $setupIntent->customer : $setupIntent->customer->id;
        }

        return $this->getOrCreateCustomer($invoice);
    }

    /**
     * Resolve the Stripe price to subscribe to, preferring the price ID
     * already stored in the setup intent's metadata (set once in
     * _generateSubscriptionForm()) over asking getOrCreatePriceId() again -
     * see resolveSubscriptionCustomerId() for why that's just avoiding a
     * redundant lookup rather than a correctness requirement.
     */
    private function resolveSubscriptionPriceId(Stripe\SetupIntent $setupIntent, Model_Invoice $invoice): string
    {
        $priceId = $setupIntent->metadata->price_id ?? null;
        if (!empty($priceId)) {
            return $priceId;
        }

        return $this->getOrCreatePriceId($invoice);
    }

    /**
     * Resolve the Stripe price ID for an invoice's product, preferring a
     * locally cached ID (see {@see PayGatewayProduct}) over asking Stripe -
     * for the same reason, and via the same pattern, as
     * {@see getOrCreateCustomer()}.
     */
    private function getOrCreatePriceId(Model_Invoice $invoice): string
    {
        $gatewayId = (int) $this->config['gateway_id'];
        $productName = $this->getInvoiceProductName($invoice);
        $amount = $this->getAmountInCents($invoice);
        $currency = strtolower($invoice->currency);
        // ClientFence core patch: recurring prices must retain the invoice period count.
        [$interval, $count] = $this->convertPeriodToStripe($this->getSubscriptionPeriodForInvoice($invoice));
        $cacheKey = $this->buildProductCacheKey($productName, $currency, $amount, $interval, $count, (bool) $this->config['test_mode']);

        $cached = $this->di['em']->getRepository(PayGatewayProduct::class)
            ->findOneByGatewayAndCacheKey($gatewayId, $cacheKey);
        if ($cached instanceof PayGatewayProduct) {
            return $cached->getExternalPriceId();
        }

        [$externalProductId, $externalPriceId] = $this->resolvePriceFromStripe($productName, $amount, $currency, $interval, $count, $invoice);

        return $this->cacheGatewayProduct($gatewayId, $cacheKey, $productName, $externalProductId, $externalPriceId);
    }

    private function getInvoiceProductName(Model_Invoice $invoice): string
    {
        $invoiceItems = $this->di['db']->getAll(
            'SELECT title FROM invoice_item WHERE invoice_id = :invoice_id',
            [':invoice_id' => $invoice->id]
        );

        if (empty($invoiceItems)) {
            throw new RuntimeException('No invoice items found for invoice ID: ' . $invoice->id);
        }

        return $invoiceItems[0]['title'];
    }

    /**
     * $testMode is folded into the hash rather than a separate column
     * (unlike PayGatewayCustomer's own testMode column - there's no natural
     * hash to fold it into a bare (gateway, client) pair): a gateway's test
     * and live Stripe API keys are two entirely separate product/price
     * namespaces, so without this a gateway flipped between test and live
     * mode would look up - and try to charge - a price ID that only exists
     * in the other one.
     */
    private function buildProductCacheKey(string $productName, string $currency, int $amount, string $interval, int $count, bool $testMode): string
    {
        return hash('sha256', implode('|', [$productName, $currency, $amount, $interval, $count, $testMode ? '1' : '0']));
    }

    /**
     * Resolve a Stripe product/price pair that isn't cached locally yet -
     * via a one-time Search/List lookup, falling back to creating them.
     * Only ever reached on a cache miss - see resolveCustomerIdFromStripe().
     *
     * @return array{0: string, 1: string} the external product ID and price ID
     */
    private function resolvePriceFromStripe(string $productName, int $amount, string $currency, string $interval, int $count, Model_Invoice $invoice): array
    {
        $products = $this->stripe->products->search([
            'query' => "name:'" . $this->escapeStripeSearchValue($productName) . "'",
            'limit' => 1,
        ]);

        $product = count($products->data) > 0
            ? $products->data[0]
            : $this->stripe->products->create([
                'name' => $productName,
                'description' => $this->getInvoiceTitle($invoice),
            ]);

        $prices = $this->stripe->prices->all([
            'product' => $product->id,
            'recurring' => ['interval' => $interval],
            'currency' => $currency,
            'limit' => 100,
        ]);

        foreach ($prices->data as $existingPrice) {
            if ($existingPrice->unit_amount === $amount && $existingPrice->recurring->interval_count === $count) {
                return [$product->id, $existingPrice->id];
            }
        }

        $price = $this->stripe->prices->create([
            'product' => $product->id,
            'unit_amount' => $amount,
            'currency' => $currency,
            'recurring' => ['interval' => $interval, 'interval_count' => $count],
        ]);

        return [$product->id, $price->id];
    }

    /**
     * Persist a resolved product/price pair and return the price ID that
     * ends up cached - see cacheGatewayCustomer() for why this uses its own
     * isolated EntityManager and re-reads the winner on a unique constraint
     * violation.
     */
    private function cacheGatewayProduct(int $gatewayId, string $cacheKey, string $name, string $externalProductId, string $externalPriceId): string
    {
        $em = $this->newIsolatedEntityManager();

        try {
            $record = new PayGatewayProduct();
            $record->setPayGatewayId($gatewayId);
            $record->setCacheKey($cacheKey);
            $record->setName($name);
            $record->setExternalProductId($externalProductId);
            $record->setExternalPriceId($externalPriceId);

            $em->persist($record);
            $em->flush();

            return $externalPriceId;
        } catch (UniqueConstraintViolationException) {
            /** @var ClientFence\Mod\Invoice\Repository\PayGatewayProductRepository $repository */
            $repository = $em->getRepository(PayGatewayProduct::class);
            $winner = $repository->findOneByGatewayAndCacheKey($gatewayId, $cacheKey);

            return $winner instanceof PayGatewayProduct ? $winner->getExternalPriceId() : $externalPriceId;
        }
    }

    private function getSubscriptionPeriodForInvoice(Model_Invoice $invoice): string
    {
        $subscriptionService = $this->di['mod_service']('Invoice', 'Subscription');
        $period = $subscriptionService->getSubscriptionPeriod($invoice);

        return $period ?? '1M';
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function convertPeriodToStripe(string $period): array
    {
        $unit = preg_replace('/[^A-Za-z]/', '', $period);
        $count = preg_replace('/[^0-9]/', '', $period);

        $interval = match (strtoupper((string) $unit)) {
            'D' => 'day',
            'W' => 'week',
            'M' => 'month',
            'Y' => 'year',
            default => 'month',
        };

        return [$interval, $count === '' ? 1 : (int) $count];
    }

    private function getClientFromTransaction(Model_Transaction $tx, Stripe\PaymentIntent $charge): Model_Client
    {
        $clientId = (int) ($charge->metadata->client_id ?? 0);

        if ($clientId > 0) {
            try {
                return $this->di['db']->getExistingModelById('Client', $clientId);
            } catch (ClientFence\Exception $e) {
                throw new Payment_Exception('Unable to load client for transaction: :msg', [':msg' => $e->getMessage()]);
            }
        }

        throw new Payment_Exception('Unable to determine client for transaction. No invoice or client metadata available.');
    }

    // ----- ClientFence: saved cards (Invoice/SavedCards.php) ------------------------------------

    /**
     * The client's card for automatic charges ({payment_method, card}), or null. It is kept with the
     * client's Stripe customer (pay_gateway_customer), so the cron charges it without asking Stripe.
     */
    public function savedCard(int $clientId): ?array
    {
        return ClientFence\Mod\Invoice\SavedCards::saved($this->di, (int) $this->config['gateway_id'], (bool) $this->config['test_mode'], $clientId);
    }

    public function gatewayId(): int
    {
        return (int) $this->config['gateway_id'];
    }

    public function testMode(): bool
    {
        return (bool) $this->config['test_mode'];
    }

    /** Validates an imported customer and payment method without modifying Stripe. */
    public function importedCard(string $customerId, string $paymentMethodId): array
    {
        $customer = $this->stripe->customers->retrieve($customerId, []);
        if (($customer->deleted ?? false) || ($customer->id ?? '') !== $customerId) {
            throw new ClientFence\InformationException('The Stripe customer was not found.');
        }
        $method = null;
        if ($paymentMethodId === '') {
            $default = $customer->invoice_settings->default_payment_method ?? null;
            $paymentMethodId = is_string($default) ? $default : ($default->id ?? '');
            $method = $paymentMethodId === '' ? null : $this->stripe->paymentMethods->retrieve($paymentMethodId, []);
            if ($method === null || ($method->type ?? '') !== 'card') {
                $paymentMethodId = $this->stripe->customers->allPaymentMethods($customerId, ['type' => 'card', 'limit' => 1])->data[0]->id ?? '';
                $method = null;
            }
        }
        if ($paymentMethodId === '') {
            throw new ClientFence\InformationException('The Stripe customer has no saved card.');
        }
        $method ??= $this->stripe->paymentMethods->retrieve($paymentMethodId, []);
        if (($method->id ?? '') !== $paymentMethodId || ($method->customer ?? null) !== $customerId || ($method->type ?? '') !== 'card') {
            throw new ClientFence\InformationException('The Stripe card does not belong to this customer.');
        }

        return ['payment_method' => $paymentMethodId, 'card' => $this->cardLabel($method)];
    }

    /** Checks all saved method types, including bank debits that are no longer enabled. */
    public function hasSavedMethod(int $clientId): bool
    {
        $customerId = $this->ownedCustomer($clientId);

        return $customerId !== null && $this->stripe->customers->allPaymentMethods($customerId, ['limit' => 1])->data !== [];
    }

    /** The client's saved cards at Stripe for the Payment methods page: {id, card, default} each. */
    public function cards(int $clientId): array
    {
        $customerId = $this->ownedCustomer($clientId);
        if ($customerId === null) {
            return [];
        }
        $default = $this->savedCard($clientId)['payment_method'] ?? '';
        $cards = [];
        foreach ($this->methodTypes($clientId) as $type) {
            foreach ($this->stripe->customers->allPaymentMethods($customerId, ['type' => $type, 'limit' => 20])->data as $method) {
                $cards[] = ['id' => $method->id, 'card' => $this->cardLabel($method), 'default' => $method->id === $default];
            }
        }
        // A bank account saved before Saved bank accounts was turned off still pays: it stays listed, so the client can remove it.
        if ($default !== '' && !in_array($default, array_column($cards, 'id'), true)) {
            $method = $this->stripe->paymentMethods->retrieve($default, []);
            if ($method->customer === $customerId) {
                $cards[] = ['id' => $method->id, 'card' => $this->cardLabel($method), 'default' => true];
            }
        }

        return $cards;
    }

    /** A Stripe setup for adding a card or bank account on the Payment methods page: {client_secret, pub_key}. */
    public function cardSetup(int $clientId): array
    {
        $params = [
            'customer' => $this->clientCustomer($clientId),
            'usage' => 'off_session',
            'payment_method_types' => $this->methodTypes($clientId),
            'metadata' => ['client_id' => (string) $clientId, 'gateway_id' => (string) $this->config['gateway_id']],
        ];

        try {
            $intent = $this->stripe->setupIntents->create($params);
        } catch (Stripe\Exception\InvalidRequestException $e) {
            if ($params['payment_method_types'] === ['card']) {
                throw $e;
            }
            // The bank debit is not turned on in the Stripe dashboard: cards only.
            $this->di['logger']->warning('Stripe: %s is not available, saving cards only: %s', $params['payment_method_types'][1], $e->getMessage());
            $intent = $this->stripe->setupIntents->create(['payment_method_types' => ['card']] + $params);
        }

        return ['client_secret' => $intent->client_secret, 'pub_key' => $this->config['test_mode'] ? $this->config['test_pub_key'] : $this->config['pub_key']];
    }

    /** After the page confirmed a setup: keeps its card, the default one when the client has none. */
    public function cardAdded(int $clientId, string $setupIntentId): void
    {
        $intent = $this->stripe->setupIntents->retrieve($setupIntentId, []);
        $customerId = $this->ownedCustomer($clientId);
        // A Bacs mandate can still be processing: the account is saved and charged once it is accepted.
        if (!in_array($intent->status, ['succeeded', 'processing'], true) || $customerId === null || $intent->customer !== $customerId || empty($intent->payment_method)) {
            throw new ClientFence\InformationException('The payment method was not saved. Please try again.');
        }
        $this->rememberCard($clientId, (string) $intent->payment_method, false);
    }

    /** Makes one of the client's cards the one charged automatically. */
    public function cardDefault(int $clientId, string $paymentMethodId): void
    {
        $this->clientMethod($clientId, $paymentMethodId);
        $this->rememberCard($clientId, $paymentMethodId, true);
    }

    /** Removes a card from the client's Stripe customer (and as the default card). */
    public function cardRemove(int $clientId, string $paymentMethodId): void
    {
        $this->clientMethod($clientId, $paymentMethodId);
        $this->stripe->paymentMethods->detach($paymentMethodId, []);
        $this->di['dbal']->executeStatement(
            'UPDATE pay_gateway_customer SET default_payment_method = NULL, default_card = NULL WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND default_payment_method = ?',
            [(int) $this->config['gateway_id'], $clientId, (int) (bool) $this->config['test_mode'], $paymentMethodId]
        );
    }

    /**
     * Charges the client's saved card for an invoice's balance (the cron or staff), off session.
     * $attempt names the try, so each one is its own idempotent charge. Returns the PaymentIntent id;
     * a declined card throws ClientFence\InformationException with Stripe's reason.
     */
    public function chargeSavedCard(Model_Invoice $invoice, string $attempt): string
    {
        $card = $this->savedCard((int) $invoice->client_id);
        $customerId = $this->ownedCustomer((int) $invoice->client_id);
        if ($card === null || $customerId === null) {
            throw new ClientFence\InformationException('The client has no saved card.');
        }
        $params = [
            'amount' => $this->getAmountInMinorUnits($invoice),
            'currency' => strtolower($invoice->currency),
            'customer' => $customerId,
            'payment_method' => $card['payment_method'],
            'off_session' => true,
            'confirm' => true,
            // A saved method needs no redirect; without this Stripe asks for a return_url and refuses.
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
            'description' => $this->getInvoiceTitle($invoice),
            'receipt_email' => $invoice->buyer_email,
            'metadata' => [
                'client_id' => (string) $invoice->client_id,
                'invoice_id' => (string) $invoice->id,
                'gateway_id' => (string) $this->config['gateway_id'],
                // A bank debit that fails days later emails the client (handlePaymentIntentFailedWebhook()).
                'auto_pay' => '1',
            ],
        ];

        try {
            $intent = $this->stripe->paymentIntents->create($params, ['idempotency_key' => sprintf('saved_card_invoice_%d_%s_%s', $invoice->id, $attempt, hash('sha256', json_encode($params, JSON_THROW_ON_ERROR)))]);
        } catch (Stripe\Exception\CardException $e) {
            throw new ClientFence\InformationException('The card was declined: :reason', [':reason' => $e->getMessage()]);
        }
        // A bank debit stays processing until it clears; Stripe's webhook then marks the invoice paid.
        if (!in_array($intent->status, ['succeeded', 'processing'], true)) {
            // Off session there is nobody to complete a bank check (3-D Secure): the client pays by hand.
            throw new ClientFence\InformationException('The card needs the client to confirm the payment.');
        }

        return $intent->id;
    }

    /**
     * Finds saved cards at Stripe for clients who have none here (after a move from WHMCS, which saved
     * them in the same Stripe account): the Stripe customer with the client's email, and its default
     * card or else its newest one. Checks up to $limit clients after $afterId: {checked, found, next}
     * (next: the id to continue after, or null when all were checked).
     */
    public function findCards(int $afterId, int $limit): array
    {
        $rows = $this->di['dbal']->fetchAllAssociative(
            "SELECT c.id FROM client c LEFT JOIN pay_gateway_customer g ON g.client_id = c.id AND g.pay_gateway_id = ? AND g.test_mode = ?
              WHERE c.id > ? AND (g.default_payment_method IS NULL OR g.default_payment_method = '') ORDER BY c.id LIMIT " . max(1, $limit),
            [(int) $this->config['gateway_id'], (int) (bool) $this->config['test_mode'], $afterId]
        );
        $found = 0;
        foreach ($rows as $row) {
            $clientId = (int) $row['id'];
            $site = ClientFence\Site::forRecord($this->di, 'client', $clientId);
            if (ClientFence\Mod\Invoice\SavedCards::stripe($this->di, $site)?->gatewayId() !== $this->gatewayId()) {
                continue;
            }
            $customerId = $this->ownedCustomer($clientId);
            if ($customerId === null) {
                $email = filter_var((string) $this->di['dbal']->fetchOne('SELECT email FROM client WHERE id = ?', [$clientId]), FILTER_VALIDATE_EMAIL);
                $match = $email === false ? [] : $this->stripe->customers->search(['query' => "email:'" . $this->escapeStripeSearchValue($email) . "'", 'limit' => 1])->data;
                // A customer another client here already uses (on any Stripe gateway: a copy may share the account) is theirs, whatever its email says now.
                if (count($match) === 0 || $this->di['dbal']->fetchOne('SELECT 1 FROM pay_gateway_customer WHERE test_mode = ? AND external_customer_id = ? AND client_id <> ?', [(int) (bool) $this->config['test_mode'], $match[0]->id, $clientId]) !== false) {
                    continue;
                }
                $customerId = $match[0]->id;
                $this->linkCustomer($clientId, $customerId);
            }
            $customer = $this->stripe->customers->retrieve($customerId, []);
            $default = $customer->invoice_settings->default_payment_method ?? null;
            $method = is_string($default) ? $default : ($default->id ?? null);
            $method ??= $this->stripe->customers->allPaymentMethods($customerId, ['type' => 'card', 'limit' => 1])->data[0]->id ?? null;
            if ($method !== null) {
                $this->rememberCard($clientId, $method, false);
                ++$found;
            }
        }

        return ['checked' => count($rows), 'found' => $found, 'next' => count($rows) < $limit ? null : (int) end($rows)['id']];
    }

    /** ClientFence: the client's "Save this card" choice (and "Use this card for automatic payments", GitHub #11) on invoice $invoiceId's card form, set on the payment before it is confirmed (GitHub #7). */
    public function cardSaveChoice(int $clientId, int $invoiceId, string $paymentIntentId, bool $save, bool $makeDefault): void
    {
        $intent = $this->stripe->paymentIntents->retrieve($paymentIntentId, []);
        $customerId = $this->ownedCustomer($clientId);
        if (($intent->metadata['invoice_id'] ?? null) !== (string) $invoiceId || ($intent->metadata['gateway_id'] ?? null) !== (string) $this->gatewayId()
            || $customerId === null || $intent->customer !== $customerId
            || !in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
            throw new ClientFence\InformationException('This payment cannot be changed. Reload the page and try again.');
        }
        // ClientFence core patch: the metadata only the server sets tells rememberPaidCard() to make the paid card the automatic one (GitHub #11).
        $this->stripe->paymentIntents->update($paymentIntentId, ['payment_method_options' => ['card' => ['setup_future_usage' => $save ? 'off_session' : '']], 'metadata' => ['make_default' => $makeDefault ? '1' : '']]);
    }

    /** A successful payment the client chose to save the card with: keeps the card (default when none, or when the client chose it). */
    private function rememberPaidCard(object $paymentIntent, int $clientId): void
    {
        $save = ($paymentIntent->setup_future_usage ?? null) === 'off_session' || ($paymentIntent->payment_method_options->card->setup_future_usage ?? null) === 'off_session';
        if (($paymentIntent->status ?? '') !== 'succeeded' || !$save
            || empty($paymentIntent->payment_method) || $clientId <= 0
            || ($paymentIntent->customer ?? null) === null || $paymentIntent->customer !== $this->ownedCustomer($clientId)) {
            return;
        }
        $method = is_string($paymentIntent->payment_method) ? $paymentIntent->payment_method : $paymentIntent->payment_method->id;

        // A payment already recorded is a replay (webhook retry, old return link): it must not undo a default chosen since.
        $makeDefault = ($paymentIntent->metadata->make_default ?? '') === '1'
            && !$this->di['dbal']->fetchOne('SELECT 1 FROM `transaction` WHERE txn_id = ? AND status = ? LIMIT 1', [$paymentIntent->id, Model_Transaction::STATUS_PROCESSED]);

        try {
            $this->rememberCard($clientId, $method, $makeDefault);
        } catch (Throwable $e) {
            // Keeping the card must never stop the payment being recorded; the client can add it again.
            $this->di['logger']->warning('Stripe: the card saved with payment %s was not kept: %s', $paymentIntent->id ?? '', $e->getMessage());
        }
    }

    /** Keeps a card as the client's default: always with $makeDefault, else only when there is none. */
    private function rememberCard(int $clientId, string $paymentMethodId, bool $makeDefault): void
    {
        $method = $this->stripe->paymentMethods->retrieve($paymentMethodId, []);
        // A method Stripe did not save (paid with another way than the card the client chose to save) cannot be charged later.
        if ($method->customer !== $this->ownedCustomer($clientId)) {
            return;
        }
        $this->di['dbal']->executeStatement(
            // auto_pay_at: the card a client saved or chose last pays, also over a saved PayPal account (SavedCards::method()).
            'UPDATE pay_gateway_customer SET default_payment_method = ?, default_card = ?, auto_pay_at = ? WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND saved_cards = 1'
                . ($makeDefault ? '' : ' AND (default_payment_method IS NULL OR default_payment_method = \'\')'),
            [$method->id, $this->cardLabel($method), date('Y-m-d H:i:s'), (int) $this->config['gateway_id'], $clientId, (int) (bool) $this->config['test_mode']]
        );
    }

    /** The client's payment method, or an error when it is not on the client's Stripe customer. */
    private function clientMethod(int $clientId, string $paymentMethodId): void
    {
        $customerId = $this->ownedCustomer($clientId);
        $method = $customerId === null ? null : $this->stripe->paymentMethods->retrieve($paymentMethodId, []);
        if ($method === null || $method->customer !== $customerId) {
            throw new ClientFence\InformationException('Payment method not found.');
        }
    }

    /** "Visa •••• 4242 (12/2028)", "BECS Direct Debit •••• 3456 (000-000)". */
    private function cardLabel(object $method): string
    {
        $card = $method->card ?? null;
        $bank = $method->{$method->type} ?? null;

        return match (true) {
            $card !== null => sprintf('%s •••• %s (%02d/%d)', ucfirst((string) $card->brand), (string) $card->last4, (int) $card->exp_month, (int) $card->exp_year),
            $method->type === 'au_becs_debit' => sprintf('BECS Direct Debit •••• %s (%s)', $bank->last4 ?? '', substr_replace((string) ($bank->bsb_number ?? ''), '-', 3, 0)),
            $method->type === 'sepa_debit' => sprintf('SEPA Direct Debit •••• %s (%s)', $bank->last4 ?? '', $bank->country ?? ''),
            $method->type === 'bacs_debit' => sprintf('Bacs Direct Debit •••• %s (%s)', $bank->last4 ?? '', implode('-', str_split((string) ($bank->sort_code ?? ''), 2))),
            default => (string) $method->type,
        };
    }

    /** Whether the client can save a bank account (Saved bank accounts on, and a bank debit for the client's currency). */
    public function bankDebit(int $clientId): bool
    {
        return count($this->methodTypes($clientId)) > 1;
    }

    /** The payment methods a client can save: cards, and with Saved bank accounts on, the bank debit of the client's currency. */
    private function methodTypes(int $clientId): array
    {
        if ((string) ($this->config['bank_debits'] ?? '') !== '1') {
            return ['card'];
        }
        $currency = strtolower((string) $this->di['dbal']->fetchOne('SELECT currency FROM client WHERE id = ?', [$clientId]));

        return array_filter(['card', self::BANK_DEBITS[$currency] ?? null]);
    }

    /** The Stripe customer that holds the client's saved cards (made for them, or linked by staff), or null. */
    private function ownedCustomer(int $clientId): ?string
    {
        $id = $this->di['dbal']->fetchOne(
            'SELECT external_customer_id FROM pay_gateway_customer WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND saved_cards = 1',
            [(int) $this->config['gateway_id'], $clientId, (int) (bool) $this->config['test_mode']]
        );

        return $id === false ? null : (string) $id;
    }

    /**
     * The client's saved-card customer, made at Stripe when there is none. Never one found by email:
     * a client could take another person's old email and so their cards. A customer cached for a
     * subscription (possibly found by email) is replaced by the new one.
     */
    private function clientCustomer(int $clientId): string
    {
        $customerId = $this->ownedCustomer($clientId);
        if ($customerId !== null) {
            return $customerId;
        }
        $client = $this->di['db']->getExistingModelById('Client', $clientId, 'Client not found');
        $customerId = $this->stripe->customers->create([
            'email' => $client->email,
            'name' => trim($client->first_name . ' ' . $client->last_name),
            'metadata' => ['client_id' => (string) $clientId],
        ])->id;
        $this->linkCustomer($clientId, $customerId);

        return $this->ownedCustomer($clientId) ?? $customerId;
    }

    /** Makes $customerId the client's saved-card customer (kept with the subscription customer cache). */
    private function linkCustomer(int $clientId, string $customerId): void
    {
        $key = [(int) $this->config['gateway_id'], $clientId, (int) (bool) $this->config['test_mode']];
        if ($this->di['dbal']->executeStatement(
            'UPDATE pay_gateway_customer SET external_customer_id = ?, saved_cards = 1, default_payment_method = NULL, default_card = NULL WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND saved_cards = 0',
            [$customerId, ...$key]
        ) === 0 && $this->ownedCustomer($clientId) === null) {
            $this->cacheGatewayCustomer($key[0], $clientId, (bool) $key[2], $customerId);
            $this->di['dbal']->executeStatement('UPDATE pay_gateway_customer SET saved_cards = 1 WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND external_customer_id = ?', [...$key, $customerId]);
        }
    }

    protected function _generateForm(Model_Invoice $invoice): string
    {
        $intentParams = [
            'amount' => $this->getAmountInMinorUnits($invoice),
            'currency' => strtolower($invoice->currency),
            'description' => $this->getInvoiceTitle($invoice),
            'automatic_payment_methods' => ['enabled' => true],
            'receipt_email' => $invoice->buyer_email,
            'metadata' => [
                'client_id' => (string) $invoice->client_id,
                'invoice_id' => (string) $invoice->id,
                'gateway_id' => (string) $this->config['gateway_id'],
            ],
        ];
        // ClientFence: on their own invoice, a signed-in client may save the card (and pay with a saved
        // one), through a customer session.
        $customerSession = null;
        $saveCard = null;
        $autoCard = null;
        $user = ClientFence\Mod\Client\Users::context($this->di);
        if ((int) ($this->di['session']->get('client_id') ?? 0) === (int) $invoice->client_id && ($user === null || $user['owner'])) {
            try {
                $customerId = $this->clientCustomer((int) $invoice->client_id);
                $autoCard = $this->savedCard((int) $invoice->client_id);
                $customerSession = $this->stripe->customerSessions->create([
                    'customer' => $customerId,
                    'components' => ['payment_element' => ['enabled' => true, 'features' => [
                        'payment_method_redisplay' => 'enabled',
                        // ClientFence core patch: cards saved on the Payment methods page are "unspecified", which Stripe hides by default (GitHub #6).
                        'payment_method_allow_redisplay_filters' => ['always', 'limited', 'unspecified'],
                        // ClientFence core patch: our own "Save this card" box, ticked as WHMCS does; Stripe's box is always unticked (GitHub #7).
                        'payment_method_save' => 'disabled',
                        'payment_method_remove' => 'disabled',
                    ]]],
                ]);
                $intentParams['customer'] = $customerId;
                // Staff signed in as the client tick it themselves. On the card only: Stripe hides methods that cannot be saved.
                $saveCard = empty($this->di['session']->get('admin'));
                if ($saveCard) {
                    $intentParams['payment_method_options'] = ['card' => ['setup_future_usage' => 'off_session']];
                }
            } catch (Throwable $e) {
                // Saving a card is extra: the client can always pay without it.
                $this->di['logger']->warning('Stripe: no saved cards on invoice #%s: %s', $invoice->id, $e->getMessage());
            }
        }
        $idempotencyKey = sprintf(
            'one_time_invoice_%d_gateway_%d_%s',
            $invoice->id,
            $this->config['gateway_id'],
            hash('sha256', json_encode($intentParams, JSON_THROW_ON_ERROR))
        );
        $intent = $this->stripe->paymentIntents->create($intentParams, ['idempotency_key' => $idempotencyKey]);

        $pubKey = ($this->config['test_mode']) ? $this->config['test_pub_key'] : $this->config['pub_key'];

        $form = '<form id="payment-form" data-secret=":intent_secret">
                <div class="loading" style="display:none;"><span>{% trans \'Loading ...\' %}</span></div>
                <script nonce="' . \ClientFence\Csp::nonce() . '" src="https://js.stripe.com/v3/"></script>

                    <div id="error-message">
                        <!-- Error messages will be displayed here -->
                    </div>
                    <div id="payment-element">
                        <!-- Stripe Elements will create form elements here -->
                    </div>
:save_card

                    <button id="submit" class="btn btn-primary mt-2" style="margin-top: 0.5em;">Submit</button>

                <script nonce="' . \ClientFence\Csp::nonce() . '">
                    const stripe = Stripe(\':pub_key\');

                    var stripeAppearance = {
                        theme: (document.documentElement.getAttribute(\'data-bs-theme\') === \'dark\'
                                || localStorage.getItem(\'theme\') === \'dark\')
                            ? \'night\'
                            : \'stripe\'
                    };

                    var elements = stripe.elements({
                        clientSecret: \':intent_secret\',
                        appearance: stripeAppearance,:customer_session
                      });

                    var paymentElement = elements.create(\'payment\', {
                        billingDetails: {
                            name: \'never\',
                            email: \'never\',
                        },
                    });

                    paymentElement.mount(\'#payment-element\');

                    const form = document.getElementById(\'payment-form\');
                    const saveCard = document.getElementById(\'cf-save-card\');
                    const cardDefault = document.getElementById(\'cf-card-default\');
                    let newCard = true;
                    if (saveCard) {
                        // The save boxes are for a new card only: not a saved method (payment_method) or a bank debit.
                        paymentElement.on(\'change\', (event) => {
                            newCard = event.value.type === \'card\' && !event.value.payment_method;
                            document.getElementById(\'cf-save-card-box\').hidden = !newCard;
                        });
                        saveCard.addEventListener(\'change\', () => {
                            if (cardDefault) {
                                document.getElementById(\'cf-card-default-box\').hidden = !saveCard.checked;
                            }
                        });
                    }

                    form.addEventListener(\'submit\', async (event) => {
                    event.preventDefault();

                    if (saveCard) {
                        const save = newCard && saveCard.checked;
                        try {
                            await new Promise((resolve, reject) => ClientFence.api.client.post(\'invoice/card_save_choice\', {hash: \':invoice_hash\', gateway_id: :gateway_id, intent: \':intent_id\', save: save ? 1 : 0, make_default: save && cardDefault && cardDefault.checked ? 1 : 0}, resolve, reject));
                            const updated = await elements.fetchUpdates();
                            if (updated.error) {
                                throw updated.error;
                            }
                        } catch (saveError) {
                            ClientFence.message(saveError.message, \'error\');
                            return;
                        }
                    }

                    const {error} = await stripe.confirmPayment({
                        elements,
                        confirmParams: {
                            return_url: \':callbackUrl&redirect=true&invoice_hash=:invoice_hash\',
                            payment_method_data: {
                                billing_details: {
                                    name: :buyer_name,
                                    email: :buyer_email,
                                },
                            },
                        },
                    });

                    if (error) {
                        const messageContainer = document.querySelector(\'#error-message\');
                        messageContainer.innerHTML = `<p class="alert alert-danger">${error.message}</p>`;
                    }
                    });

                  </script>
                </form>';

        $bindings = [
            ':pub_key' => $pubKey,
            ':intent_secret' => $intent->client_secret,
            ':intent_id' => $intent->id,
            ':gateway_id' => (string) $this->gatewayId(),
            // ClientFence core patch: a client with an automatic card chooses whether the new card replaces it (GitHub #11).
            ':save_card' => $saveCard === null ? '' : sprintf(
                '<div id="cf-save-card-box" class="mt-2"><div class="form-check"><input class="form-check-input" type="checkbox" id="cf-save-card"%s><label class="form-check-label" for="cf-save-card">%s</label><div class="form-text">%s</div></div>%s</div>',
                $saveCard ? ' checked' : '',
                htmlspecialchars(__trans('Save this card for future invoices'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($autoCard === null
                    ? __trans('This card will pay this account\'s invoices automatically. You can remove it on the Payment methods page.')
                    : __trans('A saved card can pay this account\'s invoices automatically. You can remove it on the Payment methods page.'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                $autoCard === null ? '' : sprintf(
                    '<div class="form-check" id="cf-card-default-box"%s><input class="form-check-input" type="checkbox" id="cf-card-default"><label class="form-check-label" for="cf-card-default">%s</label></div>',
                    $saveCard ? '' : ' hidden',
                    htmlspecialchars(__trans('Use this card for automatic payments instead of :card', [':card' => $autoCard['card']]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                )
            ),
            ':buyer_email' => self::encodeJsString((string) $invoice->buyer_email),
            ':buyer_name' => self::encodeJsString(trim($invoice->buyer_first_name . ' ' . $invoice->buyer_last_name)),
            ':callbackUrl' => $this->config['notify_url'],
            ':invoice_hash' => $invoice->hash,
            ':customer_session' => $customerSession === null ? '' : ' customerSessionClientSecret: ' . self::encodeJsString((string) $customerSession->client_secret) . ',',
        ];

        return strtr($form, $bindings);
    }

    protected function _generateSubscriptionForm(Model_Invoice $invoice): string
    {
        // This is the sole point where the Stripe customer/product/price are
        // resolved for a subscription checkout, but the checkout page can be
        // loaded more than once for the same invoice (a reload, a duplicate
        // tab, the user pressing back and forward). getOrCreateCustomer()
        // and getOrCreatePriceId() are each individually safe to call from
        // two such loads at once (see their docblocks), but locking on the
        // invoice ID here still avoids two loads redundantly repeating the
        // same cache lookups and Stripe calls, and the idempotency key on
        // setupIntents->create() below makes a second load reuse the very
        // same setup intent instead of creating another one.
        return $this->withStripeObjectLock(
            'gen_subscription_form_invoice_' . $invoice->id,
            (int) $this->config['gateway_id'],
            fn (): string => $this->generateSubscriptionFormUnderLock($invoice)
        );
    }

    private function generateSubscriptionFormUnderLock(Model_Invoice $invoice): string
    {
        $customerId = $this->getOrCreateCustomer($invoice);
        $priceId = $this->getOrCreatePriceId($invoice);

        $setupIntentParams = [
            'customer' => $customerId,
            'payment_method_types' => ['card'],
            'usage' => 'off_session',
            'metadata' => [
                'invoice_id' => $invoice->id,
                'price_id' => $priceId,
                'gateway_id' => (string) $this->config['gateway_id'],
            ],
        ];
        // Hashing the resolved params into the key, like _generateForm() does for
        // one-time payments, covers the case where they legitimately differ between
        // two loads of the same invoice's checkout page (e.g. an admin edits the
        // invoice's items/amount between them) - reusing a plain invoice-id key
        // across that would hit the same idempotency_error this file exists to avoid.
        $idempotencyKey = sprintf(
            'setup_invoice_%d_gateway_%d_%s',
            $invoice->id,
            $this->config['gateway_id'],
            hash('sha256', json_encode($setupIntentParams, JSON_THROW_ON_ERROR))
        );
        $setupIntent = $this->stripe->setupIntents->create($setupIntentParams, ['idempotency_key' => $idempotencyKey]);

        $pubKey = ($this->config['test_mode']) ? $this->config['test_pub_key'] : $this->config['pub_key'];

        $form = '<form id="subscription-form" data-secret=":setup_intent_secret">
                <div class="loading" style="display:none;"><span>{% trans \'Loading ...\' %}</span></div>
                <script nonce="' . \ClientFence\Csp::nonce() . '" src="https://js.stripe.com/v3/"></script>

                    <div id="error-message">
                    </div>
                    <div id="payment-element">
                    </div>

                    <button id="submit" class="btn btn-primary mt-2" style="margin-top: 0.5em;">Subscribe</button>

                <script nonce="' . \ClientFence\Csp::nonce() . '">
                    const stripe = Stripe(\':pub_key\');

                    var elements = stripe.elements({
                        clientSecret: \':setup_intent_secret\',
                    });

                    var paymentElement = elements.create(\'payment\', {
                        billingDetails: {
                            name: \'never\',
                            email: \'never\',
                        },
                    });

                    paymentElement.mount(\'#payment-element\');

                    const form = document.getElementById(\'subscription-form\');

                    form.addEventListener(\'submit\', async (event) => {
                        event.preventDefault();

                        const {error} = await stripe.confirmSetup({
                            elements,
                            confirmParams: {
                                return_url: \':callbackUrl&redirect=true&invoice_hash=:invoice_hash\',
                                payment_method_data: {
                                    billing_details: {
                                        name: :buyer_name,
                                        email: :buyer_email,
                                    },
                                },
                            },
                        });

                        if (error) {
                            const messageContainer = document.querySelector(\'#error-message\');
                            messageContainer.innerHTML = `<p class="alert alert-danger">${error.message}</p>`;
                        }
                    });
                </script>
            </form>';

        $bindings = [
            ':pub_key' => $pubKey,
            ':setup_intent_secret' => $setupIntent->client_secret,
            ':buyer_email' => self::encodeJsString($invoice->buyer_email ?? ''),
            ':buyer_name' => self::encodeJsString(trim($invoice->buyer_first_name . ' ' . $invoice->buyer_last_name)),
            ':callbackUrl' => $this->config['notify_url'],
            ':invoice_hash' => $invoice->hash,
        ];

        return strtr($form, $bindings);
    }
}
