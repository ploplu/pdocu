<?php
declare(strict_types=1);

namespace Pdocu;

use DI\ContainerBuilder;
use Pdocu\Auth\Acl;
use Pdocu\Auth\LdapGroupProvider;
use Pdocu\Auth\LocalUserStore;
use Pdocu\Auth\LoginThrottle;
use Pdocu\Controller\UsersController;
use Pdocu\Auth\RoleConfig;
use Pdocu\Auth\RoleResolver;
use Pdocu\Auth\UserResolver;
use Pdocu\Content\MediaStore;
use Pdocu\Content\PageRepository;
use Pdocu\Content\TreeBuilder;
use Pdocu\Controller\AdminController;
use Pdocu\Controller\AuthController;
use Pdocu\Controller\EditController;
use Pdocu\Controller\ExportController;
use Pdocu\Controller\HistoryController;
use Pdocu\Controller\MediaController;
use Pdocu\Controller\PageController;
use Pdocu\Controller\SearchController;
use Pdocu\Controller\SettingsController;
use Pdocu\Controller\SitesController;
use Pdocu\Export\HtmlExporter;
use Pdocu\Export\PdfExporter;
use Pdocu\Export\PdfLayoutStore;
use Pdocu\History\HistoryStore;
use Pdocu\Http\AuthMiddleware;
use Pdocu\Http\CsrfMiddleware;
use Pdocu\Http\ErrorRenderer;
use Pdocu\Http\SecurityMiddleware;
use Pdocu\Http\SessionMiddleware;
use Pdocu\Http\TwigExtension;
use Pdocu\Http\View;
use Pdocu\I18n\Translator;
use Pdocu\Lock\LockManager;
use Pdocu\Render\MarkdownRenderer;
use Pdocu\Render\WebLinkResolver;
use Pdocu\Search\SearchIndex;
use Pdocu\Settings\Settings;
use Pdocu\Site\SiteContext;
use Pdocu\Site\SiteMiddleware;
use Pdocu\Site\SiteRegistry;
use Pdocu\Site\SiteServices;
use Pdocu\Util\AuditLog;
use Psr\Container\ContainerInterface as C;
use Slim\App as SlimApp;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\Twig;
use Pdocu\Theme\ThemeRegistry;
use Pdocu\Auth\UserPreferences;
use Pdocu\Controller\ThemeController;

final class App
{
    /** Loads config/config.php and merges config/config.local.php (if present). */
    public static function loadConfig(string $root): array
    {
        $root = \Pdocu\Util\Paths::norm($root);
        $config = require $root . '/config/config.php';
        $local = $root . '/config/config.local.php';
        if (is_file($local)) {
            $config = array_replace_recursive($config, require $local);
        }
        // __DIR__ has backslashes on Windows: one spelling ("/") for every *_dir / *_file path
        $config = \Pdocu\Util\Paths::normConfig($config);
        // Admin → Sign-in & security (config/security.json) goes on top
        return \Pdocu\Settings\SecuritySettings::apply($config, self::securityFile($root, $config), self::secrets($root, $config));
    }

    public static function securityFile(string $root, array $config): string
    {
        return (string)($config['security_file'] ?? $root . '/config/security.json');
    }

    /** Encryption of stored secrets; the key is kept in config/secret.key (fallback: data/). */
    public static function secrets(string $root, array $config): \Pdocu\Util\Secrets
    {
        return new \Pdocu\Util\Secrets(array_values(array_filter([
            isset($config['secret_key_file']) ? (string)$config['secret_key_file'] : null,
            $root . '/config/secret.key',
            rtrim((string)$config['data_dir'], '/\\') . '/secret.key',
        ])));
    }

    /** Detects the URL prefix when installed in a sub folder (e.g. IIS application "/docs"). */
    public static function detectBasePath(array $server): string
    {
        $script = str_replace('\\', '/', (string)($server['SCRIPT_NAME'] ?? ''));
        // PHP's built-in server reports the requested URL (e.g. "/theme/x/theme.css") as
        // SCRIPT_NAME when it contains a dot: only a front controller tells the base path.
        if (!str_ends_with(strtolower($script), '.php')) {
            return '';
        }
        // dirname() returns "\" on Windows for "/index.php", so normalize again.
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/.');
        // Installed in a sub-folder whose .htaccess routes everything into public/ (shared hosting):
        // the script is /docs/public/index.php, but the visitor's URLs are /docs/… without "public".
        if (str_ends_with($dir, '/public')) {
            $uri = (string)parse_url((string)($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            if ($uri !== $dir && !str_starts_with($uri, $dir . '/')) {
                $dir = substr($dir, 0, -strlen('/public'));
            }
        }
        return $dir === '' || $dir === '/' ? '' : $dir;
    }

    public static function create(string $root, ?array $config = null): SlimApp
    {
        $root = \Pdocu\Util\Paths::norm($root);
        $config = $config === null ? self::loadConfig($root) : \Pdocu\Util\Paths::normConfig($config);
        $basePath = $config['base_path'] ?? null;
        $basePath = is_string($basePath) ? rtrim($basePath, '/') : self::detectBasePath($_SERVER);
        $data = rtrim((string)$config['data_dir'], '/\\');

        // Site dependent services are created lazily, i.e. after SiteMiddleware has
        // selected the site for this request.
        $site = static fn(C $c) => $c->get(SiteContext::class)->site();
        $link = static fn(C $c): string => $c->get(SiteContext::class)->linkBase();

        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            'config' => $config,
            SiteRegistry::class => fn() => new SiteRegistry((string)($config['sites_file'] ?? $root . '/config/sites.xml')),
            SiteContext::class => fn(C $c) => new SiteContext($c->get(SiteRegistry::class), $basePath),
            SiteServices::class => fn() => new SiteServices($data, $config, self::secrets($root, $config)),
            Settings::class => fn() => new Settings((string)($config['settings_file'] ?? $root . '/config/settings.json'), $config),
            AuditLog::class => fn() => new AuditLog($data . '/audit.log'),
            PdfLayoutStore::class => fn() => new PdfLayoutStore(
                (string)($config['pdf_layouts_file'] ?? $root . '/config/pdf-layouts.xml'), $data . '/pdf'),

            PageRepository::class => fn(C $c) => $c->get(SiteServices::class)->repo($site($c)),
            HistoryStore::class => fn(C $c) => $c->get(SiteServices::class)->history($site($c)),
            LockManager::class => fn(C $c) => $c->get(SiteServices::class)->locks($site($c)),
            \Pdocu\Stats\ContributionLog::class => fn(C $c) => $c->get(SiteServices::class)->contributions($site($c)),
            SearchIndex::class => fn(C $c) => $c->get(SiteServices::class)->index($site($c)),
            Acl::class => fn(C $c) => $c->get(SiteServices::class)->acl($site($c)),
            MediaStore::class => fn(C $c) => new MediaStore($c->get(PageRepository::class),
                (int)($config['upload_max_bytes'] ?? 10 * 1024 * 1024), (bool)($config['allow_svg'] ?? false),
                (int)($config['attachments']['max_bytes'] ?? 20 * 1024 * 1024),
                // enabled = false → no allowed types → attachments switched off
                !($config['attachments']['enabled'] ?? true) ? []
                    : (isset($config['attachments']['types']) ? (array)$config['attachments']['types'] : null)),
            Translator::class => fn() => new Translator($root . '/lang', $config['languages'] ?? ['en'], $config['default_lang'] ?? 'en'),
            MarkdownRenderer::class => fn(C $c) => new MarkdownRenderer(
                fn(string $key): string => $c->get(Translator::class)->t($key),
                fn(string $name): ?string => $c->get(SiteServices::class)->snippets($site($c))->get($name),
                // {{include path}}: another page of the same site …
                fn(string $path): ?string => $c->get(PageRepository::class)->load($path)?->markdown,
                // … shown only when the reader may read it
                fn(string $path): bool => $c->get(Acl::class)->canRead(
                    $c->has('current_user') ? $c->get('current_user') : \Pdocu\Auth\User::anonymous(), $path)),
            \Pdocu\Render\Diagrams::class => fn(C $c) => new \Pdocu\Render\Diagrams($data . '/cache/diagrams',
                (string)$c->get(Settings::class)->get('plantuml_server')),
            WebLinkResolver::class => fn(C $c) => new WebLinkResolver($link($c), $c->get(\Pdocu\Render\Diagrams::class), $basePath),
            UserResolver::class => fn() => new UserResolver($config['auth'] ?? []),
            RoleResolver::class => fn() => new RoleResolver(
                RoleConfig::load($config['roles_file']),
                // groups from single sign-on (session), else from the directory
                new \Pdocu\Auth\SsoGroupProvider(!empty($config['ldap']['enabled']) ? new LdapGroupProvider($config['ldap']) : null)
            ),
            \Pdocu\Auth\Oidc::class => fn() => new \Pdocu\Auth\Oidc((array)($config['oidc'] ?? []), $data . '/cache/oidc'),
            \Pdocu\Auth\Saml::class => fn() => new \Pdocu\Auth\Saml((array)($config['saml'] ?? []), $data . '/auth/saml-requests.json'),
            \Pdocu\Controller\SsoController::class => fn(C $c) => new \Pdocu\Controller\SsoController($basePath,
                $c->get(\Pdocu\Auth\Oidc::class), $c->get(\Pdocu\Auth\Saml::class), $c->get(UserResolver::class),
                $c->get(Translator::class), $config),
            TreeBuilder::class => fn(C $c) => new TreeBuilder($c->get(PageRepository::class), $c->get(Acl::class)),
            Twig::class => function (C $c) use ($root, $config, $data) {
                $twig = Twig::create($root . '/templates', [
                    'cache' => !empty($config['debug']) ? false : $data . '/cache/twig',
                    // recompile when a template file is newer than its cache (after an update)
                    'auto_reload' => true,
                    'autoescape' => 'html',
                    'strict_variables' => false,
                ]);
                // "@base/…" = the original templates, so theme templates can extend them
                $twig->getLoader()->setPaths([$root . '/templates'], 'base');
                $twig->addExtension(new TwigExtension($c->get(SiteContext::class), $c->get(Translator::class)));
                return $twig;
            },
            View::class => fn(C $c) => new View($c->get(Twig::class), $c, $c->get(SiteContext::class),
                $c->get(RoleResolver::class), $c->get(Translator::class), $config),
            HtmlExporter::class => fn(C $c) => new HtmlExporter($c->get(PageRepository::class), $c->get(MarkdownRenderer::class), $c->get(Translator::class)),
            PdfExporter::class => fn(C $c) => new PdfExporter($c->get(PageRepository::class), $c->get(MarkdownRenderer::class),
                $c->get(PdfLayoutStore::class), $data . '/cache/dompdf', $c->get(Translator::class)),

            PageController::class => fn(C $c) => new PageController($link($c), $c->get(PageRepository::class), $c->get(Acl::class),
                $c->get(View::class), $c->get(MarkdownRenderer::class), $c->get(WebLinkResolver::class), $c->get(LockManager::class),
                $c->get(SearchIndex::class), $c->get(Translator::class), $c->get(PdfLayoutStore::class),
                $c->get(SiteContext::class), $c->get(SiteServices::class), $c->get(\Pdocu\Auth\UserLists::class)),
            \Pdocu\Controller\ReviewController::class => fn(C $c) => new \Pdocu\Controller\ReviewController($c->get(SiteContext::class),
                $c->get(SiteServices::class), $c->get(Acl::class), $c->get(View::class), $c->get(MarkdownRenderer::class),
                $c->get(WebLinkResolver::class), $c->get(Translator::class)),
            \Pdocu\Controller\ContentAdminController::class => fn(C $c) => new \Pdocu\Controller\ContentAdminController(
                $c->get(SiteContext::class), $c->get(SiteServices::class), $c->get(Acl::class), $c->get(View::class), $c->get(Translator::class)),
            \Pdocu\Controller\AuditController::class => fn(C $c) => new \Pdocu\Controller\AuditController($c->get(SiteContext::class),
                $c->get(View::class), $c->get(Translator::class), $c->get(AuditLog::class)),
            \Pdocu\Controller\ApiController::class => fn(C $c) => new \Pdocu\Controller\ApiController($c->get(SiteContext::class),
                $c->get(SiteServices::class), $c->get(Acl::class), $c->get(MarkdownRenderer::class), $c->get(WebLinkResolver::class),
                $c->get(Translator::class), $c->get(View::class)),
            \Pdocu\Ops\Backup::class => fn() => new \Pdocu\Ops\Backup($root, $config),
            \Pdocu\Controller\BackupController::class => fn(C $c) => new \Pdocu\Controller\BackupController($c->get(SiteContext::class),
                $c->get(View::class), $c->get(Translator::class), $c->get(\Pdocu\Ops\Backup::class)),
            \Pdocu\Controller\GitController::class => fn(C $c) => new \Pdocu\Controller\GitController($c->get(SiteContext::class),
                $c->get(SiteServices::class), $c->get(View::class), $c->get(Translator::class), (string)($config['updater']['git'] ?? 'git')),
            \Pdocu\Controller\ImportController::class => fn(C $c) => new \Pdocu\Controller\ImportController($c->get(SiteContext::class),
                $c->get(SiteServices::class), $c->get(Acl::class), $c->get(View::class), $c->get(Translator::class), $c->get(MediaStore::class)),
            \Pdocu\Controller\SiteToolsController::class => fn(C $c) => new \Pdocu\Controller\SiteToolsController($c->get(SiteContext::class),
                $c->get(SiteServices::class), $c->get(Acl::class), $c->get(View::class), $c->get(Translator::class),
                $c->get(MarkdownRenderer::class), $root, $data),
            \Pdocu\Controller\DiagramController::class => fn(C $c) => new \Pdocu\Controller\DiagramController($c->get(\Pdocu\Render\Diagrams::class)),
            EditController::class => fn(C $c) => new EditController($link($c), $c->get(PageRepository::class), $c->get(Acl::class),
                $c->get(View::class), $c->get(WebLinkResolver::class), $c->get(LockManager::class), $c->get(HistoryStore::class),
                $c->get(SearchIndex::class), $c->get(Translator::class), (int)($config['lock_ttl'] ?? 900), $c->get(MediaStore::class),
                $c->get(SiteContext::class), $c->get(SiteServices::class), $c->get(Settings::class)->drawioUrl()),
            MediaController::class => fn(C $c) => new MediaController($link($c), $c->get(PageRepository::class), $c->get(MediaStore::class),
                $c->get(Acl::class), $c->get(WebLinkResolver::class), $c->get(Translator::class)),
            HistoryController::class => fn(C $c) => new HistoryController($link($c), $c->get(PageRepository::class), $c->get(HistoryStore::class),
                $c->get(Acl::class), $c->get(View::class), $c->get(MarkdownRenderer::class), $c->get(WebLinkResolver::class),
                $c->get(SearchIndex::class), $c->get(LockManager::class), $c->get(Translator::class),
                $c->get(\Pdocu\Stats\ContributionLog::class)),
            SearchController::class => fn(C $c) => new SearchController($link($c), $c->get(SiteContext::class),
                $c->get(SiteServices::class), $c->get(RoleResolver::class), $c->get(View::class)),
            ExportController::class => fn(C $c) => new ExportController($link($c), $c->get(PageRepository::class), $c->get(Acl::class),
                $c->get(HtmlExporter::class), $c->get(PdfExporter::class), $c->get(PdfLayoutStore::class),
                $c->get(Settings::class), $c->get(SiteContext::class)),
            AdminController::class => fn(C $c) => new AdminController($link($c), $config['roles_file'], $c->get(PageRepository::class),
                $c->get(Acl::class), $c->get(View::class), $c->get(SearchIndex::class), $c->get(LockManager::class),
                $c->get(HistoryStore::class), $c->get(Translator::class), $config),
            LocalUserStore::class => fn() => new LocalUserStore($data . '/auth/users.json', (array)($config['local_users'] ?? [])),
            LoginThrottle::class => fn() => new LoginThrottle($data . '/auth/throttle.json',
                (int)($config['local_users']['max_attempts'] ?? 5), (int)($config['local_users']['lockout_seconds'] ?? 900)),
            AuthController::class => fn(C $c) => new AuthController($basePath, $c->get(UserResolver::class), $c->get(Translator::class),
                $c->get(View::class), $c->get(LocalUserStore::class), $c->get(LoginThrottle::class), $config,
                $c->get(UserPreferences::class), $c->get(ThemeRegistry::class), $c->get(Settings::class),
                $c->get(\Pdocu\Auth\Mfa::class), $c->get(\Pdocu\Auth\MfaStore::class),
                \Pdocu\Auth\LdapAuthenticator::available() ? new \Pdocu\Auth\LdapAuthenticator((array)($config['ldap'] ?? [])) : null),
            \Pdocu\Util\Secrets::class => fn() => self::secrets($root, $config),
            \Pdocu\Auth\MfaStore::class => fn(C $c) => new \Pdocu\Auth\MfaStore($data . '/auth/mfa.json', $c->get(\Pdocu\Util\Secrets::class)),
            \Pdocu\Auth\Mfa::class => fn(C $c) => new \Pdocu\Auth\Mfa($c->get(\Pdocu\Auth\MfaStore::class),
                $c->get(RoleResolver::class), $c->get(SiteRegistry::class), $config),
            \Pdocu\Settings\SecuritySettings::class => fn(C $c) => new \Pdocu\Settings\SecuritySettings(
                self::securityFile($root, $config), $c->get(\Pdocu\Util\Secrets::class)),
            \Pdocu\Controller\SecurityController::class => fn(C $c) => new \Pdocu\Controller\SecurityController(
                $c->get(SiteContext::class), $c->get(View::class), $c->get(Translator::class),
                $c->get(\Pdocu\Settings\SecuritySettings::class), $c->get(\Pdocu\Auth\MfaStore::class), $config, $root),
            \Pdocu\Controller\SiteSettingsController::class => fn(C $c) => new \Pdocu\Controller\SiteSettingsController(
                $c->get(SiteContext::class), $c->get(View::class), $c->get(Translator::class),
                $c->get(PdfLayoutStore::class), $c->get(ThemeRegistry::class), (array)($config['languages'] ?? ['en']),
                $c->get(RoleResolver::class)),
            \Pdocu\Controller\SuperadminsController::class => fn(C $c) => new \Pdocu\Controller\SuperadminsController(
                $c->get(SiteContext::class), $c->get(View::class), $c->get(Translator::class), $c->get(RoleResolver::class),
                $c->get(\Pdocu\Auth\LocalUserStore::class), (string)$config['roles_file']),
            UserPreferences::class => fn() => new UserPreferences($data . '/auth/preferences.json'),
            \Pdocu\Auth\UserLists::class => fn() => new \Pdocu\Auth\UserLists($data . '/auth/lists'),
            \Pdocu\Setup\Setup::class => fn() => new \Pdocu\Setup\Setup($root, $config),
            \Pdocu\Controller\SetupController::class => fn(C $c) => new \Pdocu\Controller\SetupController($basePath,
                $c->get(\Pdocu\Setup\Setup::class), $c->get(View::class), $c->get(Translator::class), $config),
            \Pdocu\Auth\MagicLinkStore::class => fn() => new \Pdocu\Auth\MagicLinkStore($data . '/auth/magic-links.json'),
            \Pdocu\Controller\MagicLinkController::class => fn(C $c) => new \Pdocu\Controller\MagicLinkController($link($c),
                $c->get(SiteContext::class), $c->get(\Pdocu\Auth\MagicLinkStore::class), $c->get(Acl::class),
                $c->get(View::class), $c->get(Translator::class), $c->get(PageRepository::class),
                (bool)($config['magic_links']['enabled'] ?? true)),
            UsersController::class => fn(C $c) => new UsersController($c->get(SiteContext::class), $c->get(LocalUserStore::class),
                $c->get(View::class), $c->get(Translator::class), $config, $c->get(UserPreferences::class)),
            SitesController::class => fn(C $c) => new SitesController($c->get(SiteContext::class), $c->get(View::class),
                $c->get(Translator::class), $data, $c->get(PdfLayoutStore::class), $c->get(ThemeRegistry::class),
                $root, $config),
            \Pdocu\Controller\UpdateController::class => fn(C $c) => new \Pdocu\Controller\UpdateController(
                $c->get(SiteContext::class), $c->get(View::class), $c->get(Translator::class), $root, $config),
            SettingsController::class => fn(C $c) => new SettingsController($c->get(SiteContext::class), $c->get(Settings::class),
                $c->get(PdfLayoutStore::class), $c->get(PdfExporter::class), $c->get(View::class), $c->get(Translator::class),
                $c->get(AuditLog::class), $c->get(ThemeRegistry::class)),
            ThemeRegistry::class => fn() => new ThemeRegistry((string)($config['themes_dir'] ?? $root . '/themes')),
            ThemeController::class => fn(C $c) => new ThemeController($c->get(ThemeRegistry::class)),
        ]);
        $container = $builder->build();
        AuditLog::setDefault($container->get(AuditLog::class));
        self::afterResponse($container);

        AppFactory::setContainer($container);
        $app = AppFactory::create();
        $app->setBasePath($basePath);

        self::routes($app);

        // Middleware runs bottom-up: Security → Session → Site → Auth → CSRF → routing
        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $app->add(new CsrfMiddleware());
        $app->add(new AuthMiddleware($container));
        $app->add(new SiteMiddleware($container->get(SiteContext::class), $app->getResponseFactory(),
            static fn(\Pdocu\Site\Site $site, string $slug) => $container->get(SiteServices::class)->versionSite($site, $slug)));
        // a fresh installation (no configuration yet) answers with the setup wizard
        $app->add(new \Pdocu\Setup\SetupMiddleware($container->get(\Pdocu\Setup\Setup::class), $basePath, $app->getResponseFactory()));
        $session = (array)($config['session'] ?? []);
        $app->add(new SessionMiddleware($basePath,
            isset($config['session_dir']) ? (string)$config['session_dir'] : null,
            array_key_exists('session_domain', $config) ? ($config['session_domain'] === null || $config['session_domain'] === false ? null : (string)$config['session_domain']) : 'auto',
            (int)($session['idle_timeout'] ?? 28800),
            (int)($session['absolute_timeout'] ?? 86400),
            $container->get(SiteRegistry::class)->concreteHosts(),
            !empty($session['persistent']),
            (int)($session['signed_out_before'] ?? 0)));

        $errors = $app->addErrorMiddleware(!empty($config['debug']), true, true);
        $errors->setDefaultErrorHandler(new ErrorRenderer($app, $container, !empty($config['debug'])));
        // GET /health for monitoring: before sessions and sign-in
        $app->add(new \Pdocu\Http\HealthMiddleware($basePath, $config,
            static fn() => new \Pdocu\Ops\HealthCheck($root, $config, $container->get(\Pdocu\Ops\Backup::class)),
            $app->getResponseFactory()));
        $app->add(new SecurityMiddleware((array)($config['security'] ?? []), $container->get(SiteRegistry::class),
            $app->getResponseFactory()));

        return $app;
    }

    /**
     * Work done after the response was sent: Git sync of sites changed in this request
     * (auto = save) and the scheduled backup when it is due.
     */
    private static function afterResponse(\Psr\Container\ContainerInterface $c): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        register_shutdown_function(static function () use ($c) {
            $sites = $c->get(SiteServices::class)->gitEnabled() ? \Pdocu\Ops\GitSync::dirtySites() : [];
            $backup = $c->get(\Pdocu\Ops\Backup::class);
            // history cleanup rules of the sites: checked once a day
            $dayFile = rtrim(str_replace('\\', '/', (string)$c->get('config')['data_dir']), '/') . '/cache/history-cleanup.day';
            $cleanup = @file_get_contents($dayFile) !== gmdate('Y-m-d');
            if ($sites === [] && !$backup->isDue() && !$cleanup) {
                return;
            }
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            ignore_user_abort(true);
            @set_time_limit(600);
            try {
                $registry = $c->get(SiteRegistry::class);
                foreach ($sites as $id) {
                    $site = $registry->get($id);
                    if ($site !== null) {
                        $r = $c->get(SiteServices::class)->git($site)->run('save');
                        if (!$r['ok']) {
                            AuditLog::default()?->write('git.failed', 'system', $id, ['message' => mb_substr($r['message'], 0, 300)]);
                        }
                    }
                }
                if (($f = $backup->runIfDue()) !== null) {
                    AuditLog::default()?->write('backup.auto', 'system', '', ['file' => $f]);
                }
                if ($cleanup) {
                    \Pdocu\Util\AtomicFile::write($dayFile, gmdate('Y-m-d'));
                    $svc = $c->get(SiteServices::class);
                    foreach ($registry->all() as $site) {
                        $storage = $svc->storage($site);
                        if ($storage->isDue()) {
                            $r = $storage->prune($svc->history($site));
                            if ($r['revisions'] > 0) {
                                AuditLog::default()?->write('history.cleanup', 'system', $site->id, $r);
                            }
                        }
                    }
                }
            } catch (\Throwable) {
                // never break a finished request
            }
        });
    }

    private static function routes(SlimApp $app): void
    {
        $app->get('/', [PageController::class, 'home']);
        $app->get('/p/{path:.+}', [PageController::class, 'show']);
        $app->post('/new', [PageController::class, 'create']);
        $app->post('/folder[/{path:.*}]', [PageController::class, 'folderSettings']);
        $app->post('/order', [PageController::class, 'order']);
        $app->post('/favorite', [PageController::class, 'favorite']);
        $app->post('/delete/{path:.+}', [PageController::class, 'delete']);

        $app->get('/edit[/{path:.*}]', [EditController::class, 'form']);
        $app->post('/edit[/{path:.*}]', [EditController::class, 'save']);
        $app->post('/api/lock[/{path:.*}]', [EditController::class, 'renewLock']);
        $app->post('/api/unlock[/{path:.*}]', [EditController::class, 'releaseLock']);

        $app->post('/api/media', [MediaController::class, 'upload']);
        $app->get('/api/media/list', [MediaController::class, 'gallery']);
        $app->post('/api/media/delete', [MediaController::class, 'deleteImage']);
        $app->get('/media/{path:.+}', [MediaController::class, 'serve']);

        $app->get('/translate/{path:.+}', [PageController::class, 'translateForm']);
        $app->post('/translate/{path:.+}', [PageController::class, 'translate']);
        $app->get('/move/{path:.+}', [PageController::class, 'moveForm']);
        $app->post('/move/{path:.+}', [PageController::class, 'move']);
        $app->get('/review', [\Pdocu\Controller\ReviewController::class, 'index']);
        $app->get('/review/{path:.+}', [\Pdocu\Controller\ReviewController::class, 'show']);
        $app->post('/review/approve/{path:.+}', [\Pdocu\Controller\ReviewController::class, 'approve']);
        $app->post('/review/reject/{path:.+}', [\Pdocu\Controller\ReviewController::class, 'reject']);
        $app->get('/diagram/{id:[0-9a-f]{64}}.svg', [\Pdocu\Controller\DiagramController::class, 'svg']);

        $app->get('/api/v1/pages', [\Pdocu\Controller\ApiController::class, 'pages']);
        $app->get('/api/v1/pages/{path:.+}', [\Pdocu\Controller\ApiController::class, 'page']);
        $app->put('/api/v1/pages/{path:.+}', [\Pdocu\Controller\ApiController::class, 'put']);
        $app->get('/api/v1/search', [\Pdocu\Controller\ApiController::class, 'search']);

        $app->get('/history[/{path:.*}]', [HistoryController::class, 'index']);
        $app->post('/restore[/{path:.*}]', [HistoryController::class, 'restore']);

        $app->get('/search', [SearchController::class, 'search']);
        $app->get('/export/{format:html|pdf}[/{path:.*}]', [ExportController::class, 'export']);

        $app->get('/signin', [AuthController::class, 'signinForm']);
        $app->post('/signin', [AuthController::class, 'signin']);
        $app->get('/signin/oidc', [\Pdocu\Controller\SsoController::class, 'oidcStart']);
        $app->get('/signin/oidc/callback', [\Pdocu\Controller\SsoController::class, 'oidcCallback']);
        $app->get('/signin/saml', [\Pdocu\Controller\SsoController::class, 'samlStart']);
        $app->post('/saml/acs', [\Pdocu\Controller\SsoController::class, 'samlAcs']);
        $app->get('/saml/metadata', [\Pdocu\Controller\SsoController::class, 'samlMetadata']);
        $app->get('/signin/mfa', [AuthController::class, 'mfaForm']);
        $app->post('/signin/mfa', [AuthController::class, 'mfaVerify']);
        $app->get('/account/mfa', [AuthController::class, 'mfaSetup']);
        $app->post('/account/mfa', [AuthController::class, 'mfaSetupConfirm']);
        $app->post('/account/mfa/disable', [AuthController::class, 'mfaManage']);
        $app->post('/account/mfa/recovery', [AuthController::class, 'mfaManage']);
        $app->get('/account', [AuthController::class, 'account']);
        $app->post('/account', [AuthController::class, 'saveAccount']);
        $app->post('/account/preferences', [AuthController::class, 'savePreferences']);
        $app->get('/login', [AuthController::class, 'login']);
        $app->get('/login/', [AuthController::class, 'login']);
        $app->post('/logout', [AuthController::class, 'logout']);

        $app->get('/start', [SitesController::class, 'start']);
        $app->get('/setup', [\Pdocu\Controller\SetupController::class, 'form']);
        $app->post('/setup', [\Pdocu\Controller\SetupController::class, 'install']);
        $app->post('/setup/code', [\Pdocu\Controller\SetupController::class, 'code']);
        $app->get('/access/{token:[A-Za-z0-9_-]{32}}', [\Pdocu\Controller\MagicLinkController::class, 'access']);
        $app->post('/access/end', [\Pdocu\Controller\MagicLinkController::class, 'end']);
        $app->get('/theme/{id}/{file:.+}', [ThemeController::class, 'asset']);

        $app->group('/admin', function (RouteCollectorProxy $g) {
            $g->get('/sites', [SitesController::class, 'index']);
            $g->get('/sites/edit', [SitesController::class, 'form']);
            $g->post('/sites/save', [SitesController::class, 'save']);
            $g->post('/sites/remove', [SitesController::class, 'remove']);
            $g->get('/users', [UsersController::class, 'index']);
            $g->get('/users/edit', [UsersController::class, 'form']);
            $g->post('/users/save', [UsersController::class, 'save']);
            $g->post('/users/delete', [UsersController::class, 'delete']);
            $g->get('/site', [\Pdocu\Controller\SiteSettingsController::class, 'form']);
            $g->post('/site', [\Pdocu\Controller\SiteSettingsController::class, 'save']);
            $g->get('/site/roles', [\Pdocu\Controller\SiteSettingsController::class, 'roles']);
            $g->post('/site/roles', [\Pdocu\Controller\SiteSettingsController::class, 'saveRoles']);
            $g->get('/superadmins', [\Pdocu\Controller\SuperadminsController::class, 'index']);
            $g->post('/superadmins', [\Pdocu\Controller\SuperadminsController::class, 'save']);
            $g->post('/superadmins/migrate', [\Pdocu\Controller\SuperadminsController::class, 'migrate']);
            $g->get('/security', [\Pdocu\Controller\SecurityController::class, 'index']);
            $g->post('/security', [\Pdocu\Controller\SecurityController::class, 'save']);
            $g->post('/security/ad-test', [\Pdocu\Controller\SecurityController::class, 'adTest']);
            $g->post('/security/mfa-reset', [\Pdocu\Controller\SecurityController::class, 'mfaReset']);
            $g->post('/security/sign-out-all', [\Pdocu\Controller\SecurityController::class, 'signOutAll']);
            $g->get('/features', [\Pdocu\Controller\SecurityController::class, 'features']);
            $g->post('/features', [\Pdocu\Controller\SecurityController::class, 'saveFeatures']);
            $g->get('/settings', [SettingsController::class, 'settings']);
            $g->post('/settings', [SettingsController::class, 'saveSettings']);
            $g->get('/pdf', [SettingsController::class, 'layouts']);
            $g->get('/pdf/edit', [SettingsController::class, 'editLayout']);
            $g->post('/pdf/save', [SettingsController::class, 'saveLayout']);
            $g->post('/pdf/remove', [SettingsController::class, 'removeLayout']);
            $g->get('/pdf/preview', [SettingsController::class, 'preview']);
            $g->get('/update', [\Pdocu\Controller\UpdateController::class, 'index']);
            $g->post('/update/check', [\Pdocu\Controller\UpdateController::class, 'check']);
            $g->post('/update/install', [\Pdocu\Controller\UpdateController::class, 'install']);
            $g->post('/update/rollback', [\Pdocu\Controller\UpdateController::class, 'rollback']);
            $g->get('/links', [\Pdocu\Controller\MagicLinkController::class, 'index']);
            $g->post('/links/create', [\Pdocu\Controller\MagicLinkController::class, 'create']);
            $g->post('/links/revoke', [\Pdocu\Controller\MagicLinkController::class, 'revoke']);
            $g->post('/links/delete', [\Pdocu\Controller\MagicLinkController::class, 'delete']);
            $g->get('/trash', [\Pdocu\Controller\ContentAdminController::class, 'trash']);
            $g->post('/trash', [\Pdocu\Controller\ContentAdminController::class, 'trashAction']);
            $g->get('/templates', [\Pdocu\Controller\ContentAdminController::class, 'blocksIndex']);
            $g->get('/templates/edit', [\Pdocu\Controller\ContentAdminController::class, 'blockForm']);
            $g->post('/templates/save', [\Pdocu\Controller\ContentAdminController::class, 'blockSave']);
            $g->post('/templates/delete', [\Pdocu\Controller\ContentAdminController::class, 'blockDelete']);
            $g->get('/replace', [\Pdocu\Controller\ContentAdminController::class, 'replaceForm']);
            $g->post('/replace', [\Pdocu\Controller\ContentAdminController::class, 'replaceApply']);
            $g->get('/reports', [\Pdocu\Controller\ContentAdminController::class, 'reports']);
            $g->post('/reports/media', [\Pdocu\Controller\ContentAdminController::class, 'deleteMedia']);
            $g->get('/audit', [\Pdocu\Controller\AuditController::class, 'site']);
            $g->get('/audit/all', [\Pdocu\Controller\AuditController::class, 'all']);
            $g->get('/api', [\Pdocu\Controller\ApiController::class, 'tokens']);
            $g->post('/api', [\Pdocu\Controller\ApiController::class, 'tokenAction']);
            $g->get('/backups', [\Pdocu\Controller\BackupController::class, 'index']);
            $g->post('/backups', [\Pdocu\Controller\BackupController::class, 'action']);
            $g->get('/backups/download', [\Pdocu\Controller\BackupController::class, 'download']);
            $g->get('/git', [\Pdocu\Controller\GitController::class, 'index']);
            $g->post('/git', [\Pdocu\Controller\GitController::class, 'action']);
            $g->get('/versions', [\Pdocu\Controller\SiteToolsController::class, 'versions']);
            $g->post('/versions', [\Pdocu\Controller\SiteToolsController::class, 'versionAction']);
            $g->get('/storage', [\Pdocu\Controller\SiteToolsController::class, 'storage']);
            $g->post('/storage', [\Pdocu\Controller\SiteToolsController::class, 'storageAction']);
            $g->get('/export', [\Pdocu\Controller\SiteToolsController::class, 'exportForm']);
            $g->post('/export', [\Pdocu\Controller\SiteToolsController::class, 'export']);
            $g->get('/import', [\Pdocu\Controller\ImportController::class, 'form']);
            $g->post('/import', [\Pdocu\Controller\ImportController::class, 'import']);
            $g->get('', [AdminController::class, 'index']);
            $g->post('/reindex', [AdminController::class, 'reindex']);
            $g->post('/unlock', [AdminController::class, 'unlock']);
        });
    }
}
