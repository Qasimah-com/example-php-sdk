<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use QasimhaDemo\App;
use QasimhaDemo\Settings;

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

(new App(Settings::fromEnvironment(dirname(__DIR__, 5))))
    ->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', is_string($path) ? $path : '/');
