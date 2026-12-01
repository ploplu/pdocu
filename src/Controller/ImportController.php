<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\MediaStore;
use Pdocu\Content\PathGuard;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Import\ConfluenceImporter;
use Pdocu\Import\DocumentConverter;
use Pdocu\Import\DokuWikiImporter;
use Pdocu\Import\ImportTarget;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Pdocu\Util\AtomicFile;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * This site → Import (site admins): a Word, PDF, Markdown or HTML file becomes a page;
 * a ZIP with a Confluence HTML export or DokuWiki data becomes a page tree.
 */
final class ImportController extends BaseController
{
    private const ZIP_MAX_BYTES = 1024 * 1024 * 1024;
    private const ZIP_MAX_FILES = 50000;

    public function __construct(
        private readonly SiteContext $ctx,
        private readonly SiteServices $svc,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly Translator $t,
        private readonly MediaStore $media,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->acl->isAdmin($this->user($req))) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
    }

    /** @return list<array{path:string,label:string}> */
    private function folders(string $folder = '', int $depth = 0): array
    {
        $repo = $this->svc->repo($this->ctx->site());
        $out = [['path' => $folder, 'label' => str_repeat('— ', $depth) . $repo->titleOf($folder) . ($folder !== '' ? ' (/' . $folder . ')' : '')]];
        if ($depth < 12) {
            foreach ($repo->children($folder) as $c) {
                if ($c['type'] === 'folder') {
                    array_push($out, ...$this->folders($c['path'], $depth + 1));
                }
            }
        }
        return $out;
    }

    public function form(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $report = $_SESSION['pdocu_import_report'] ?? null;
        unset($_SESSION['pdocu_import_report']);
        return $this->view->render($req, $res, 'admin/import.twig', [
            'folders' => $this->folders(),
            'report' => is_array($report) ? $report : null,
            'upload_max' => $this->media->attachmentMaxBytes(),
            'pdf_ok' => class_exists(\Smalot\PdfParser\Parser::class),
        ]);
    }

    public function import(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $up = $req->getUploadedFiles()['file'] ?? null;
        if (!$up instanceof UploadedFileInterface || $up->getError() !== UPLOAD_ERR_OK) {
            View::flash('error', $this->t->t('import_no_file'));
            return $this->redirect($res, '/admin/import');
        }
        $site = $this->ctx->site();
        $repo = $this->svc->repo($site);
        try {
            $folder = PathGuard::normalize($this->str($b, 'folder'));
        } catch (InvalidPathException) {
            $folder = '';
        }
        if (!$repo->folderExists($folder)) {
            $folder = '';
        }
        $user = $this->user($req);
        $target = new ImportTarget($repo, $this->svc->writer($site), $this->media, $folder, $user->name,
            $this->str($b, 'overwrite') === '1');
        $name = (string)$up->getClientFilename();
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $tmp = tempnam(sys_get_temp_dir(), 'pdi');
        $up->moveTo($tmp);
        @set_time_limit(900);
        $kind = $ext;
        $first = null;
        try {
            if ($ext === 'zip') {
                $dir = $this->extract($tmp);
                try {
                    if (ConfluenceImporter::looksLike($dir)) {
                        $kind = 'confluence';
                        (new ConfluenceImporter($dir, $target))->run();
                    } elseif (DokuWikiImporter::looksLike($dir)) {
                        $kind = 'dokuwiki';
                        (new DokuWikiImporter($dir, $target))->run();
                    } else {
                        throw new \RuntimeException($this->t->t('import_zip_unknown'));
                    }
                } finally {
                    AtomicFile::removeTree($dir);
                }
            } else {
                $first = $this->single($target, $folder, $tmp, $name, $ext, $this->str($b, 'title'));
            }
        } catch (\Throwable $e) {
            View::flash('error', $this->t->t('import_failed') . ': ' . $e->getMessage());
            return $this->redirect($res, '/admin/import');
        } finally {
            @unlink($tmp);
        }
        $r = $target->report;
        \Pdocu\Ops\GitSync::markDirty($site->id);
        $this->audit($req, 'import.' . $kind, ['file' => mb_substr($name, 0, 100), 'pages' => $r->pages, 'folder' => $folder]);
        if ($first !== null && $r->pages === 1 && $r->warnings === []) {
            View::flash('success', $this->t->t('import_page_done'));
            return $this->redirectToPage($res, $first);
        }
        $_SESSION['pdocu_import_report'] = ['kind' => $kind, 'file' => $name, 'pages' => $r->pages, 'folders' => $r->folders,
            'media' => $r->media, 'attachments' => $r->attachments, 'skipped' => array_slice($r->skipped, 0, 200),
            'warnings' => array_slice($r->warnings, 0, 200), 'folder' => $folder];
        return $this->redirect($res, '/admin/import');
    }

    /** One file → one page. @return string the page path */
    private function single(ImportTarget $target, string $folder, string $file, string $name, string $ext, string $title): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $img = fn(string $folderOfPage) => fn(string $n, string $data): ?string => $target->image($folderOfPage, $n, $data);
        $doc = match ($ext) {
            'docx' => DocumentConverter::docx($file, $img($folder)),
            'pdf' => DocumentConverter::pdf($file),
            'md', 'markdown', 'txt' => ['title' => '', 'markdown' => (string)file_get_contents($file)],
            'html', 'htm' => (function () use ($file) {
                $html = (string)file_get_contents($file);
                $t = preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m) ? trim(html_entity_decode(strip_tags($m[1]))) : '';
                if (preg_match('#<body[^>]*>(.*)</body>#is', $html, $m)) {
                    $html = $m[1];
                }
                return ['title' => $t, 'markdown' => DocumentConverter::htmlToMarkdown($html)];
            })(),
            default => throw new \RuntimeException($this->t->t('import_type_unknown', ['ext' => $ext])),
        };
        $md = str_replace(["\r\n", "\r"], "\n", mb_check_encoding($doc['markdown'], 'UTF-8') ? $doc['markdown'] : mb_convert_encoding($doc['markdown'], 'UTF-8', 'Windows-1252'));
        if ($title === '') {
            $title = $doc['title'] !== '' ? $doc['title'] : (preg_match('/^#\s+(.+)$/m', $md, $m) ? trim($m[1]) : ucfirst(str_replace(['-', '_'], ' ', $base)));
        }
        if (!preg_match('/^#\s/', ltrim($md))) {
            $md = '# ' . $title . "\n\n" . $md;
        }
        $taken = [];
        $path = $target->freePath($folder, $title, $taken);
        if (!$target->page($path, $title, $md)) {
            throw new \RuntimeException($this->t->t('err_exists', ['path' => $path]));
        }
        return $path;
    }

    /** Safe ZIP extraction into a new temporary folder. */
    private function extract(string $zipFile): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            throw new \RuntimeException('Not a ZIP file');
        }
        if ($zip->numFiles > self::ZIP_MAX_FILES) {
            throw new \RuntimeException('Too many files in the ZIP');
        }
        $dir = sys_get_temp_dir() . '/pdocu-import-' . bin2hex(random_bytes(6));
        AtomicFile::ensureDir($dir);
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $n = str_replace('\\', '/', (string)$st['name']);
            if ($n === '' || str_contains($n, '..') || str_starts_with($n, '/') || preg_match('#^[a-z]:#i', $n) || str_contains($n, "\0")) {
                continue;
            }
            $total += (int)$st['size'];
            if ($total > self::ZIP_MAX_BYTES) {
                $zip->close();
                AtomicFile::removeTree($dir);
                throw new \RuntimeException('ZIP too large when unpacked');
            }
            if (str_ends_with($n, '/')) {
                AtomicFile::ensureDir($dir . '/' . $n);
                continue;
            }
            if (in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), PathGuard::BLOCKED_EXT, true)) {
                continue;
            }
            AtomicFile::ensureDir(dirname($dir . '/' . $n));
            $in = $zip->getStream($zip->getNameIndex($i));
            if ($in !== false) {
                $out = fopen($dir . '/' . $n, 'wb');
                stream_copy_to_stream($in, $out);
                fclose($out);
                fclose($in);
            }
        }
        $zip->close();
        return $dir;
    }
}
