<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Extractors;

use DOMElement;
use DOMNode;
use DOMXPath;

/** Consultas XPath con tipos claros para los lectores de Word y de páginas web. */
final class Xml
{
    public static function first(DOMXPath $xp, string $query, ?DOMNode $context = null): ?DOMNode
    {
        $list = $xp->query($query, $context);
        $node = $list === false ? null : $list->item(0);

        return $node instanceof DOMNode ? $node : null;
    }

    /** @return list<DOMElement> */
    public static function elements(DOMXPath $xp, string $query, ?DOMNode $context = null): array
    {
        $list = $xp->query($query, $context);
        $out = [];
        if ($list !== false) {
            foreach ($list as $node) {
                if ($node instanceof DOMElement) {
                    $out[] = $node;
                }
            }
        }

        return $out;
    }

    public static function text(DOMXPath $xp, string $query, ?DOMNode $context = null): string
    {
        return trim((string) self::first($xp, $query, $context)?->textContent);
    }
}
