<?php
declare(strict_types=1);

namespace Pdocu\Site;

use Pdocu\Auth\Role;
use Pdocu\Auth\RoleConfig;

/**
 * A site is an independent documentation space (project, product, software …)
 * with its own content tree, history, search index, locks and optional role mapping.
 */
final class Site
{
    /** @var list<string> host names / patterns ("erp.docs.example.com", "erp.*") */
    public array $hosts = [];
    public string $title = '';
    public string $description = '';
    /** default UI language for this site ('' = global default) */
    public string $lang = '';
    /** minimum role to see the site at all / to edit anything in it */
    public string $readRole = Role::PUBLIC;
    public string $editRole = Role::EDITOR;
    /** site specific user/group → role mappings (added to the global roles.xml) */
    public RoleConfig $roles;
    /** storage directory relative to data_dir; null = "sites/<id>" */
    public ?string $dir = null;
    public int $order = 100;
    /** default PDF layout id for exports ('' = global default layout) */
    public string $pdfLayout = '';
    /** theme id ('' = global theme from Admin → Settings) */
    public string $theme = '';
    /** PDF export offered on this site */
    public bool $pdfExport = true;
    /** minimum role to see the page history ('' = everyone who can read the page) */
    public string $historyRole = '';
    /** changes by editors wait for approval by a site admin */
    public bool $review = false;
    /** anonymous page view / search statistics */
    public bool $stats = true;
    /** a frozen documentation version of the site (read-only), '' = the live content */
    public string $version = '';
    /** label of that version ("2.1", "Version 2.1 (LTS)") */
    public string $versionLabel = '';

    public function __construct(public readonly string $id)
    {
        $this->roles = new RoleConfig();
        $this->roles->default = '';
        $this->roles->anonymous = '';
    }

    public function title(): string
    {
        return $this->title !== '' ? $this->title : $this->id;
    }

    public function dataDir(string $dataRoot): string
    {
        $rel = $this->dir ?? 'sites/' . $this->id;
        return rtrim($dataRoot, '/\\') . ($rel === '' ? '' : '/' . trim($rel, '/\\'));
    }

    /** May this role see page histories (revisions, differences, restore)? */
    public function historyVisibleTo(string $role): bool
    {
        return $this->historyRole === '' || Role::atLeast($role, $this->historyRole);
    }

    /**
     * The read-only view of a frozen version: same id, roles and settings, its own storage
     * below <site>/versions/<slug>/ (content, search index).
     */
    public function asVersion(string $slug, string $label): self
    {
        $v = clone $this;
        $v->roles = clone $this->roles;
        $v->dir = ($this->dir ?? 'sites/' . $this->id) . '/versions/' . $slug;
        $v->version = $slug;
        $v->versionLabel = $label;
        $v->review = false;
        $v->stats = false;
        return $v;
    }

    public function isVersion(): bool
    {
        return $this->version !== '';
    }

    public function hasRoleMappings(): bool
    {
        return $this->roles->users !== [] || $this->roles->groups !== [] || $this->roles->default !== '' || $this->roles->anonymous !== '';
    }
}
