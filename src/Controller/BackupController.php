<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Ops\Backup;
use Pdocu\Site\SiteContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/** General → Backups (superadmins): create, download, upload, restore, schedule. */
final class BackupController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly View $view,
        private readonly Translator $t,
        private readonly Backup $backup,
    ) {
        parent::__construct($ctx->basePath());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->user($req)->isSuperadmin()) {
            $this->deny($req, $this->t->t('err_superadmin_only'));
        }
    }

    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        return $this->view->render($req, $res, 'admin/backups.twig', [
            'backups' => $this->backup->all(),
            'schedule' => $this->backup->schedule(),
            'dir' => $this->backup->dir(),
            'zip_ok' => class_exists(\ZipArchive::class),
            'no_site' => true,
        ]);
    }

    public function action(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $file = $this->str($b, 'file');
        try {
            switch ($this->str($b, 'action')) {
                case 'create':
                    $r = $this->backup->create();
                    $this->audit($req, 'backup.create', ['file' => $r['file'], 'size' => $r['size']]);
                    View::flash('success', $this->t->t('backup_created', ['file' => $r['file']]));
                    break;
                case 'delete':
                    $this->backup->delete($file);
                    $this->audit($req, 'backup.delete', ['file' => $file]);
                    View::flash('success', $this->t->t('deleted'));
                    break;
                case 'restore':
                    $safety = $this->backup->restore($file);
                    $this->audit($req, 'backup.restore', ['file' => $file, 'safety' => $safety]);
                    View::flash('success', $this->t->t('backup_restored', ['file' => $file, 'safety' => $safety]));
                    break;
                case 'schedule':
                    $this->backup->saveSchedule($this->str($b, 'interval'), (int)$this->str($b, 'keep', '7'));
                    $this->audit($req, 'backup.schedule', ['interval' => $this->str($b, 'interval')]);
                    View::flash('success', $this->t->t('saved'));
                    break;
                case 'upload':
                    $up = $req->getUploadedFiles()['backup'] ?? null;
                    if (!$up instanceof UploadedFileInterface || $up->getError() !== UPLOAD_ERR_OK) {
                        throw new \RuntimeException($this->t->t('upload_failed'));
                    }
                    $tmp = tempnam(sys_get_temp_dir(), 'pdb');
                    $up->moveTo($tmp);
                    $name = $this->backup->import($tmp);
                    $this->audit($req, 'backup.upload', ['file' => $name]);
                    View::flash('success', $this->t->t('backup_uploaded', ['file' => $name]));
                    break;
            }
        } catch (\Throwable $e) {
            View::flash('error', $this->t->t('backup_failed') . ': ' . ($e->getMessage() === 'not_a_backup' ? $this->t->t('err_not_a_backup') : $e->getMessage()));
        }
        return $this->redirect($res, '/admin/backups');
    }

    public function download(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $name = (string)($req->getQueryParams()['file'] ?? '');
        $path = $this->backup->path($name);
        if ($path === null) {
            $this->notFound($req);
        }
        $this->audit($req, 'backup.download', ['file' => $name]);
        $fh = fopen($path, 'rb');
        return $res->withBody(new \Slim\Psr7\Stream($fh))
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Length', (string)filesize($path))
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"');
    }
}
