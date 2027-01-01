<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#101b33">
    <title>DARAJA API - PHP | WambuLabs</title>
    <link rel="icon" href="/assets/favicon.svg">
    <link rel="stylesheet" href="/assets/app.css">
    <link rel="stylesheet" href="/assets/payment-progress.css">
    <script src="/assets/payment-progress.js" defer></script>
</head>
<body class="min-h-screen bg-slate-100 text-slate-900 antialiased">

<header class="border-b border-slate-700 bg-slate-900 text-white">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-4 px-5 py-5 sm:px-8">
        <a href="/" class="flex items-center gap-3">
            <span class="grid h-11 w-11 place-items-center rounded-xl bg-brand-600 text-2xl font-bold">W</span>
            <span>
                <span class="block text-xl font-bold tracking-tight">
                    Wambu<span class="text-indigo-300">Labs</span>
                </span>
                <span class="block text-xs text-slate-400">Payment integrations</span>
            </span>
        </a>

        <div class="flex gap-3">
            <span class="rounded-full bg-amber-400/15 px-3 py-1.5 text-xs font-semibold text-amber-300">Sandbox</span>
            <span class="rounded-lg bg-white/10 px-3 py-1.5 text-xs">PHP</span>
        </div>
    </div>
</header>

<main class="mx-auto max-w-7xl px-5 py-8 sm:px-8">

    <section class="rounded-3xl bg-gradient-to-br from-slate-900 via-indigo-950 to-indigo-700 p-7 text-white shadow-lg sm:p-10">
        <div class="flex flex-wrap items-start justify-between gap-6">
            <div>
                <div class="mb-4 flex items-center gap-2 text-sm text-indigo-200">
                    <span class="h-2.5 w-2.5 rounded-full bg-emerald-400"></span>
                    M-Pesa Express
                </div>
                <h1 class="text-3xl font-bold tracking-tight sm:text-4xl">DARAJA API - PHP</h1>
                <p class="mt-3 max-w-xl text-sm leading-6 text-indigo-100 sm:text-base">
                    Initiate payments, monitor transactions and reconcile payment status.
                </p>
            </div>

            <a href="#new-payment" class="rounded-xl bg-white px-5 py-3 text-sm font-bold text-indigo-950 hover:bg-indigo-50">
                + New payment
            </a>
        </div>
    </section>

    <?php
    $total = (int) $stats['total'];
    $confirmed = (int) $stats['confirmed'];

    $cards = [
        ['Total transactions', $total, 'bg-indigo-50 text-indigo-700', '#'],
        ['Confirmed payments', $confirmed, 'bg-emerald-50 text-emerald-700', 'OK'],
        ['Unconfirmed requests', $total - $confirmed, 'bg-amber-50 text-amber-700', '...'],
        ['Confirmed amount', 'KES ' . $stats['confirmed_amount'], 'bg-teal-50 text-teal-700', 'KES'],
    ];
    ?>

    <section class="my-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Transaction overview">
        <?php foreach ($cards as $card): ?>
            <article class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="mb-3 grid h-10 w-10 place-items-center rounded-xl font-bold <?= e($card[2]) ?>">
                    <?= e($card[3]) ?>
                </div>
                <p class="text-sm text-slate-500"><?= e($card[0]) ?></p>
                <strong class="mt-1 block text-2xl tracking-tight"><?= e($card[1]) ?></strong>
            </article>
        <?php endforeach; ?>
    </section>

    <div class="grid items-start gap-6 lg:grid-cols-[340px_minmax(0,1fr)]">

        <section id="new-payment" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="mb-6 border-b border-slate-100 pb-5">
                <h2 class="text-xl font-bold">New payment</h2>
                <p class="mt-1 text-sm leading-6 text-slate-500">
                    Send an M-Pesa authorization prompt.
                </p>
            </div>

            <?php if (!$ready): ?>
                <div role="status" class="mb-5 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    <strong class="block">Sandbox setup required</strong>
                    Run the private configuration utility and configure your HTTPS callback origin.
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div role="alert" class="mb-5 rounded-xl bg-rose-50 p-4 text-sm text-rose-800">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <form method="post"
                  action="/payments/create/"
                  data-payment-progress="Sending STK Push to Daraja..."
                  data-payment-label="Sending..."
                  class="space-y-5">

                <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                <input type="hidden" name="request_id" value="<?= e($requestId) ?>">

                <div>
                    <label for="phone" class="mb-2 block text-sm font-semibold">Mobile number</label>
                    <input id="phone" name="phone" type="tel" autocomplete="tel" required
                           maxlength="20" placeholder="07XX XXX XXX"
                           class="w-full rounded-xl border border-slate-300 bg-slate-50 px-4 py-3 text-sm">
                    <p class="mt-2 text-xs text-slate-500">Use a Daraja sandbox test number.</p>
                </div>

                <div>
                    <label for="amount" class="mb-2 block text-sm font-semibold">Amount</label>

                    <div class="flex items-center rounded-xl border border-slate-300 bg-slate-50">
                        <span class="border-r border-slate-200 px-4 py-3 text-sm text-slate-500">KES</span>
                        <input id="amount" name="amount" type="number" min="1" max="1000" step="1"
                               required placeholder="0"
                               class="min-w-0 flex-1 rounded-xl bg-transparent px-4 py-3">
                    </div>

                    <p class="mt-2 text-xs text-slate-500">Application limit: KES 1-1,000.</p>
                </div>

                <button type="submit" <?= !$ready ? 'disabled' : '' ?>
                        class="w-full rounded-xl bg-brand-600 px-4 py-3.5 text-sm font-bold text-white hover:bg-brand-700 disabled:cursor-not-allowed disabled:opacity-40">
                    Send STK Push
                </button>

                <p class="text-center text-xs leading-5 text-slate-500">
                    Never enter your M-Pesa PIN into this application.
                </p>
            </form>
        </section>

        <section class="min-w-0 rounded-2xl border border-slate-200 bg-white shadow-sm">

            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-5">
                <div>
                    <h2 class="text-xl font-bold">Transactions</h2>
                    <p class="mt-1 text-sm text-slate-500">Latest payment activity</p>
                </div>

                <a href="/" data-payment-refresh
                   class="rounded-lg border border-slate-200 px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50">
                    Refresh
                </a>
            </div>

            <?php if (!$payments): ?>
                <div class="flex min-h-80 flex-col items-center justify-center p-8 text-center">
                    <div class="mb-5 grid h-20 w-20 place-items-center rounded-3xl bg-indigo-50 text-3xl font-bold text-indigo-600">
                        KES
                    </div>
                    <h3 class="text-lg font-bold">No transactions yet</h3>
                    <p class="mt-2 max-w-xs text-sm text-slate-500">
                        Payment requests and confirmation status will appear here.
                    </p>
                </div>
            <?php else: ?>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-slate-50 text-xs font-semibold uppercase text-slate-500">
                            <tr>
                                <th class="px-5 py-4">Transaction</th>
                                <th class="px-5 py-4">Amount</th>
                                <th class="px-5 py-4">Status</th>
                                <th class="px-5 py-4">Action</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">

                        <?php
                        $badges = [
                            'confirmed' => ['Confirmed', 'bg-emerald-100 text-emerald-800'],
                            'pending' => ['Pending', 'bg-amber-100 text-amber-800'],
                            'submitting' => ['Submitting', 'bg-indigo-100 text-indigo-800'],
                            'unknown' => ['Uncertain', 'bg-slate-200 text-slate-700'],
                        ];
                        ?>

                        <?php foreach ($payments as $payment): ?>
                            <?php $badge = $badges[$payment['status']]; ?>

                            <tr class="align-top hover:bg-slate-50">

                                <td class="min-w-[180px] px-5 py-5">
                                    <span class="block font-semibold"><?= e($payment['reference']) ?></span>

                                    <span class="mt-1 block text-xs text-slate-500">
                                        <?= e(substr($payment['phone'], 0, 5) . '****' . substr($payment['phone'], -3)) ?>
                                    </span>

                                    <span class="mt-1 block text-xs text-slate-500">
                                        <?= e(date('d M Y, H:i', strtotime($payment['created_at']))) ?>
                                    </span>

                                    <?php if ($payment['callback_received_at']): ?>
                                        <span class="mt-2 block text-xs text-indigo-700">
                                            Callback received: <?= e($payment['callback_code']) ?>
                                        </span>
                                    <?php endif; ?>

                                    <?php if ($payment['reported_receipt']): ?>
                                        <span class="mt-1 block text-xs text-slate-500">
                                            Reported receipt: <?= e($payment['reported_receipt']) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-5 font-semibold">
                                    KES <?= e($payment['amount']) ?>
                                </td>

                                <td class="min-w-[180px] px-5 py-5">

                                    <span class="rounded-full px-3 py-1 text-xs font-bold <?= e($badge[1]) ?>">
                                        <?= e($badge[0]) ?>
                                    </span>

                                    <p class="mt-3 text-xs leading-5 text-slate-500">
                                        <?= e($payment['message']) ?>
                                    </p>

                                    <?php if ($payment['last_queried_at']): ?>
                                        <p class="mt-1 text-xs text-slate-500">
                                            Checked <?= e(date('H:i:s', strtotime($payment['last_queried_at']))) ?>
                                        </p>
                                    <?php endif; ?>
                                </td>

                                <td class="whitespace-nowrap px-5 py-5">

                                    <?php if ($payment['checkout_request_id'] && $payment['status'] !== 'confirmed'): ?>

                                        <form method="post"
                                              action="/payments/<?= e($payment['id']) ?>/query/"
                                              data-payment-progress="Checking payment status with Daraja..."
                                              data-payment-label="Checking...">

                                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">

                                            <button type="submit"
                                                    class="rounded-lg bg-indigo-50 px-3 py-2 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 disabled:opacity-40">
                                                Check status
                                            </button>
                                        </form>

                                    <?php else: ?>
                                        <span class="text-xs text-slate-400">-</span>
                                    <?php endif; ?>

                                </td>

                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

        </section>
    </div>

    <footer class="mt-8 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 py-6 text-xs text-slate-500">
        <span>&copy; <?= e(date('Y')) ?> WambuLabs</span>

        <div class="flex gap-5">
            <a href="https://developer.safaricom.co.ke/">Daraja portal</a>
            <a href="https://github.com/wambuakitheka/daraja-api-php">Source code</a>
        </div>
    </footer>

</main>

<div id="payment-progress" class="payment-progress" role="status" aria-live="polite" hidden>
    <span class="payment-spinner" aria-hidden="true"></span>
    <div>
        <strong id="payment-progress-message"></strong>
        <p>Please wait while the request is processed.</p>
    </div>
</div>

</body>
</html>
