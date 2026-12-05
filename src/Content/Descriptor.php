<?php
declare(strict_types=1);

namespace Pdocu\Content;

use DOMDocument;
use DOMElement;

/**
 * Page metadata stored in the sibling XML descriptor (page.md ↔ page.xml).
 */
final class Descriptor
{
    public const STATUSES = ['draft', 'published', 'archived'];

    public string $title = '';
    /** @var list<string> */
    public array $tags = [];
    public int $major = 1;
    public int $minor = 0;
    public int $revision = 0;
    public string $status = 'published';
    public string $createdBy = '';
    public string $createdAt = '';
    public string $modifiedBy = '';
    public string $modifiedAt = '';
    public string $comment = '';
    /** the change was marked as a minor edit (typo, formatting) */
    public bool $minorEdit = false;
    public ?string $aclRead = null;
    public ?string $aclEdit = null;
    /** sort position among siblings (lower first; 100 = default, then by title) */
    public int $order = 100;
    /** language of the page text ('' = the site's language) */
    public string $lang = '';
    /** translations: path of the original page ('' = not a translation) */
    public string $translationOf = '';
    /** revision of the original this translation is up to date with */
    public int $translationRev = 0;
    /** date (YYYY-MM-DD) by which the page should be checked again ('' = none) */
    public string $reviewDue = '';
    /**
     * Files attached to the page (stored in the folder's _media/).
     * @var list<array{file:string,name:string,size:int,by:string,at:string}>
     */
    public array $attachments = [];

    /** Attachment names, for the search index. */
    public function attachmentText(): string
    {
        return implode("
", array_column($this->attachments, 'name'));
    }

    public function setReviewDue(string $date): void
    {
        $date = trim($date);
        $this->reviewDue = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4)) ? $date : '';
    }

    /** The review date has passed (or is today). */
    public function reviewOverdue(?string $today = null): bool
    {
        return $this->reviewDue !== '' && $this->reviewDue <= ($today ?? date('Y-m-d'));
    }

    /** Language code: 2-3 letters, optional region ("de", "pt-br"); '' if invalid. */
    public static function validLang(string $lang): string
    {
        $lang = strtolower(trim($lang));
        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $lang) ? $lang : '';
    }

    public function versionLabel(): string
    {
        return sprintf('%d.%d', $this->major, $this->minor);
    }

    /** @param iterable<string>|string $tags */
    public function setTags(iterable|string $tags): void
    {
        if (is_string($tags)) {
            $tags = preg_split('/[,;]+/', $tags) ?: [];
        }
        $out = [];
        foreach ($tags as $t) {
            $t = trim(mb_strtolower((string)$t));
            $t = preg_replace('/\s+/u', '-', $t) ?? '';
            if ($t !== '' && mb_strlen($t) <= 50) {
                $out[$t] = true;
            }
        }
        $this->tags = array_keys($out);
    }

    public static function fromXml(string $xml): self
    {
        $d = new self();
        $doc = \Pdocu\Util\Xml::load($xml);
        if ($doc === null) {
            return $d;
        }
        $root = $doc->documentElement;
        if (!$root instanceof DOMElement) {
            return $d;
        }
        $d->title = self::text($root, 'title');
        $tags = [];
        foreach ($root->getElementsByTagName('tag') as $t) {
            $tags[] = $t->textContent;
        }
        $d->setTags($tags);
        if ($v = self::el($root, 'version')) {
            $d->major = (int)$v->getAttribute('major');
            $d->minor = (int)$v->getAttribute('minor');
            $d->revision = (int)$v->getAttribute('revision');
        }
        $status = self::text($root, 'status');
        $d->status = in_array($status, self::STATUSES, true) ? $status : 'published';
        if ($c = self::el($root, 'created')) {
            $d->createdBy = $c->getAttribute('by');
            $d->createdAt = $c->getAttribute('at');
        }
        if ($m = self::el($root, 'modified')) {
            $d->modifiedBy = $m->getAttribute('by');
            $d->modifiedAt = $m->getAttribute('at');
        }
        $d->comment = self::text($root, 'comment');
        $d->minorEdit = ($ce = self::el($root, 'comment')) !== null && $ce->getAttribute('minor') === '1';
        if (($o = self::text($root, 'order')) !== '' && is_numeric($o)) {
            $d->order = (int)$o;
        }
        $lang = self::text($root, 'language');
        $d->lang = preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/i', $lang) ? strtolower($lang) : '';
        if ($tr = self::el($root, 'translation')) {
            $of = trim($tr->getAttribute('of'));
            $d->translationOf = $of !== '' && PathGuard::isValid($of) ? $of : '';
            $d->translationRev = max(0, (int)$tr->getAttribute('rev'));
        }
        if ($rv = self::el($root, 'review')) {
            $d->setReviewDue($rv->getAttribute('due'));
        }
        if ($att = self::el($root, 'attachments')) {
            foreach ($att->getElementsByTagName('file') as $f) {
                $file = $f->getAttribute('name');
                if ($file === '') {
                    continue;
                }
                $d->attachments[] = [
                    'file' => $file,
                    'name' => trim($f->textContent) !== '' ? trim($f->textContent) : $file,
                    'size' => (int)$f->getAttribute('size'),
                    'by' => $f->getAttribute('by'),
                    'at' => $f->getAttribute('at'),
                ];
            }
        }
        if ($acl = self::el($root, 'acl')) {
            $d->aclRead = self::text($acl, 'read') ?: null;
            $d->aclEdit = self::text($acl, 'edit') ?: null;
        }
        return $d;
    }

    public function toXml(): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->appendChild($doc->createElement('page'));
        $root->appendChild($doc->createElement('title'))->appendChild($doc->createTextNode(self::x($this->title)));
        $tags = $root->appendChild($doc->createElement('tags'));
        foreach ($this->tags as $t) {
            $tags->appendChild($doc->createElement('tag'))->appendChild($doc->createTextNode(self::x($t)));
        }
        $v = $doc->createElement('version');
        $v->setAttribute('major', self::x((string)$this->major));
        $v->setAttribute('minor', self::x((string)$this->minor));
        $v->setAttribute('revision', self::x((string)$this->revision));
        $root->appendChild($v);
        $root->appendChild($doc->createElement('status'))->appendChild($doc->createTextNode(self::x($this->status)));
        $c = $doc->createElement('created');
        $c->setAttribute('by', self::x($this->createdBy));
        $c->setAttribute('at', self::x($this->createdAt));
        $root->appendChild($c);
        $m = $doc->createElement('modified');
        $m->setAttribute('by', self::x($this->modifiedBy));
        $m->setAttribute('at', self::x($this->modifiedAt));
        $root->appendChild($m);
        $ce = $root->appendChild($doc->createElement('comment'));
        $ce->appendChild($doc->createTextNode(self::x($this->comment)));
        if ($this->minorEdit) {
            $ce->setAttribute('minor', '1');
        }
        if ($this->order !== 100) {
            $root->appendChild($doc->createElement('order', (string)$this->order));
        }
        if ($this->lang !== '') {
            $root->appendChild($doc->createElement('language'))->appendChild($doc->createTextNode(self::x($this->lang)));
        }
        if ($this->translationOf !== '') {
            $tr = $doc->createElement('translation');
            $tr->setAttribute('of', self::x($this->translationOf));
            $tr->setAttribute('rev', (string)$this->translationRev);
            $root->appendChild($tr);
        }
        if ($this->reviewDue !== '') {
            $rv = $doc->createElement('review');
            $rv->setAttribute('due', $this->reviewDue);
            $root->appendChild($rv);
        }
        if ($this->attachments !== []) {
            $att = $root->appendChild($doc->createElement('attachments'));
            foreach ($this->attachments as $a) {
                $f = $doc->createElement('file');
                $f->setAttribute('name', self::x($a['file']));
                $f->setAttribute('size', self::x((string)$a['size']));
                $f->setAttribute('by', self::x($a['by']));
                $f->setAttribute('at', self::x($a['at']));
                $f->appendChild($doc->createTextNode(self::x($a['name'])));
                $att->appendChild($f);
            }
        }
        if ($this->aclRead !== null || $this->aclEdit !== null) {
            $acl = $root->appendChild($doc->createElement('acl'));
            if ($this->aclRead !== null) {
                $acl->appendChild($doc->createElement('read'))->appendChild($doc->createTextNode(self::x($this->aclRead)));
            }
            if ($this->aclEdit !== null) {
                $acl->appendChild($doc->createElement('edit'))->appendChild($doc->createTextNode(self::x($this->aclEdit)));
            }
        }
        return (string)$doc->saveXML();
    }

    /** Text that is safe in XML: valid UTF-8 without the control characters XML 1.0 forbids. */
    private static function x(string $s): string
    {
        $s = mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
        return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
    }

    private static function el(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $n) {
            if ($n instanceof DOMElement && $n->nodeName === $name) {
                return $n;
            }
        }
        return null;
    }

    private static function text(DOMElement $parent, string $name): string
    {
        return trim(self::el($parent, $name)?->textContent ?? '');
    }
}
