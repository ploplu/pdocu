<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Acl;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\History\HistoryStore;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Lock\LockManager;
use Pdocu\Search\SearchIndex;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class AdminController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly string $rolesFile,
        private readonly PageRepository $repo,
        private readonly Acl $acl,
        private readonly View $view,
        private readonly SearchIndex $search,
        private readonly LockManager $locks,
        private readonly HistoryStore $history,
        private readonly Translator $t,
        private readonly array $config,
    ) {
        parent::__construct($basePath);
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->acl->isAdmin($this->user($req))) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
    }

    /** roles.xml applies to all sites → only global admins may change it. */
    private function guardGlobal(ServerRequestInterface $req): void
    {
        if (!$this->user($req)->isGlobalAdmin()) {
            $this->deny($req, $this->t->t('err_global_admin_only'));
        }
    }

    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $deleted = [];
        foreach ($this->history->allPaths() as $p) {
            if (!$this->repo->pageExists($p)) {
                $revs = $this->history->list($p);
                $deleted[] = ['path' => $p, 'title' => $revs[0]['descriptor']->title ?? $p, 'last' => $revs[0]['id'] ?? ''];
            }
        }
        $user = $this->user($req);
        return $this->view->render($req, $res, 'admin/index.twig', [
            'locks' => $this->locks->all(),
            'deleted' => $deleted,
            'server_user' => [
                'detected' => $user->raw,
                'normalized' => $user->name,
                'source' => $user->source,
                'role' => $user->role,
                'ldap_enabled' => !empty($this->config['ldap']['enabled']),
                'ldap_ext' => function_exists('ldap_connect'),
            ],
            'activity' => \Pdocu\Util\AuditLog::default()?->tail(40,
                ($s = $req->getAttribute('site')) instanceof \Pdocu\Site\Site ? $s->id : null) ?? [],
            'php_version' => PHP_VERSION,
            'server_software' => (string)($req->getServerParams()['SERVER_SOFTWARE'] ?? ''),
        ]);
    }

    public function roles(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guardGlobal($req);
        return $this->view->render($req, $res, 'admin/roles.twig', [
            'rc' => RoleConfig::load($this->rolesFile),
            'roles' => Role::ALL,
        ]);
    }

    public function saveRoles(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guardGlobal($req);
        $b = $this->body($req);
        $rc = new RoleConfig();
        $rc->default = Role::isValid($b['default'] ?? null) ? $b['default'] : Role::READER;
        $rc->anonymous = Role::isValid($b['anonymous'] ?? null) ? $b['anonymous'] : Role::PUBLIC;
        foreach ((array)($b['user_name'] ?? []) as $i => $name) {
            $name = mb_strtolower(trim((string)$name));
            $role = (string)(($b['user_role'] ?? [])[$i] ?? '');
            if ($name !== '' && Role::isValid($role)) {
                $rc->users[$name] = $role;
            }
        }
        foreach ((array)($b['group_name'] ?? []) as $i => $name) {
            $name = trim((string)$name);
            $role = (string)(($b['group_role'] ?? [])[$i] ?? '');
            if ($name !== '' && Role::isValid($role)) {
                $rc->groups[$name] = $role;
            }
        }
        // Never lock yourself out.
        $me = $this->user($req)->name;
        if ($me !== '' && ($rc->users[$me] ?? null) !== Role::ADMIN && !in_array(Role::ADMIN, $rc->users, true)) {
            $rc->users[$me] = Role::ADMIN;
            View::flash('info', $this->t->t('kept_admin'));
        }
        $rc->save($this->rolesFile);
        $this->audit($req, "roles.save");
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/roles');
    }

    public function reindex(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        @set_time_limit(600);
        $n = $this->search->rebuild($this->repo);
        $this->audit($req, "index.rebuild");
        View::flash('success', $this->t->t('reindexed', ['count' => $n]));
        return $this->redirect($res, '/admin');
    }

    public function unlock(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $path = $this->str($this->body($req), 'path');
        if (PathGuard::isValid($path)) {
            $this->locks->release($path, '', true);
            $this->audit($req, "lock.break", ["path" => $path]);
            View::flash('success', $this->t->t('lock_released'));
        }
        return $this->redirect($res, '/admin');
    }
}
