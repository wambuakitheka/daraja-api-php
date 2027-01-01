# DARAJA API - PHP

A standalone WambuLabs M-Pesa Express integration built with native
PHP, Tailwind CSS and SQLite.

The application demonstrates safe sandbox payment initiation,
callback reporting and transaction reconciliation without requiring
a PHP framework or external database server.

## Features

- Native PHP and PDO SQLite.
- Daraja OAuth authentication using cURL.
- M-Pesa Express STK Push and STK Query.
- Kenyan mobile number and amount validation.
- Responsive Tailwind CSS dashboard.
- Animated progress indicators for submission, queries and refresh.
- Duplicate submission protection.
- Private credential configuration utility.
- CSRF protection on dashboard mutations.
- Separate local dashboard and callback-only listeners.
- Automated tests using an in-memory database and mocked Daraja responses.

## Requirements

- PHP 8.1 or newer, with curl, PDO, pdo_sqlite and openssl.
- Node.js and npm for Tailwind compilation.
- Safaricom Daraja sandbox account.
- An HTTPS tunnel for local callback testing.

Composer is not required.

Check the installed PHP configuration:

    php --version
    php --ini
    php -m

If an extension is missing, enable it in the loaded php.ini file.
Configure PHP's trusted CA certificate bundle if HTTPS requests fail.
Never disable certificate verification.

## Installation

    git clone https://github.com/wambuakitheka/daraja-api-php.git
    cd daraja-api-php
    npm ci
    npm run css:build
    php scripts/init-db.php

## Create a Daraja sandbox application

1. Visit https://developer.safaricom.co.ke/.
2. Create or sign in to your developer account.
3. Create an application that includes M-Pesa Express Sandbox.
4. Obtain the Consumer Key and Consumer Secret.
5. Obtain the sandbox shortcode and M-Pesa Express Passkey
   from the sandbox test data or simulator.

The default shortcode in this example is 174379. Verify the
assigned sandbox parameters against your Daraja application.

## Configure credentials privately

Windows PowerShell:

    powershell.exe -NoProfile -ExecutionPolicy Bypass -File scripts/configure-sandbox.ps1

The utility prompts for:

- Consumer Key
- Consumer Secret
- M-Pesa Express Passkey
- Sandbox shortcode
- Public HTTPS callback origin

Secrets are not echoed. Existing values can be retained by pressing
Enter. The utility verifies OAuth before saving credentials to
.env.

OAuth verification authenticates the application. It does not
independently validate the shortcode, passkey or STK delivery.

The callback origin can initially be left blank.

On other operating systems, copy .env.example to
.env and populate it privately.

| Configuration field | Meaning |
| --- | --- |
| DARAJA_CONSUMER_KEY | Sandbox application's OAuth key |
| DARAJA_CONSUMER_SECRET | Sandbox application's OAuth secret |
| DARAJA_SHORTCODE | Business identifier for sandbox testing |
| DARAJA_PASSKEY | M-Pesa Express password-signing credential |
| DARAJA_CALLBACK_BASE_URL | Public HTTPS origin of callback-only listener |

The private configuration is plaintext on the local disk.
Restrict file access and do not share it, commit it or log it.

## Environment file conventions

The tracked .env.example contains public sandbox defaults and blank
credential placeholders. The private .env is ignored by Git and loaded
by the application at startup (Express) or per request (PHP).

Use KEY=value entries. Values may be unquoted, single-quoted literal
strings, or double-quoted strings with JSON escaping. Values are never
interpolated or executed as shell commands. The private setup utility
writes the file atomically after OAuth verification.

The Daraja variable names match the WambuLabs Django integration.
The sandbox host remains fixed: changing environment values does not
enable production payments. The optional trusted CA certificate bundle
config.local.ca.pem is separate from the credentials and is also ignored.

For a new clone on any platform, copy .env.example to .env, then fill
the values privately or run the Windows configuration utility. Never
copy real credentials back into .env.example.

## Start the callback listener

Open a dedicated PowerShell window:

    $env:DARAJA_CALLBACK_ONLY = "1"
    php -S 127.0.0.1:8352 -t public public/index.php

On Linux or macOS:

    DARAJA_CALLBACK_ONLY=1 php -S 127.0.0.1:8352 -t public public/index.php

The callback-only listener handles transaction callbacks and rejects
all dashboard, health, static asset and payment initiation routes.

Keep this terminal running.

## Start ngrok

In a second terminal:

    ngrok http http://127.0.0.1:8352

Explicit IPv4 forwarding avoids localhost resolving to ::1 while
the PHP listener binds to 127.0.0.1.

Copy the assigned HTTPS forwarding origin, for example:

    https://your-tunnel.example

Run the private configuration utility again and enter this origin.
Do not append a callback path, query parameter or fragment.

Do not reuse an existing tunnel pointed at another project.

Opening the public root URL should return HTTP 404. This is
intentional because only callback routes are exposed.

Never expose dashboard port 8351 through ngrok.

## Start the payment dashboard

Open another PowerShell window in the repository:

    Remove-Item Env:DARAJA_CALLBACK_ONLY -ErrorAction SilentlyContinue
    php -S 127.0.0.1:8351 -t public public/index.php

On Linux or macOS:

    php -S 127.0.0.1:8351 -t public public/index.php

Open http://127.0.0.1:8351.

The dashboard is a single-user local testing workspace.
It does not provide account authentication.

The PHP built-in server is intended for development and controlled
testing, not production deployment.

## Test a sandbox payment

1. Confirm that the dashboard no longer shows the setup warning.
2. Use the test phone number supplied by your Daraja sandbox.
3. Enter a small sandbox test amount, such as KES 1.
4. Select Send STK Push.
5. Observe the loading indicator while the API request is processed.
6. Complete the sandbox simulation or applicable phone authorization.
7. Refresh to inspect any reported callback.
8. Select Check status to reconcile the CheckoutRequestID.

Sandbox behavior can differ from actual handset STK delivery.

Never enter an M-Pesa PIN into the web application.

## Payment lifecycle

Submitting:
The payment request has been registered locally.

Pending:
Daraja returned an accepted initiation and transaction identifiers.
An accepted request is not proof that funds were transferred.

Uncertain:
The app could not establish the initiation outcome. Do not
automatically retry, because the original request may have succeeded.

Confirmed:
A matching authenticated STK Query returned successful response
and result codes.

A callback cannot independently change a payment to Confirmed.

The callback validates the per-transaction random token,
MerchantRequestID, CheckoutRequestID, amount and payer number
where applicable.

An early callback received before initiation identifiers are saved
returns HTTP 409. Use STK Query to reconcile the transaction.

The first accepted callback is retained. Duplicate callbacks do
not overwrite its reported receipt.

A callback-reported receipt is not independently verified
financial settlement evidence.

## Daraja API integration

Sandbox base URL:

    https://sandbox.safaricom.co.ke

| Operation | Method | Endpoint |
| --- | --- | --- |
| OAuth | GET | /oauth/v1/generate |
| STK initiation | POST | /mpesa/stkpush/v1/processrequest |
| STK query | POST | /mpesa/stkpushquery/v1/query |

The OAuth request uses HTTP Basic authentication and the
client_credentials grant type.

Subsequent payment requests use the returned Bearer access token.

The M-Pesa Express request password is formed using:

    Base64(BusinessShortCode + Passkey + Timestamp)

Timestamp format: YYYYMMDDHHMMSS in Africa/Nairobi time.

Base64 is encoding, not encryption. Never expose generated
passwords, access tokens or passkeys.

### STK Push fields

| Field | Purpose |
| --- | --- |
| BusinessShortCode | Authorized business identifier |
| Password | Encoded shortcode, passkey and timestamp |
| Timestamp | Request timestamp |
| TransactionType | PayBill or Buy Goods operation |
| Amount | Requested KES amount |
| PartyA | Customer phone number |
| PartyB | Receiving business identifier |
| PhoneNumber | Number receiving the prompt |
| CallBackURL | Per-transaction public HTTPS callback |
| AccountReference | Local transaction reference |
| TransactionDesc | Payment description |

This application uses CustomerPayBillOnline in sandbox mode.

## Application routes

| Method | Route | Listener |
| --- | --- | --- |
| GET | / | Dashboard |
| GET | /health/ | Dashboard |
| POST | /payments/create/ | Dashboard |
| POST | /payments/{id}/query/ | Dashboard |
| POST | /callbacks/stk/{token}/ | Callback-only |

## Application structure

- app/core.php: configuration, validation and database setup.
- app/daraja.php: sandbox HTTP client and API contract.
- app/payments.php: payment persistence and reconciliation.
- public/index.php: HTTP routing and security controls.
- templates/dashboard.php: responsive interface.
- public/assets/: frontend assets and progress indicators.
- scripts/: database initialization and private credential setup.
- tests/run.php: automated application tests.

## Automated tests

    php tests/run.php

Tests use in-memory SQLite and simulated provider responses.
No real STK requests or money transfers are initiated.

## Troubleshooting

| Symptom | Suggested action |
| --- | --- |
| OAuth fails | Confirm sandbox application credentials and certificate configuration |
| OAuth succeeds but STK fails | Check passkey, shortcode and enabled sandbox product |
| No phone prompt | Check the sandbox simulator and eligible test number |
| ERR_NGROK_8012 | Verify PHP port 8352 and explicit IPv4 forwarding |
| Public root returns 404 | Expected behavior for the callback-only listener |
| No callback | Confirm current tunnel origin and running listener |
| CSRF verification fails | Reopen the local dashboard and refresh the form |
| Transaction pending | Use Check status; do not blindly initiate again |
| Missing styles | Run npm ci and npm run css:build |

## Moving from sandbox to live

This repository deliberately supports sandbox only. Adding live
credentials to .env does not activate production.

### 1. Obtain an approved merchant payment facility

Obtain an authorized M-Pesa PayBill or Buy Goods facility with
M-Pesa Express enabled. Confirm the production merchant identifiers
and permissions through Safaricom.

### 2. Complete Daraja Go Live

Open the Daraja portal, follow the application's Go Live process,
provide the required merchant and organization details, and complete
the requested verification and approval steps.

Obtain the production Consumer Key, Consumer Secret, authorized
BusinessShortCode and M-Pesa Express Passkey.

Follow Safaricom's current onboarding instructions.

### 3. Separate environments

| Configuration | Sandbox | Production |
| --- | --- | --- |
| API host | sandbox.safaricom.co.ke | api.safaricom.co.ke |
| OAuth credentials | Sandbox app | Approved production app |
| Passkey | Sandbox passkey | Assigned production passkey |
| Business identifier | Sandbox test shortcode | Authorized merchant identifier |
| Callback | Temporary HTTPS tunnel | Stable production HTTPS endpoint |
| Database | Sandbox records | Separate production records |

Production support requires an explicit environment selector and
a fixed allowlist of API hosts.

The SANDBOX_URL constant is intentionally fixed in app/core.php.
Do not merely replace the URL and expose this development server
to customers.

Implement separate production configuration, deployment validation,
credential handling and automated tests.

### 4. Select the correct transaction type

For an approved PayBill integration use CustomerPayBillOnline.

For an approved Buy Goods integration use CustomerBuyGoodsOnline.

For Buy Goods, BusinessShortCode may be the authorized Head Office
or Store shortcode, while PartyB can be the receiving Till number.
Confirm the assigned identifiers with Safaricom rather than assuming
they are identical.

The current implementation uses the configured sandbox shortcode
for both BusinessShortCode and PartyB.

### 5. Harden production deployment

Use a maintained production web server and PHP runtime, valid TLS,
secure configuration storage, restricted callback routing and
appropriate database backups.

Add:

- Authenticated and authorized payment initiation.
- Rate limiting and abuse prevention.
- Production credential rotation.
- Durable early-callback processing.
- Automatic reconciliation jobs.
- Audit trails and settlement checks.
- Redacted logs and monitoring.
- Operational recovery and incident response procedures.

Do not publish the unauthenticated dashboard or use the PHP
development server as a production payment service.

### 6. Perform controlled live verification

After production approval and deployment hardening:

- Verify production OAuth.
- Validate the merchant identifiers and payment operation.
- Perform an authorized low-value real payment.
- Verify the callback and STK Query.
- Reconcile the receipt and amount against official merchant records.
- Test unsuccessful, duplicate and uncertain payment scenarios.

Production payments involve actual money. Do not enable them
without controlled testing and independent settlement verification.

## Privacy

Credentials, local transaction databases and generated assets are
excluded from Git.

Callback URLs contain private transaction tokens. Restrict access
to server and tunnel logs.

The application uses a same-origin dashboard referrer policy and
retains a no-referrer policy on the callback-only listener.

## HTTPS certificate troubleshooting

PHP installations using OpenSSL on Windows may require an
appropriate trusted certificate authority bundle.

If PHP reports cURL error 60, verify the trusted CA configuration.
The application accepts an optional local CA bundle at:

    config.local.ca.pem

Use a maintained, trusted CA bundle. The local bundle is excluded
from Git.

When a local bundle is absent, Windows native trusted certificates
are used when supported by the installed PHP cURL library.

TLS peer verification and hostname verification remain enabled.

Never resolve certificate errors by disabling SSL verification.

The OAuth verification utility reports safe transport error codes
or HTTP status codes without displaying credentials, access tokens
or provider response bodies.

## Official resources

- https://developer.safaricom.co.ke/
- https://developer.safaricom.co.ke/apis/MpesaExpressSimulate
- https://developer.safaricom.co.ke/apis/MpesaExpressQuery
- https://org.ke.m-pesa.com/
- https://www.php.net/features.commandline.webserver
- https://www.php.net/curl.constants

## License

MIT.

Copyright 2027 WambuLabs / Wambua Kitheka.
