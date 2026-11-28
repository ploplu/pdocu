<?php
declare(strict_types=1);

namespace Pdocu\Theme;

/**
 * A theme package in themes/<id>/:
 *   theme.json        name, description, author, version, scheme, preview colours
 *   theme.css         loaded after the base styles (optional)
 *   templates/*.twig  overrides of any template (optional; "@base/…" = the original)
 *   assets/…          images and fonts referenced from theme.css (optional)
 */
final class Theme
{
    public const SCHEMES = ['auto', 'light', 'dark'];

    public string $name = '';
    public string $description = '';
    public string $author = '';
    public string $version = '';
    /** auto = follows the OS / the reader's choice; light / dark = fixed */
    public string $scheme = 'auto';
    /** @var list<string> colours for the picker preview: background, sidebar, accent, text */
    public array $preview = [];

    public function __construct(public readonly string $id, public readonly string $dir)
    {
    }

    public function label(): string
    {
        return $this->name !== '' ? $this->name : $this->id;
    }

    public function hasCss(): bool
    {
        return is_file($this->dir . '/theme.css');
    }

    public function templatesDir(): ?string
    {
        return is_dir($this->dir . '/templates') ? $this->dir . '/templates' : null;
    }

    /** cache-busting version of theme.css */
    public function cssVersion(): string
    {
        return $this->hasCss() ? substr(md5((string)filemtime($this->dir . '/theme.css') . $this->version), 0, 10) : '';
    }

    public function fixedScheme(): bool
    {
        return $this->scheme !== 'auto';
    }
}
