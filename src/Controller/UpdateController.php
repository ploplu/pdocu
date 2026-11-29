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
 * Installing: on the server with "php bin/pdocu.php update" — or, with updater.web = true, with the
 * buttons on this page (shared hosting without shell; the web server account writes the program files).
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
            'install_dir' => $this->root, 'web' => ['enabled' => false, 'problems' => []],
            'source' => (string)($u['source'] ?? 'auto'),
        ];
        try {
            $up = $this->updater();
            $vars['web'] = $up->webStatus();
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

    /**
     * POST /admin/update/install — for installations without shell access (shared hosting).
     * Only with updater.web = true; the web server account must be allowed to write the program files.
     */
    public function install(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $up = $this->updater();
        if (!$this->webAllowed($up)) {
            return $this->redirect($res, '/admin/update');
        }
        $this->prepareLongRun();
        try {
            $r = $up->update();
            if ($r['up_to_date']) {
                View::flash('info', $this->t->t('update_already'));
            } else {
                $this->audit($req, 'update.install', ['from' => $r['version_from'] ?? null, 'to' => $r['latest']['version'] ?? null,
                    'sha' => $r['to'], 'source' => $r['source']]);
                View::flash('success', $this->t->t('update_done', ['version' => $r['latest']['version'] ?? substr($r['to'], 0, 7),
                    'n' => count($r['added']) + count($r['changed']) + count($r['deleted'])]));
                if ($r['kept'] !== []) {
                    View::flash('info', $this->t->t('update_kept', ['files' => implode(', ', $r['kept'])]));
                }
            }
        } catch (\RuntimeException $e) {
            View::flash('error', $this->t->t('update_failed', ['error' => $e->getMessage()]));
        }
        $this->resetOpcache();
        return $this->redirect($res, '/admin/update');
    }

    /** POST /admin/update/rollback */
    public function rollback(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $up = $this->updater();
        if (!$this->webAllowed($up)) {
            return $this->redirect($res, '/admin/update');
        }
        $this->prepareLongRun();
        try {
            $r = $up->rollback();
            $this->audit($req, 'update.rollback', ['sha' => $r['sha']]);
            View::flash($r['failed'] === [] ? 'success' : 'error', $r['failed'] === []
                ? $this->t->t('update_rolled_back')
                : $this->t->t('update_failed', ['error' => 'not restored: ' . implode(', ', $r['failed'])]));
        } catch (\RuntimeException $e) {
            View::flash('error', $this->t->t('update_failed', ['error' => $e->getMessage()]));
        }
        $this->resetOpcache();
        return $this->redirect($res, '/admin/update');
    }

    private function webAllowed(Updater $up): bool
    {
        $s = $up->webStatus();
        if (!$s['enabled']) {
            View::flash('error', $this->t->t('update_web_disabled'));
            return false;
        }
        if ($s['problems'] !== []) {
            View::flash('error', $this->t->t('update_failed', ['error' => implode('; ', $s['problems'])]));
            return false;
        }
        return true;
    }

    /** The update keeps running if the browser gives up waiting. */
    private function prepareLongRun(): void
    {
        ignore_user_abort(true);
        @set_time_limit(600);
    }

    /** Replaced PHP files must not run from the old OPcache entries. */
    private function resetOpcache(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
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
