<?php
declare(strict_types=1);

namespace Pdocu\Util;

use DOMDocument;

/**
 * Hardened XML loading for descriptors and config files:
 *  - documents with a DOCTYPE are rejected (no entity expansion / "billion laughs", no XXE)
 *  - no network access, no entity substitution
 *  - size limit
 */
final class Xml
{
    public const MAX_BYTES = 2_000_000;

    public static function load(?string $xml): ?DOMDocument
    {
        if ($xml === null || $xml === '' || strlen($xml) > self::MAX_BYTES) {
            return null;
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            return null;
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
        return $ok && $doc->documentElement !== null ? $doc : null;
    }
}
