<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/daraja.php';

try {
    $config = json_decode(
        stream_get_contents(STDIN),
        true,
        16,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($config) || !valid_credentials($config)) {
        throw new RuntimeException('Invalid credentials.');
    }

    if (
        !empty($config['callback_base'])
        && !valid_origin($config['callback_base'])
    ) {
        throw new RuntimeException('Invalid callback URL.');
    }

    (new Daraja($config))->token();

    echo "Sandbox OAuth credentials: VERIFIED\n";

} catch (DarajaError $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "OAuth or configuration verification failed.\n");
    exit(1);
}
