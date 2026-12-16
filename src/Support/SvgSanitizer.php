<?php

namespace Treconyl\ApexFinder\Support;

/** Strict allow-list SVG rewrite, used only when config apexfinder.allow_svg is true. Returns null when the file is unusable. */
final class SvgSanitizer
{
    private const ELEMENTS = [
        'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'defs',
        'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'use', 'title', 'desc', 'symbol', 'pattern',
    ];

    private const ATTRIBUTES = [
        'id', 'class', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height', 'd', 'points',
        'viewbox', 'preserveaspectratio', 'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap',
        'stroke-linejoin', 'stroke-dasharray', 'stroke-opacity', 'opacity', 'transform', 'offset', 'stop-color', 'stop-opacity',
        'gradientunits', 'gradienttransform', 'clip-path', 'clip-rule', 'mask', 'font-family', 'font-size', 'font-weight',
        'text-anchor', 'dominant-baseline', 'xmlns', 'version', 'href', 'xlink:href', 'xmlns:xlink', 'patternunits',
    ];

    public static function clean(string $svg): ?string
    {
        // DTDs carry entity expansion (billion laughs) and external entities (XXE): refuse outright.
        if (stripos($svg, '<!DOCTYPE') !== false || stripos($svg, '<!ENTITY') !== false) {
            return null;
        }
        $doc = new \DOMDocument;
        if (! @$doc->loadXML($svg, LIBXML_NONET) || strtolower($doc->documentElement?->localName ?? '') !== 'svg') {
            return null;
        }
        self::walk($doc->documentElement);

        return $doc->saveXML($doc->documentElement) ?: null;
    }

    private static function walk(\DOMElement $el): void
    {
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof \DOMElement && in_array(strtolower($child->localName), self::ELEMENTS, true)) {
                self::walk($child);
            } elseif (! $child instanceof \DOMText || $child instanceof \DOMCdataSection) {
                // Unknown elements (script, foreignObject, style, a, image...), comments, CDATA and processing instructions go.
                $el->removeChild($child);
            }
        }
        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            $value = trim($attr->value);
            $bad = ! in_array($name, self::ATTRIBUTES, true)
                || (str_ends_with($name, 'href') && ! str_starts_with($value, '#')) // only same-document references
                || preg_match('/url\s*\(\s*[^#\s)]/i', $value); // url(...) only to local fragments
            if ($bad) {
                $el->removeAttributeNode($attr);
            }
        }
    }
}
