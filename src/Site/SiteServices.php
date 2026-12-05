<?php
declare(strict_types=1);

namespace Pdocu\Site;

use Pdocu\Auth\Acl;
use Pdocu\Auth\Role;
use Pdocu\Content\PageRepository;
use Pdocu\History\HistoryStore;
use Pdocu\Lock\LockManager;
use Pdocu\Search\SearchIndex;

/**
 * Builds the storage services of any site (not only the active one), e.g. for
 * searching across all sites. Instances are cached per site and request.
 */
final class SiteServices
{
    /** @var array<string,array<string,object>> */
    private array $cache = [];

    public function __construct(
        private readonly string $dataDir,
        private readonly array $config,
        private readonly ?\Pdocu\Util\Secrets $secrets = null,
    ) {
    }

    /** Git mirror of the site's content (Admin → Git sync). */
    public function git(Site $site): \Pdocu\Ops\GitSync
    {
        return $this->cached($site, \Pdocu\Ops\GitSync::class, fn() => new \Pdocu\Ops\GitSync($this->dir($site), $this->repo($site),
            $this->history($site), $this->index($site), $this->secrets, (string)($this->config['updater']['git'] ?? 'git')));
    }

    private function dir(Site $site): string
    {
        return $site->dataDir($this->dataDir);
    }

    /**
     * @template T of object
     * @param class-string<T> $key
     * @param callable():T $make
     * @return T
     */
    private function cached(Site $site, string $key, callable $make): object
    {
        // a frozen version shares the id of its site but has its own storage
        return $this->cache[$site->id . '|' . $site->version][$key] ??= $make();
    }

    public function repo(Site $site): PageRepository
    {
        return $this->cached($site, PageRepository::class, fn() => new PageRepository($this->dir($site) . '/content'));
    }

    public function history(Site $site): HistoryStore
    {
        return $this->cached($site, HistoryStore::class, fn() => new HistoryStore($this->dir($site) . '/history'));
    }

    public function locks(Site $site): LockManager
    {
        return $this->cached($site, LockManager::class,
            fn() => new LockManager($this->dir($site) . '/locks', (int)($this->config['lock_ttl'] ?? 900)));
    }

    public function index(Site $site): SearchIndex
    {
        return $this->cached($site, SearchIndex::class, fn() => new SearchIndex($this->dir($site) . '/index/search.json'));
    }

    public function review(Site $site): \Pdocu\Review\ReviewStore
    {
        return $this->cached($site, \Pdocu\Review\ReviewStore::class, fn() => new \Pdocu\Review\ReviewStore($this->dir($site) . '/review'));
    }

    /** Global switch (config git_sync.enabled, Admin → Sign-in & security). */
    public function gitEnabled(): bool
    {
        return (bool)($this->config['git_sync']['enabled'] ?? true);
    }

    /** Global switch (config api.enabled, Admin → Sign-in & security). */
    public function apiEnabled(): bool
    {
        return (bool)($this->config['api']['enabled'] ?? true);
    }

    public function writer(Site $site): \Pdocu\Content\PageWriter
    {
        return $this->cached($site, \Pdocu\Content\PageWriter::class, function () use ($site) {
            $git = $this->git($site)->settings();
            // Git sync "after saving": run once when the request is done
            $hook = $this->gitEnabled() && $git['enabled'] && $git['auto'] === 'save' ? static fn() => \Pdocu\Ops\GitSync::markDirty($site->id) : null;
            return new \Pdocu\Content\PageWriter($this->repo($site), $this->history($site), $this->index($site), $this->review($site), $hook);
        });
    }

    public function trash(Site $site): \Pdocu\Content\Trash
    {
        return $this->cached($site, \Pdocu\Content\Trash::class, fn() => new \Pdocu\Content\Trash($this->dir($site) . '/trash'));
    }

    public function redirects(Site $site): \Pdocu\Content\Redirects
    {
        return $this->cached($site, \Pdocu\Content\Redirects::class, fn() => new \Pdocu\Content\Redirects($this->dir($site) . '/redirects.json'));
    }

    public function mover(Site $site): \Pdocu\Content\PageMover
    {
        return $this->cached($site, \Pdocu\Content\PageMover::class, fn() => new \Pdocu\Content\PageMover(
            $this->repo($site), $this->writer($site), $this->history($site), $this->index($site),
            $this->redirects($site), $this->review($site)));
    }

    /** Page templates (site's own + built-in ones in the given language). */
    public function templates(Site $site, string $lang = 'en'): \Pdocu\Content\TextBlocks
    {
        $builtin = dirname(__DIR__, 2) . '/resources/page-templates/';
        $dir = is_dir($builtin . $lang) ? $builtin . $lang : $builtin . 'en';
        return $this->cached($site, 'templates:' . $lang, fn() => new \Pdocu\Content\TextBlocks($this->dir($site) . '/templates', $dir));
    }

    public function snippets(Site $site): \Pdocu\Content\TextBlocks
    {
        return $this->cached($site, 'snippets', fn() => new \Pdocu\Content\TextBlocks($this->dir($site) . '/snippets'));
    }

    public function contributions(Site $site): \Pdocu\Stats\ContributionLog
    {
        return $this->cached($site, \Pdocu\Stats\ContributionLog::class, fn() => new \Pdocu\Stats\ContributionLog($this->dir($site) . '/stats/contrib'));
    }

    public function stats(Site $site): \Pdocu\Stats\StatsLog
    {
        return $this->cached($site, \Pdocu\Stats\StatsLog::class, fn() => new \Pdocu\Stats\StatsLog($this->dir($site) . '/stats'));
    }

    public function apiTokens(Site $site): \Pdocu\Api\ApiTokenStore
    {
        return $this->cached($site, \Pdocu\Api\ApiTokenStore::class, fn() => new \Pdocu\Api\ApiTokenStore($this->dir($site) . '/api-tokens.json'));
    }

    /** Disk usage and history cleanup rules. */
    public function storage(Site $site): \Pdocu\Ops\Storage
    {
        return $this->cached($site, \Pdocu\Ops\Storage::class, fn() => new \Pdocu\Ops\Storage($this->dir($site)));
    }

    /** Frozen documentation versions of a site (always of the live site). */
    public function versions(Site $site): VersionStore
    {
        return $this->cached($site, VersionStore::class, fn() => new VersionStore($this->dir($site)));
    }

    /** The read-only site object of a frozen version, or null when it does not exist. */
    public function versionSite(Site $site, string $slug): ?Site
    {
        if ($site->isVersion() || !VersionStore::validSlug($slug)) {
            return null;
        }
        $v = $this->versions($site)->get($slug);
        return $v === null ? null : $site->asVersion($slug, $v['label']);
    }

    public function dataDir(Site $site): string
    {
        return $this->dir($site);
    }

    /** A site's read/edit roles raise the global defaults for its whole tree. */
    public function acl(Site $site): Acl
    {
        return $this->cached($site, Acl::class, fn() => new Acl(
            $this->repo($site),
            Role::max($this->config['default_read_role'] ?? Role::PUBLIC, $site->readRole),
            Role::max($this->config['default_edit_role'] ?? Role::EDITOR, $site->editRole),
        ));
    }
}
