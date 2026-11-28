<?php
declare(strict_types=1);

namespace Pdocu\Export;

/**
 * A named PDF layout: page setup plus custom header / footer HTML and CSS.
 *
 * Placeholders in header/footer (values are HTML-escaped):
 *   {app} {site} {title} {path} {version} {revision} {status} {author} {modified}
 *   {date} {datetime} {page} {pages} {logo}
 */
final class PdfLayout
{
    public const PAPERS = ['A3', 'A4', 'A5', 'letter', 'legal'];
    public const PLACEHOLDERS = ['app', 'site', 'title', 'path', 'version', 'revision', 'status', 'author',
        'modified', 'date', 'datetime', 'page', 'pages', 'logo'];

    public string $title = '';
    public string $paper = 'A4';
    public string $orientation = 'portrait';
    /** margins in mm: top, right, bottom, left */
    public int $marginTop = 28;
    public int $marginRight = 18;
    public int $marginBottom = 22;
    public int $marginLeft = 18;
    public string $header = '';
    public string $footer = '';
    public string $css = '';
    public bool $cover = false;
    public bool $toc = false;
    /** logo file name inside the layout asset directory ('' = none) */
    public string $logo = '';

    public function __construct(public readonly string $id)
    {
    }

    public function label(): string
    {
        return $this->title !== '' ? $this->title : $this->id;
    }

    public static function standard(): self
    {
        $l = new self('standard');
        $l->title = 'Standard';
        $l->cover = true;
        $l->toc = true;
        $l->header = '<table class="hf"><tr><td class="l">{logo} <strong>{site}</strong></td><td class="r">{title}</td></tr></table>';
        $l->footer = '<table class="hf"><tr><td class="l">{app} · v{version} · {date}</td><td class="r">{page} / {pages}</td></tr></table>';
        $l->css = ".hf { width: 100%; border-collapse: collapse; font-size: 8pt; color: #555; }\n"
            . ".hf td { border: 0; padding: 0; }\n.hf .r { text-align: right; }\n"
            . "#pdf-header { border-bottom: 0.5pt solid #bbb; padding-bottom: 2mm; }\n"
            . "#pdf-footer { border-top: 0.5pt solid #bbb; padding-top: 2mm; }\n"
            . ".pdf-logo { height: 8mm; vertical-align: middle; }";
        return $l;
    }

    public static function minimal(): self
    {
        $l = new self('minimal');
        $l->title = 'Minimal';
        $l->marginTop = 18;
        $l->footer = '<div style="text-align:center;font-size:8pt;color:#777">{page}</div>';
        return $l;
    }
}
