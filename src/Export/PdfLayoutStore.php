<?php
declare(strict_types=1);

namespace Pdocu\Export;

use DOMDocument;
use DOMElement;
use Pdocu\Content\PathGuard;
use Pdocu\Util\AtomicFile;
use Pdocu\Util\Xml;
use Psr\Http\Message\UploadedFileInterface;

/**
 * config/pdf-layouts.xml — named PDF layouts; logos are stored in data/pdf/.
 */
final class PdfLayoutStore
{
    /** @var array<string,PdfLayout> */
    private array $layouts = [];
    private string $default = 'standard';

    public function __construct(private readonly string $file, private readonly string $assetDir)
    {
        $this->load();
    }

    private function load(): void
    {
        $doc = Xml::load(AtomicFile::read($this->file));
        if ($doc === null) {
            $this->layouts = ['standard' => PdfLayout::standard(), 'minimal' => PdfLayout::minimal()];
            return;
        }
        $root = $doc->documentElement;
        foreach ($root->getElementsByTagName('layout') as $el) {
            $id = strtolower(trim($el->getAttribute('id')));
            if (!self::validId($id)) {
                continue;
            }
            $l = new PdfLayout($id);
            $l->title = trim($el->getAttribute('title'));
            $paper = $el->getAttribute('paper');
            $l->paper = in_array($paper, PdfLayout::PAPERS, true) ? $paper : 'A4';
            $l->orientation = $el->getAttribute('orientation') === 'landscape' ? 'landscape' : 'portrait';
            foreach (['top' => 'marginTop', 'right' => 'marginRight', 'bottom' => 'marginBottom', 'left' => 'marginLeft'] as $a => $p) {
                if ($el->hasAttribute('margin-' . $a)) {
                    $l->$p = self::clampMargin((int)$el->getAttribute('margin-' . $a));
                }
            }
            $l->cover = $el->getAttribute('cover') === 'true';
            $l->toc = $el->getAttribute('toc') === 'true';
            $logo = $el->getAttribute('logo');
            $l->logo = preg_match('/^[a-z0-9_-]+\.(png|jpe?g|gif)$/', $logo) ? $logo : '';
            foreach ($el->childNodes as $c) {
                if ($c instanceof DOMElement && in_array($c->nodeName, ['header', 'footer', 'css'], true)) {
                    $l->{$c->nodeName} = $c->textContent;
                }
            }
            $this->layouts[$id] = $l;
        }
        if ($this->layouts === []) {
            $this->layouts = ['standard' => PdfLayout::standard()];
        }
        $def = $root->getAttribute('default');
        $this->default = isset($this->layouts[$def]) ? $def : (string)array_key_first($this->layouts);
    }

    public static function validId(string $id): bool
    {
        return PathGuard::isValid($id) && !str_contains($id, '/') && $id !== '';
    }

    public static function clampMargin(int $mm): int
    {
        return max(0, min(80, $mm));
    }

    /** @return array<string,PdfLayout> */
    public function all(): array
    {
        return $this->layouts;
    }

    public function get(string $id): ?PdfLayout
    {
        return $this->layouts[$id] ?? null;
    }

    public function defaultId(): string
    {
        return $this->default;
    }

    /** Layout to use: explicit choice → site default → global default. */
    public function resolve(?string $requested, string $siteDefault = ''): PdfLayout
    {
        foreach ([$requested, $siteDefault, $this->default] as $id) {
            if (is_string($id) && $id !== '' && isset($this->layouts[$id])) {
                return $this->layouts[$id];
            }
        }
        return reset($this->layouts);
    }

    public function put(PdfLayout $l, bool $makeDefault = false): void
    {
        $this->layouts[$l->id] = $l;
        if ($makeDefault) {
            $this->default = $l->id;
        }
    }

    public function remove(string $id): void
    {
        $l = $this->layouts[$id] ?? null;
        if ($l === null || count($this->layouts) <= 1) {
            return;
        }
        if ($l->logo !== '') {
            @unlink($this->assetDir . '/' . $l->logo);
        }
        unset($this->layouts[$id]);
        if ($this->default === $id) {
            $this->default = (string)array_key_first($this->layouts);
        }
    }

    public function logoPath(PdfLayout $l): ?string
    {
        if ($l->logo === '') {
            return null;
        }
        $p = $this->assetDir . '/' . $l->logo;
        return is_file($p) ? $p : null;
    }

    public function assetDir(): string
    {
        return $this->assetDir;
    }

    /** Stores an uploaded logo (PNG/JPEG/GIF, max 2 MB) for the layout. */
    public function storeLogo(PdfLayout $l, UploadedFileInterface $file): void
    {
        if ($file->getError() !== UPLOAD_ERR_OK || ($file->getSize() ?? 0) > 2 * 1024 * 1024) {
            throw new \RuntimeException('Invalid logo upload');
        }
        $data = (string)$file->getStream();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'][$mime] ?? null;
        if ($ext === null || @getimagesizefromstring($data) === false) {
            throw new \RuntimeException('Logo must be a PNG, JPEG or GIF image');
        }
        if ($l->logo !== '') {
            @unlink($this->assetDir . '/' . $l->logo);
        }
        $l->logo = $l->id . '-' . substr(hash('sha256', $data), 0, 8) . '.' . $ext;
        AtomicFile::write($this->assetDir . '/' . $l->logo, $data);
    }

    public function save(): void
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('layouts'));
        $root->setAttribute('default', $this->default);
        foreach ($this->layouts as $l) {
            $e = $root->appendChild($doc->createElement('layout'));
            $e->setAttribute('id', $l->id);
            $e->setAttribute('title', $l->title);
            $e->setAttribute('paper', $l->paper);
            $e->setAttribute('orientation', $l->orientation);
            $e->setAttribute('margin-top', (string)$l->marginTop);
            $e->setAttribute('margin-right', (string)$l->marginRight);
            $e->setAttribute('margin-bottom', (string)$l->marginBottom);
            $e->setAttribute('margin-left', (string)$l->marginLeft);
            $e->setAttribute('cover', $l->cover ? 'true' : 'false');
            $e->setAttribute('toc', $l->toc ? 'true' : 'false');
            if ($l->logo !== '') {
                $e->setAttribute('logo', $l->logo);
            }
            foreach (['header', 'footer', 'css'] as $part) {
                $n = $e->appendChild($doc->createElement($part));
                // CDATA keeps the HTML readable; libxml splits a "]]>" inside the text itself
                $n->appendChild($doc->createCDATASection($l->$part));
            }
        }
        AtomicFile::write($this->file, (string)$doc->saveXML());
    }
}
