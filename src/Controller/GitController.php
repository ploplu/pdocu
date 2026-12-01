<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Ops\GitSync;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteServices;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** This site → Git sync (superadmins: it runs git on the server with the configured remote). */
final class GitController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly SiteServices $svc,
        private readonly View $view,
        private readonly Translator $t,
        private readonly string $gitBinary,
    ) {
        parent::__construct($ctx->linkBase());
    }

    private function guard(ServerRequestInterface $req): GitSync
    {
        if (!$this->user($req)->isSuperadmin()) {
            $this->deny($req, $this->t->t('err_superadmin_only'));
        }
        if (!$this->svc->gitEnabled()) {
            $this->notFound($req, $this->t->t('feature_disabled'));
        }
        return $this->svc->git($this->ctx->site());
    }

    public function index(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $git = $this->guard($req);
        return $this->view->render($req, $res, 'admin/git.twig', [
            'g' => $git->settings(),
            'available' => GitSync::available($this->gitBinary),
            'log' => $git->log(),
        ]);
    }

    public function action(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $git = $this->guard($req);
        $b = $this->body($req);
        if ($this->str($b, 'action') === 'sync') {
            $r = $git->run('manual');
            $this->audit($req, 'git.sync', ['ok' => $r['ok'], 'pulled' => $r['pulled'], 'commit' => $r['commit']]);
            View::flash($r['ok'] ? 'success' : 'error', $r['ok'] ? $this->t->t('git_synced', ['commit' => $r['commit'] ?: '—', 'pulled' => $r['pulled']])
                : $this->t->t('git_failed') . ': ' . $r['message']);
            return $this->redirect($res, '/admin/git');
        }
        $remote = $this->str($b, 'remote');
        $enabled = $this->str($b, 'enabled') === '1';
        if ($remote !== '' && !GitSync::validRemote($remote)) {
            View::flash('error', $this->t->t('git_err_remote'));
            return $this->redirect($res, '/admin/git');
        }
        if ($enabled && $remote === '') {
            View::flash('error', $this->t->t('git_err_remote'));
            return $this->redirect($res, '/admin/git');
        }
        $git->saveSettings([
            'enabled' => $enabled,
            'remote' => $remote,
            'branch' => $this->str($b, 'branch'),
            'mode' => $this->str($b, 'mode'),
            'auto' => $this->str($b, 'auto'),
            'author' => $this->str($b, 'author'),
            'token' => is_string($b['token'] ?? null) ? trim($b['token']) : '',
            'token_clear' => $this->str($b, 'token_clear') === '1',
        ]);
        $this->audit($req, 'git.settings', ['enabled' => $enabled, 'remote' => preg_replace('#//[^/@]+@#', '//***@', $remote)]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/git');
    }
}
