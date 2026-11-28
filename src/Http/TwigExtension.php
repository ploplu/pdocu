<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class TwigExtension extends AbstractExtension
{
    public function __construct(private readonly SiteContext $ctx, private readonly Translator $translator)
    {
    }

    public function getFunctions(): array
    {
        return [
            // links inside the active site (keeps a /s/<id> prefix)
            new TwigFunction('url', fn(string $p = '/'): string => $this->ctx->linkBase() . '/' . ltrim($p, '/')),
            new TwigFunction('page_url', fn(string $path): string => $this->ctx->linkBase() . ($path === '' ? '/' : '/p/' . $path)),
            // site independent links (assets, /login/, /start)
            new TwigFunction('root_url', fn(string $p = '/'): string => $this->ctx->basePath() . '/' . ltrim($p, '/')),
            new TwigFunction('asset', fn(string $p): string => $this->ctx->basePath() . '/assets/' . ltrim($p, '/')),
            new TwigFunction('icon', static fn(string $name, string $class = ''): string => Icons::svg($name, $class), ['is_safe' => ['html']]),
            new TwigFunction('t', fn(string $key, array $params = []): string => $this->translator->t($key, $params)),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('rev_date', static function (string $id): string {
                // 20261124-103000-123456 → 2026-11-24 10:30:00
                if (preg_match('/^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})/', $id, $m)) {
                    return "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]";
                }
                return $id;
            }),
            // 1536 → "1.5 KB"
            new TwigFilter('filesize', static function (int|float|string|null $bytes): string {
                $b = (float)$bytes;
                foreach (['B', 'KB', 'MB', 'GB'] as $i => $unit) {
                    if ($b < 1024 || $unit === 'GB') {
                        return ($i === 0 ? (string)(int)$b : number_format($b, $b < 10 ? 1 : 0)) . ' ' . $unit;
                    }
                    $b /= 1024;
                }
                return '';
            }),
            new TwigFilter('iso_date', static function (?string $iso): string {
                if ($iso === null || $iso === '') {
                    return '';
                }
                $t = strtotime($iso);
                return $t === false ? $iso : date('Y-m-d H:i', $t);
            }),
        ];
    }
}
