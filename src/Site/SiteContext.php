<?php
declare(strict_types=1);

namespace Pdocu\Site;

/**
 * Request-scoped: which site is active and how URLs for it are built.
 *
 *  - resolved by host  → links use the plain base path        ("/p/guide")
 *  - resolved by /s/id → links keep the prefix                 ("/s/erp/p/guide")
 */
final class SiteContext
{
    private ?Site $site = null;
    private string $prefix = '';
    private string $originalUri = '/';
    private string $scheme = 'http';
    private string $port = '';
    private string $resolvedBy = '';
    /** the live site while a frozen version of it is shown */
    private ?Site $versionOf = null;
    private string $livePrefix = '';
    /** request path inside the site (without base path, site and version prefix) */
    private string $innerPath = '/';

    public function __construct(
        private readonly SiteRegistry $registry,
        private readonly string $basePath,
    ) {
    }

    /** @param string $by prefix | host | default */
    public function set(Site $site, string $prefix = '', string $by = 'default'): void
    {
        $this->site = $site;
        $this->prefix = $prefix;
        $this->resolvedBy = $by;
    }

    /** Shows the frozen version $version (of the active site) below "<prefix>/v/<slug>". */
    public function enterVersion(Site $version): void
    {
        $this->versionOf = $this->site;
        $this->livePrefix = $this->prefix;
        $this->site = $version;
        $this->prefix .= '/v/' . $version->version;
    }

    /** The live site of the frozen version being shown (null = the live content is shown). */
    public function versionOf(): ?Site
    {
        return $this->versionOf;
    }

    /** The live site: the active site, or the site of the version being shown. */
    public function liveSite(): Site
    {
        return $this->versionOf ?? $this->site();
    }

    /** Base for links into the live content of the active site. */
    public function liveBase(): string
    {
        return $this->basePath . ($this->versionOf !== null ? $this->livePrefix : $this->prefix);
    }

    public function setInnerPath(string $path): void
    {
        $this->innerPath = $path === '' ? '/' : $path;
    }

    public function innerPath(): string
    {
        return $this->innerPath;
    }

    /**
     * The site was opened through its own host name (e.g. erp.docs.example.com):
     * other sites are hidden and cannot be reached from this host.
     */
    public function isHostBound(): bool
    {
        return $this->resolvedBy === 'host';
    }

    public function setRequestInfo(string $originalUri, string $scheme, ?int $port): void
    {
        $this->originalUri = $originalUri;
        $this->scheme = $scheme;
        $this->port = $port !== null && !in_array($port, [80, 443], true) ? ':' . $port : '';
    }

    public function isResolved(): bool
    {
        return $this->site !== null;
    }

    /** Active site; falls back to the default/first site (e.g. while rendering an error). */
    public function site(): Site
    {
        return $this->site ?? $this->registry->first();
    }

    public function registry(): SiteRegistry
    {
        return $this->registry;
    }

    /** Base path of the web application (no site prefix) — for assets, /login/, /start. */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /** Base for links inside the active site. */
    public function linkBase(): string
    {
        return $this->basePath . $this->prefix;
    }

    public function originalUri(): string
    {
        return $this->originalUri;
    }

    /** Entry URL of any site: its own host if it has one, otherwise the /s/<id> prefix. */
    public function urlFor(Site $site, string $currentHost = ''): string
    {
        $host = $this->registry->hostFor($site);
        if ($host !== null && $host !== strtolower($currentHost)) {
            return $this->scheme . '://' . $host . $this->port . $this->basePath . '/';
        }
        if ($host !== null) {
            return $this->basePath . '/';
        }
        // The default site is what "/" shows on any host that is not mapped to a site.
        if ($this->registry->default()?->id === $site->id && $this->registry->byHost($currentHost) === null) {
            return $this->basePath . '/';
        }
        return $this->basePath . '/s/' . $site->id . '/';
    }
}
