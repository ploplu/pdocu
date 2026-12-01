<?php
declare(strict_types=1);

namespace Pdocu\Tests;

use Pdocu\Content\MediaStore;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PageWriter;
use Pdocu\History\HistoryStore;
use Pdocu\Import\ConfluenceImporter;
use Pdocu\Import\DocumentConverter;
use Pdocu\Import\DokuWikiImporter;
use Pdocu\Import\ImportTarget;
use Pdocu\Search\SearchIndex;
use PHPUnit\Framework\TestCase;

/** Word, PDF, Confluence HTML export and DokuWiki imports. */
final class ImportFormatsTest extends TestCase
{
    use TempDirTrait;

    private const PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\x0f\x00\x00\x01\x01\x00\x05\x18\xd8N\x00\x00\x00\x00IEND\xaeB`\x82";

    private PageRepository $repo;

    private function target(string $root = '', bool $overwrite = false): ImportTarget
    {
        $dir = $this->tmp;
        $this->repo ??= new PageRepository($dir . '/content');
        $writer = new PageWriter($this->repo, new HistoryStore($dir . '/history'), new SearchIndex($dir . '/index.json'));
        return new ImportTarget($this->repo, $writer, new MediaStore($this->repo, 1 << 20, false), $root, 'importer', $overwrite);
    }

    public function testWordDocument(): void
    {
        $dir = $this->makeTmp();
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"';
        $doc = '<?xml version="1.0" encoding="UTF-8"?><w:document ' . $w . '><w:body>'
            . '<w:p><w:pPr><w:pStyle w:val="berschrift1"/></w:pPr><w:r><w:t>Server setup</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t xml:space="preserve">Install the </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>agent</w:t></w:r><w:r><w:t xml:space="preserve"> and read </w:t></w:r>'
            . '<w:hyperlink r:id="rIdLink"><w:r><w:t>the manual</w:t></w:r></w:hyperlink><w:r><w:t>.</w:t></w:r></w:p>'
            . '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>First</w:t></w:r></w:p>'
            . '<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr><w:r><w:t>Second</w:t></w:r></w:p>'
            . '<w:p><w:r><w:drawing><wp:inline><wp:docPr id="1" name="Pic" descr="Diagram"/><a:graphic><a:graphicData><a:blip r:embed="rIdImg"/></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>'
            . '<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Port</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Use</w:t></w:r></w:p></w:tc></w:tr>'
            . '<w:tr><w:tc><w:p><w:r><w:t>443</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>HTTPS</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
            . '</w:body></w:document>';
        $styles = '<?xml version="1.0"?><w:styles ' . $w . '><w:style w:type="paragraph" w:styleId="berschrift1"><w:name w:val="heading 1"/></w:style></w:styles>';
        $numbering = '<?xml version="1.0"?><w:numbering ' . $w . '><w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum><w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num></w:numbering>';
        $rels = '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rIdLink" Type="hyperlink" Target="https://example.com/manual" TargetMode="External"/>'
            . '<Relationship Id="rIdImg" Type="image" Target="media/image1.png"/></Relationships>';
        $file = $dir . '/setup.docx';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', $doc);
        $zip->addFromString('word/styles.xml', $styles);
        $zip->addFromString('word/numbering.xml', $numbering);
        $zip->addFromString('word/_rels/document.xml.rels', $rels);
        $zip->addFromString('word/media/image1.png', self::PNG);
        $zip->close();

        $t = $this->target();
        $r = DocumentConverter::docx($file, fn($n, $d) => $t->image('', $n, $d));
        self::assertSame('Server setup', $r['title']);
        $md = $r['markdown'];
        self::assertStringContainsString('# Server setup', $md);
        self::assertStringContainsString('Install the **agent** and read [the manual](https://example.com/manual).', $md);
        self::assertMatchesRegularExpression('/1\. First\s+2\. Second/', $md);
        self::assertMatchesRegularExpression('/!\[Diagram\]\(_media\/image1-[0-9a-f]{8}\.png\)/', $md);
        self::assertStringContainsString('| Port | Use |', $md);
        self::assertStringContainsString('| 443 | HTTPS |', $md);
        self::assertSame(1, $t->report->media);
    }

    public function testPdf(): void
    {
        $dir = $this->makeTmp();
        $pdf = new \Dompdf\Dompdf();
        $pdf->loadHtml('<html><head><title>Network plan</title></head><body><h1>Network plan</h1><p>The firewall allows HTTPS from the office.</p></body></html>');
        $pdf->render();
        file_put_contents($dir . '/plan.pdf', $pdf->output());
        $r = DocumentConverter::pdf($dir . '/plan.pdf');
        self::assertSame('Network plan', $r['title']);
        self::assertStringContainsString('firewall allows HTTPS', $r['markdown']);
    }

    public function testDokuWiki(): void
    {
        $dir = $this->makeTmp();
        $p = $dir . '/wiki/data/pages';
        mkdir($p . '/ops', 0777, true);
        mkdir($dir . '/wiki/data/media/ops', 0777, true);
        file_put_contents($dir . '/wiki/data/media/ops/net.png', self::PNG);
        file_put_contents($p . '/start.txt', "====== Welcome ======\nSee [[ops:backup|the backup guide]] and [[ops:start]].\n");
        file_put_contents($p . '/ops/start.txt', "====== Operations ======\n  * [[backup]]\n  * [[https://example.com|Vendor]]\n");
        file_put_contents($p . '/ops/backup.txt', "===== Backup =====\n**Daily** at //02:00//, run ''backup.sh'':\n<code bash>\n/opt/backup.sh --all\n</code>\n^ Host ^ Time ^\n| db1 | 02:00 |\n\n{{ops:net.png|Network}}\n  - first\n  - second\nLine\\\\ break\n");

        $t = $this->target('wiki');
        (new DokuWikiImporter($dir . '/wiki', $t))->run();
        self::assertSame(3, $t->report->pages);
        $home = $this->repo->load('wiki/index')->markdown;
        self::assertStringContainsString('# Welcome', $home);
        self::assertStringContainsString('[the backup guide](ops/backup)', $home);
        self::assertStringContainsString('[ops](ops)', $home);
        $ops = $this->repo->load('wiki/ops/index')->markdown;
        self::assertStringContainsString('- [backup](backup)', $ops);
        self::assertStringContainsString('[Vendor](https://example.com)', $ops);
        $b = $this->repo->load('wiki/ops/backup');
        self::assertSame('Backup', $b->title());
        self::assertStringContainsString('## Backup', $b->markdown);
        self::assertStringContainsString('**Daily** at *02:00*, run `backup.sh`:', $b->markdown);
        self::assertStringContainsString("```bash\n/opt/backup.sh --all\n```", $b->markdown);
        self::assertStringContainsString("| Host | Time |\n| --- | --- |\n| db1 | 02:00 |", $b->markdown);
        self::assertMatchesRegularExpression('/!\[Network\]\(_media\/net-[0-9a-f]{8}\.png\)/', $b->markdown);
        self::assertStringContainsString("1. first\n1. second", $b->markdown);
        self::assertStringContainsString("Line  \nbreak", $b->markdown);
        self::assertTrue($this->repo->folderExists('wiki/ops'));

        // a second import skips what exists
        $t2 = $this->target('wiki');
        (new DokuWikiImporter($dir . '/wiki', $t2))->run();
        self::assertSame(0, $t2->report->pages);
        self::assertCount(3, $t2->report->skipped);
    }

    public function testConfluenceExport(): void
    {
        $dir = $this->makeTmp();
        $e = $dir . '/export/SPACE';
        mkdir($e . '/attachments/2', 0777, true);
        file_put_contents($e . '/attachments/2/10.png', self::PNG);
        file_put_contents($e . '/attachments/2/11.pdf', "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        file_put_contents($e . '/index.html', '<html><head><title>Confluence</title></head><body><div class="pageSection"><h2>Available Pages:</h2>'
            . '<ul><li><a href="Home_1.html">Home</a><ul><li><a href="Setup-Guide_2.html">Setup Guide</a></li></ul></li></ul></div></body></html>');
        file_put_contents($e . '/Home_1.html', '<html><body><h1 id="title-heading"><span id="title-text">SPACE : Home</span></h1><div id="main-content" class="wiki-content">'
            . '<p>Start with the <a href="Setup-Guide_2.html#Prereq">setup guide</a>.</p>'
            . '<div class="confluence-information-macro confluence-information-macro-warning"><div class="confluence-information-macro-body"><p>Read this first.</p></div></div>'
            . '</div></body></html>');
        file_put_contents($e . '/Setup-Guide_2.html', '<html><body><div id="main-content" class="wiki-content"><h2 id="Prereq">Prerequisites</h2>'
            . '<p><img src="attachments/2/10.png" alt="screen"> See <a href="attachments/2/11.pdf">the PDF</a>.</p>'
            . '<div class="code panel"><div class="codeContent"><pre class="syntaxhighlighter-pre" data-syntaxhighlighter-params="brush: bash; gutter: false">apt install agent</pre></div></div>'
            . '</div></body></html>');
        self::assertTrue(ConfluenceImporter::looksLike($dir . '/export'));
        $t = $this->target();
        (new ConfluenceImporter($dir . '/export', $t))->run();
        self::assertSame(2, $t->report->pages, implode("\n", $t->report->warnings));
        $home = $this->repo->load('home/index');
        self::assertSame('Home', $home->title());
        self::assertStringContainsString('[setup guide](setup-guide#Prereq)', $home->markdown);
        self::assertStringContainsString("> [!CAUTION]", $home->markdown);
        $guide = $this->repo->load('home/setup-guide');
        self::assertMatchesRegularExpression('/!\[screen\]\(_media\/10-[0-9a-f]{8}\.png\)/', $guide->markdown);
        self::assertStringContainsString('```bash', $guide->markdown);
        self::assertStringContainsString('apt install agent', $guide->markdown);
        self::assertCount(1, $guide->descriptor->attachments);
        self::assertStringContainsString('(_media/' . $guide->descriptor->attachments[0]['file'] . ')', $guide->markdown);
    }
}
