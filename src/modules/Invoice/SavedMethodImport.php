<?php

declare(strict_types=1);

namespace ClientFence\Mod\Invoice;

use ClientFence\InformationException;
use ClientFence\Site;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Imports existing gateway payment methods without replacing a client's saved method. */
final class SavedMethodImport
{
    private const HEADERS = ['gateway_id', 'name', 'email', 'customer_id', 'token'];

    public static function preview(\Pimple\Container $di, ?UploadedFile $file): array
    {
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() <= 0 || $file->getSize() > 1024 * 1024) {
            throw new InformationException('Choose a CSV file smaller than 1 MB.');
        }
        $stream = fopen($file->getPathname(), 'rb');
        if ($stream === false) {
            throw new InformationException('The CSV file could not be read.');
        }

        try {
            $headers = fgetcsv($stream, null, ',', '"', '');
            if (!is_array($headers)) {
                throw new InformationException('The CSV file has no header.');
            }
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
            $headers = array_map(static fn ($value): string => strtolower(trim((string) $value)), $headers);
            if (count($headers) !== count(array_unique($headers)) || array_diff(self::HEADERS, $headers) !== []) {
                throw new InformationException('The CSV must have gateway_id, name, email, customer_id and token columns.');
            }
            $rows = [];
            while (($fields = fgetcsv($stream, null, ',', '"', '')) !== false) {
                if ($fields === [null]) {
                    continue;
                }
                if (count($rows) >= 500 || count($fields) !== count($headers)) {
                    throw new InformationException('The CSV must contain at most 500 rows, each with the same number of columns as the header.');
                }
                $row = array_combine($headers, $fields);
                $values = [];
                foreach (self::HEADERS as $header) {
                    $values[$header] = trim((string) $row[$header]);
                }
                if (!ctype_digit($values['gateway_id']) || (int) $values['gateway_id'] < 1
                    || $values['name'] === '' || filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false
                    || !self::identifier($values['customer_id']) || ($values['token'] !== '' && !self::identifier($values['token']))) {
                    throw new InformationException('CSV row :row has invalid fields. Supply gateway IDs, names, email addresses and gateway identifiers, never card numbers.', [':row' => count($rows) + 2]);
                }
                $match = self::matches($di, $values['email'], $values['name']);
                $rows[] = $values + $match;
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /** A unique email is automatic; otherwise only a name match may be confirmed by staff. */
    public static function matches(\Pimple\Container $di, string $email, string $name): array
    {
        $db = $di['dbal'];
        $emails = $db->fetchAllAssociative('SELECT id, first_name, last_name, email FROM client WHERE LOWER(email) = LOWER(?)', [$email]);
        if (count($emails) === 1) {
            $client = $emails[0];
            if (!Site::staffMayOpen($di, 'client', (int) $client['id'], 'act')) {
                return ['client_id' => null, 'candidates' => []];
            }

            return ['client_id' => (int) $client['id'], 'client_name' => trim($client['first_name'] . ' ' . $client['last_name']), 'candidates' => []];
        }
        $fullName = $db->getDatabasePlatform()->getConcatExpression('first_name', "' '", 'last_name');
        $names = $db->fetchAllAssociative("SELECT id, first_name, last_name, email FROM client WHERE LOWER(TRIM($fullName)) = LOWER(?) ORDER BY id", [$name]);
        $candidates = [];
        foreach ($names as $client) {
            if (Site::staffMayOpen($di, 'client', (int) $client['id'], 'act')) {
                $candidates[] = ['id' => (int) $client['id'], 'name' => trim($client['first_name'] . ' ' . $client['last_name']), 'email' => $client['email']];
            }
        }

        return ['client_id' => null, 'candidates' => $candidates];
    }

    public static function apply(\Pimple\Container $di, array $data): void
    {
        $clientId = filter_var($data['client_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $gatewayId = filter_var($data['gateway_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = trim((string) ($data['name'] ?? ''));
        $email = trim((string) ($data['email'] ?? ''));
        // These names are deliberately not *_id: the API activity log must not record gateway credentials.
        $customer = trim((string) ($data['customer_reference'] ?? ''));
        $token = trim((string) ($data['payment_token'] ?? ''));
        if ($clientId === false || $gatewayId === false || $name === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || !self::identifier($customer) || ($token !== '' && !self::identifier($token))) {
            throw new InformationException('Invalid payment import row.');
        }
        $matches = self::matches($di, $email, $name);
        if ($matches['client_id'] !== $clientId && !in_array($clientId, array_column($matches['candidates'], 'id'), true)) {
            throw new InformationException('The client no longer matches this row.');
        }
        $gateway = $di['db']->findOne('PayGateway', 'id = ? AND enabled = 1', [$gatewayId]);
        if (!$gateway instanceof \Model_PayGateway || !in_array($gateway->gateway, ['Stripe', 'GoCardless', 'PayPalEmail'], true)) {
            throw new InformationException('The payment gateway is not enabled or supported.');
        }
        if ($token === '' && $gateway->gateway !== 'Stripe') {
            throw new InformationException('A payment token or mandate ID is required for this gateway.');
        }
        $site = Site::forRecord($di, 'client', $clientId);
        $adapter = match ($gateway->gateway) {
            'Stripe' => SavedCards::stripe($di, $site),
            'GoCardless' => SavedCards::gocardless($di, $site),
            'PayPalEmail' => SavedCards::paypal($di, $site),
        };
        if ($adapter === null || $adapter->gatewayId() !== $gatewayId) {
            throw new InformationException('The gateway is not available for this client’s site.');
        }
        $db = $di['dbal'];
        if (self::hasSaved($di, $clientId)) {
            throw new InformationException('The client already has a saved payment method.');
        }
        \ClientFence\Tools::withLock($di, 'cf:method-import-client:' . $clientId, static function () use ($di, $db, $gateway, $gatewayId, $adapter, $clientId, $customer, $token): void {
            \ClientFence\Tools::withLock($di, 'cf:import:' . substr(hash('sha256', $gateway->gateway . ':' . (int) $adapter->testMode() . ':' . $customer), 0, 48), static function () use ($di, $db, $gateway, $gatewayId, $adapter, $clientId, $customer, $token): void {
                if ($db->fetchOne('SELECT 1 FROM pay_gateway_customer c JOIN pay_gateway g ON g.id = c.pay_gateway_id WHERE g.gateway = ? AND c.test_mode = ? AND c.external_customer_id = ? AND c.client_id <> ?', [$gateway->gateway, (int) $adapter->testMode(), $customer, $clientId]) !== false) {
                    throw new InformationException('This gateway customer is already linked to another client.');
                }
                $method = $adapter->importedCard($customer, $token);
                if ($db->fetchOne('SELECT 1 FROM pay_gateway_customer c JOIN pay_gateway g ON g.id = c.pay_gateway_id WHERE g.gateway = ? AND c.test_mode = ? AND c.default_payment_method = ? AND c.client_id <> ?', [$gateway->gateway, (int) $adapter->testMode(), $method['payment_method'], $clientId]) !== false) {
                    throw new InformationException('This payment method is already linked to another client.');
                }
                if (self::hasSaved($di, $clientId)) {
                    throw new InformationException('The client already has a saved payment method.');
                }
                $now = date('Y-m-d H:i:s');
                $key = [$gatewayId, $clientId, (int) $adapter->testMode()];
                $changed = $db->executeStatement(
                    "UPDATE pay_gateway_customer SET external_customer_id = ?, saved_cards = 1, default_payment_method = ?, default_card = ?, auto_pay_at = ?, updated_at = ? WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ? AND (saved_cards = 0 OR default_payment_method IS NULL OR default_payment_method = '')",
                    [$customer, $method['payment_method'], mb_substr($method['card'], 0, 100), $now, $now, ...$key]
                );
                if ($changed === 0) {
                    if ($db->fetchOne('SELECT 1 FROM pay_gateway_customer WHERE pay_gateway_id = ? AND client_id = ? AND test_mode = ?', $key) !== false) {
                        throw new InformationException('The client already has a saved payment method.');
                    }
                    $db->insert('pay_gateway_customer', [
                        'pay_gateway_id' => $gatewayId, 'client_id' => $clientId, 'test_mode' => (int) $adapter->testMode(), 'external_customer_id' => $customer,
                        'saved_cards' => 1, 'default_payment_method' => $method['payment_method'], 'default_card' => mb_substr($method['card'], 0, 100),
                        'auto_pay_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
                $di['logger']->info('Invoice: imported a saved payment method for client #%s on gateway #%s', $clientId, $gatewayId);
            });
        });
    }

    private static function hasSaved(\Pimple\Container $di, int $clientId): bool
    {
        $db = $di['dbal'];
        if ($db->fetchOne("SELECT 1 FROM pay_gateway_customer WHERE client_id = ? AND saved_cards = 1 AND default_payment_method IS NOT NULL AND default_payment_method <> ''", [$clientId]) !== false) {
            return true;
        }
        // A Stripe customer can have cards even when no automatic card is selected.
        $gateways = $db->fetchAllAssociative("SELECT g.id, c.test_mode FROM pay_gateway g JOIN pay_gateway_customer c ON c.pay_gateway_id = g.id WHERE g.gateway = 'Stripe' AND c.client_id = ? AND c.saved_cards = 1 AND c.external_customer_id <> ''", [$clientId]);
        foreach ($gateways as $row) {
            $gateway = $di['db']->load('PayGateway', (int) $row['id']);
            $stripe = $di['mod_service']('Invoice', 'PayGateway')->getPaymentAdapter($gateway);
            if (!$stripe instanceof \Payment_Adapter_Stripe || $stripe->testMode() !== (bool) $row['test_mode']) {
                throw new InformationException('The client’s existing Stripe cards could not be checked.');
            }
            if ($stripe->hasSavedMethod($clientId)) {
                return true;
            }
        }

        return false;
    }

    private static function identifier(string $value): bool
    {
        $digits = str_replace('-', '', $value);

        return preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $value) === 1
            && !(ctype_digit($digits) && strlen($digits) >= 12 && strlen($digits) <= 19);
    }
}
