<?php

namespace Modules\Outbound\Services;

use DOMDocument;
use Modules\Outbound\DTOs\ChargeRequest;
use RuntimeException;
use SoapClient;
use SoapHeader;
use stdClass;

class PayaSandboxChargeService
{
    public function charge(ChargeRequest $request, array $credentials = []): array
    {
        $config    = $this->resolveConfig($credentials);
        $payaToken = trim((string) ($request->billing['paya_token'] ?? ''));

        if ($payaToken !== '') {
            return $this->chargeWithToken($request, $payaToken, $config, $credentials);
        }

        $paymentInfo = (object) array_merge(
            $this->defaultPaymentInfo(),
            $credentials['payment_info'] ?? [],
            [
                'RoutingNumber' => (string) ($request->billing['routing_number'] ?? ''),
                'AccountNumber' => (string) ($request->billing['account_number'] ?? ''),
            ]
        );

        if (trim((string) $paymentInfo->RoutingNumber) === '' || trim((string) $paymentInfo->AccountNumber) === '') {
            throw new RuntimeException('Payment cannot be done because account number and routing number are missing in invoice custom fields.');
        }

        $paymentInfo->RequestID    = 'R'.now()->format('ymdHis').random_int(111, 999);
        $paymentInfo->TransactionID = 'T'.now()->format('ymdHis').random_int(111, 999);
        // Paya's CHECK_AMOUNT convention: a positive amount is processed as a debit
        // (payment taken from the customer); a negative amount is a credit (paid back
        // to the customer, i.e. a refund).
        $sign   = strtolower($request->transactionType) === 'credit' ? '-' : '';
        $amount = $sign . number_format($request->amountInCents / 100, 2, '.', '');

        $client = $this->makeSoapClient($config);
        $xml    = $this->makeDataPacket($paymentInfo, $amount, $config['terminal_id']);

        $terminalSettingsMethod = $config['terminal_settings_method'] ?: 'GetCertificationTerminalSettings';
        $processMethod          = $config['process_method'] ?: 'ProcessSingleCertificationCheck';

        $settingsResult = $client->__soapCall($terminalSettingsMethod, []);
        $settingsXml    = (string) ($settingsResult->{$terminalSettingsMethod.'Result'} ?? '');

        if (! $this->isCertified($settingsXml)) {
            throw new RuntimeException($this->certificationFailureMessage($settingsXml));
        }

        \Log::debug('Paya direct charge request', ['method' => $processMethod, 'xml' => $xml]);
        $processResult = $client->__soapCall($processMethod, [['DataPacket' => $xml]]);
        $rawResult = (string) ($processResult->{$processMethod.'Result'} ?? '');
        \Log::debug('Paya direct charge response', ['method' => $processMethod, 'raw' => $rawResult]);

        return $this->parseChargeResponse($rawResult, $paymentInfo->Identifier ?? 'A');
    }

    private function chargeWithToken(ChargeRequest $request, string $payaToken, array $config, array $credentials): array
    {
        $paymentInfo = (object) array_merge(
            $this->defaultPaymentInfo(),
            $credentials['payment_info'] ?? [],
        );
        $paymentInfo->RequestID    = 'R'.now()->format('ymdHis').random_int(111, 999);
        $paymentInfo->TransactionID = 'T'.now()->format('ymdHis').random_int(111, 999);
        // Paya's CHECK_AMOUNT convention: a positive amount is processed as a debit
        // (payment taken from the customer); a negative amount is a credit (paid back
        // to the customer, i.e. a refund).
        $sign   = strtolower($request->transactionType) === 'credit' ? '-' : '';
        $amount = $sign . number_format($request->amountInCents / 100, 2, '.', '');

        $client = $this->makeSoapClient($config);
        $xml    = $this->makeTokenChargeDataPacket($payaToken, $paymentInfo, $amount, $config['terminal_id']);

        $terminalSettingsMethod  = $config['terminal_settings_method'] ?: 'GetCertificationTerminalSettings';
        $processMethod           = ($config['process_method'] ?: 'ProcessSingleCertificationCheck') . 'WithToken';

        $settingsResult = $client->__soapCall($terminalSettingsMethod, []);
        $settingsXml    = (string) ($settingsResult->{$terminalSettingsMethod.'Result'} ?? '');

        if (! $this->isCertified($settingsXml)) {
            throw new RuntimeException($this->certificationFailureMessage($settingsXml));
        }

        $processResult = $client->__soapCall($processMethod, [['DataPacket' => $xml]]);
        $rawResult = (string) ($processResult->{$processMethod.'Result'} ?? '');
        \Log::debug('Paya token charge response', ['method' => $processMethod, 'raw' => $rawResult]);

        return $this->parseChargeResponse(
            $rawResult,
            $paymentInfo->Identifier ?? 'A',
        );
    }

    /**
     * Read-only check for the "Test credentials" button: asks Paya for the terminal's settings
     * (the call every ACH payment makes first) with these credentials. No check is processed
     * and no money moves. Returns one entry per check: ['label', 'status' => pass|warn|fail, 'message'].
     */
    public function testCredentials(array $credentials): array
    {
        $missing = array_values(array_filter(
            ['username' => 'Username', 'password' => 'Password', 'terminal_id' => 'Terminal ID'],
            fn (string $label, string $key) => trim((string) ($credentials[$key] ?? '')) === '',
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($missing !== []) {
            return [['label' => 'Credentials', 'status' => 'fail', 'message' => 'Missing: '.implode(', ', $missing).'. Enter them, or save them first.']];
        }

        $config = $this->resolveConfig($credentials);
        $method = $config['terminal_settings_method'];
        $where  = $config['environment'] === 'production' ? 'Paya live' : 'Paya sandbox (demo)';

        if (! class_exists(SoapClient::class)) {
            return [['label' => 'Connection', 'status' => 'fail', 'message' => 'This server cannot talk to Paya (PHP SOAP extension missing). This is a SimpHub server problem; contact support.']];
        }

        $timeout = ini_set('default_socket_timeout', '20');

        try {
            $result = $this->makeSoapClient($config)->__soapCall($method, []);
            $xml    = (string) ($result->{$method.'Result'} ?? '');
        } catch (\Throwable $e) {
            \Log::warning('Paya credential test: call failed', ['environment' => $config['environment'], 'error' => $e->getMessage()]);

            return [['label' => 'Connection', 'status' => 'fail', 'message' => "Could not get an answer from {$where}: ".mb_substr($e->getMessage(), 0, 200)]];
        } finally {
            if ($timeout !== false) {
                ini_set('default_socket_timeout', $timeout);
            }
        }

        return $this->interpretTerminalSettings($xml, $where);
    }

    /** Turns Paya's terminal-settings answer into the button's checks. */
    public function interpretTerminalSettings(string $xml, string $where): array
    {
        $parsed = $xml !== '' ? @simplexml_load_string($xml) : false;

        if ($parsed === false) {
            return [['label' => 'Login', 'status' => 'fail', 'message' => "{$where} sent an empty or unreadable answer. Try again in a minute."]];
        }

        if (isset($parsed->EXCEPTION)) {
            $message = trim((string) ($parsed->EXCEPTION->MESSAGE ?? $parsed->EXCEPTION->ERROR_MESSAGE ?? ''));
            $hint    = stripos($message, 'not authenticated') !== false
                ? ' Paya does not accept this username and password. They must be the gateway (web service) login Paya has set up for this merchant.'
                : '';

            return [['label' => 'Login', 'status' => 'fail', 'message' => "Rejected by {$where}: ".($message !== '' ? $message : 'no reason given').'.'.$hint]];
        }

        $checks = [['label' => 'Login', 'status' => 'pass', 'message' => "Accepted by {$where}. The username, password and Terminal ID work together. No payment was made."]];

        $sec = strtoupper(trim((string) ($parsed->xpath('//SEC_CODE')[0] ?? '')));
        if ($sec !== '') {
            $checks[] = $sec === 'WEB'
                ? ['label' => 'Terminal type', 'status' => 'pass', 'message' => 'WEB: right for payments customers authorize on the payment page.']
                : ['label' => 'Terminal type', 'status' => 'warn', 'message' => "{$sec}: customers authorize ACH online on the payment page, which normally needs a WEB terminal. Confirm with Paya."];
        }

        return $checks;
    }

    private function parseChargeResponse(string $rawXml, string $identifier): array
    {
        if ($rawXml === '') {
            throw new RuntimeException('Paya gateway returned an empty response.');
        }

        $parsed = simplexml_load_string($rawXml);
        if (! $parsed) {
            throw new RuntimeException('Paya gateway response could not be parsed.');
        }

        $resultCode    = (string) ($parsed->AUTHORIZATION_MESSAGE->RESULT_CODE ?? '');
        $transactionId = (string) ($parsed->AUTHORIZATION_MESSAGE->TRANSACTION_ID ?? '');
        $message       = (string) ($parsed->AUTHORIZATION_MESSAGE->MESSAGE ?? $parsed->VALIDATION_MESSAGE->VALIDATION_ERROR->MESSAGE ?? 'Payment was declined.');

        return [
            'approved'           => $resultCode === '0',
            'result_code'        => $resultCode,
            'transaction_id'     => $transactionId,
            'message'            => $message,
            'response_type'      => (string) ($parsed->AUTHORIZATION_MESSAGE->RESPONSE_TYPE ?? ''),
            'response_type_text' => (string) ($parsed->AUTHORIZATION_MESSAGE->RESPONSE_TYPE_TEXT ?? ''),
            'type_code'          => (string) ($parsed->AUTHORIZATION_MESSAGE->TYPE_CODE ?? ''),
            'code'               => (string) ($parsed->AUTHORIZATION_MESSAGE->CODE ?? ''),
            'request_id'         => (string) ($parsed['REQUEST_ID'] ?? ''),
            'identifier'         => $identifier,
            'raw_xml'            => $rawXml,
        ];
    }

    // No SEC_CODE element in either packet: Paya fixes the SEC code (PPD, CCD, WEB, ...) per Terminal ID
    // and validates against that SEC code's schema, so CHECK rejects it. See
    // https://github.com/PayaDev/PayaServices/blob/main/Authorization%20Gateway/Process.md#what-are-the-different-standard-entry-class-sec-codes
    private function makeTokenChargeDataPacket(string $payaToken, object $paymentInfo, string $amount, string $terminalId): string
    {
        $dom = new DOMDocument('1.0', 'ISO-8859-1');
        $dom->formatOutput = true;

        $auth = $dom->createElement('AUTH_GATEWAY');
        $auth->appendChild(new \DOMAttr('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance'));
        $auth->appendChild(new \DOMAttr('xmlns:xsd', 'http://www.w3.org/2001/XMLSchema'));
        $auth->appendChild(new \DOMAttr('REQUEST_ID', $paymentInfo->RequestID));

        $transaction = $dom->createElement('TRANSACTION');
        $transaction->appendChild($dom->createElement('TRANSACTION_ID', $paymentInfo->TransactionID));

        $merchant = $dom->createElement('MERCHANT');
        $merchant->appendChild($dom->createElement('TERMINAL_ID', $terminalId));
        $transaction->appendChild($merchant);

        $packet = $dom->createElement('PACKET');
        $packet->appendChild($dom->createElement('IDENTIFIER', 'R'));

        $account = $dom->createElement('ACCOUNT');
        $account->appendChild($dom->createElement('TOKEN', $payaToken));
        $packet->appendChild($account);

        $consumer = $dom->createElement('CONSUMER');
        foreach ([
            'FIRST_NAME'   => $paymentInfo->FirstName,
            'LAST_NAME'    => $paymentInfo->LastName,
            'ADDRESS1'     => $paymentInfo->Address1,
            'ADDRESS2'     => $paymentInfo->Address2,
            'CITY'         => $paymentInfo->City,
            'STATE'        => $paymentInfo->State,
            'ZIP'          => $paymentInfo->Zip,
            'PHONE_NUMBER' => $paymentInfo->PhoneNumber,
            'DL_STATE'     => $paymentInfo->DLState,
            'DL_NUMBER'    => $paymentInfo->DLNumber,
        ] as $name => $value) {
            if (in_array($name, ['DL_STATE', 'DL_NUMBER'], true) && trim((string) $value) === '') {
                continue;
            }
            $consumer->appendChild($dom->createElement($name, (string) $value));
        }
        $consumer->appendChild($dom->createElement('COURTESY_CARD_ID'));
        $packet->appendChild($consumer);

        $check = $dom->createElement('CHECK');
        $check->appendChild($dom->createElement('CHECK_AMOUNT', $amount));
        $packet->appendChild($check);

        $transaction->appendChild($packet);
        $auth->appendChild($transaction);

        return $dom->saveXML($auth);
    }

    private function makeSoapClient(array $config): SoapClient
    {
        $wsdl = $config['environment'] === 'production'
            ? base_path('paya_payment/AuthGatewayWSDL-GetiGateway.eftchecks.com.xml')
            : base_path('paya_payment/AuthGatewayWSDL-Demo.eftchecks.com.xml');

        $client = new SoapClient($wsdl, [
            'trace' => true,
            'exceptions' => true,
            'cache_wsdl' => WSDL_CACHE_NONE,
        ]);

        $header = new SoapHeader($config['namespace'], 'AuthGatewayHeader', [
            'UserName' => $config['username'],
            'Password' => $config['password'],
            'TerminalID' => $config['terminal_id'],
        ]);

        $client->__setSoapHeaders([$header]);

        return $client;
    }

    private function makeDataPacket(object $paymentInfo, string $amount, string $terminalId): string
    {
        $dom = new DOMDocument('1.0', 'ISO-8859-1');
        $dom->formatOutput = true;

        $auth = $dom->createElement('AUTH_GATEWAY');
        $auth->appendChild(new \DOMAttr('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance'));
        $auth->appendChild(new \DOMAttr('xmlns:xsd', 'http://www.w3.org/2001/XMLSchema'));
        $auth->appendChild(new \DOMAttr('REQUEST_ID', $paymentInfo->RequestID));

        $transaction = $dom->createElement('TRANSACTION');
        $transaction->appendChild($dom->createElement('TRANSACTION_ID', $paymentInfo->TransactionID));

        $merchant = $dom->createElement('MERCHANT');
        $merchant->appendChild($dom->createElement('TERMINAL_ID', $terminalId));
        $transaction->appendChild($merchant);

        $packet = $dom->createElement('PACKET');
        $packet->appendChild($dom->createElement('IDENTIFIER', 'R'));

        $account = $dom->createElement('ACCOUNT');
        $account->appendChild($dom->createElement('ROUTING_NUMBER', $paymentInfo->RoutingNumber));
        $account->appendChild($dom->createElement('ACCOUNT_NUMBER', $paymentInfo->AccountNumber));
        $account->appendChild($dom->createElement('ACCOUNT_TYPE', 'Checking'));
        $packet->appendChild($account);

        $consumer = $dom->createElement('CONSUMER');
        foreach ([
            'FIRST_NAME' => $paymentInfo->FirstName,
            'LAST_NAME' => $paymentInfo->LastName,
            'ADDRESS1' => $paymentInfo->Address1,
            'ADDRESS2' => $paymentInfo->Address2,
            'CITY' => $paymentInfo->City,
            'STATE' => $paymentInfo->State,
            'ZIP' => $paymentInfo->Zip,
            'PHONE_NUMBER' => $paymentInfo->PhoneNumber,
            'DL_STATE' => $paymentInfo->DLState,
            'DL_NUMBER' => $paymentInfo->DLNumber,
        ] as $name => $value) {
            // Skip DL fields when not configured — terminals with DLOptional schema
            // reject any DL value that doesn't match the state mask, so omit rather than guess.
            if (in_array($name, ['DL_STATE', 'DL_NUMBER'], true) && trim((string) $value) === '') {
                continue;
            }
            $consumer->appendChild($dom->createElement($name, (string) $value));
        }
        $consumer->appendChild($dom->createElement('COURTESY_CARD_ID'));
        $packet->appendChild($consumer);

        $check = $dom->createElement('CHECK');
        $check->appendChild($dom->createElement('CHECK_AMOUNT', $amount));
        $packet->appendChild($check);

        $transaction->appendChild($packet);
        $auth->appendChild($transaction);

        return $dom->saveXML($auth);
    }

    private function isCertified(string $xml): bool
    {
        if ($xml === '') {
            return false;
        }

        $parsed = simplexml_load_string($xml);

        return $parsed !== false && ! isset($parsed->EXCEPTION);
    }

    private function resolveConfig(array $credentials): array
    {
        $isProduction = ($credentials['environment'] ?? 'sandbox') === 'production';

        return [
            'environment'              => $isProduction ? 'production' : 'sandbox',
            'username'                 => (string) ($credentials['username']    ?? ''),
            'password'                 => (string) ($credentials['password']    ?? ''),
            'terminal_id'              => (string) ($credentials['terminal_id'] ?? ''),
            'namespace'                => $this->normalizeNamespace(
                (string) ($credentials['namespace'] ?? 'http://tempuri.org/GETI.eMagnus.WebServices/AuthGateway')
            ),
            'terminal_settings_method' => $isProduction ? 'GetTerminalSettings'   : 'GetCertificationTerminalSettings',
            'process_method'           => $isProduction ? 'ProcessSingleCheck'     : 'ProcessSingleCertificationCheck',
        ];
    }

    private function defaultPaymentInfo(): array
    {
        return [
            'RoutingNumber' => '',
            'AccountNumber' => '',
            'CheckNumber' => env('PAYA_CHECK_NUMBER', '11111'),
            'FirstName' => env('PAYA_FIRST_NAME', 'Sandbox'),
            'LastName' => env('PAYA_LAST_NAME', 'Payer'),
            'Address1' => env('PAYA_ADDRESS1', '123 Demo Street'),
            'Address2' => env('PAYA_ADDRESS2', 'Suite 100'),
            'City' => env('PAYA_CITY', 'Memphis'),
            'State' => env('PAYA_STATE', 'TN'),
            'Zip' => env('PAYA_ZIP', '38103'),
            'PhoneNumber' => env('PAYA_PHONE_NUMBER', '9015551212'),
            'DLState' => env('PAYA_DL_STATE', ''),
            'DLNumber' => env('PAYA_DL_NUMBER', ''),
        ];
    }

    private function credentialValue(array $credentials, string $key, string $envKey, string $default): string
    {
        $value = $credentials[$key] ?? null;

        if (is_string($value) && trim($value) !== '') {
            return $value;
        }

        return (string) env($envKey, $default);
    }

    private function certificationFailureMessage(string $settingsXml): string
    {
        if ($settingsXml === '') {
            return 'Paya certification terminal settings failed: empty response from gateway.';
        }

        $parsed = simplexml_load_string($settingsXml);

        if ($parsed === false) {
            return 'Paya certification terminal settings failed: invalid XML returned by gateway.';
        }

        $message = (string) ($parsed->EXCEPTION->MESSAGE ?? $parsed->EXCEPTION->ERROR_MESSAGE ?? '');
        $code = (string) ($parsed->EXCEPTION->CODE ?? '');

        if ($message !== '') {
            return 'Paya certification terminal settings failed: '.$message.($code !== '' ? " ({$code})" : '');
        }

        return 'Paya certification terminal settings failed.';
    }

    private function normalizeNamespace(string $namespace): string
    {
        $namespace = trim($namespace);

        if ($namespace === '') {
            return 'http://tempuri.org/GETI.eMagnus.WebServices/AuthGateway';
        }

        foreach ([
            '/GetCertificationTerminalSettings',
            '/ProcessSingleCertificationCheck',
            '/GetTerminalSettings',
            '/ProcessSingleCheck',
        ] as $suffix) {
            if (str_ends_with($namespace, $suffix)) {
                return substr($namespace, 0, -strlen($suffix));
            }
        }

        return $namespace;
    }
}
