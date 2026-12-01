<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\Role;
use Pdocu\Export\PdfLayoutStore;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Pdocu\Theme\ThemeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET/POST /admin/site — settings of the current site for its administrators:
 * name, description, language, theme, PDF export and layout, history visibility.
 * GET/POST /admin/site/roles — who may read and edit, and the role mapping of this site.
 * Addresses and storage stay in Admin → Sites (superadmins).
 */
final class SiteSettingsController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly View $view,
        private readonly Translator $t,
        private readonly PdfLayoutStore $layouts,
        private readonly ThemeRegistry $themes,
        private readonly array $languages,
        private readonly ?\Pdocu\Auth\RoleResolver $roles = null,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->user($req)->hasRole(Role::ADMIN)) {
            $this->deny($req, $this->t->t('err_admin_only'));
        }
    }

    public function form(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        return $this->view->render($req, $res, 'admin/site.twig', [
            's' => $this->ctx->site(),
            'layouts' => $this->layouts->all(),
            'themes' => $this->themes->all(),
            'history_roles' => [Role::READER, Role::EDITOR, Role::ADMIN],
        ]);
    }

    public function save(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $site = $this->ctx->site();
        $title = mb_substr($this->str($b, 'title'), 0, 120);
        $site->title = $title !== '' ? $title : $site->id;
        $site->description = mb_substr($this->str($b, 'description'), 0, 1000);
        $lang = $this->str($b, 'lang');
        $site->lang = in_array($lang, $this->languages, true) ? $lang : '';
        $theme = $this->str($b, 'theme');
        $site->theme = $this->themes->get($theme) !== null ? $theme : '';
        $layout = $this->str($b, 'pdf_layout');
        $site->pdfLayout = $this->layouts->get($layout) !== null ? $layout : '';
        $site->pdfExport = $this->str($b, 'pdf_export') === '1';
        $site->review = $this->str($b, 'review') === '1';
        $site->stats = $this->str($b, 'stats') === '1';
        $history = $this->str($b, 'history');
        $site->historyRole = in_array($history, [Role::READER, Role::EDITOR, Role::ADMIN], true) ? $history : '';

        $registry = $this->ctx->registry();
        $registry->put($site);
        $registry->save();
        $this->audit($req, 'site.settings', ['id' => $site->id, 'pdf_export' => $site->pdfExport, 'review' => $site->review, 'stats' => $site->stats, 'history' => $site->historyRole ?: 'all']);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/site');
    }

    /** GET /admin/site/roles */
    public function roles(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $global = $this->roles?->config() ?? new \Pdocu\Auth\RoleConfig();
        return $this->view->render($req, $res, 'admin/site_roles.twig', [
            's' => $this->ctx->site(),
            'roles' => Role::ALL,
            'global' => $global,
        ]);
    }

    /** POST /admin/site/roles */
    public function saveRoles(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $site = clone $this->ctx->site();
        $rc = new \Pdocu\Auth\RoleConfig();
        $rc->default = Role::isValid($this->str($b, 'role_default')) ? $this->str($b, 'role_default') : '';
        $rc->anonymous = Role::isValid($this->str($b, 'role_anonymous')) ? $this->str($b, 'role_anonymous') : '';
        foreach ((array)($b['user_name'] ?? []) as $i => $name) {
            $name = mb_strtolower(trim((string)$name));
            $role = (string)(($b['user_role'] ?? [])[$i] ?? '');
            if ($name !== '' && mb_strlen($name) <= 100 && Role::isValid($role)) {
                $rc->users[$name] = $role;
            }
        }
        foreach ((array)($b['group_name'] ?? []) as $i => $name) {
            $name = trim((string)$name);
            $role = (string)(($b['group_role'] ?? [])[$i] ?? '');
            if ($name !== '' && mb_strlen($name) <= 500 && Role::isValid($role)) {
                $rc->groups[$name] = $role;
            }
        }
        $site->roles = $rc;
        $site->readRole = Role::isValid($this->str($b, 'read')) ? $this->str($b, 'read') : Role::PUBLIC;
        $site->editRole = Role::isValid($this->str($b, 'edit')) && $this->str($b, 'edit') !== Role::PUBLIC
            ? $this->str($b, 'edit') : Role::EDITOR;

        // Never lock yourself out of this site's administration.
        $me = $this->user($req);
        if ($this->roles !== null && !$me->isSuperadmin() && $this->roles->roleFor($me, $site) !== Role::ADMIN) {
            $site->roles->users[$me->name] = Role::ADMIN;
            View::flash('info', $this->t->t('kept_admin'));
        }

        $registry = $this->ctx->registry();
        $registry->put($site);
        $registry->save();
        $this->audit($req, 'site.roles', ['id' => $site->id, 'users' => count($rc->users), 'groups' => count($rc->groups),
            'read' => $site->readRole, 'edit' => $site->editRole]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/site/roles');
    }
}
