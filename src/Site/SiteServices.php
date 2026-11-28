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

    public function __construct(private readonly string $dataDir, private readonly array $config)
    {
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
        return $this->cache[$site->id][$key] ??= $make();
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
