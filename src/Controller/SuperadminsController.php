<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleMigration;
use Pdocu\Auth\RoleResolver;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Admin → Superadmins (superadmins only): who manages the whole installation (roles.xml),
 * the fallback roles for sites without their own, and moving older installation-wide
 * mappings into the sites. Everything else is mapped per site (Admin → Roles & access).
 */
final class SuperadminsController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly View $view,
        private readonly Translator $t,
        private readonly RoleResolver $roles,
        private readonly LocalUserStore $local,
        private readonly string $rolesFile,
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
        $rc = RoleConfig::load($this->rolesFile);
        $localSupers = [];
        foreach ($this->local->all() as $a) {
            if ($a->role === Role::SUPERADMIN) {
                $localSupers[] = $a;
            }
        }
        return $this->view->render($req, $res, 'admin/superadmins.twig', [
            'rc' => $rc,
            'roles' => Role::ALL,
            'local_supers' => $localSupers,
            'legacy' => RoleMigration::pending($rc, $this->local),
            'legacy_local' => array_values(array_filter($this->local->all(), fn($a) => Role::isValid($a->role))),
            'no_site' => true,
        ]);
    }

    public function save(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $old = RoleConfig::load($this->rolesFile);
        $rc = new RoleConfig();
        $rc->default = Role::isValid($b['default'] ?? null) && $b['default'] !== Role::ADMIN ? $b['default'] : Role::READER;
        $rc->anonymous = Role::isValid($b['anonymous'] ?? null) && $b['anonymous'] !== Role::ADMIN ? $b['anonymous'] : Role::PUBLIC;
        $rc->users = $old->users;                   // older mappings stay until they are moved
        $rc->groups = $old->groups;
        foreach ((array)($b['super_user'] ?? []) as $name) {
            $name = mb_strtolower(trim((string)$name));
            if ($name !== '' && mb_strlen($name) <= 100) {
                $rc->superUsers[] = $name;
                unset($rc->users[$name]);
            }
        }
        foreach ((array)($b['super_group'] ?? []) as $name) {
            $name = trim((string)$name);
            if ($name !== '' && mb_strlen($name) <= 500) {
                $rc->superGroups[] = $name;
                unset($rc->groups[$name]);
            }
        }
        $rc->superUsers = array_values(array_unique($rc->superUsers));
        $rc->superGroups = array_values(array_unique($rc->superGroups));

        // Never lock yourself out: a directory superadmin stays one.
        $me = $this->user($req);
        if (!$me->isLocal() && !$this->roles->withConfig($rc)->isSuperadmin($me)) {
            $rc->superUsers[] = $me->name;
            View::flash('info', $this->t->t('kept_superadmin'));
        }
        $rc->save($this->rolesFile);
        $this->audit($req, 'roles.superadmins', ['users' => implode(',', $rc->superUsers), 'groups' => count($rc->superGroups)]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/superadmins');
    }

    /** POST /admin/superadmins/migrate — older installation-wide mappings → every site's role mapping */
    public function migrate(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $r = RoleMigration::moveToSites($this->rolesFile, $this->ctx->registry(), $this->local);
        $this->audit($req, 'roles.migrate', $r);
        View::flash('success', $this->t->t('roles_migrated', ['count' => $r['users'] + $r['groups'] + $r['local'], 'sites' => $r['sites']]));
        return $this->redirect($res, '/admin/superadmins');
    }
}
