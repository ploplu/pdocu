<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Content\PageRepository;
use Pdocu\Export\HtmlExporter;
use Pdocu\Export\PdfExporter;
use Pdocu\Export\PdfLayoutStore;
use Pdocu\Settings\Settings;
use Pdocu\Site\SiteContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ExportController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly PageRepository $repo,
        private readonly Acl $acl,
        private readonly HtmlExporter $html,
        private readonly PdfExporter $pdf,
        private readonly PdfLayoutStore $layouts,
        private readonly Settings $settings,
        private readonly SiteContext $sites,
    ) {
        parent::__construct($basePath);
    }

    private function siteUrl(ServerRequestInterface $req): string
    {
        $u = $req->getUri();
        $port = $u->getPort();
        return $u->getScheme() . '://' . $u->getHost() . ($port ? ':' . $port : '') . $this->basePath;
    }

    /**
     * GET /export/{format}/{path}[?layout=id]
     * format: html | pdf. Folders export as ZIP (html) or a combined PDF.
     */
    public function export(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $format = (string)($args['format'] ?? '');
        $path = $this->path($req, $args);
        $user = $this->user($req);
        $canRead = fn(string $p): bool => $this->repo->folderExists($p)
            ? $this->acl->canReadFolder($user, $p)
            : $this->acl->canRead($user, $p);

        $isFolder = $this->repo->folderExists($path);
        if (!$isFolder && !$this->repo->pageExists($path)) {
            $this->notFound($req);
        }
        if (!$canRead($path)) {
            $this->deny($req);
        }
        $name = PdfExporter::fileName($path);
        @set_time_limit(300);

        if ($format === 'pdf') {
            if (!$this->sites->site()->pdfExport) {
                $this->notFound($req, 'PDF export is turned off for this site');
            }
            $requested = $req->getQueryParams()['layout'] ?? null;
            $layout = $this->layouts->resolve(is_string($requested) ? $requested : null, $this->sites->site()->pdfLayout);
            $bytes = $this->pdf->export($path, $this->siteUrl($req), $canRead, $layout, [
                'app' => $this->settings->appName(),
                'site' => $this->sites->site()->title(),
            ]);
            $res->getBody()->write($bytes);
            return $res->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', self::disposition($name . '.pdf'));
        }
        if ($format !== 'html') {
            $this->notFound($req);
        }
        if ($isFolder) {
            $zip = $this->html->folderZip($path, $this->siteUrl($req), $canRead);
            $data = (string)file_get_contents($zip);
            @unlink($zip);
            $res->getBody()->write($data);
            return $res->withHeader('Content-Type', 'application/zip')
                ->withHeader('Content-Disposition', self::disposition($name . '.zip'));
        }
        $page = $this->repo->load($path);
        $res->getBody()->write($this->html->page($page, $this->siteUrl($req)));
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Disposition', self::disposition($name . '.html'));
    }

    public static function disposition(string $file): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $file) ?? 'export';
        return 'attachment; filename="' . $safe . '"';
    }
}
