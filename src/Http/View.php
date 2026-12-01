<?php
declare(strict_types=1);

namespace Pdocu\Http;

use Pdocu\Auth\Role;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\User;
use Pdocu\Content\PageRepository;
use Pdocu\Content\PathGuard;
use Pdocu\Content\TreeBuilder;
use Pdocu\I18n\Translator;
use Pdocu\Site\Site;
use Pdocu\Site\SiteContext;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Pdocu\Theme\Theme;
use Pdocu\Theme\ThemeRegistry;
use Slim\Views\Twig;
use Twig\Loader\FilesystemLoader;

/** Renders Twig templates with the request-wide context (user, site, tree, language …). */
final class View
{
    public function __construct(
        private readonly Twig $twig,
        private readonly ContainerInterface $c,
        private readonly SiteContext $sites,
        private readonly RoleResolver $roles,
        private readonly Translator $translator,
        private readonly array $config,
    ) {
    }

    /** @param array<string,mixed> $data */
    public function render(ServerRequestInterface $req, ResponseInterface $res, string $template, array $data = [], int $status = 200): ResponseInterface
    {
        /** @var User $user */
        $user = $req->getAttribute('user') ?? User::anonymous();
        $active = (string)($data['active_path'] ?? '');
        $withSite = $this->sites->isResolved() && !($data['no_site'] ?? false);
        $formLogin = (bool)($this->config['local_users']['enabled'] ?? true)
            || (!empty($this->config['ldap']['login']) && function_exists('ldap_connect'))
            || !empty($this->config['oidc']['enabled']) || !empty($this->config['saml']['enabled']);
        $settings = $this->c->get(\Pdocu\Settings\Settings::class);
        $isolated = $this->sites->isHostBound();
        $theme = $this->theme($req, $user, $settings);
        $ctx = [
            'app_name' => $settings->appName(),
            'tagline' => $settings->get('tagline'),
            'footer_text' => $settings->get('footer_text'),
            // '' = keep the theme's own accent colour
            'accent_color' => $settings->all()['accent_color'],
            'custom_css' => $settings->all()['custom_css'],
            'theme' => $theme,
            'theme_preview' => $_SESSION['pdocu_theme_preview'] ?? null,
            'color_scheme' => $this->scheme($req, $theme, $user),
            'scheme_saved' => $user->isAuthenticated(),
            'isolated' => $isolated,
            'user' => $user,
            'role' => $user->role,
            'is_editor' => $user->hasRole('editor'),
            'is_admin' => $user->hasRole('admin'),
            'is_superadmin' => $user->isSuperadmin(),
            // global switches (Admin → Sign-in & security → Features)
            'api_enabled' => (bool)($this->config['api']['enabled'] ?? true),
            'git_enabled' => (bool)($this->config['git_sync']['enabled'] ?? true),
            'csrf' => CsrfMiddleware::token(),
            'lang' => $this->translator->lang(),
            'languages' => $this->translator->languages(),
            'site' => $withSite ? $this->sites->site() : null,
            // the admin menu offers the current site's pages on superadmin pages too
            'admin_site' => $this->sites->isResolved() ? $this->sites->site() : null,
            // Admin → Site settings: history visibility and PDF export
            'can_history' => !$withSite || $this->sites->site()->historyVisibleTo($user->role),
            'pdf_export' => !$withSite || $this->sites->site()->pdfExport,
            // a site opened through its own host name hides all other sites
            'multi_site' => !$isolated && count($this->sites->registry()->all()) > 1,
            'tree' => $withSite ? $this->c->get(TreeBuilder::class)->build($user, $active) : [],
            'root_title' => $withSite ? $this->c->get(PageRepository::class)->titleOf('') : $settings->appName(),
            'current_uri' => $this->sites->originalUri(),
            'login_enabled' => (bool)($this->config['auth']['login_route'] ?? true) || $formLogin,
            // sign-in form (local accounts / AD) → sign-in page offering all methods, else straight to /login/
            'signin_path' => $formLogin ? 'signin' : 'login/',
            'flash' => $this->takeFlash(),
            // review queue (site setting): editors and admins see how many changes are waiting
            'review_count' => $withSite && $this->sites->site()->review && $user->hasRole('editor')
                ? $this->c->get(\Pdocu\Site\SiteServices::class)->review($this->sites->site())->count() : null,
            // magic link on the current site (only shown to visitors without an account)
            'guest_access' => $withSite ? ($user->grants[$this->sites->site()->id] ?? null) : null,
            // footer: version number for everyone (config show_version), the exact commit only for admins
            'app_version' => ($this->config['show_version'] ?? true) || $user->isSuperadmin() ? \Pdocu\Version::number() : null,
            'app_commit' => $user->isSuperadmin() ? \Pdocu\Version::commit((string)($this->config['data_dir'] ?? '')) : null,
        ];
        return $this->twig->render($res->withStatus($status), $template, $data + $ctx);
    }

    /**
     * Theme for this request; switches the template search path so a theme can
     * override any template ("@base/layout.twig" always refers to the original).
     */
    private function theme(ServerRequestInterface $req, User $user, \Pdocu\Settings\Settings $settings): Theme
    {
        $themes = $this->c->get(ThemeRegistry::class);
        // superadmins can preview a theme while browsing (?theme_preview=<id> / off)
        $preview = null;
        if ($user->isSuperadmin()) {
            $q = $req->getQueryParams()['theme_preview'] ?? null;
            if (is_string($q)) {
                if ($themes->get($q) !== null) {
                    $_SESSION['pdocu_theme_preview'] = $q;
                } else {
                    unset($_SESSION['pdocu_theme_preview']);
                }
            }
            $preview = $_SESSION['pdocu_theme_preview'] ?? null;
        } else {
            unset($_SESSION['pdocu_theme_preview']);
        }
        // a signed-in user's own choice (Account → Theme) beats the site and global theme
        if ($preview === null && $settings->get('user_themes') !== 'off') {
            $mine = $this->c->get(\Pdocu\Auth\UserPreferences::class)->get($user, 'theme');
            $preview = $mine !== '' ? $mine : null;
        }
        $site = $this->sites->isResolved() ? $this->sites->site() : null;
        $theme = $themes->resolve($site, $settings->get('theme'), $preview);

        $loader = $this->twig->getLoader();
        if ($loader instanceof FilesystemLoader) {
            $base = $loader->getPaths('base');
            $loader->setPaths(array_values(array_filter([$theme->templatesDir(), ...$base])));
        }
        return $theme;
    }

    /** light | dark | auto (auto is resolved in the browser by assets/js/scheme.js) */
    private function scheme(ServerRequestInterface $req, Theme $theme, User $user): string
    {
        if ($theme->fixedScheme()) {
            return $theme->scheme;
        }
        // signed in: the choice saved in the account follows the user to every site and device
        $mine = $this->c->get(\Pdocu\Auth\UserPreferences::class)->get($user, 'scheme');
        if (in_array($mine, \Pdocu\Auth\UserPreferences::SCHEMES, true)) {
            return $mine;
        }
        $c = $req->getCookieParams()['pdocu_scheme'] ?? '';
        return in_array($c, ['light', 'dark'], true) ? $c : 'auto';
    }

    public function canSeeSite(User $user, Site $site): bool
    {
        return Role::atLeast($this->roles->roleFor($user, $site), $site->readRole);
    }

    /** @return list<array{label:string,path:string}> */
    public function breadcrumbs(string $path): array
    {
        $repo = $this->c->get(PageRepository::class);
        $crumbs = [['label' => $repo->titleOf(''), 'path' => '']];
        if ($path === '') {
            return $crumbs;
        }
        $acc = '';
        foreach (explode('/', $path) as $seg) {
            if ($seg === PageRepository::INDEX) {
                break;
            }
            $acc = PathGuard::join($acc, $seg);
            $crumbs[] = ['label' => $repo->titleOf($acc), 'path' => $acc];
        }
        return $crumbs;
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['pdocu_flash'][] = ['type' => $type, 'message' => $message];
    }

    private function takeFlash(): array
    {
        $f = $_SESSION['pdocu_flash'] ?? [];
        unset($_SESSION['pdocu_flash']);
        return is_array($f) ? $f : [];
    }
}
