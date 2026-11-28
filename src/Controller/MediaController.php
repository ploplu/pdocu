<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Content\InvalidPathException;
use Pdocu\Content\MediaStore;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\I18n\Translator;
use Pdocu\Render\WebLinkResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Stream;

final class MediaController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly PageRepository $repo,
        private readonly MediaStore $media,
        private readonly Acl $acl,
        private readonly WebLinkResolver $links,
        private readonly Translator $t,
    ) {
        parent::__construct($basePath);
    }

    /** POST /api/media  (multipart: file, page) → {url, name, markdown} */
    public function upload(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $b = $this->body($req);
        $user = $this->user($req);
        try {
            $page = PathGuard::normalize($this->str($b, 'page'));
        } catch (InvalidPathException) {
            return $this->json($res, ['error' => 'Invalid page'], 400);
        }
        $folder = $this->repo->folderExists($page) && PathGuard::basename($page) !== PageRepository::INDEX
            ? $page : PathGuard::parent($page);
        if (!$this->repo->folderExists($folder)) {
            return $this->json($res, ['error' => 'Folder not found'], 404);
        }
        $allowed = $this->repo->pageExists($page) ? $this->acl->canEdit($user, $page) : $this->acl->canEditFolder($user, $folder);
        if (!$allowed) {
            return $this->json($res, ['error' => $this->t->t('err_no_edit')], 403);
        }
        $file = $req->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof \Psr\Http\Message\UploadedFileInterface) {
            return $this->json($res, ['error' => 'No file'], 400);
        }
        if ($this->str($b, 'kind') === 'attachment') {
            if (!$this->media->attachmentsEnabled()) {
                return $this->json($res, ['error' => 'Attachments are disabled'], 403);
            }
            try {
                $a = $this->media->storeAttachment($folder, $file);
            } catch (\RuntimeException | InvalidPathException $e) {
                return $this->json($res, ['error' => $e->getMessage()], 422);
            }
            $this->audit($req, 'attachment.upload', ['folder' => $folder, 'file' => $a['file'], 'size' => $a['size']]);
            return $this->json($res, $a + [
                'url' => $this->links->mediaUrl($folder, $a['file']),
                'relative' => PageRepository::MEDIA_DIR . '/' . $a['file'],
            ]);
        }
        try {
            $name = $this->media->store($folder, $file);
        } catch (\RuntimeException $e) {
            return $this->json($res, ['error' => $e->getMessage()], 422);
        }
        $this->audit($req, 'media.upload', ['folder' => $folder, 'file' => $name]);
        return $this->json($res, [
            'name' => $name,
            'url' => $this->links->mediaUrl($folder, $name),
            'relative' => PageRepository::MEDIA_DIR . '/' . $name,
        ]);
    }

    /**
     * An attachment of a page with stricter read rights (page ACL) is only served to users who
     * may read at least one of the pages it is attached to. Files no page lists (e.g. linked
     * from the text only) follow the folder's rights, like images.
     */
    private function canReadAttachment(\Pdocu\Auth\User $user, string $folder, string $file): bool
    {
        $listed = false;
        foreach ($this->repo->children($folder) as $c) {
            if ($c['type'] !== 'page') {
                continue;
            }
            $page = $this->repo->load($c['path']);
            if ($page === null || !in_array($file, array_column($page->descriptor->attachments, 'file'), true)) {
                continue;
            }
            if ($this->acl->canRead($user, $c['path'])) {
                return true;
            }
            $listed = true;
        }
        // the folder's index page is not part of children()
        $index = $this->repo->load(PathGuard::join($folder, PageRepository::INDEX));
        if ($index !== null && in_array($file, array_column($index->descriptor->attachments, 'file'), true)) {
            if ($this->acl->canRead($user, PathGuard::join($folder, PageRepository::INDEX))) {
                return true;
            }
            $listed = true;
        }
        return !$listed;
    }

    /** GET /media/{path} — serves an image or attachment after checking read access. */
    public function serve(ServerRequestInterface $req, ResponseInterface $res, array $args): ResponseInterface
    {
        $resolved = $this->media->resolve(rawurldecode((string)($args['path'] ?? '')));
        if ($resolved === null) {
            $this->notFound($req);
        }
        [$folder, $file] = $resolved;
        $user = $this->user($req);
        if (!$this->acl->canReadFolder($user, $folder)) {
            $this->deny($req);
        }
        if (!\Pdocu\Content\PathGuard::isImageFile($file) && !$this->canReadAttachment($user, $folder, basename($file))) {
            $this->deny($req);
        }
        $mtime = (int)filemtime($file);
        $etag = '"' . md5($file . $mtime . filesize($file)) . '"';
        $res = $res->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'private, max-age=3600')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if ($req->getHeaderLine('If-None-Match') === $etag) {
            return $res->withStatus(304);
        }
        $mime = MediaStore::mimeFor($file);
        if ($mime === 'image/svg+xml') {
            $res = $res->withHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }
        if (!\Pdocu\Content\PathGuard::isImageFile($file)) {
            // attachments: PDFs open in the browser's viewer, everything else is downloaded
            $name = basename($file);
            $inline = $mime === 'application/pdf' && ($req->getQueryParams()['download'] ?? '') === '';
            $res = $res->withHeader('Content-Disposition', ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
            if (!$inline) {
                $res = $res->withHeader('Content-Security-Policy', "default-src 'none'; sandbox");
            }
        }
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            $this->notFound($req);
        }
        return $res->withHeader('Content-Type', $mime)
            ->withHeader('Content-Length', (string)filesize($file))
            ->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', $mtime) . ' GMT')
            ->withBody(new Stream($fh));
    }
}
