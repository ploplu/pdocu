<?php
declare(strict_types=1);

namespace Pdocu\Import;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\HtmlConverter;
use ZipArchive;

/**
 * Converts single documents to Markdown:
 *  - Word (.docx): headings, bold / italic / strike, lists, links, tables, images
 *  - PDF: the text, page by page (layout and images are not kept)
 *  - HTML: through league/html-to-markdown (tables included)
 */
final class DocumentConverter
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    public static function htmlToMarkdown(string $html): string
    {
        $c = new HtmlConverter([
            'strip_tags' => true,
            'header_style' => 'atx',
            'remove_nodes' => 'script style head meta link noscript iframe object embed form button input select textarea',
            'hard_break' => false,
            'use_autolinks' => false,
            'strip_placeholder_links' => true,
        ]);
        $c->getEnvironment()->addConverter(new TableConverter());
        $md = $c->convert($html);
        // no more than one blank line in a row
        return trim(preg_replace("/\n{3,}/", "\n\n", $md) ?? $md) . "\n";
    }

    /**
     * @param callable(string $name, string $bytes):?string $image stores an image, returns its Markdown reference
     * @return array{title:string,markdown:string}
     */
    public static function docx(string $file, callable $image): array
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true || $zip->locateName('word/document.xml') === false) {
            throw new \RuntimeException('Not a Word document (.docx)');
        }
        $doc = self::xml((string)$zip->getFromName('word/document.xml'));
        $rels = [];
        $relDoc = self::xml((string)$zip->getFromName('word/_rels/document.xml.rels'));
        foreach ($relDoc->getElementsByTagName('Relationship') as $r) {
            $rels[$r->getAttribute('Id')] = ['target' => $r->getAttribute('Target'), 'external' => $r->getAttribute('TargetMode') === 'External'];
        }
        // style id → heading level (the style *names* are language independent: "heading 1")
        $headings = [];
        if (($styles = $zip->getFromName('word/styles.xml')) !== false) {
            $sx = new DOMXPath(self::xml($styles));
            $sx->registerNamespace('w', self::W);
            foreach ($sx->query('//w:style[@w:type="paragraph"]') as $st) {
                $name = strtolower((string)$sx->evaluate('string(w:name/@w:val)', $st));
                $id = $st->getAttributeNS(self::W, 'styleId');
                if (preg_match('/^heading ([1-6])$/', $name, $m)) {
                    $headings[$id] = (int)$m[1];
                } elseif ($name === 'title') {
                    $headings[$id] = 1;
                } elseif (in_array($name, ['quote', 'intense quote'], true)) {
                    $headings[$id] = 'quote';
                }
            }
        }
        // numbering id → bullet or numbered
        $numFmt = [];
        if (($num = $zip->getFromName('word/numbering.xml')) !== false) {
            $nx = new DOMXPath(self::xml($num));
            $nx->registerNamespace('w', self::W);
            $abstract = [];
            foreach ($nx->query('//w:abstractNum') as $a) {
                $fmt = (string)$nx->evaluate('string(w:lvl[@w:ilvl="0"]/w:numFmt/@w:val)', $a);
                $abstract[$a->getAttributeNS(self::W, 'abstractNumId')] = $fmt === 'bullet' ? 'ul' : 'ol';
            }
            foreach ($nx->query('//w:num') as $n) {
                $numFmt[$n->getAttributeNS(self::W, 'numId')] = $abstract[(string)$nx->evaluate('string(w:abstractNumId/@w:val)', $n)] ?? 'ul';
            }
        }
        $x = new DOMXPath($doc);
        $x->registerNamespace('w', self::W);
        $x->registerNamespace('r', self::R);
        $x->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $ctx = ['x' => $x, 'zip' => $zip, 'rels' => $rels, 'image' => $image, 'n' => 0];

        $html = '';
        $title = '';
        $list = null;          // [type, level] of the open list
        $body = $x->query('/w:document/w:body')->item(0);
        foreach ($body?->childNodes ?? [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->localName === 'tbl') {
                $html .= self::closeList($list) . self::table($node, $ctx);
                continue;
            }
            if ($node->localName !== 'p') {
                continue;
            }
            $style = (string)$x->evaluate('string(w:pPr/w:pStyle/@w:val)', $node);
            $numId = (string)$x->evaluate('string(w:pPr/w:numPr/w:numId/@w:val)', $node);
            $ilvl = (int)$x->evaluate('number(w:pPr/w:numPr/w:ilvl/@w:val)', $node);
            $inner = self::runs($node, $ctx);
            $level = $headings[$style] ?? (preg_match('/^(?:heading|berschrift|titre)\s*([1-6])$/i', $style, $m) ? (int)$m[1] : null);
            if ($numId !== '' && $numId !== '0' && !is_int($level)) {
                $type = $numFmt[$numId] ?? 'ul';
                if ($list === null) {
                    $html .= "<$type>";
                    $list = [$type, 0];
                }
                while ($ilvl > $list[1]) {
                    $html .= "<$type>";
                    $list[1]++;
                }
                while ($ilvl < $list[1]) {
                    $html .= '</' . $list[0] . '>';
                    $list[1]--;
                }
                $html .= '<li>' . $inner . '</li>';
                continue;
            }
            $html .= self::closeList($list);
            if (trim(strip_tags($inner, '<img>')) === '') {
                continue;
            }
            if (is_int($level)) {
                if ($title === '') {
                    $title = trim(html_entity_decode(strip_tags($inner)));
                }
                $html .= "<h$level>$inner</h$level>";
            } elseif ($level === 'quote') {
                $html .= "<blockquote><p>$inner</p></blockquote>";
            } else {
                $html .= "<p>$inner</p>";
            }
        }
        $html .= self::closeList($list);
        $zip->close();
        return ['title' => $title, 'markdown' => self::htmlToMarkdown($html)];
    }

    private static function closeList(?array &$list): string
    {
        if ($list === null) {
            return '';
        }
        $out = str_repeat('</' . $list[0] . '>', $list[1] + 1);
        $list = null;
        return $out;
    }

    private static function table(DOMElement $tbl, array &$ctx): string
    {
        $x = $ctx['x'];
        $out = '<table>';
        $first = true;
        foreach ($x->query('w:tr', $tbl) as $tr) {
            $out .= '<tr>';
            foreach ($x->query('w:tc', $tr) as $tc) {
                $cells = [];
                foreach ($x->query('w:p', $tc) as $p) {
                    $cells[] = self::runs($p, $ctx);
                }
                $tag = $first ? 'th' : 'td';
                $out .= "<$tag>" . implode('<br>', array_filter($cells, static fn($c) => trim($c) !== '')) . "</$tag>";
            }
            $out .= '</tr>';
            $first = false;
        }
        return $out . '</table>';
    }

    /** Text runs of a paragraph as inline HTML. */
    private static function runs(DOMNode $p, array &$ctx): string
    {
        $x = $ctx['x'];
        $out = '';
        foreach ($p->childNodes as $c) {
            if (!$c instanceof DOMElement) {
                continue;
            }
            if ($c->localName === 'hyperlink') {
                $text = self::runs($c, $ctx);
                $id = $c->getAttributeNS(self::R, 'id');
                $href = $id !== '' ? ($ctx['rels'][$id]['target'] ?? '') : '';
                if ($href === '' && $c->getAttributeNS(self::W, 'anchor') !== '') {
                    $href = '#' . $c->getAttributeNS(self::W, 'anchor');
                }
                $out .= $href !== '' && preg_match('#^(https?:|mailto:|\#)#i', $href)
                    ? '<a href="' . htmlspecialchars($href) . '">' . $text . '</a>' : $text;
                continue;
            }
            if (in_array($c->localName, ['ins', 'smartTag', 'sdt', 'sdtContent', 'fldSimple'], true)) {
                $out .= self::runs($c, $ctx);
                continue;
            }
            if ($c->localName !== 'r') {
                continue;
            }
            $text = '';
            foreach ($c->childNodes as $t) {
                if (!$t instanceof DOMElement) {
                    continue;
                }
                $text .= match ($t->localName) {
                    't' => htmlspecialchars($t->textContent),
                    'tab' => ' ',
                    'br', 'cr' => '<br>',
                    'drawing', 'pict' => self::image($t, $ctx),
                    default => '',
                };
            }
            if ($text === '') {
                continue;
            }
            $b = $x->query('w:rPr/w:b[not(@w:val="0" or @w:val="false")]', $c)->length > 0;
            $i = $x->query('w:rPr/w:i[not(@w:val="0" or @w:val="false")]', $c)->length > 0;
            $s = $x->query('w:rPr/w:strike[not(@w:val="0" or @w:val="false")]', $c)->length > 0;
            $mono = preg_match('/courier|consolas|mono/i', (string)$x->evaluate('string(w:rPr/w:rFonts/@w:ascii)', $c)) === 1;
            if ($mono && !str_contains($text, '<img')) {
                $text = '<code>' . $text . '</code>';
            }
            if ($s) {
                $text = '<del>' . $text . '</del>';
            }
            if ($i) {
                $text = '<em>' . $text . '</em>';
            }
            if ($b) {
                $text = '<strong>' . $text . '</strong>';
            }
            $out .= $text;
        }
        // joined runs with the same formatting: "</strong><strong>" → ""
        return preg_replace('#</(strong|em|del|code)><\1>#', '', $out) ?? $out;
    }

    private static function image(DOMElement $drawing, array &$ctx): string
    {
        $x = $ctx['x'];
        $blip = $x->query('.//a:blip', $drawing)->item(0);
        $id = $blip instanceof DOMElement ? $blip->getAttributeNS(self::R, 'embed') : '';
        $target = $ctx['rels'][$id]['target'] ?? '';
        if ($target === '' || ($ctx['rels'][$id]['external'] ?? false)) {
            return '';
        }
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : 'word/' . $target;
        $data = $ctx['zip']->getFromName($path);
        if ($data === false) {
            return '';
        }
        $alt = (string)$x->evaluate('string(.//*[local-name()="docPr"]/@descr)', $drawing);
        $ref = ($ctx['image'])(basename($path), $data);
        return $ref === null ? '' : '<img src="' . htmlspecialchars($ref) . '" alt="' . htmlspecialchars($alt !== '' ? $alt : 'image') . '">';
    }

    /** @return array{title:string,markdown:string} */
    public static function pdf(string $file): array
    {
        if (!class_exists(\Smalot\PdfParser\Parser::class)) {
            throw new \RuntimeException('PDF import needs smalot/pdfparser');
        }
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($file);
        $details = $pdf->getDetails();
        $title = trim((string)($details['Title'] ?? ''));
        $parts = [];
        foreach ($pdf->getPages() as $i => $page) {
            $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], (string)$page->getText());
            $paras = [];
            foreach (preg_split("/\n\s*\n/", $text) ?: [] as $block) {
                $lines = array_values(array_filter(array_map('trim', explode("\n", $block)), 'strlen'));
                if ($lines === []) {
                    continue;
                }
                // bullet lines stay lines, everything else becomes one paragraph
                if (preg_match('/^([•▪\-–*]|\d+[.)])\s/u', $lines[0])) {
                    $paras[] = implode("\n", array_map(static fn($l) => preg_replace('/^[•▪–*]\s*/u', '- ', $l) ?? $l, $lines));
                } else {
                    $p = implode(' ', $lines);
                    $p = preg_replace('/(\w)- (\w)/u', '$1$2', $p) ?? $p;       // hyphenation at line ends
                    $paras[] = self::escapeMd($p);
                }
            }
            if ($paras !== []) {
                $parts[] = ($i > 0 ? "\n---\n\n" : '') . implode("\n\n", $paras);
            }
        }
        if ($title === '' && $parts !== []) {
            $first = trim(strtok(ltrim($parts[0]), "\n") ?: '');
            $title = mb_strlen($first) <= 120 ? $first : '';
        }
        return ['title' => $title, 'markdown' => implode("\n\n", $parts) . "\n"];
    }

    private static function escapeMd(string $s): string
    {
        return preg_replace('/^(#{1,6}\s|>\s|[*+-]\s|\d+\.\s)/', '\\\\$1', $s) ?? $s;
    }

    /** Office XML part (white space kept: it separates words between runs). */
    public static function xml(string $xml): DOMDocument
    {
        if ($xml === '' || strlen($xml) > 100_000_000 || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new \RuntimeException('Invalid XML in the document');
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null) {
            throw new \RuntimeException('Invalid XML in the document');
        }
        return $doc;
    }

    /** HTML fragment → DOM (UTF-8), for the importers. */
    public static function html(string $html): DOMDocument
    {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?>' . $html, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $doc;
    }
}
