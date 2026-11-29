<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Setup\Setup;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET  /setup        step 1: requirements + one-time code, step 2: the settings form
 * POST /setup/code   checks the code from data/setup-code.txt
 * POST /setup        writes the installation and signs the new admin in
 */
final class SetupController extends BaseController
{
    public function __construct(
        string $basePath,
        private readonly Setup $setup,
        private readonly View $view,
        private readonly Translator $t,
        private readonly array $config,
    ) {
        parent::__construct($basePath);
    }

    public function form(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->setup->needed()) {
            return $this->redirect($res, '/');
        }
        return $this->render($req, $res, []);
    }

    public function code(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->setup->needed()) {
            return $this->redirect($res, '/');
        }
        if ($this->setup->checkCode($this->str($this->body($req), 'code'))) {
            session_regenerate_id(true);
            $_SESSION['pdocu_setup_ok'] = true;
            return $this->redirect($res, '/setup');
        }
        return $this->render($req, $res, [], $this->t->t('setup_code_wrong'), 403);
    }

    public function install(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        if (!$this->setup->needed()) {
            return $this->redirect($res, '/');
        }
        if (empty($_SESSION['pdocu_setup_ok'])) {
            return $this->redirect($res, '/setup');
        }
        $in = $this->body($req);
        try {
            $r = $this->setup->install($in);
        } catch (\RuntimeException $e) {
            return $this->render($req, $res, $in, $this->t->t('setup_failed', ['error' => $e->getMessage()]), 500);
        }
        if ($r['errors'] !== []) {
            return $this->render($req, $res, $in, null, 422, $r['errors']);
        }
        // sign the new admin in
        unset($_SESSION['pdocu_setup_ok']);
        session_regenerate_id(true);
        $_SESSION['pdocu_local'] = $r['user']->username;
        $_SESSION['pdocu_local_ver'] = $r['user']->sessionVersion();
        $_SESSION['pdocu_start'] = time();
        View::flash('success', $this->t->t('setup_done'));
        return $this->redirect($res, '/');
    }

    private function render(ServerRequestInterface $req, ResponseInterface $res, array $values, ?string $error = null,
                            int $status = 200, array $errors = []): ResponseInterface
    {
        $unlocked = !empty($_SESSION['pdocu_setup_ok']);
        if (!$unlocked) {
            $this->setup->code();                 // make sure data/setup-code.txt exists
        }
        $data = rtrim((string)$this->config['data_dir'], '/\\');
        return $this->view->render($req, $res, 'setup.twig', [
            'unlocked' => $unlocked,
            'checks' => $this->setup->requirements(),
            'checks_ok' => $this->setup->requirementsMet(),
            'code_file' => $data . '/setup-code.txt',
            'error' => $error,
            'errors' => $errors,
            'v' => $values + $this->setup->prefill() + ['read' => 'reader', 'lang' => (string)($this->config['default_lang'] ?? 'en'),
                    'web_updates' => $this->setup->programWritable() ? '1' : ''],
            'min_pw' => (int)($this->config['local_users']['min_password_length'] ?? 10),
            'languages' => (array)($this->config['languages'] ?? ['en']),
            'program_writable' => $this->setup->programWritable(),
        ], $status);
    }
}
