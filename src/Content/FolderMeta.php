<?php
declare(strict_types=1);

namespace Pdocu\Content;

use DOMDocument;

/**
 * Folder metadata stored in "_folder.xml" inside a content folder.
 */
final class FolderMeta
{
    public string $title = '';
    public int $order = 100;
    public ?string $aclRead = null;
    public ?string $aclEdit = null;
    /** approvals a change in this folder (and below) needs; 0 = inherit / site rules */
    public int $approvals = 0;

    public static function fromXml(string $xml): self
    {
        $m = new self();
        $doc = \Pdocu\Util\Xml::load($xml);
        if ($doc === null) {
            return $m;
        }
        $x = simplexml_import_dom($doc);
        if ($x === null) {
            return $m;
        }
        $m->title = trim((string)($x->title ?? ''));
        if (isset($x->order)) {
            $m->order = (int)$x->order;
        }
        if (isset($x->approvals)) {
            $m->approvals = max(0, min(3, (int)$x->approvals));
        }
        if (isset($x->acl)) {
            $m->aclRead = trim((string)$x->acl->read) ?: null;
            $m->aclEdit = trim((string)$x->acl->edit) ?: null;
        }
        return $m;
    }

    public function toXml(): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('folder'));
        $root->appendChild($doc->createElement('title'))->appendChild($doc->createTextNode($this->title));
        $root->appendChild($doc->createElement('order', (string)$this->order));
        if ($this->approvals > 0) {
            $root->appendChild($doc->createElement('approvals', (string)$this->approvals));
        }
        if ($this->aclRead !== null || $this->aclEdit !== null) {
            $acl = $root->appendChild($doc->createElement('acl'));
            if ($this->aclRead !== null) {
                $acl->appendChild($doc->createElement('read', $this->aclRead));
            }
            if ($this->aclEdit !== null) {
                $acl->appendChild($doc->createElement('edit', $this->aclEdit));
            }
        }
        return (string)$doc->saveXML();
    }
}
