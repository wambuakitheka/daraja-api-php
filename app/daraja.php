<?php

declare(strict_types=1);

require_once __DIR__ . '/core.php';

final class DarajaError extends RuntimeException {}

interface PaymentProvider
{
    public function initiate(array $payment): array;

    public function query(string $checkoutId): array;
}

function request_json(
    string $url,
    ?array $payload,
    ?array $basic,
    ?string $bearer
): array {
    $curl = curl_init($url);

    if ($curl === false) {
        throw new DarajaError('HTTP client unavailable.');
    }

    $headers = ['Accept: application/json'];

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];

    // Use an explicitly installed trusted CA bundle when available.
    // Otherwise use Windows native certificate roots when supported.
    // Peer and hostname verification remain enabled in every case.
    $localCa = ROOT . '/config.local.ca.pem';

    if (is_file($localCa)) {
        $options[CURLOPT_CAINFO] = $localCa;
    } elseif (
        PHP_OS_FAMILY === 'Windows'
        && defined('CURLSSLOPT_NATIVE_CA')
    ) {
        $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }

    if ($basic !== null) {
        $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
        $options[CURLOPT_USERPWD] = $basic[0] . ':' . $basic[1];
    }

    if ($bearer !== null) {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }

    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = json_encode(
            $payload,
            JSON_THROW_ON_ERROR
        );
    }

    $options[CURLOPT_HTTPHEADER] = $headers;

    try {
        curl_setopt_array($curl, $options);

        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);

        if ($body === false) {
            throw new DarajaError(
                'HTTPS transport failed. cURL code: ' . curl_errno($curl)
            );
        }

        if ($status < 200 || $status >= 300) {
            throw new DarajaError(
                'Daraja request unsuccessful. HTTP status: ' . $status
            );
        }

        $result = json_decode($body, true, 32, JSON_THROW_ON_ERROR);

        if (!is_array($result)) {
            throw new DarajaError('Unexpected provider response.');
        }

        return $result;
    } catch (JsonException $error) {
        throw new DarajaError('Invalid provider response.', 0, $error);
    } finally {
        curl_close($curl);
    }
}

final class Daraja implements PaymentProvider
{
    private Closure $transport;

    public function __construct(
        private array $config,
        ?Closure $transport = null
    ) {
        $this->transport = $transport
            ?? Closure::fromCallable('request_json');
    }

    public function token(): string
    {
        if (!valid_credentials($this->config)) {
            throw new DarajaError('Sandbox credentials are incomplete.');
        }

        $result = ($this->transport)(
            SANDBOX_URL . '/oauth/v1/generate?grant_type=client_credentials',
            null,
            [
                $this->config['consumer_key'],
                $this->config['consumer_secret'],
            ],
            null
        );

        $token = $result['access_token'] ?? null;

        if (
            !is_string($token)
            || $token === ''
            || preg_match('/[\r\n]/', $token)
        ) {
            throw new DarajaError('OAuth token was not returned.');
        }

        return $token;
    }

    private function signature(): array
    {
        $timestamp = (new DateTimeImmutable(
            'now',
            new DateTimeZone('Africa/Nairobi')
        ))->format('YmdHis');

        return [
            'BusinessShortCode' => $this->config['shortcode'],
            'Password' => base64_encode(
                $this->config['shortcode']
                . $this->config['passkey']
                . $timestamp
            ),
            'Timestamp' => $timestamp,
        ];
    }

    private function send(string $endpoint, array $payload): array
    {
        return ($this->transport)(
            SANDBOX_URL . $endpoint,
            $payload,
            null,
            $this->token()
        );
    }

    public function initiate(array $payment): array
    {
        if (!configured($this->config)) {
            throw new DarajaError('Sandbox configuration is incomplete.');
        }

        $callback = rtrim($this->config['callback_base'], '/')
            . '/callbacks/stk/' . $payment['callback_token'] . '/';

        return $this->send(
            '/mpesa/stkpush/v1/processrequest',
            $this->signature() + [
                'TransactionType' => 'CustomerPayBillOnline',
                'Amount' => (int) $payment['amount'],
                'PartyA' => $payment['phone'],
                'PartyB' => $this->config['shortcode'],
                'PhoneNumber' => $payment['phone'],
                'CallBackURL' => $callback,
                'AccountReference' => $payment['reference'],
                'TransactionDesc' => 'WambuLabs payment',
            ]
        );
    }

    public function query(string $checkoutId): array
    {
        return $this->send(
            '/mpesa/stkpushquery/v1/query',
            $this->signature() + [
                'CheckoutRequestID' => $checkoutId,
            ]
        );
    }
}
