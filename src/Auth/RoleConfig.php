<?php
declare(strict_types=1);

namespace Pdocu\Auth;

use DOMDocument;
use Pdocu\Util\AtomicFile;

/**
 * config/roles.xml:
 * <roles default="reader" anonymous="public">
 *   <user name="jdoe" role="admin"/>
 *   <group name="CN=Docs-Editors,OU=Groups,DC=corp,DC=lu" role="editor"/>
 * </roles>
 */
final class RoleConfig
{
    /** role for authenticated users without any mapping */
    public string $default = Role::READER;
    /** role for unauthenticated visitors */
    public string $anonymous = Role::PUBLIC;
    /** @var array<string,string> username => role */
    public array $users = [];
    /** @var array<string,string> group DN or CN => role */
    public array $groups = [];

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
            if ($name !== '' && Role::isValid($u->getAttribute('role'))) {
                $c->users[$name] = $u->getAttribute('role');
            }
        }
        foreach ($root->getElementsByTagName('group') as $g) {
            $name = trim($g->getAttribute('name') ?: $g->getAttribute('dn'));
            if ($name !== '' && Role::isValid($g->getAttribute('role'))) {
                $c->groups[$name] = $g->getAttribute('role');
            }
        }
        return $c;
    }

    public function save(string $file): void
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('roles'));
        $root->setAttribute('default', $this->default);
        $root->setAttribute('anonymous', $this->anonymous);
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
