<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Pdocu\Util\AtomicFile;

/**
 * Page templates and reusable snippets of a site — plain Markdown files:
 *   <site>/templates/<name>.md      offered when a page is created
 *   <site>/snippets/<name>.md       included in pages with {{snippet name}}
 * plus index.json (title, description). Templates also come built in
 * (resources/page-templates/<lang>/), a site template with the same name replaces one.
 */
final class TextBlocks
{
    public const NAME = '/^[a-z0-9][a-z0-9_-]{0,59}$/';

    private ?array $index = null;

    public function __construct(private readonly string $dir, private readonly ?string $builtinDir = null)
    {
    }

    private function loadIndex(): array
    {
        if ($this->index === null) {
            $d = json_decode((string)AtomicFile::read($this->dir . '/index.json'), true);
            $this->index = is_array($d) ? $d : [];
        }
        return $this->index;
    }

    public static function validName(string $name): bool
    {
        return (bool)preg_match(self::NAME, $name);
    }

    /** @return array<string,array{name:string,title:string,description:string,builtin:bool,own:bool}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->builtins() as $name => $b) {
            $out[$name] = ['name' => $name, 'title' => $b['title'], 'description' => $b['description'], 'builtin' => true, 'own' => false];
        }
        $idx = $this->loadIndex();
        foreach (glob($this->dir . '/*.md') ?: [] as $f) {
            $name = basename($f, '.md');
            if (!self::validName($name)) {
                continue;
            }
            $out[$name] = [
                'name' => $name,
                'title' => (string)($idx[$name]['title'] ?? $name) ?: $name,
                'description' => (string)($idx[$name]['description'] ?? ''),
                'builtin' => isset($out[$name]),
                'own' => true,
            ];
        }
        uasort($out, static fn($a, $b) => strcasecmp($a['title'], $b['title']));
        return $out;
    }

    public function get(string $name): ?string
    {
        if (!self::validName($name)) {
            return null;
        }
        $own = AtomicFile::read($this->dir . '/' . $name . '.md');
        if ($own !== null) {
            return $own;
        }
        return $this->builtins()[$name]['text'] ?? null;
    }

    public function isOwn(string $name): bool
    {
        return self::validName($name) && is_file($this->dir . '/' . $name . '.md');
    }

    public function meta(string $name): array
    {
        return $this->all()[$name] ?? ['name' => $name, 'title' => '', 'description' => '', 'builtin' => false, 'own' => false];
    }

    public function save(string $name, string $title, string $description, string $text): void
    {
        if (!self::validName($name)) {
            throw new InvalidPathException('name');
        }
        AtomicFile::ensureDir($this->dir);
        AtomicFile::write($this->dir . '/' . $name . '.md', str_replace(["\r\n", "\r"], "\n", $text));
        AtomicFile::update($this->dir . '/index.json', function (?string $raw) use ($name, $title, $description) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : [];
            $d[$name] = ['title' => $title, 'description' => $description];
            ksort($d);
            $this->index = $d;
            return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    public function delete(string $name): void
    {
        if (!$this->isOwn($name)) {
            return;
        }
        @unlink($this->dir . '/' . $name . '.md');
        AtomicFile::update($this->dir . '/index.json', function (?string $raw) use ($name) {
            $d = $raw !== null ? json_decode($raw, true) : null;
            $d = is_array($d) ? $d : [];
            unset($d[$name]);
            $this->index = $d;
            return (string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
    }

    /**
     * Built-in templates: "<!-- title | description -->" on the first line, then Markdown.
     * @return array<string,array{title:string,description:string,text:string}>
     */
    private function builtins(): array
    {
        if ($this->builtinDir === null || !is_dir($this->builtinDir)) {
            return [];
        }
        $out = [];
        foreach (glob($this->builtinDir . '/*.md') ?: [] as $f) {
            $name = basename($f, '.md');
            $raw = (string)file_get_contents($f);
            $title = $name;
            $desc = '';
            if (preg_match('/^<!--\s*(.*?)\s*(?:\|\s*(.*?)\s*)?-->\r?\n/', $raw, $m)) {
                $title = $m[1];
                $desc = $m[2] ?? '';
                $raw = substr($raw, strlen($m[0]));
            }
            $out[$name] = ['title' => $title, 'description' => $desc, 'text' => ltrim($raw, "\r\n")];
        }
        return $out;
    }

    /** Placeholders in templates: {{title}}, {{date}}, {{user}}. */
    public static function fill(string $text, array $vars): string
    {
        return preg_replace_callback('/\{\{\s*(title|date|user)\s*\}\}/', static fn($m) => (string)($vars[$m[1]] ?? ''), $text) ?? $text;
    }
}
