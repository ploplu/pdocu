<?php
declare(strict_types=1);

namespace Pdocu\Content;

use Pdocu\Auth\Acl;
use Pdocu\Auth\User;

/** Builds the navigation tree, filtered by what the user may read. */
final class TreeBuilder
{
    public function __construct(private readonly PageRepository $repo, private readonly Acl $acl)
    {
    }

    /**
     * @return list<array{type:string,path:string,title:string,status:string,children:array,open:bool,active:bool}>
     */
    public function build(User $user, string $activePath = '', string $folder = '', int $depth = 0): array
    {
        if ($depth > 20) {
            return [];
        }
        $out = [];
        foreach ($this->repo->children($folder) as $c) {
            $active = $activePath === $c['path'];
            $open = $active || str_starts_with($activePath, $c['path'] . '/');
            if ($c['type'] === 'folder') {
                if (!$this->acl->canReadFolder($user, $c['path'])) {
                    continue;
                }
                $c['children'] = $this->build($user, $activePath, $c['path'], $depth + 1);
                // its contents can be reordered by drag and drop
                $c['sortable'] = $user->hasRole('editor') && $this->acl->canEditFolder($user, $c['path']);
            } else {
                if (!$this->acl->canRead($user, $c['path'])
                    || (PageRepository::isSideTranslation($c, $folder) && $c['path'] !== $activePath && $this->repo->pageExists($c['tof']))) {
                    continue;
                }
                $c['children'] = [];
                $c['sortable'] = false;
            }
            $c['open'] = $open;
            $c['active'] = $active;
            $out[] = $c;
        }
        return $out;
    }
}
