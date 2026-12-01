<?php
declare(strict_types=1);

namespace Pdocu\Render;

use Pdocu\Util\AtomicFile;
use Pdocu\Util\Http;

/**
 * PlantUML diagrams: the page's ```plantuml source is sent to the PlantUML server configured
 * in Admin → Appearance (your own, e.g. the plantuml/plantuml-server container, or the public
 * one) by pdocu itself — never by the reader's browser — and the SVG is cached in
 * data/cache/diagrams. Mermaid diagrams are drawn in the browser and need no server.
 */
final class Diagrams
{
    public function __construct(private readonly string $cacheDir, private readonly string $server)
    {
    }

    public function enabled(): bool
    {
        return $this->server !== '';
    }

    /** Remembers the source and returns its id (used in /diagram/<id>.svg). */
    public function register(string $source): ?string
    {
        if (!$this->enabled() || strlen($source) > 200_000) {
            return null;
        }
        $id = hash('sha256', $this->server . "\n" . $source);
        $file = $this->cacheDir . '/' . $id . '.puml';
        if (!is_file($file)) {
            AtomicFile::ensureDir($this->cacheDir);
            AtomicFile::write($file, $source);
        }
        return $id;
    }

    /** The SVG of a registered diagram (fetched once, then cached). */
    public function svg(string $id): ?string
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $id)) {
            return null;
        }
        $svg = $this->cacheDir . '/' . $id . '.svg';
        if (is_file($svg)) {
            return AtomicFile::read($svg);
        }
        $src = AtomicFile::read($this->cacheDir . '/' . $id . '.puml');
        if ($src === null || !$this->enabled()) {
            return null;
        }
        $res = Http::request('GET', rtrim($this->server, '/') . '/svg/' . self::encode($src), [], null, 15);
        $body = (string)($res['body'] ?? '');
        if (($res['status'] ?? 0) >= 500 || !preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*<svg\b/s', $body)) {
            return null;
        }
        AtomicFile::write($svg, $body);
        return $body;
    }

    /** PlantUML text encoding: raw deflate + PlantUML's own base64 alphabet. */
    public static function encode(string $source): string
    {
        $data = (string)gzdeflate($source, 9);
        $map = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz-_';
        $out = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i += 3) {
            $b1 = ord($data[$i]);
            $b2 = $i + 1 < $len ? ord($data[$i + 1]) : 0;
            $b3 = $i + 2 < $len ? ord($data[$i + 2]) : 0;
            $out .= $map[$b1 >> 2] . $map[(($b1 & 0x3) << 4) | ($b2 >> 4)]
                . $map[(($b2 & 0xF) << 2) | ($b3 >> 6)] . $map[$b3 & 0x3F];
        }
        return $out;
    }
}
