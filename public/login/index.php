<?php
declare(strict_types=1);

/*
 * Physical entry point for /login/.
 * Being a real folder lets the web server require integrated authentication
 * for this URL only (IIS <location path="login">, Apache <Directory>/<Location>),
 * because rewritten virtual URLs would otherwise inherit the anonymous settings.
 */
$base = rtrim(str_replace('\\', '/', dirname((string)$_SERVER['SCRIPT_NAME'], 2)), '/');
$_SERVER['SCRIPT_NAME'] = $base . '/index.php';
require dirname(__DIR__) . '/index.php';
