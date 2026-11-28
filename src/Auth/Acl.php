<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;

/**
 * Access rules. Folder (_folder.xml) and page (<acl>) settings can only
 * raise the minimum role — inherited from the root down.
 *
 *   view            : default_read (public) or higher
 *   create/edit/upload/restore : editor
 *   delete, roles, reindex, break locks : admin
 */
final class Acl
{
    /** @var array<string,array{0:string,1:string}> */
    private array $folderCache = [];

    public function __construct(
        private readonly PageRepository $repo,
        private readonly string $defaultRead = Role::PUBLIC,
        private readonly string $defaultEdit = Role::EDITOR,
    ) {
    }

    /** @return array{0:string,1:string} [minRead, minEdit] for a folder */
    public function folderRequirements(string $folder): array
    {
        if (isset($this->folderCache[$folder])) {
            return $this->folderCache[$folder];
        }
        if ($folder === '') {
            $read = $this->defaultRead;
            $edit = $this->defaultEdit;
        } else {
            [$read, $edit] = $this->folderRequirements(PathGuard::parent($folder));
        }
        if ($this->repo->folderExists($folder)) {
            $meta = $this->repo->folderMeta($folder);
            $read = Role::max($read, $meta->aclRead ?? Role::PUBLIC);
            $edit = Role::max($edit, $meta->aclEdit ?? Role::PUBLIC);
        }
        $edit = Role::max($edit, $read);
        return $this->folderCache[$folder] = [$read, $edit];
    }

    /** @return array{0:string,1:string} [minRead, minEdit] for a page */
    public function pageRequirements(string $path): array
    {
        [$read, $edit] = $this->folderRequirements(PathGuard::parent($path));
        if ($this->repo->pageExists($path)) {
            $d = $this->repo->descriptor($path);
            $read = Role::max($read, $d->aclRead ?? Role::PUBLIC);
            $edit = Role::max($edit, $d->aclEdit ?? Role::PUBLIC);
            if ($d->status === 'draft') {
                $read = Role::max($read, Role::EDITOR);
            }
        }
        return [$read, Role::max($edit, $read)];
    }

    public function canReadFolder(User $u, string $folder): bool
    {
        return $u->hasRole($this->folderRequirements($folder)[0]);
    }

    public function canEditFolder(User $u, string $folder): bool
    {
        return $u->hasRole($this->folderRequirements($folder)[1]);
    }

    public function canRead(User $u, string $path): bool
    {
        return $u->hasRole($this->pageRequirements($path)[0]);
    }

    public function canEdit(User $u, string $path): bool
    {
        return $u->hasRole($this->pageRequirements($path)[1]);
    }

    public function canDelete(User $u): bool
    {
        return $u->hasRole(Role::ADMIN);
    }

    public function isAdmin(User $u): bool
    {
        return $u->hasRole(Role::ADMIN);
    }
}
