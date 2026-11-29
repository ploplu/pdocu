<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Site\SiteContext;
use Pdocu\Update\Updater;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Admin → Update (global admins): installed version, newest version on GitHub, changes in between.
 * Installing is done on the server with "php bin/pdocu.php update" — the web server account usually
 * may not (and should not) write the program files.
 */
final class UpdateController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly View $view,
        private readonly Translator $t,
        private readonly string $root,
        private readonly array $config,
    ) {
        parent::__construct($ctx->basePath());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->user($req)->isGlobalAdmin()) {
            $this->deny($req, $this->t->t('err_global_admin_only'));
        }
    }

    private function updater(): Updater
    {
        return Updater::fromConfig($this->root, $this->config);
    }

    /** GET /admin/update */
    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $u = (array)($this->config['updater'] ?? []);
        $vars = [
            'repo' => (string)($u['repo'] ?? ''),
            'ref' => (string)($u['ref'] ?? 'main'),
            'token_set' => (string)($u['token'] ?? '') !== '' || (string)getenv('PDOCU_GITHUB_TOKEN') !== '',
            'config_error' => null, 'installed' => null, 'last_check' => null, 'backups' => [],
            'install_dir' => $this->root,
        ];
        try {
            $up = $this->updater();
            $vars['installed'] = $up->installed();
            $vars['backups'] = $up->backups();
            $check = $up->lastCheck();
            // a check made before the last installation is outdated
            if ($check !== null && ($check['installed']['sha'] ?? null) === $vars['installed']['sha']) {
                $vars['last_check'] = $check;
            }
        } catch (\RuntimeException $e) {
            $vars['config_error'] = $e->getMessage();
        }
        return $this->view->render($req, $res, 'admin/update.twig', $vars);
    }

    /** POST /admin/update/check */
    public function check(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        try {
            $this->updater()->check();
        } catch (\RuntimeException $e) {
            View::flash('error', $this->t->t('update_check_failed', ['error' => $e->getMessage()]));
        }
        return $this->redirect($res, '/admin/update');
    }
}
