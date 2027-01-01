<?php

declare(strict_types=1);

require_once __DIR__ . '/daraja.php';

final class Payments
{
    public function __construct(
        private PDO $db,
        private PaymentProvider $provider
    ) {}

    private function execute(string $sql, array $args = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($args);

        return $statement;
    }

    public function find(string $id): ?array
    {
        $row = $this->execute(
            'SELECT * FROM payments WHERE id = ?',
            [$id]
        )->fetch();

        return $row === false ? null : $row;
    }

    public function latest(): array
    {
        return $this->db->query(
            'SELECT * FROM payments ORDER BY created_at DESC LIMIT 100'
        )->fetchAll();
    }

    public function stats(): array
    {
        return $this->db->query("
            SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END)
                    AS confirmed,
                COALESCE(SUM(
                    CASE WHEN status = 'confirmed' THEN amount ELSE 0 END
                ), 0) AS confirmed_amount
            FROM payments
        ")->fetch();
    }

    public function create(
        string $id,
        mixed $phone,
        mixed $amount
    ): array {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new InvalidArgumentException('Invalid payment request.');
        }

        $phone = normalize_phone($phone);
        $amount = normalize_amount($amount);

        $created = $this->execute("
            INSERT INTO payments (
                id, callback_token, reference, phone, amount,
                status, created_at, message
            )
            VALUES (?, ?, ?, ?, ?, 'submitting', ?, ?)
            ON CONFLICT(id) DO NOTHING
        ", [
            $id,
            bin2hex(random_bytes(32)),
            'WL' . strtoupper(bin2hex(random_bytes(5))),
            $phone,
            $amount,
            utc_now(),
            'Submitting payment request.',
        ])->rowCount();

        if ($created === 0) {
            return $this->find($id);
        }

        $payment = $this->find($id);

        try {
            $response = $this->provider->initiate($payment);

            $merchant = $response['MerchantRequestID'] ?? null;
            $checkout = $response['CheckoutRequestID'] ?? null;

            if (
                result_code($response['ResponseCode'] ?? null) !== 0
                || !valid_provider_id($merchant)
                || !valid_provider_id($checkout)
            ) {
                throw new DarajaError('Unable to establish acceptance.');
            }

            $this->execute("
                UPDATE payments
                SET status = 'pending',
                    merchant_request_id = ?,
                    checkout_request_id = ?,
                    message = ?
                WHERE id = ?
            ", [
                $merchant,
                $checkout,
                'STK request accepted. Awaiting confirmation.',
                $id,
            ]);
        } catch (DarajaError | PDOException $error) {
            $this->execute("
                UPDATE payments
                SET status = 'unknown', message = ?
                WHERE id = ?
            ", [
                'Request outcome uncertain. Do not automatically resubmit.',
                $id,
            ]);
        }

        return $this->find($id);
    }

    public function query(string $id): bool
    {
        $payment = $this->find($id);

        if ($payment === null) {
            return false;
        }

        if (
            empty($payment['checkout_request_id'])
            || $payment['status'] === 'confirmed'
        ) {
            return true;
        }

        try {
            $response = $this->provider->query(
                $payment['checkout_request_id']
            );

            $matches = (
                ($response['CheckoutRequestID'] ?? null)
                    === $payment['checkout_request_id']
                && (
                    !isset($response['MerchantRequestID'])
                    || $response['MerchantRequestID']
                        === $payment['merchant_request_id']
                )
            );

            $code = $matches
                ? result_code($response['ResultCode'] ?? null)
                : null;

            $success = $matches
                && $code === 0
                && result_code($response['ResponseCode'] ?? null) === 0;

            $this->execute("
                UPDATE payments
                SET status = ?,
                    query_result_code = ?,
                    last_queried_at = ?,
                    message = ?
                WHERE id = ? AND status <> 'confirmed'
            ", [
                $success ? 'confirmed' : $payment['status'],
                $code,
                utc_now(),
                $success
                    ? 'Payment confirmed by Daraja status query.'
                    : 'Latest query has not confirmed payment.',
                $id,
            ]);
        } catch (DarajaError $error) {
            $this->execute("
                UPDATE payments
                SET last_queried_at = ?, message = ?
                WHERE id = ? AND status <> 'confirmed'
            ", [
                utc_now(),
                'Status query unavailable. Check again later.',
                $id,
            ]);
        }

        return true;
    }

    public function callback(string $token, array $payload): int
    {
        $payment = $this->execute(
            'SELECT * FROM payments WHERE callback_token = ?',
            [$token]
        )->fetch();

        if ($payment === false) {
            return 404;
        }

        $event = $payload['Body']['stkCallback'] ?? null;

        if (!is_array($event)) {
            return 400;
        }

        $code = result_code($event['ResultCode'] ?? null);

        if ($code === null) {
            return 400;
        }

        if (empty($payment['checkout_request_id'])) {
            return 409;
        }

        if (
            ($event['CheckoutRequestID'] ?? null)
                !== $payment['checkout_request_id']
            || ($event['MerchantRequestID'] ?? null)
                !== $payment['merchant_request_id']
        ) {
            return 400;
        }

        $receipt = '';

        if ($code === 0) {
            $items = $event['CallbackMetadata']['Item'] ?? null;

            if (!is_array($items)) {
                return 400;
            }

            $values = [];

            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item['Name'] ?? null)) {
                    return 400;
                }

                $name = $item['Name'];

                if (array_key_exists($name, $values)) {
                    return 400;
                }

                $values[$name] = $item['Value'] ?? null;
            }

            $amount = $values['Amount'] ?? null;
            $phone = $values['PhoneNumber'] ?? null;

            if (
                (!is_int($amount) && !is_float($amount))
                || (float) $amount !== (float) $payment['amount']
                || (!is_int($phone) && !is_string($phone))
                || (string) $phone !== $payment['phone']
            ) {
                return 400;
            }

            $reported = $values['MpesaReceiptNumber'] ?? '';

            if (
                is_string($reported)
                && preg_match('/^[A-Za-z0-9]{1,40}$/D', $reported)
            ) {
                $receipt = $reported;
            }
        }

        // Callback reports do not independently confirm payment.
        $this->execute("
            UPDATE payments
            SET callback_code = ?,
                callback_received_at = ?,
                reported_receipt = ?
            WHERE id = ? AND callback_received_at IS NULL
        ", [
            $code,
            utc_now(),
            $receipt,
            $payment['id'],
        ]);

        return 200;
    }
}
