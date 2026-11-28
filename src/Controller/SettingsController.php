<?php
declare(strict_types=1);

namespace Pdocu\Controller;

use Pdocu\Export\PdfExporter;
use Pdocu\Export\PdfLayout;
use Pdocu\Export\PdfLayoutStore;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Settings\Settings;
use Pdocu\Site\SiteContext;
use Pdocu\Util\AuditLog;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/** Global settings and PDF layouts (global admins only). */
final class SettingsController extends BaseController
{
    public function __construct(
        private readonly SiteContext $ctx,
        private readonly Settings $settings,
        private readonly PdfLayoutStore $layouts,
        private readonly PdfExporter $pdf,
        private readonly View $view,
        private readonly Translator $t,
        private readonly AuditLog $audit,
        private readonly \Pdocu\Theme\ThemeRegistry $themes,
    ) {
        parent::__construct($ctx->basePath());
    }

    private function guard(ServerRequestInterface $req): void
    {
        if (!$this->user($req)->isGlobalAdmin()) {
            $this->deny($req, $this->t->t('err_global_admin_only'));
        }
    }

    public function settings(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        return $this->view->render($req, $res, 'admin/settings.twig', [
            'values' => $this->settings->all(),
            'themes' => $this->themes->all(),
            'no_site' => true,
        ]);
    }

    public function saveSettings(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $values = [];
        foreach (array_keys(Settings::KEYS) as $k) {
            $values[$k] = $k === 'custom_css' && is_string($b[$k] ?? null) ? $b[$k] : $this->str($b, $k);
        }
        if ($this->str($b, 'accent_custom') !== '1') {
            $values['accent_color'] = '';      // use the theme's accent colour
        }
        $values['user_themes'] = $this->str($b, 'user_themes') === '1' ? '' : 'off';
        if ($this->themes->get($values['theme']) === null) {
            $values['theme'] = '';
        }
        $this->settings->save($values);
        $this->audit->write('settings.save', $this->user($req)->name, '', ['app_name' => $this->settings->appName()]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/settings');
    }

    public function layouts(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        return $this->view->render($req, $res, 'admin/pdf_layouts.twig', [
            'layouts' => $this->layouts->all(),
            'default_id' => $this->layouts->defaultId(),
            'no_site' => true,
        ]);
    }

    public function editLayout(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $id = (string)($req->getQueryParams()['id'] ?? '');
        $copy = (string)($req->getQueryParams()['copy'] ?? '');
        $layout = $id !== '' ? $this->layouts->get($id) : null;
        if ($id !== '' && $layout === null) {
            $this->notFound($req);
        }
        $isNew = $layout === null;
        if ($isNew) {
            $source = $this->layouts->get($copy) ?? PdfLayout::standard();
            $layout = clone $source;
            $layout->logo = '';
        }
        return $this->view->render($req, $res, 'admin/pdf_layout_edit.twig', [
            'l' => $layout,
            'is_new' => $isNew,
            'is_default' => !$isNew && $this->layouts->defaultId() === $layout->id,
            'papers' => PdfLayout::PAPERS,
            'placeholders' => PdfLayout::PLACEHOLDERS,
            'no_site' => true,
        ]);
    }

    public function saveLayout(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $b = $this->body($req);
        $isNew = $this->str($b, 'is_new') === '1';
        $id = strtolower($this->str($b, 'id'));
        if (!PdfLayoutStore::validId($id)) {
            View::flash('error', $this->t->t('err_site_id'));
            return $this->redirect($res, '/admin/pdf/edit');
        }
        $existing = $this->layouts->get($id);
        if ($isNew && $existing !== null) {
            View::flash('error', $this->t->t('err_exists', ['path' => $id]));
            return $this->redirect($res, '/admin/pdf/edit');
        }
        $l = new PdfLayout($id);
        $l->logo = $existing?->logo ?? '';
        $l->title = mb_substr($this->str($b, 'title'), 0, 100);
        $paper = $this->str($b, 'paper');
        $l->paper = in_array($paper, PdfLayout::PAPERS, true) ? $paper : 'A4';
        $l->orientation = $this->str($b, 'orientation') === 'landscape' ? 'landscape' : 'portrait';
        $l->marginTop = PdfLayoutStore::clampMargin((int)$this->str($b, 'margin_top', '28'));
        $l->marginRight = PdfLayoutStore::clampMargin((int)$this->str($b, 'margin_right', '18'));
        $l->marginBottom = PdfLayoutStore::clampMargin((int)$this->str($b, 'margin_bottom', '22'));
        $l->marginLeft = PdfLayoutStore::clampMargin((int)$this->str($b, 'margin_left', '18'));
        $l->cover = $this->str($b, 'cover') === '1';
        $l->toc = $this->str($b, 'toc') === '1';
        // header / footer / css keep their line breaks; limited in size
        foreach (['header', 'footer', 'css'] as $part) {
            $v = $b[$part] ?? '';
            $l->$part = is_string($v) ? mb_substr(str_replace("\r\n", "\n", self::utf8($v)), 0, 20000) : '';
        }
        if ($this->str($b, 'remove_logo') === '1' && $l->logo !== '') {
            @unlink($this->layouts->assetDir() . '/' . $l->logo);
            $l->logo = '';
        }
        $logo = $req->getUploadedFiles()['logo'] ?? null;
        if ($logo instanceof UploadedFileInterface && $logo->getError() !== UPLOAD_ERR_NO_FILE) {
            try {
                $this->layouts->storeLogo($l, $logo);
            } catch (\RuntimeException $e) {
                View::flash('error', $e->getMessage());
            }
        }
        $this->layouts->put($l, $this->str($b, 'is_default') === '1');
        $this->layouts->save();
        $this->audit->write('pdf_layout.save', $this->user($req)->name, '', ['layout' => $id]);
        View::flash('success', $this->t->t('saved'));
        return $this->redirect($res, '/admin/pdf/edit?id=' . rawurlencode($id));
    }

    public function removeLayout(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $id = $this->str($this->body($req), 'id');
        if (count($this->layouts->all()) > 1) {
            $this->layouts->remove($id);
            $this->layouts->save();
            $this->audit->write('pdf_layout.remove', $this->user($req)->name, '', ['layout' => $id]);
            View::flash('success', $this->t->t('deleted'));
        }
        return $this->redirect($res, '/admin/pdf');
    }

    /** GET /admin/pdf/preview?id= — sample PDF rendered with the layout. */
    public function preview(ServerRequestInterface $req, ResponseInterface $res): ResponseInterface
    {
        $this->guard($req);
        $layout = $this->layouts->get((string)($req->getQueryParams()['id'] ?? ''));
        if ($layout === null) {
            $this->notFound($req);
        }
        $bytes = $this->pdf->preview($layout, ['app' => $this->settings->appName(), 'site' => $this->ctx->site()->title()]);
        $res->getBody()->write($bytes);
        return $res->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="preview-' . $layout->id . '.pdf"');
    }
}
