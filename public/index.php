<?php
declare(strict_types=1);

// PHP's built-in dev server (php -S … public/index.php): serve existing static files directly
if (PHP_SAPI === 'cli-server') {
    $file = realpath(__DIR__ . '/' . ltrim(rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)), '/'));
    if ($file !== false && is_file($file) && !str_ends_with($file, '.php')
        && str_starts_with($file, realpath(__DIR__) . DIRECTORY_SEPARATOR)) {
        return false;
    }
}

$root = str_replace('\\', '/', dirname(__DIR__));   // forward slashes on Windows too
require $root . '/vendor/autoload.php';

Pdocu\App::create($root)->run();
