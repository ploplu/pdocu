<?php
declare(strict_types=1);

namespace Pdocu\Theme;

use Pdocu\Site\Site;

/**
 * Discovers themes in the themes directory and resolves which theme a request uses:
 * admin preview (?theme=…) → site theme (sites.xml theme="…") → global setting → "default".
 */
final class ThemeRegistry
{
    public const DEFAULT = 'default';
    private const ID = '/^[a-z0-9][a-z0-9_-]{0,49}$/';
    /** files a theme may serve to the browser */
    public const ASSET_TYPES = [
        'css' => 'text/css; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
    ];

    /** @var array<string,Theme>|null */
    private ?array $themes = null;

    public function __construct(private readonly string $dir)
    {
    }

    public static function validId(string $id): bool
    {
        return (bool)preg_match(self::ID, $id);
    }

    /** @return array<string,Theme> sorted: default first, then by name */
    public function all(): array
    {
        if ($this->themes !== null) {
            return $this->themes;
        }
        $out = [];
        foreach (scandir($this->dir) ?: [] as $id) {
            $path = $this->dir . '/' . $id;
            if (!self::validId($id) || !is_dir($path) || !is_file($path . '/theme.json')) {
                continue;
            }
            $out[$id] = self::load($id, $path);
        }
        if (!isset($out[self::DEFAULT])) {
            $out[self::DEFAULT] = new Theme(self::DEFAULT, $this->dir . '/' . self::DEFAULT);
            $out[self::DEFAULT]->name = 'Default';
        }
        uasort($out, static fn(Theme $a, Theme $b) => [$a->id !== self::DEFAULT, mb_strtolower($a->label())]
            <=> [$b->id !== self::DEFAULT, mb_strtolower($b->label())]);
        return $this->themes = $out;
    }

    public function get(string $id): ?Theme
    {
        return self::validId($id) ? ($this->all()[$id] ?? null) : null;
    }

    public function resolve(?Site $site, string $globalId, ?string $previewId = null): Theme
    {
        foreach ([$previewId, $site?->theme, $globalId, self::DEFAULT] as $id) {
            if ($id !== null && $id !== '' && ($t = $this->get($id)) !== null) {
                return $t;
            }
        }
        return $this->all()[self::DEFAULT];
    }

    /**
     * Absolute path of a servable theme file, or null.
     * Only theme.css and files below assets/ with an allowed extension, never outside the theme.
     */
    public function assetPath(string $id, string $file): ?string
    {
        $theme = $this->get($id);
        if ($theme === null || str_contains($file, "\0") || str_contains($file, '\\')) {
            return null;
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!isset(self::ASSET_TYPES[$ext])) {
            return null;
        }
        if ($file !== 'theme.css' && !preg_match('#^assets/([a-zA-Z0-9_-][a-zA-Z0-9._-]*/)*[a-zA-Z0-9_-][a-zA-Z0-9._-]*$#', $file)) {
            return null;
        }
        if (preg_match('#(^|/)\.\.?(/|$)#', $file)) {
            return null;
        }
        $real = \Pdocu\Util\Paths::real($theme->dir . '/' . $file);
        $base = \Pdocu\Util\Paths::real($theme->dir);
        if ($real === null || $base === null || !is_file($real)
            || !str_starts_with($real, rtrim($base, '/') . '/')) {
            return null;
        }
        return $real;
    }

    private static function load(string $id, string $dir): Theme
    {
        $t = new Theme($id, $dir);
        $j = json_decode((string)file_get_contents($dir . '/theme.json'), true);
        if (!is_array($j)) {
            return $t;
        }
        $str = static fn(string $k, int $max) => is_string($j[$k] ?? null) ? mb_substr(trim($j[$k]), 0, $max) : '';
        $t->name = $str('name', 60);
        $t->description = $str('description', 300);
        $t->author = $str('author', 100);
        $t->version = $str('version', 20);
        $scheme = $str('scheme', 10);
        $t->scheme = in_array($scheme, Theme::SCHEMES, true) ? $scheme : 'auto';
        foreach ((array)($j['preview'] ?? []) as $c) {
            if (is_string($c) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) && count($t->preview) < 6) {
                $t->preview[] = $c;
            }
        }
        return $t;
    }
}
