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

// "bin/pdocu.php update" is replacing program files right now (a flag older than 15 min = crashed update, ignored)
if (is_file($root . '/.maintenance') && filemtime($root . '/.maintenance') > time() - 900) {
    http_response_code(503);
    header('Retry-After: 30');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="15"><title>Updating</title>'
        . '<p style="font:16px system-ui,sans-serif;margin:3em auto;max-width:30em">This documentation is being updated. '
        . 'It will be back in a moment.</p>';
    exit;
}
require $root . '/vendor/autoload.php';

Pdocu\App::create($root)->run();
