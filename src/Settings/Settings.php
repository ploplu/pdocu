<?php
declare(strict_types=1);

namespace Pdocu\Settings;

use Pdocu\Util\AtomicFile;

/**
 * Global settings editable in Admin → Settings (config/settings.json).
 * Values fall back to config.php.
 */
final class Settings
{
    public const KEYS = [
        'app_name' => 120,      // key => max length
        'tagline' => 200,
        'footer_text' => 300,
        'accent_color' => 7,
        'theme' => 50,
        // 'off' = readers cannot choose their own theme
        'user_themes' => 3,
        'custom_css' => 50000,
        // PlantUML server for ```plantuml diagrams ('' = show the source)
        'plantuml_server' => 300,
        // draw.io editor for diagrams in pages ('' = embed.diagrams.net, 'off' = no draw.io)
        'drawio_server' => 300,
    ];

    public const DRAWIO_DEFAULT = 'https://embed.diagrams.net';

    private array $values = [];

    public function __construct(private readonly string $file, private readonly array $config)
    {
        $raw = AtomicFile::read($file);
        $data = $raw !== null ? json_decode($raw, true) : null;
        if (is_array($data)) {
            foreach (self::KEYS as $k => $_) {
                if (isset($data[$k]) && is_string($data[$k])) {
                    $this->values[$k] = $data[$k];
                }
            }
        }
    }

    public function get(string $key): string
    {
        $v = $this->values[$key] ?? null;
        if ($v !== null && $v !== '') {
            return $v;
        }
        return match ($key) {
            'app_name' => (string)($this->config['app_name'] ?? 'pdocu'),
            'accent_color' => '#2563eb',
            default => '',
        };
    }

    /** URL of the draw.io editor, '' when switched off. */
    public function drawioUrl(): string
    {
        $v = $this->values['drawio_server'] ?? '';
        return $v === 'off' ? '' : rtrim($v !== '' ? $v : self::DRAWIO_DEFAULT, '/');
    }

    public function appName(): string
    {
        return $this->get('app_name');
    }

    /** @param array<string,string> $values */
    public function save(array $values): void
    {
        foreach (self::KEYS as $k => $max) {
            if (!array_key_exists($k, $values)) {
                continue;
            }
            if ($k === 'custom_css') {
                $this->values[$k] = self::cleanCss((string)$values[$k], $max);
                continue;
            }
            $v = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$values[$k]) ?? '');
            $v = mb_substr($v, 0, $max);
            if ($k === 'accent_color' && !preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
                $v = '';
            }
            if ($k === 'plantuml_server' && !preg_match('#^https?://[^\s"\'<>]+$#i', $v)) {
                $v = '';
            }
            if ($k === 'drawio_server' && $v !== 'off' && !preg_match('#^https://[^\s"\'<>/]+(/[^\s"\'<>]*)?$#i', $v)) {
                $v = '';
            }
            $this->values[$k] = $v;
        }
        AtomicFile::write($this->file, (string)json_encode($this->values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Custom CSS is printed inside <style>: it must not be able to close that element
     * or pull in remote stylesheets.
     */
    public static function cleanCss(string $css, int $max = 50000): string
    {
        $css = str_replace(["\r\n", "\r"], "\n", $css);
        $css = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $css) ?? '';
        $css = str_replace('<', '\3C ', $css);                  // no </style>, no <!--
        $css = preg_replace('/@import\b[^;]*;?/i', '', $css) ?? '';
        return trim(mb_substr($css, 0, $max));
    }

    /** @return array<string,string> */
    public function all(): array
    {
        $out = [];
        foreach (self::KEYS as $k => $_) {
            $out[$k] = $this->values[$k] ?? '';
        }
        return $out;
    }
}
