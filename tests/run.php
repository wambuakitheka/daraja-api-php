<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/payments.php';

$count = 0;

function expect(bool $condition, string $description): void
{
    global $count;

    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $description);
    }

    $count++;

    echo "PASS: $description\n";
}

final class FakeProvider implements PaymentProvider
{
    public int $calls = 0;
    public bool $fail = false;

    public array $response = [
        'ResponseCode' => '0',
        'MerchantRequestID' => 'merchant-test',
        'CheckoutRequestID' => 'checkout-test',
    ];

    public array $queryResponse = [];

    public function initiate(array $payment): array
    {
        $this->calls++;

        if ($this->fail) {
            throw new DarajaError('Mock timeout');
        }

        return $this->response;
    }

    public function query(string $checkoutId): array
    {
        return $this->queryResponse;
    }
}

$db = database(':memory:');
$provider = new FakeProvider();
$payments = new Payments($db, $provider);

$id = bin2hex(random_bytes(16));

$payment = $payments->create($id, '0712345678', '10');

expect($payment['phone'] === '254712345678', 'Kenyan phone normalization');

expect($payment['status'] === 'pending', 'Initiation is not confirmation');

$payments->create($id, '0712345678', '10');

expect($provider->calls === 1, 'Duplicate request does not initiate another STK Push');

$invalid = false;

try {
    $payments->create(bin2hex(random_bytes(16)), '123', '0');
} catch (InvalidArgumentException) {
    $invalid = true;
}

expect($invalid, 'Invalid payment rejected');

$event = [
    'Body' => [
        'stkCallback' => [
            'CheckoutRequestID' => 'checkout-test',
            'MerchantRequestID' => 'merchant-test',
            'ResultCode' => 0,
            'CallbackMetadata' => [
                'Item' => [
                    ['Name' => 'Amount', 'Value' => 10],
                    ['Name' => 'PhoneNumber', 'Value' => 254712345678],
                    ['Name' => 'MpesaReceiptNumber', 'Value' => 'TEST123'],
                ],
            ],
        ],
    ],
];

$wrong = $event;
$wrong['Body']['stkCallback']['CheckoutRequestID'] = 'wrong-id';

expect(
    $payments->callback($payment['callback_token'], $wrong) === 400,
    'Callback identifier mismatch rejected'
);

$wrong = $event;
$wrong['Body']['stkCallback']['CallbackMetadata']['Item'][0]['Value'] = 50;

expect(
    $payments->callback($payment['callback_token'], $wrong) === 400,
    'Callback amount mismatch rejected'
);

expect(
    $payments->callback(str_repeat('a', 64), $event) === 404,
    'Unknown callback token rejected'
);

expect(
    $payments->callback($payment['callback_token'], $event) === 200,
    'Valid callback recorded'
);

expect(
    $payments->find($id)['status'] === 'pending',
    'Callback alone cannot confirm payment'
);

$replay = $event;
$replay['Body']['stkCallback']['CallbackMetadata']['Item'][2]['Value'] = 'OTHER123';

$payments->callback($payment['callback_token'], $replay);

expect(
    $payments->find($id)['reported_receipt'] === 'TEST123',
    'Callback replay cannot replace first receipt'
);

$provider->queryResponse = [
    'ResponseCode' => '0',
    'ResultCode' => '1032',
    'CheckoutRequestID' => 'checkout-test',
];

$payments->query($id);

expect(
    $payments->find($id)['status'] === 'pending',
    'Non-successful query remains unconfirmed'
);

$provider->queryResponse = [
    'ResponseCode' => '0',
    'ResultCode' => '0',
    'CheckoutRequestID' => 'wrong-id',
];

$payments->query($id);

expect(
    $payments->find($id)['status'] === 'pending',
    'Mismatched query cannot confirm payment'
);

$provider->queryResponse['CheckoutRequestID'] = 'checkout-test';

$payments->query($id);

expect(
    $payments->find($id)['status'] === 'confirmed',
    'Matching successful Daraja query confirms payment'
);

$provider->queryResponse['ResultCode'] = '1032';
$payments->query($id);

expect(
    $payments->find($id)['status'] === 'confirmed',
    'Confirmed payment cannot be downgraded'
);

$provider->fail = true;

$unknown = $payments->create(
    bin2hex(random_bytes(16)),
    '0712345678',
    1
);

expect(
    $unknown['status'] === 'unknown',
    'Uncertain initiation remains recorded'
);

expect(
    valid_csrf('test-token', 'test-token', 'http://127.0.0.1:8351', '127.0.0.1:8351'),
    'Same-origin CSRF token accepted'
);

expect(
    !valid_csrf('test-token', 'wrong', 'http://127.0.0.1:8351', '127.0.0.1:8351'),
    'Invalid CSRF token rejected'
);

expect(
    !valid_csrf('test-token', 'test-token', 'null', '127.0.0.1:8351'),
    'Null browser origin rejected'
);

expect(
    valid_origin('https://callback.example.test'),
    'HTTPS callback origin accepted'
);

expect(
    !valid_origin('http://localhost:8352'),
    'Local callback origin rejected'
);

$config = [
    'consumer_key' => 'test-key',
    'consumer_secret' => 'test-secret',
    'shortcode' => '174379',
    'passkey' => 'test-passkey',
    'callback_base' => 'https://callback.example.test',
];

$requests = [];

$transport = function ($url, $payload, $basic, $bearer) use (&$requests) {
    $requests[] = [$url, $payload, $basic, $bearer];

    if ($payload === null) {
        return ['access_token' => 'mock-token'];
    }

    return [
        'ResponseCode' => '0',
        'MerchantRequestID' => 'merchant-test',
        'CheckoutRequestID' => 'checkout-test',
    ];
};

$daraja = new Daraja($config, $transport);

$daraja->initiate($payment);

expect(
    $requests[0][0] === SANDBOX_URL . '/oauth/v1/generate?grant_type=client_credentials',
    'Sandbox OAuth endpoint verified'
);

expect(
    $requests[0][2] === ['test-key', 'test-secret'],
    'OAuth Basic authentication verified'
);

expect(
    $requests[1][0] === SANDBOX_URL . '/mpesa/stkpush/v1/processrequest',
    'STK Push endpoint verified'
);

$payload = $requests[1][1];

expect(
    $requests[1][3] === 'mock-token',
    'Bearer token transport verified'
);

expect(
    base64_decode($payload['Password'])
        === '174379test-passkey' . $payload['Timestamp'],
    'M-Pesa Express password construction verified'
);

expect(
    $payload['CallBackURL']
        === $config['callback_base'] . '/callbacks/stk/' . $payment['callback_token'] . '/',
    'Per-transaction callback URL verified'
);

expect(
    $payload['TransactionType'] === 'CustomerPayBillOnline',
    'Sandbox PayBill transaction contract verified'
);

$daraja->query('checkout-test');

expect(
    $requests[3][0] === SANDBOX_URL . '/mpesa/stkpushquery/v1/query',
    'STK Query endpoint verified'
);

$template = file_get_contents(ROOT . '/templates/dashboard.php');

expect(
    str_contains($template, 'data-payment-progress')
        && str_contains($template, 'payment-progress.js'),
    'Dashboard progress indicators integrated'
);

$envSecret = 'abc#= $ " \\ value';
$dotenvText = implode("\n", [
    '# sandbox',
    'DARAJA_CONSUMER_KEY=test-key',
    'DARAJA_CONSUMER_SECRET=' . json_encode($envSecret),
    'DARAJA_SHORTCODE=174379',
    "DARAJA_PASSKEY='literal#key'",
    'DARAJA_CALLBACK_BASE_URL=',
]);

$envConfig = config_from_env(parse_daraja_env($dotenvText));

expect(
    $envConfig['consumer_secret'] === $envSecret
        && $envConfig['passkey'] === 'literal#key'
        && $envConfig['callback_base'] === '',
    'Dotenv preserves quoted secrets and placeholders'
);

$duplicateRejected = false;
try {
    parse_daraja_env("DARAJA_PASSKEY=a\nDARAJA_PASSKEY=b");
} catch (RuntimeException) {
    $duplicateRejected = true;
}
expect($duplicateRejected, 'Duplicate dotenv variables rejected');

echo "\nALL $count TESTS PASSED\n";
echo "Tests used mocked provider responses and in-memory SQLite.\n";
