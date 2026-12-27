<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Feed\Reader;

use App\Domain\Commerce\Feed\FeedProblem;
use Generator;
use XMLReader;

/**
 * Los productos de un XML, uno por uno y sin cargarlo entero (0.95.0): los `item` de un RSS y los `entry` de un Atom. No sale a la red ni resuelve
 * entidades, y con un `<!DOCTYPE` ni sigue (`FeedItems` ya lo rechazó; aquí se vuelve a mirar por si iba más adelante).
 */
final class XmlItems
{
    private const SHOPIFY_NS = 'http://jadedpixel.com/-/spec/shopify';

    /** El nombre que Shopify le pone a la única variante de un producto sin opciones. */
    private const ONLY_VARIANT = 'default title';

    public function __construct(private readonly string $path, private readonly bool $shopify) {}

    /** @return Generator<int, array<string, string>> */
    public function each(): Generator
    {
        $before = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $xml = XMLReader::open($this->path, null, LIBXML_NONET | LIBXML_COMPACT);
        if (! $xml instanceof XMLReader) {
            libxml_use_internal_errors($before);
            throw new FeedProblem('unreadable');
        }
        $complete = false;
        try {
            while (@$xml->read()) {
                if ($xml->nodeType === XMLReader::DOC_TYPE || $xml->nodeType === XMLReader::ENTITY_REF || $xml->nodeType === XMLReader::ENTITY) {
                    throw new FeedProblem('unsafe_file');
                }
                $complete = $complete || ($xml->depth === 0 && ($xml->nodeType === XMLReader::END_ELEMENT || ($xml->nodeType === XMLReader::ELEMENT && $xml->isEmptyElement)));
                if ($xml->nodeType === XMLReader::ELEMENT && ($xml->localName === 'item' || $xml->localName === 'entry') && ! $xml->isEmptyElement) {
                    if ($this->shopify) {
                        yield from $this->shopifyProduct($xml);
                    } elseif (($item = $this->item($xml)) !== []) {
                        yield $item;
                    }
                }
            }
            $error = libxml_get_last_error();
            // En un archivo cortado, el lector de libxml 2.9 cierra solo lo que quedó abierto, como si estuviera completo: lo delata el error.
            if (! $complete || ($error !== false && $error->level === LIBXML_ERR_FATAL)) {
                throw new FeedProblem('broken', $error !== false && $error->line > 0 ? ['line' => $error->line] : []);
            }
        } finally {
            $xml->close();
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    /**
     * Un producto de Google: los que llevan `g:` mandan sobre los del RSS, y lo que va adentro de otro dato (el precio del envío) no es suyo.
     *
     * @return array<string, string>
     */
    private function item(XMLReader $xml): array
    {
        $google = $plain = [];
        foreach ($this->children($xml) as $_) {
            $g = $xml->prefix === 'g' || str_contains($xml->namespaceURI, 'base.google.com') || str_starts_with($xml->name, 'g:');
            $field = FeedFields::of($g && str_starts_with($xml->localName, 'g:') ? substr($xml->localName, 2) : $xml->localName);
            if ($field === null || isset(($g ? $google : $plain)[$field])) {
                continue;
            }
            $value = $field === 'link' ? $this->link($xml) : $xml->readString();
            if ($value !== null && trim($value) !== '') {
                $g ? $google[$field] = FeedFields::cut($field, $value) : $plain[$field] = FeedFields::cut($field, $value);
            }
        }
        $item = $google + $plain;
        if (! isset($item['id']) && isset($item['guid'])) {
            $item['id'] = $item['guid'];
        }
        unset($item['guid']);

        return $item;
    }

    /**
     * Una entrada de Shopify: sus variantes, cada una como un producto del mismo grupo. Sus precios y sus nombres van con el nombre de Shopify, la
     * foto va dentro del resumen y no trae existencias.
     *
     * @return Generator<int, array<string, string>>
     */
    private function shopifyProduct(XMLReader $xml): Generator
    {
        $base = [];
        $tags = $variants = [];
        foreach ($this->children($xml) as $_) {
            if ($xml->namespaceURI === self::SHOPIFY_NS) {
                match ($xml->localName) {
                    'type' => $base['category'] = FeedFields::cut('category', $xml->readString()),
                    'vendor' => $base['brand'] = FeedFields::cut('brand', $xml->readString()),
                    'tag' => $tags[] = trim($xml->readString()),
                    'variant' => $variants[] = $this->variant($xml),
                    default => null,
                };
            } elseif ($xml->localName === 'link') {
                $base['link'] ??= (string) $this->link($xml);
            } elseif ($xml->localName === 'id' || $xml->localName === 'title') {
                $base[$xml->localName] = FeedFields::cut($xml->localName, $xml->readString());
            } elseif ($xml->localName === 'summary' || $xml->localName === 'content') {
                $html = $xml->readString();
                $base['image'] = preg_match('/<img\b[^>]*\bsrc\s*=\s*["\']([^"\']+)["\']/i', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5) : '';
                // Lo de arriba repite la marca, el tipo y el precio.
                $base['description'] = FeedFields::cut('description', (string) preg_replace('~^.*?<strong>\s*(?:Price|Precio)\s*:?\s*</strong>.*?</p>(?:\s*</div>)?~is', '', $html));
            }
        }
        $id = preg_match('/(\d+)\D*$/', $base['id'] ?? '', $m) === 1 ? $m[1] : ($base['id'] ?? '');
        $base = ['id' => $id, 'tags' => implode(', ', array_filter($tags))] + $base;
        $variants = $variants ?: [[]];
        $used = [];
        foreach ($variants as $n => $variant) {
            $title = $variant['title'] ?? '';
            $item = ['price' => $variant['price'] ?? '', 'currency' => $variant['currency'] ?? '', 'sku' => $variant['sku'] ?? ''] + $base;
            if (count($variants) > 1) {
                // El id de la variante a veces es el del producto: se distingue por él, por su referencia o por su nombre.
                $own = preg_match('/variant[=\/](\d+)/', $variant['id'] ?? '', $m) === 1 ? $m[1] : (preg_match('/(\d+)\D*$/', $variant['id'] ?? '', $m) === 1 && $m[1] !== $id ? $m[1] : ($item['sku'] !== '' ? $item['sku'] : $title));
                $key = $own === '' || isset($used[$own]) ? $own.'#'.$n : $own;
                $used[$key] = true;
                $item = ['id' => $id.'-'.$key, 'group' => $id, 'variant' => $title] + $item;
            }
            $item = array_filter($item, fn (string $v): bool => $v !== '');
            if (strtolower($item['variant'] ?? '') === self::ONLY_VARIANT) {
                unset($item['variant']);
            }
            yield $item;
        }
    }

    /** @return array<string, string> */
    private function variant(XMLReader $xml): array
    {
        $out = [];
        foreach ($this->children($xml) as $_) {
            $name = $xml->localName;
            if (! in_array($name, ['id', 'title', 'price', 'sku'], true)) {
                continue;
            }
            if ($name === 'price') {
                $out['currency'] = trim((string) $xml->getAttribute('currency'));
            }
            $out[$name] = FeedFields::cut($name, $xml->readString());
        }

        return $out;
    }

    /** En un RSS el enlace es el texto; en un Atom, el atributo `href` del que no diga otra cosa que `alternate`. */
    private function link(XMLReader $xml): ?string
    {
        $href = $xml->getAttribute('href');
        if ($href === null) {
            return $xml->readString();
        }

        return in_array($xml->getAttribute('rel'), [null, '', 'alternate'], true) ? $href : null;
    }

    /**
     * Deja el lector en cada dato de adentro, uno por uno, y al terminar en el cierre.
     *
     * @return Generator<int, true>
     */
    private function children(XMLReader $xml): Generator
    {
        $depth = $xml->depth;
        if ($xml->isEmptyElement) {
            return;
        }
        while (@$xml->read()) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->depth === $depth) {
                return;
            }
            if ($xml->nodeType === XMLReader::ENTITY_REF || $xml->nodeType === XMLReader::ENTITY) {
                throw new FeedProblem('unsafe_file');
            }
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->depth === $depth + 1) {
                yield true;
            }
        }
        // Se acabó antes de cerrar: está cortado, y lo que se leyó de este producto está a medias.
        $error = libxml_get_last_error();
        throw new FeedProblem('broken', $error !== false && $error->line > 0 ? ['line' => $error->line] : []);
    }
}
