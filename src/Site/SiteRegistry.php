<?php
declare(strict_types=1);

namespace Pdocu\Site;

use DOMDocument;
use DOMElement;
use Pdocu\Auth\Role;
use Pdocu\Content\PathGuard;
use Pdocu\Util\AtomicFile;

/**
 * config/sites.xml
 *
 * <sites default="docs">
 *   <host-pattern>{site}.docs.example.com</host-pattern>     (optional: subdomain = site id)
 *   <site id="docs" title="Documentation" order="10">
 *     <host>docs.example.com</host>
 *   </site>
 *   <site id="erp" title="ERP Suite" lang="de" read="reader" edit="editor">
 *     <description>Manuals for the ERP software</description>
 *     <host>erp.example.com</host>
 *     <host>erp.*</host>
 *     <roles default="reader">
 *       <user name="jdoe" role="editor"/>
 *       <group name="ERP-Team" role="editor"/>
 *     </roles>
 *   </site>
 * </sites>
 *
 * Without sites.xml a single implicit site "default" stores its data directly
 * in data_dir (the layout used before sites existed).
 */
final class SiteRegistry
{
    /** @var array<string,Site> */
    private array $sites = [];
    private ?string $default = null;
    /** @var list<string> */
    public array $hostPatterns = [];
    private bool $implicit = false;

    public function __construct(private readonly string $file)
    {
        $this->load();
    }

    private function load(): void
    {
        $xml = AtomicFile::read($this->file);
        $doc = \Pdocu\Util\Xml::load($xml);
        if ($doc === null) {
            $site = new Site('default');
            $site->dir = '';
            $this->sites = ['default' => $site];
            $this->default = 'default';
            $this->implicit = true;
            return;
        }
        $root = $doc->documentElement;
        foreach ($root->childNodes as $n) {
            if ($n instanceof DOMElement && $n->nodeName === 'host-pattern' && str_contains($n->textContent, '{site}')) {
                $this->hostPatterns[] = strtolower(trim($n->textContent));
            }
        }
        foreach ($root->getElementsByTagName('site') as $el) {
            $id = strtolower(trim($el->getAttribute('id')));
            if (!PathGuard::isValid($id) || str_contains($id, '/')) {
                continue;
            }
            $s = new Site($id);
            $s->title = trim($el->getAttribute('title'));
            $s->lang = trim($el->getAttribute('lang'));
            $s->order = $el->hasAttribute('order') ? (int)$el->getAttribute('order') : 100;
            $layout = trim($el->getAttribute('pdf-layout'));
            $s->pdfLayout = PathGuard::isValid($layout) && !str_contains($layout, '/') ? $layout : '';
            $theme = trim($el->getAttribute('theme'));
            $s->theme = \Pdocu\Theme\ThemeRegistry::validId($theme) ? $theme : '';
            $s->pdfExport = strtolower($el->getAttribute('pdf-export')) !== 'off';
            $s->review = strtolower($el->getAttribute('review')) === 'on';
            $s->stats = strtolower($el->getAttribute('stats')) !== 'off';
            $s->historyRole = Role::isValid($el->getAttribute('history')) ? $el->getAttribute('history') : '';
            if (Role::isValid($el->getAttribute('read'))) {
                $s->readRole = $el->getAttribute('read');
            }
            if (Role::isValid($el->getAttribute('edit'))) {
                $s->editRole = $el->getAttribute('edit');
            }
            if ($el->hasAttribute('dir')) {
                $dir = str_replace('\\', '/', trim($el->getAttribute('dir')));
                // keep the storage inside data_dir
                $s->dir = str_contains($dir, '..') ? null : $dir;
            }
            foreach ($el->childNodes as $c) {
                if (!$c instanceof DOMElement) {
                    continue;
                }
                if ($c->nodeName === 'host' && trim($c->textContent) !== '') {
                    $s->hosts[] = strtolower(trim($c->textContent));
                } elseif ($c->nodeName === 'description') {
                    $s->description = trim($c->textContent);
                } elseif ($c->nodeName === 'roles') {
                    $s->roles = self::readRoles($c);
                }
            }
            $this->sites[$id] = $s;
        }
        uasort($this->sites, static fn(Site $a, Site $b) => [$a->order, $a->title()] <=> [$b->order, $b->title()]);
        $def = trim($root->getAttribute('default'));
        $this->default = isset($this->sites[$def]) ? $def : null;
    }

    private static function readRoles(DOMElement $el): \Pdocu\Auth\RoleConfig
    {
        $rc = new \Pdocu\Auth\RoleConfig();
        $rc->default = Role::isValid($el->getAttribute('default')) ? $el->getAttribute('default') : '';
        $rc->anonymous = Role::isValid($el->getAttribute('anonymous')) ? $el->getAttribute('anonymous') : '';
        foreach ($el->getElementsByTagName('user') as $u) {
            $name = mb_strtolower(trim($u->getAttribute('name')));
            if ($name !== '' && Role::isValid($u->getAttribute('role'))) {
                $rc->users[$name] = $u->getAttribute('role');
            }
        }
        foreach ($el->getElementsByTagName('group') as $g) {
            $name = trim($g->getAttribute('name'));
            if ($name !== '' && Role::isValid($g->getAttribute('role'))) {
                $rc->groups[$name] = $g->getAttribute('role');
            }
        }
        return $rc;
    }

    public function isImplicit(): bool
    {
        return $this->implicit;
    }

    /** @return array<string,Site> */
    public function all(): array
    {
        return $this->sites;
    }

    public function get(string $id): ?Site
    {
        return $this->sites[$id] ?? null;
    }

    /** Configured default site, or the only site if there is exactly one. */
    public function default(): ?Site
    {
        if ($this->default !== null) {
            return $this->sites[$this->default];
        }
        return count($this->sites) === 1 ? reset($this->sites) : null;
    }

    public function defaultId(): ?string
    {
        return $this->default;
    }

    /** First site; used as rendering fallback when no site could be resolved. */
    public function first(): Site
    {
        return $this->default() ?? reset($this->sites);
    }

    public function byHost(string $host): ?Site
    {
        $host = strtolower(preg_replace('/:\d+$/', '', trim($host)) ?? '');
        if ($host === '') {
            return null;
        }
        foreach ($this->sites as $s) {
            foreach ($s->hosts as $h) {
                if ($h === $host || (str_contains($h, '*') && preg_match(self::wildcard($h), $host))) {
                    return $s;
                }
            }
        }
        foreach ($this->hostPatterns as $p) {
            $re = '/^' . str_replace(preg_quote('{site}', '/'), '([a-z0-9][a-z0-9_-]*)', preg_quote($p, '/')) . '$/';
            if (preg_match($re, $host, $m) && isset($this->sites[$m[1]])) {
                return $this->sites[$m[1]];
            }
        }
        return null;
    }

    /**
     * Concrete host names of all sites (wildcards skipped, host patterns expanded with a
     * placeholder label) — used to share the session cookie between the site hosts.
     * @return list<string>
     */
    public function concreteHosts(): array
    {
        $out = [];
        foreach ($this->sites as $s) {
            foreach ($s->hosts as $h) {
                if (!str_contains($h, '*')) {
                    $out[] = $h;
                }
            }
        }
        foreach ($this->hostPatterns as $p) {
            $out[] = str_replace('{site}', 'site', $p);
        }
        return array_values(array_unique($out));
    }

    private static function wildcard(string $pattern): string
    {
        return '/^' . str_replace('\*', '[^.]+', preg_quote($pattern, '/')) . '$/';
    }

    /** Canonical host for a site (first exact host, else derived from a host pattern), or null. */
    public function hostFor(Site $s): ?string
    {
        foreach ($s->hosts as $h) {
            if (!str_contains($h, '*')) {
                return $h;
            }
        }
        foreach ($this->hostPatterns as $p) {
            return str_replace('{site}', $s->id, $p);
        }
        return null;
    }

    public function put(Site $site): void
    {
        $this->sites[$site->id] = $site;
        $this->implicit = false;
    }

    public function remove(string $id): void
    {
        unset($this->sites[$id]);
        if ($this->default === $id) {
            $this->default = null;
        }
    }

    public function setDefault(?string $id): void
    {
        $this->default = $id !== null && isset($this->sites[$id]) ? $id : null;
    }

    public function save(): void
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('sites'));
        if ($this->default !== null) {
            $root->setAttribute('default', $this->default);
        }
        foreach ($this->hostPatterns as $p) {
            $root->appendChild($doc->createElement('host-pattern'))->appendChild($doc->createTextNode($p));
        }
        foreach ($this->sites as $s) {
            $e = $root->appendChild($doc->createElement('site'));
            $e->setAttribute('id', $s->id);
            $e->setAttribute('title', $s->title);
            $e->setAttribute('order', (string)$s->order);
            if ($s->lang !== '') {
                $e->setAttribute('lang', $s->lang);
            }
            if ($s->pdfLayout !== '') {
                $e->setAttribute('pdf-layout', $s->pdfLayout);
            }
            if ($s->theme !== '') {
                $e->setAttribute('theme', $s->theme);
            }
            if (!$s->pdfExport) {
                $e->setAttribute('pdf-export', 'off');
            }
            if ($s->review) {
                $e->setAttribute('review', 'on');
            }
            if (!$s->stats) {
                $e->setAttribute('stats', 'off');
            }
            if ($s->historyRole !== '') {
                $e->setAttribute('history', $s->historyRole);
            }
            if ($s->readRole !== Role::PUBLIC) {
                $e->setAttribute('read', $s->readRole);
            }
            if ($s->editRole !== Role::EDITOR) {
                $e->setAttribute('edit', $s->editRole);
            }
            if ($s->dir !== null) {
                $e->setAttribute('dir', $s->dir);
            }
            if ($s->description !== '') {
                $e->appendChild($doc->createElement('description'))->appendChild($doc->createTextNode($s->description));
            }
            foreach ($s->hosts as $h) {
                $e->appendChild($doc->createElement('host'))->appendChild($doc->createTextNode($h));
            }
            if ($s->hasRoleMappings()) {
                $r = $e->appendChild($doc->createElement('roles'));
                if ($s->roles->default !== '') {
                    $r->setAttribute('default', $s->roles->default);
                }
                if ($s->roles->anonymous !== '') {
                    $r->setAttribute('anonymous', $s->roles->anonymous);
                }
                foreach ($s->roles->users as $name => $role) {
                    $u = $r->appendChild($doc->createElement('user'));
                    $u->setAttribute('name', $name);
                    $u->setAttribute('role', $role);
                }
                foreach ($s->roles->groups as $name => $role) {
                    $g = $r->appendChild($doc->createElement('group'));
                    $g->setAttribute('name', $name);
                    $g->setAttribute('role', $role);
                }
            }
        }
        AtomicFile::write($this->file, (string)$doc->saveXML());
    }
}
