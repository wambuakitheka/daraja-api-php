<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once __DIR__ . '/../app/payments.php';

$callbackOnly = getenv('DARAJA_CALLBACK_ONLY') === '1';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: ' . ($callbackOnly ? 'no-referrer' : 'same-origin'));
header(
    "Content-Security-Policy: default-src 'none'; "
    . "script-src 'self'; style-src 'self'; img-src 'self' data:; "
    . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
);

function json_response(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body);
    exit;
}

function not_found(): never
{
    http_response_code(404);
    echo 'Not found.';
    exit;
}

function method_not_allowed(string $method): never
{
    header('Allow: ' . $method);
    http_response_code(405);
    echo 'Method not allowed.';
    exit;
}

function redirect_dashboard(): never
{
    header('Location: /', true, 303);
    exit;
}

try {
    $path = parse_url(
        $_SERVER['REQUEST_URI'] ?? '/',
        PHP_URL_PATH
    );

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $host = $_SERVER['HTTP_HOST'] ?? '';

    if (!is_string($path)) {
        not_found();
    }

    if (
        $method === 'POST'
        && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 32768
    ) {
        json_response(['error' => 'Request too large'], 413);
    }

    if ($callbackOnly) {
        if (!preg_match(
            '~^/callbacks/stk/([a-f0-9]{64})/$~D',
            $path,
            $matches
        )) {
            not_found();
        }

        if ($method !== 'POST') {
            method_not_allowed('POST');
        }

        $contentType = strtolower(trim(explode(
            ';',
            $_SERVER['CONTENT_TYPE'] ?? ''
        )[0]));

        if ($contentType !== 'application/json') {
            json_response(['error' => 'JSON required'], 415);
        }

        $body = file_get_contents('php://input', false, null, 0, 32769);

        if ($body === false || strlen($body) > 32768) {
            json_response(['error' => 'Request too large'], 413);
        }

        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            json_response(['error' => 'Invalid callback'], 400);
        }

        if (!is_array($payload)) {
            json_response(['error' => 'Invalid callback'], 400);
        }

        $service = new Payments(database(), new Daraja(config()));
        $status = $service->callback($matches[1], $payload);

        if ($status === 200) {
            json_response(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }

        json_response(['error' => 'Callback not accepted'], $status);
    }

    // The dashboard is deliberately restricted to the local computer.
    if (!in_array($host, ['127.0.0.1:8351', 'localhost:8351'], true)) {
        not_found();
    }

    $assets = [
        '/assets/app.css' => 'text/css; charset=utf-8',
        '/assets/payment-progress.css' => 'text/css; charset=utf-8',
        '/assets/payment-progress.js' => 'text/javascript; charset=utf-8',
        '/assets/favicon.svg' => 'image/svg+xml',
    ];

    if (isset($assets[$path])) {
        if ($method !== 'GET') {
            method_not_allowed('GET');
        }

        $file = __DIR__ . $path;

        if (!is_file($file)) {
            not_found();
        }

        header('Content-Type: ' . $assets[$path]);
        readfile($file);
        exit;
    }

    if ($path === '/health/') {
        if ($method !== 'GET') {
            method_not_allowed('GET');
        }

        database();

        json_response([
            'status' => 'ok',
            'product' => 'daraja-api-php',
            'environment' => 'sandbox',
        ]);
    }

    $isCreate = $path === '/payments/create/';

    $isQuery = preg_match(
        '~^/payments/([a-f0-9]{32})/query/$~D',
        $path,
        $queryMatch
    ) === 1;

    if ($path !== '/' && !$isCreate && !$isQuery) {
        not_found();
    }

    if (($isCreate || $isQuery) && $method !== 'POST') {
        method_not_allowed('POST');
    }

    if ($path === '/' && $method !== 'GET') {
        method_not_allowed('GET');
    }

    session_name('WAMBU_DARAJA_PHP');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => false,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    if (!session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'use_trans_sid' => 0,
    ])) {
        throw new RuntimeException('Local session unavailable.');
    }

    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    $csrf = $_SESSION['csrf'];

    // Release the session lock before a potentially slow API request.
    session_write_close();

    if ($method === 'POST') {
        if (
            ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site'
            || !valid_csrf(
                $csrf,
                $_POST['csrf'] ?? null,
                $_SERVER['HTTP_ORIGIN'] ?? null,
                $host
            )
        ) {
            json_response(['error' => 'CSRF verification failed'], 403);
        }
    }

    $settings = config();
    $ready = configured($settings);
    $service = new Payments(database(), new Daraja($settings));
    $error = '';

    if ($isCreate) {
        if (!$ready) {
            http_response_code(503);
            $error = 'Configure sandbox credentials and callback origin.';
        } else {
            try {
                $requestId = $_POST['request_id'] ?? '';

                if (!is_string($requestId)) {
                    throw new InvalidArgumentException('Invalid request.');
                }

                $service->create(
                    $requestId,
                    $_POST['phone'] ?? null,
                    $_POST['amount'] ?? null
                );

                redirect_dashboard();
            } catch (InvalidArgumentException $exception) {
                http_response_code(400);
                $error = $exception->getMessage();
            }
        }
    }

    if ($isQuery) {
        if (!$ready) {
            http_response_code(503);
            $error = 'Sandbox configuration is incomplete.';
        } else {
            if (!$service->query($queryMatch[1])) {
                not_found();
            }

            redirect_dashboard();
        }
    }

    $stats = $service->stats();
    $payments = $service->latest();
    $requestId = bin2hex(random_bytes(16));

    header('Content-Type: text/html; charset=utf-8');

    require __DIR__ . '/../templates/dashboard.php';

} catch (Throwable $error) {
    error_log('Daraja PHP request failed: ' . get_class($error));

    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to process the request.';
}
