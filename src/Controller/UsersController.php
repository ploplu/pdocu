<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Auth\LocalUser;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Admin → Users: manage local accounts (superadmins only). */
final class UsersController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly LocalUserStore $store,
        private readonly View $view,
        private readonly Translator $t,
        private readonly array $config,
        private readonly \Pdocu\Auth\UserPreferences $prefs,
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
        return $this->view->render($req, $res, 'admin/users.twig', [
            'accounts' => $this->store->all(),
            'enabled' => (bool)($this->config['local_users']['enabled'] ?? true),
            'no_site' => true,
        ]);
    }

    public function form(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        return $this->renderForm($req, $res);
    }

    private function renderForm(ServerRequestInterface $req, ResponseInterface $res, ?LocalUser $draft = null, array $errors = [], int $status = 200): ResponseInterface
    {
        $this->guard($req);
        $name = (string)($req->getQueryParams()['u'] ?? '');
        $account = $draft ?? ($name !== '' ? $this->store->get($name) : null);
        if ($name !== '' && $account === null) {
            $this->notFound($req);
        }
        $isNew = $draft !== null ? $this->store->get($draft->username) === null : $account === null;
        return $this->view->render($req, $res, 'admin/user_edit.twig', [
            'a' => $account ?? new LocalUser(''),
            'is_new' => $isNew,
            'errors' => $errors,
            'min_length' => (int)($this->config['local_users']['min_password_length'] ?? 10),
            'is_self' => $account !== null && $account->username === $this->user($req)->name && $this->user($req)->isLocal(),
            'no_site' => true,
        ], $status);
    }

    public function save(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $me = $this->user($req);
        $isNew = $this->str($b, 'is_new') === '1';
        $name = LocalUserStore::normalizeName($this->str($b, 'username'));
        $existing = $this->store->get($name);

        $errors = [];
        if (!LocalUserStore::validName($name)) {
            $errors[] = 'err_username';
        } elseif ($isNew && $existing !== null) {
            $errors[] = 'err_user_exists';
        } elseif (!$isNew && $existing === null) {
            $this->notFound($req);
        }
        // Names that are already mapped for directory users would inherit those mappings.
        $rc = RoleConfig::load((string)$this->config['roles_file']);
        if ($isNew && (isset($rc->users[$name]) || in_array($name, $rc->superUsers, true))) {
            $errors[] = 'err_user_mapped';
        }

        $a = $existing ?? new LocalUser(LocalUserStore::validName($name) ? $name : 'invalid');
        $a->displayName = mb_substr($this->str($b, 'display_name'), 0, 120);
        $email = $this->str($b, 'email');
        $a->email = $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) ? mb_substr($email, 0, 200) : $a->email;
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'err_email';
        }
        $role = $this->str($b, 'role');
        $isSelf = $me->isLocal() && $me->name === $a->username;
        // an admin cannot lock themselves out by demoting / disabling their own account
        if (!$isSelf) {
            // superadmin, or "" = roles per site; an older reader / editor role stays unless changed
            $a->role = $role === Role::SUPERADMIN ? Role::SUPERADMIN
                : ($role === 'legacy' && Role::isValid($a->role) ? $a->role : '');
            $a->active = $this->str($b, 'active') === '1';
        }
        $a->mustChange = $this->str($b, 'must_change') === '1';

        $mode = $this->str($b, 'password_mode');      // keep | set | generate
        $generated = null;
        if ($isNew && $mode === 'keep') {
            $mode = 'generate';
        }
        if ($mode === 'set') {
            $pw = is_string($b['password'] ?? null) ? $b['password'] : '';
            $errors = array_merge($errors, $this->store->checkPolicy($pw, $a->username));
            if ($errors === []) {
                $this->store->setPassword($a, $pw);
            }
        } elseif ($mode === 'generate') {
            $generated = LocalUserStore::generatePassword();
            $this->store->setPassword($a, $generated);
            $a->mustChange = true;
        }

        if ($errors !== []) {
            return $this->renderForm($req, $res, $a, array_values(array_unique($errors)), 422);
        }
        if ($isNew) {
            $a->created = self::now();
        }
        $this->store->save($a);
        $this->audit($req, $isNew ? 'user.create' : 'user.update',
            ['account' => $a->username, 'role' => $a->role, 'active' => $a->active ? 1 : 0, 'password' => $mode]);

        if ($generated !== null) {
            // shown exactly once; never stored in plain text
            View::flash('warning', $this->t->t('pw_generated', ['user' => $a->username, 'password' => $generated]));
        } else {
            View::flash('success', $this->t->t('saved'));
        }
        return $this->redirect($res, '/admin/users');
    }

    public function delete(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $name = LocalUserStore::normalizeName($this->str($this->body($req), 'username'));
        $me = $this->user($req);
        if ($me->isLocal() && $me->name === $name) {
            View::flash('error', $this->t->t('err_delete_self'));
        } elseif ($this->store->get($name) !== null) {
            $this->store->delete($name);
            $this->prefs->forgetLocal($name);
            $this->audit($req, 'user.delete', ['account' => $name]);
            View::flash('success', $this->t->t('deleted'));
        }
        return $this->redirect($res, '/admin/users');
    }
}
