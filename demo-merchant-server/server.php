<?php

// Starts the demo backend on PHP's built-in server: `php server.php` (or `composer start`).

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Qasimha\Exception\ConfigurationException;
use QasimhaDemo\Log;
use QasimhaDemo\Settings;

$settings = Settings::fromEnvironment(dirname(__DIR__, 4));
$host = getenv('HOST') ?: '127.0.0.1';
$port = (int) (getenv('PORT') ?: 4300);

try {
    $client = $settings->client('ar');
} catch (ConfigurationException $error) {
    Log::write('error', 'DEMO_MERCHANT_SERVER_FAILED', ['message' => $error->getMessage()]);
    exit(1);
}

if (getenv('PHP_CLI_SERVER_WORKERS') === false) {
    putenv('PHP_CLI_SERVER_WORKERS=4');
}

Log::write('info', 'DEMO_MERCHANT_SERVER_STARTED', [
    'port' => $port,
    'mode' => $settings->mode,
    'api' => $client->config()->baseUrl,
    'key' => $client->maskedKey(),
    'storeOrigin' => $settings->storeOrigin,
    'backend' => 'php',
]);

$public = __DIR__ . '/public';
$server = proc_open(
    [
        PHP_BINARY, '-q', '-d', 'expose_php=0', '-d', 'display_errors=0', '-d', 'log_errors=1',
        '-S', "$host:$port", '-t', $public, $public . '/index.php',
    ],
    [STDIN, STDOUT, STDERR],
    $pipes
);
exit($server === false ? 1 : proc_close($server));
