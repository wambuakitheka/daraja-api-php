<?php

declare(strict_types=1);

const ROOT = __DIR__ . '/..';
const SANDBOX_URL = 'https://sandbox.safaricom.co.ke';

date_default_timezone_set('Africa/Nairobi');

function parse_daraja_env(string $text): array
{
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }

    $values = [];

    foreach (preg_split('/\r\n|\n|\r/', $text) as $raw) {
        $line = trim($raw);

        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/D', $line, $match)
            || array_key_exists($match[1], $values)) {
            throw new RuntimeException('Invalid .env syntax or duplicate variable.');
        }

        $value = trim($match[2]);

        if (str_starts_with($value, '"')) {
            try {
                $value = json_decode($value, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new RuntimeException('Invalid quoted .env value.');
            }

            if (!is_string($value)) {
                throw new RuntimeException('Invalid quoted .env value.');
            }
        } elseif (str_starts_with($value, "'")) {
            if (strlen($value) < 2 || !str_ends_with($value, "'")) {
                throw new RuntimeException('Invalid quoted .env value.');
            }

            $value = substr($value, 1, -1);
        } else {
            $value = trim(preg_replace('/\s+#.*$/', '', $value));
        }

        $values[$match[1]] = $value;
    }

    return $values;
}

function config_from_env(array $values): array
{
    return [
        'consumer_key' => $values['DARAJA_CONSUMER_KEY'] ?? '',
        'consumer_secret' => $values['DARAJA_CONSUMER_SECRET'] ?? '',
        'shortcode' => ($values['DARAJA_SHORTCODE'] ?? '') ?: '174379',
        'passkey' => $values['DARAJA_PASSKEY'] ?? '',
        'callback_base' => $values['DARAJA_CALLBACK_BASE_URL'] ?? '',
    ];
}

function config(): array
{
    $local = ROOT . '/.env';
    $file = is_file($local) ? $local : ROOT . '/.env.example';
    return config_from_env(parse_daraja_env(file_get_contents($file)));
}

function valid_origin(mixed $value): bool
{
    if (!is_string($value) || $value === '') {
        return false;
    }

    $url = parse_url($value);

    if (!is_array($url)) {
        return false;
    }

    $host = $url['host'] ?? '';

    return ($url['scheme'] ?? '') === 'https'
        && preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/iD', $host) === 1
        && !filter_var($host, FILTER_VALIDATE_IP)
        && !isset($url['user'], $url['pass'])
        && !isset($url['user'])
        && !isset($url['pass'])
        && !isset($url['query'])
        && !isset($url['fragment'])
        && in_array($url['path'] ?? '', ['', '/'], true)
        && ($url['port'] ?? 443) === 443;
}

function valid_credentials(array $config): bool
{
    foreach (['consumer_key', 'consumer_secret', 'passkey'] as $key) {
        $value = $config[$key] ?? null;

        if (
            !is_string($value)
            || preg_match('/^[!-~]+$/D', $value) !== 1
        ) {
            return false;
        }
    }

    return is_string($config['shortcode'] ?? null)
        && preg_match('/^[0-9]{5,7}$/D', $config['shortcode']) === 1;
}

function configured(array $config): bool
{
    return valid_credentials($config)
        && valid_origin($config['callback_base'] ?? null);
}

function database(?string $filename = null): PDO
{
    if ($filename === null) {
        $directory = ROOT . '/data';

        if (!is_dir($directory)) {
            if (!mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Database directory unavailable.');
            }
        }

        $filename = $directory . '/payments.sqlite3';
    }

    $db = new PDO('sqlite:' . $filename, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $db->exec('PRAGMA busy_timeout = 10000');
    $db->exec('PRAGMA foreign_keys = ON');

    $db->exec("
        CREATE TABLE IF NOT EXISTS payments (
            id TEXT PRIMARY KEY,
            callback_token TEXT NOT NULL UNIQUE,
            reference TEXT NOT NULL UNIQUE,
            phone TEXT NOT NULL,
            amount INTEGER NOT NULL CHECK(amount BETWEEN 1 AND 1000),
            status TEXT NOT NULL
                CHECK(status IN ('submitting','pending','unknown','confirmed')),
            merchant_request_id TEXT,
            checkout_request_id TEXT UNIQUE,
            callback_code INTEGER,
            callback_received_at TEXT,
            reported_receipt TEXT,
            query_result_code INTEGER,
            last_queried_at TEXT,
            message TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL
        )
    ");

    $db->exec("
        CREATE INDEX IF NOT EXISTS payment_status_idx
        ON payments(status, created_at)
    ");

    return $db;
}

function utc_now(): string
{
    return gmdate('c');
}

function normalize_phone(mixed $value): string
{
    if (!is_string($value)) {
        throw new InvalidArgumentException('Enter a Kenyan mobile number.');
    }

    $phone = preg_replace('/[\s-]+/', '', trim($value));

    if (str_starts_with($phone, '+')) {
        $phone = substr($phone, 1);
    }

    if (str_starts_with($phone, '0')) {
        $phone = '254' . substr($phone, 1);
    }

    if (!preg_match('/^254[17][0-9]{8}$/D', $phone)) {
        throw new InvalidArgumentException('Enter a valid Kenyan mobile number.');
    }

    return $phone;
}

function normalize_amount(mixed $value): int
{
    if (
        !is_int($value)
        && !(is_string($value) && preg_match('/^[0-9]{1,4}$/D', $value))
    ) {
        throw new InvalidArgumentException('Enter a whole-number amount.');
    }

    $amount = (int) $value;

    if ($amount < 1 || $amount > 1000) {
        throw new InvalidArgumentException('Amount must be KES 1 to 1,000.');
    }

    return $amount;
}

function result_code(mixed $value): ?int
{
    if (is_int($value)) {
        return $value;
    }

    if (is_string($value) && preg_match('/^-?[0-9]{1,9}$/D', $value)) {
        return (int) $value;
    }

    return null;
}

function valid_provider_id(mixed $value): bool
{
    return is_string($value)
        && strlen($value) > 0
        && strlen($value) <= 200;
}

function valid_csrf(
    string $expected,
    mixed $submitted,
    ?string $origin,
    string $host
): bool {
    return is_string($submitted)
        && $expected !== ''
        && hash_equals($expected, $submitted)
        && ($origin === null || $origin === 'http://' . $host);
}

function e(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}
