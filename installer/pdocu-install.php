<?php
/**
 * pdocu one-file installer — for web space without shell access (shared hosting).
 *
 *  1. Upload only this file into the (empty) folder that should hold pdocu, e.g. public_html/docs/.
 *  2. Open it in the browser: https://example.com/docs/pdocu-install.php
 *  3. It checks PHP, downloads the newest release package from GitHub (with vendor/, checks its
 *     SHA-256 digest), unpacks it into this folder and deletes itself.
 *  4. The setup wizard opens: name, first site, administrator, updates.
 *
 * Nothing else is needed: no Composer, no git, no SSH.
 */
declare(strict_types=1);

const PDOCU_REPO = 'ploplu/pdocu';
const PDOCU_PACKAGE = '/^pdocu-[0-9A-Za-z.+-]+\.zip$/';

error_reporting(E_ALL);
ini_set('display_errors', '0');
@set_time_limit(300);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'");
session_start();

$dir = rtrim(str_replace('\\', '/', __DIR__), '/');
$self = basename(__FILE__);

/** @return list<array{0:string,1:bool,2:string}> label, ok, hint */
function checks(string $dir): array
{
    return [
        ['PHP ' . PHP_VERSION, PHP_VERSION_ID >= 80200, 'pdocu needs PHP 8.2 or newer — choose it in the hosting panel.'],
        ['PHP extension zip', class_exists(ZipArchive::class), 'enable "zip" in the hosting panel.'],
        ['PHP extensions dom, mbstring, simplexml, fileinfo',
            extension_loaded('dom') && extension_loaded('mbstring') && extension_loaded('simplexml') && extension_loaded('fileinfo'),
            'enable them in the hosting panel.'],
        ['HTTPS downloads', function_exists('curl_init') || (extension_loaded('openssl') && ini_get('allow_url_fopen')),
            'enable "curl" (or "openssl" with allow_url_fopen).'],
        ['This folder is writable', is_writable($dir), 'give PHP write access to ' . $dir],
        ['Folder is not a pdocu installation yet', !is_file($dir . '/src/App.php'), 'pdocu is already here — open the folder without /' . basename(__FILE__) . ' and delete this file.'],
    ];
}

/** @return array{0:int,1:string,2:string} status, body, Location */
function fetch(string $url, array $headers): array
{
    if (function_exists('curl_init')) {
        $location = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 240,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return $body === false ? [0, $err, ''] : [$status, (string)$body, $location];
    }
    $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'ignore_errors' => true,
        'timeout' => 240, 'follow_location' => 0]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return [0, (string)(error_get_last()['message'] ?? 'request failed'), ''];
    }
    $status = 0;
    $location = '';
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
            $status = (int)$m[1];
        } elseif (stripos($h, 'Location:') === 0) {
            $location = trim(substr($h, 9));
        }
    }
    return [$status, $body, $location];
}

/** GitHub API GET; follows redirects without sending the token to other hosts. */
function github(string $path, string $token, string $accept = 'application/vnd.github+json'): array
{
    $url = 'https://api.github.com/repos/' . PDOCU_REPO . $path;
    $headers = ['Accept: ' . $accept, 'User-Agent: pdocu-installer', 'X-GitHub-Api-Version: 2022-11-28'];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    for ($hop = 0; $hop < 6; $hop++) {
        if (parse_url($url, PHP_URL_HOST) !== 'api.github.com') {
            $headers = array_values(array_filter($headers, fn($h) => stripos($h, 'Authorization:') !== 0));
        }
        [$status, $body, $location] = fetch($url, $headers);
        if ($status >= 300 && $status < 400 && str_starts_with($location, 'https://')) {
            $url = $location;
            continue;
        }
        return [$status, $body];
    }
    return [0, 'too many redirects'];
}

function install(string $dir, string $token): string
{
    [$status, $body] = github('/releases/latest', $token);
    if ($status === 404) {
        throw new RuntimeException($token === ''
            ? 'The repository was not found. It is private: enter a GitHub token with read access.'
            : 'No published release found, or the token has no access to ' . PDOCU_REPO . '.');
    }
    if ($status === 401) {
        throw new RuntimeException('GitHub rejected the token.');
    }
    $release = json_decode($body, true);
    if ($status !== 200 || !is_array($release)) {
        throw new RuntimeException("GitHub error $status: " . substr($body, 0, 200));
    }
    $asset = null;
    foreach ((array)($release['assets'] ?? []) as $a) {
        if (preg_match(PDOCU_PACKAGE, (string)($a['name'] ?? ''))) {
            $asset = $a;
        }
    }
    if ($asset === null) {
        throw new RuntimeException('Release ' . ($release['tag_name'] ?? '?') . ' has no package (pdocu-x.y.z.zip).');
    }
    [$status, $zipBytes] = github('/releases/assets/' . (int)$asset['id'], $token, 'application/octet-stream');
    if ($status !== 200 || !str_starts_with($zipBytes, 'PK')) {
        throw new RuntimeException("Download of {$asset['name']} failed ($status).");
    }
    if (preg_match('/^sha256:([0-9a-f]{64})$/', (string)($asset['digest'] ?? ''), $m)
        && !hash_equals($m[1], hash('sha256', $zipBytes))) {
        throw new RuntimeException('The download does not match its SHA-256 digest.');
    }

    $tmp = $dir . '/pdocu-download-' . bin2hex(random_bytes(4)) . '.zip';
    if (file_put_contents($tmp, $zipBytes) === false) {
        throw new RuntimeException('Cannot write into ' . $dir);
    }
    unset($zipBytes);
    $zip = new ZipArchive();
    try {
        if ($zip->open($tmp) !== true) {
            throw new RuntimeException('The package cannot be opened.');
        }
        $prefix = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $slash = strpos($name, '/');
            $prefix ??= $slash === false ? '' : substr($name, 0, $slash + 1);
            if ($prefix === '' || !str_starts_with($name, $prefix)) {
                throw new RuntimeException('Unexpected package layout.');
            }
            $rel = substr($name, strlen($prefix));
            if ($rel === '' || str_ends_with($rel, '/')) {
                continue;
            }
            if (preg_match('~(^|/)\.\.?(/|$)|^/|\\\\|:~', $rel)) {
                throw new RuntimeException("Unsafe path in the package: $rel");
            }
            $target = $dir . '/' . $rel;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true) && !is_dir(dirname($target))) {
                throw new RuntimeException('Cannot create ' . dirname($target));
            }
            $content = (string)$zip->getFromIndex($i);
            // keep what the host put into an existing .htaccess (e.g. the PHP version handler)
            if ($rel === '.htaccess' && is_file($target)) {
                $content .= "\n# --- kept from the previous .htaccess ---\n" . file_get_contents($target);
            }
            if (file_put_contents($target, $content) === false) {
                throw new RuntimeException("Cannot write $rel");
            }
        }
        $zip->close();
    } finally {
        @unlink($tmp);
    }
    return (string)($release['tag_name'] ?? '');
}

$error = null;
$done = null;
$_SESSION['pdocu_installer'] ??= bin2hex(random_bytes(16));
$checks = checks($dir);
$ok = !in_array(false, array_column($checks, 1), true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['pdocu_installer'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'The form expired — please try again.';
    } elseif (!$ok) {
        $error = 'Fix the requirements first.';
    } else {
        try {
            $token = trim((string)($_POST['token'] ?? ''));
            $done = install($dir, $token);
            if ($token !== '') {
                // the setup wizard offers it for updates (and deletes the file)
                @mkdir($dir . '/data', 0775, true);
                @file_put_contents($dir . '/data/setup-prefill.json', json_encode(['token' => $token]));
            }
            @unlink(__FILE__);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Install pdocu</title>
<style>
    body { font: 15px/1.6 "Segoe UI", system-ui, -apple-system, Roboto, sans-serif; background: #f4f5f7; color: #1b1f24; margin: 0; }
    main { max-width: 640px; margin: 48px auto; padding: 0 16px; }
    .card { background: #fff; border: 1px solid #e3e6ea; border-radius: 10px; padding: 18px 22px; margin: 18px 0; }
    h1 { margin: 0 0 4px; font-size: 1.6rem; }
    .muted { color: #5f6b78; }
    ul { list-style: none; padding: 0; margin: 0; }
    li { padding: 3px 0; }
    .ok::before { content: "✓ "; color: #1a7f45; font-weight: 700; }
    .fail { color: #b42318; }
    .fail::before { content: "✗ "; font-weight: 700; }
    label { display: block; font-weight: 600; margin: 8px 0 4px; }
    input[type=password] { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #cfd4da; border-radius: 6px; font: inherit; }
    button, .btn { display: inline-block; margin-top: 14px; background: #2563eb; color: #fff; border: 0; border-radius: 6px; padding: 10px 20px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
    button[disabled] { opacity: .5; cursor: not-allowed; }
    .error { background: #fdecec; color: #8f1a22; border-radius: 8px; padding: 10px 14px; }
    .done { background: #e7f6ed; color: #116329; border-radius: 8px; padding: 10px 14px; }
    small { color: #5f6b78; }
    code { background: #eef1f5; padding: 1px 5px; border-radius: 4px; }
</style>
</head>
<body>
<main>
    <h1>Install pdocu</h1>
    <p class="muted">Downloads the newest release of <code><?= $h(PDOCU_REPO) ?></code> into <code><?= $h($dir) ?></code>.</p>

<?php if ($done !== null): ?>
    <div class="done">pdocu <?= $h($done) ?> was installed, and this installer has deleted itself.</div>
    <div class="card">
        <p><strong>Next: the setup wizard.</strong> It asks for a one-time code that pdocu has just written
            into <code>data/setup-code.txt</code> — open that file with FTP or the file manager of your hosting panel.</p>
        <a class="btn" href="./">Open the setup</a>
        <p><small>If the address shows an error, the web server ignores <code>.htaccess</code> files (e.g. nginx):
            open <a href="public/">public/</a> instead, or point the domain at the <code>public</code> folder.</small></p>
    </div>
<?php else: ?>
    <?php if ($error !== null): ?><div class="error"><?= $h($error) ?></div><?php endif; ?>
    <div class="card">
        <strong>Requirements</strong>
        <ul>
            <?php foreach ($checks as [$label, $good, $hint]): ?>
                <li class="<?= $good ? 'ok' : 'fail' ?>"><?= $h($label) ?><?php if (!$good): ?> — <?= $h($hint) ?><?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <form method="post" class="card">
        <input type="hidden" name="csrf" value="<?= $h($_SESSION['pdocu_installer']) ?>">
        <label for="token">GitHub token</label>
        <input type="password" id="token" name="token" autocomplete="off" placeholder="github_pat_…">
        <small>Needed while the repository is private: a fine-grained token with “Contents: read-only” for
            <?= $h(PDOCU_REPO) ?>. Leave it empty for a public repository.</small><br>
        <button type="submit" <?= $ok ? '' : 'disabled' ?>>Download and install</button>
        <p><small>This takes up to a minute. Afterwards this file deletes itself.</small></p>
    </form>
<?php endif; ?>
</main>
</body>
</html>
