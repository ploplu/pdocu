<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/**
 * Stores images and page attachments in "<folder>/_media/" and resolves them for serving.
 */
final class MediaStore
{
    private const MIME = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
    ];

    /** attachment types allowed when the configuration lists none */
    public const DEFAULT_ATTACHMENT_TYPES = [
        'pdf', 'txt', 'md', 'csv', 'log', 'json', 'xml', 'yaml', 'yml', 'rtf',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'vsd', 'vsdx', 'mpp', 'msg', 'eml', 'ics', 'vcf',
        'drawio', 'zip', '7z', 'gz', 'tgz', 'tar',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'tif', 'tiff', 'bmp',
        'mp3', 'wav', 'mp4', 'webm', 'mov',
        'dwg', 'dxf', 'step', 'stp',
    ];

    /** content types that are refused whatever the file name says */
    private const BLOCKED_MIME = [
        'application/x-dosexec', 'application/x-msdownload', 'application/x-executable', 'application/x-elf',
        'application/x-mach-binary', 'application/x-sharedlib', 'application/x-pie-executable',
        'text/html', 'application/xhtml+xml', 'text/x-php', 'application/x-php', 'image/svg+xml',
        'text/x-shellscript', 'application/javascript', 'text/javascript',
    ];

    /** @var list<string> */
    private readonly array $attachmentTypes;

    /** @param list<string>|null $attachmentTypes */
    public function __construct(
        private readonly PageRepository $repo,
        private readonly int $maxBytes,
        private readonly bool $allowSvg,
        private readonly int $attachmentMaxBytes = 20 * 1024 * 1024,
        ?array $attachmentTypes = null,
    ) {
        $types = array_map(static fn($t) => strtolower(ltrim(trim((string)$t), '.')), $attachmentTypes ?? self::DEFAULT_ATTACHMENT_TYPES);
        $this->attachmentTypes = array_values(array_diff(array_unique($types), PathGuard::BLOCKED_EXT, ['']));
    }

    public function svgAllowed(): bool
    {
        return $this->allowSvg;
    }

    public function attachmentsEnabled(): bool
    {
        return $this->attachmentTypes !== [];
    }

    /** @return list<string> */
    public function attachmentTypes(): array
    {
        return $this->attachmentTypes;
    }

    /** Effective size limit: the smaller of the setting and PHP's upload limits. */
    public function attachmentMaxBytes(): int
    {
        $limits = [$this->attachmentMaxBytes];
        foreach (['upload_max_filesize', 'post_max_size'] as $ini) {
            $v = self::iniBytes((string)ini_get($ini));
            if ($v > 0) {
                $limits[] = $v;
            }
        }
        return min($limits);
    }

    private static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || !preg_match('/^(\d+)\s*([kmg]?)/i', $v, $m)) {
            return 0;
        }
        return (int)$m[1] * match (strtolower($m[2])) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
    }

    /**
     * Stores any allowed file as attachment, keeping a readable name ("Network plan.pdf" →
     * "network-plan.pdf"). The same file uploaded again is reused; a different file with the
     * same name gets "-2", "-3" ….
     *
     * @return array{file:string,name:string,size:int}
     */
    public function storeAttachment(string $folder, UploadedFileInterface $file): array
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException(match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File too large',
                UPLOAD_ERR_PARTIAL => 'Upload interrupted',
                default => 'Upload failed (code ' . $file->getError() . ')',
            });
        }
        $max = $this->attachmentMaxBytes();
        if (($file->getSize() ?? 0) > $max) {
            throw new RuntimeException('File too large');
        }
        return $this->storeAttachmentData($folder, (string)$file->getClientFilename(), (string)$file->getStream(), $max);
    }

    /**
     * Stores attachment content under the rules of {@see storeAttachment()} (also used by imports).
     * $write = false only checks and picks the name (dry runs).
     *
     * @return array{file:string,name:string,size:int}
     */
    public function storeAttachmentData(string $folder, string $client, string $data, ?int $max = null, bool $write = true): array
    {
        $max ??= $this->attachmentMaxBytes;
        if (!mb_check_encoding($client, 'UTF-8')) {
            // browsers send UTF-8; other clients (curl on Windows, old tools) the ANSI code page
            $client = mb_convert_encoding($client, 'UTF-8', 'Windows-1252');
        }
        $client = trim(str_replace(["\0", '/', '\\'], ['', '-', '-'], $client));
        $client = (string)preg_replace('/[\x00-\x1f\x7f]/u', '', $client);
        $ext = strtolower(pathinfo($client, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $this->attachmentTypes, true)) {
            throw new RuntimeException('File type not allowed: .' . ($ext !== '' ? $ext : '?'));
        }
        if ($data === '' || strlen($data) > $max) {
            throw new RuntimeException('File empty or too large');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: '';
        if (in_array($mime, self::BLOCKED_MIME, true)) {
            throw new RuntimeException('File content not allowed: ' . $mime);
        }

        $base = PathGuard::slugify(pathinfo($client, PATHINFO_FILENAME));
        $base = substr($base !== '' && $base !== 'page' ? $base : 'file-' . date('Ymd-His'), 0, 80);
        $dir = $this->repo->mediaDir($folder);
        if ($write) {
            \Pdocu\Util\AtomicFile::ensureDir($dir);
        }
        $hash = hash('sha256', $data);
        $name = null;
        for ($i = 1; $i < 1000; $i++) {
            $name = ($i === 1 ? $base : $base . '-' . $i) . '.' . $ext;
            PathGuard::assertMediaFile($name);
            $target = $dir . '/' . $name;
            if (!is_file($target)) {
                if ($write) {
                    \Pdocu\Util\AtomicFile::write($target, $data);
                }
                break;
            }
            if (hash_file('sha256', $target) === $hash) {
                break;                         // the same file again
            }
        }
        if ($name === null) {
            throw new RuntimeException('Too many files with this name');
        }
        $display = mb_substr($client, 0, 200);
        return ['file' => $name, 'name' => $display !== '' ? $display : $name, 'size' => strlen($data)];
    }

    /** Absolute path of a file in a folder's _media/, or null. */
    public function fileIn(string $folder, string $file): ?string
    {
        try {
            PathGuard::assertMediaFile($file);
        } catch (InvalidPathException) {
            return null;
        }
        $abs = $this->repo->mediaDir($folder) . '/' . $file;
        return is_file($abs) ? $abs : null;
    }

    /** @return string file name inside _media (e.g. "screenshot-1a2b3c.png") */
    public function store(string $folder, UploadedFileInterface $file): string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Upload failed (code ' . $file->getError() . ')');
        }
        if (($file->getSize() ?? 0) > $this->maxBytes) {
            throw new RuntimeException('File too large');
        }
        return $this->storeImageData($folder, (string)$file->getClientFilename(), (string)$file->getStream());
    }

    /** Stores image bytes (upload, paste, import) under the rules of {@see store()}. */
    public function storeImageData(string $folder, string $client, string $data): string
    {
        if (strlen($data) > $this->maxBytes || $data === '') {
            throw new RuntimeException('File empty or too large');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: '';
        if ($mime === 'text/xml' || $mime === 'image/svg') {
            $mime = 'image/svg+xml';
        }
        $ext = self::MIME[$mime] ?? null;
        if ($ext === null || ($ext === 'svg' && !$this->allowSvg)) {
            throw new RuntimeException('Unsupported file type: ' . $mime);
        }
        if ($ext !== 'svg') {
            $info = @getimagesizefromstring($data);
            if ($info === false) {
                throw new RuntimeException('Not a valid image');
            }
            // Decompression-bomb guard (huge dimensions in a small file).
            if ($info[0] * $info[1] > 50_000_000) {
                throw new RuntimeException('Image dimensions too large');
            }
        } elseif (preg_match('/<script|on[a-z]+\s*=|javascript:|<foreignObject|<!ENTITY/i', $data)) {
            throw new RuntimeException('SVG contains active content');
        }

        $orig = pathinfo($client, PATHINFO_FILENAME);
        $base = PathGuard::slugify($orig !== '' ? $orig : 'image');
        if ($base === 'page' || $base === 'image' || $base === 'blob') {
            $base = 'image-' . date('Ymd-His');
        }
        $base = substr($base, 0, 60);
        $name = $base . '-' . substr(hash('sha256', $data), 0, 8) . '.' . $ext;
        PathGuard::assertMediaFile($name);

        $dir = $this->repo->mediaDir($folder);
        \Pdocu\Util\AtomicFile::ensureDir($dir);
        $target = $dir . '/' . $name;
        if (!is_file($target)) {
            \Pdocu\Util\AtomicFile::write($target, $data);
        }
        return $name;
    }

    /**
     * Resolves "guides/_media/x.png" to [folder, absolute file].
     * @return array{0:string,1:string}|null
     */
    public function resolve(string $mediaPath): ?array
    {
        $mediaPath = trim(str_replace('\\', '/', $mediaPath), '/');
        $parts = explode('/', $mediaPath);
        if (count($parts) < 2) {
            return null;
        }
        $file = array_pop($parts);
        if (array_pop($parts) !== PageRepository::MEDIA_DIR) {
            return null;
        }
        try {
            $folder = PathGuard::normalize(implode('/', $parts));
            PathGuard::assertMediaFile($file);
        } catch (InvalidPathException) {
            return null;
        }
        $abs = $this->repo->mediaDir($folder) . '/' . $file;
        return is_file($abs) ? [$folder, $abs] : null;
    }

    public static function mimeFor(string $file): string
    {
        return match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            // shown as text, never interpreted by the browser
            'txt', 'md', 'csv', 'log', 'json', 'xml', 'yaml', 'yml' => 'text/plain; charset=utf-8',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'doc' => 'application/msword',
            'xls' => 'application/vnd.ms-excel',
            'ppt' => 'application/vnd.ms-powerpoint',
            'odt' => 'application/vnd.oasis.opendocument.text',
            'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
            'odp' => 'application/vnd.oasis.opendocument.presentation',
            'zip' => 'application/zip',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'tif', 'tiff' => 'image/tiff',
            'bmp' => 'image/bmp',
            default => 'application/octet-stream',
        };
    }
}
