<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use DOMDocument;
use Pdocu\Util\AtomicFile;

/**
 * Role mapping, used twice:
 *
 *  - config/roles.xml (global): the superadmins, plus the fallback roles for sites that set none:
 *      <roles default="reader" anonymous="public">
 *        <user name="jdoe" role="superadmin"/>
 *        <group name="Docs-Admins" role="superadmin"/>
 *      </roles>
 *    Older files may still map users / groups to reader, editor or admin. "admin" there always meant
 *    "admin of everything" and is read as superadmin; reader / editor entries still apply to every
 *    site until they are moved into the sites (Admin → Superadmins → Move to the sites).
 *
 *  - the <roles> element of a site in sites.xml: user / group → site role (read by SiteRegistry).
 */
final class RoleConfig
{
    /** role for authenticated users without any mapping */
    public string $default = Role::READER;
    /** role for unauthenticated visitors */
    public string $anonymous = Role::PUBLIC;
    /** @var array<string,string> username => role (global file: legacy entries for all sites) */
    public array $users = [];
    /** @var array<string,string> group DN or CN => role (global file: legacy entries for all sites) */
    public array $groups = [];
    /** @var list<string> superadmin user names (global file only) */
    public array $superUsers = [];
    /** @var list<string> superadmin group DNs or CNs (global file only) */
    public array $superGroups = [];

    public static function load(string $file): self
    {
        $c = new self();
        $xml = AtomicFile::read($file);
        if ($xml === null) {
            return $c;
        }
        $doc = \Pdocu\Util\Xml::load($xml);
        if ($doc === null) {
            return $c;
        }
        $root = $doc->documentElement;
        if ($root === null) {
            return $c;
        }
        if (Role::isValid($root->getAttribute('default'))) {
            $c->default = $root->getAttribute('default');
        }
        if (Role::isValid($root->getAttribute('anonymous'))) {
            $c->anonymous = $root->getAttribute('anonymous');
        }
        foreach ($root->getElementsByTagName('user') as $u) {
            $name = mb_strtolower(trim($u->getAttribute('name')));
            $role = $u->getAttribute('role');
            if ($name === '') {
                continue;
            }
            if ($role === Role::SUPERADMIN || $role === Role::ADMIN) {
                $c->superUsers[] = $name;
            } elseif (Role::isValid($role)) {
                $c->users[$name] = $role;
            }
        }
        foreach ($root->getElementsByTagName('group') as $g) {
            $name = trim($g->getAttribute('name') ?: $g->getAttribute('dn'));
            $role = $g->getAttribute('role');
            if ($name === '') {
                continue;
            }
            if ($role === Role::SUPERADMIN || $role === Role::ADMIN) {
                $c->superGroups[] = $name;
            } elseif (Role::isValid($role)) {
                $c->groups[$name] = $role;
            }
        }
        $c->superUsers = array_values(array_unique($c->superUsers));
        $c->superGroups = array_values(array_unique($c->superGroups));
        return $c;
    }

    /** Still holds per-user / per-group mappings that apply to every site (older installations)? */
    public function hasLegacyMappings(): bool
    {
        return $this->users !== [] || $this->groups !== [];
    }

    public function save(string $file): void
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('roles'));
        $root->setAttribute('default', $this->default);
        $root->setAttribute('anonymous', $this->anonymous);
        $root->appendChild($doc->createComment(' superadmins: admin on every site, manage the whole installation;'
            . ' all other role mappings are set per site (Admin → Roles & access) '));
        $super = array_values(array_unique($this->superUsers));
        sort($super);
        foreach ($super as $name) {
            $e = $root->appendChild($doc->createElement('user'));
            $e->setAttribute('name', $name);
            $e->setAttribute('role', Role::SUPERADMIN);
        }
        foreach (array_values(array_unique($this->superGroups)) as $name) {
            $e = $root->appendChild($doc->createElement('group'));
            $e->setAttribute('name', $name);
            $e->setAttribute('role', Role::SUPERADMIN);
        }
        ksort($this->users);
        foreach ($this->users as $name => $role) {
            $e = $root->appendChild($doc->createElement('user'));
            $e->setAttribute('name', $name);
            $e->setAttribute('role', $role);
        }
        foreach ($this->groups as $name => $role) {
            $e = $root->appendChild($doc->createElement('group'));
            $e->setAttribute('name', $name);
            $e->setAttribute('role', $role);
        }
        AtomicFile::write($file, (string)$doc->saveXML());
    }
}
