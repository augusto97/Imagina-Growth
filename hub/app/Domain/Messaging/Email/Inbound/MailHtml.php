<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\HTMLElement;
use Dom\Node;
use Dom\Text;

/**
 * El HTML de un correo, listo para «Ver el correo original» (0.96.0, docs/diseno/correo-que-entra.md §4). Lo escribió cualquiera, así que aquí
 * no se quita lo malo: se arma una página nueva solo con lo conocido. Pasan las etiquetas y los atributos que dan forma; lo que corre, pide,
 * envía o trae algo de afuera no está en la lista. Se lee con el mismo analizador que usan los navegadores (HTML5), para que no haya dos
 * maneras de entender una etiqueta mal cerrada.
 *
 * Es la primera de tres barreras: además la página lleva su propia política (`CSP`), que no deja correr ni pedir nada, y se pinta en un
 * marco aislado (`sandbox`), sin acceso a la app ni a su sesión.
 *
 * - **Nada de afuera** hasta que la persona lo pida (`$images`): quien lo mandó sabría que lo abrieron. Y ni así las imágenes de un punto,
 *   que solo sirven para eso.
 * - **Un enlace dice a dónde va** si sus palabras nombran otro sitio.
 */
final class MailHtml
{
    /** Con las que se arma una página de correo. Las demás se quitan y su contenido se queda. */
    private const TAGS = ['a', 'abbr', 'address', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'dd', 'del', 'dfn', 'dir', 'div',
        'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i', 'img', 'ins', 'kbd', 'li', 'main', 'mark', 'ol', 'p', 'pre', 'q', 's', 'samp', 'section',
        'small', 'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'wbr'];

    /** Estas se van con todo lo que traen adentro. */
    private const GONE = ['applet', 'audio', 'base', 'canvas', 'dialog', 'embed', 'frame', 'frameset', 'head', 'iframe', 'input', 'link', 'math', 'meta', 'noembed', 'noframes', 'noscript', 'object', 'option', 'param',
        'portal', 'script', 'select', 'slot', 'source', 'style', 'svg', 'template', 'textarea', 'title', 'track', 'video', 'xml', 'xmp'];

    private const ATTRIBUTES = ['align', 'alt', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'class', 'color', 'cols', 'colspan', 'dir', 'face', 'height', 'hspace', 'id', 'lang', 'nowrap', 'rows', 'rowspan', 'size', 'span',
        'start', 'style', 'title', 'type', 'valign', 'value', 'vspace', 'width'];

    private const LINKS = '/^(?:https?:\/\/|mailto:|tel:)/i';

    /** Las fotos que un navegador pinta sin correr nada. Un SVG puede traer un programa. */
    private const PICTURES = '#^data:image/(?:png|jpe?g|gif|webp|bmp);base64,[a-z0-9+/=\s]+$#i';

    /** Donde iba una imagen de afuera que no se ha cargado. */
    private const PLACE = 'display:inline-block;padding:4px 8px;border:1px dashed #b8b8c0;border-radius:6px;color:#5f5f6b;background:#fafafa;font:12px/1.4 sans-serif';

    /** Con `!important` en la etiqueta: los estilos del correo no lo pueden esconder. */
    private const WARNING = 'all:revert!important;display:inline!important;visibility:visible!important;opacity:1!important;color:#b42318!important;font:600 12px/1.4 system-ui,Arial,sans-serif!important';

    private const DEPTH = 400;

    private int $outside = 0;

    /**
     * @param  array<string, string>  $inside  las imágenes que venían dentro del correo: su nombre («cid:…») y su contenido como `data:`
     * @param  bool  $images  cargar también las de afuera
     */
    private function __construct(private readonly array $inside, private readonly bool $images, private readonly bool $marks) {}

    /**
     * @param  array<string, string>  $inside
     * @param  bool  $marks  decir a dónde va un enlace que nombra otro sitio
     * @return array{html: string, outside: int} la página entera y cuántas imágenes de afuera tiene
     */
    public static function page(string $html, array $inside = [], bool $images = false, bool $marks = true): array
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html>'.mb_scrub($html, 'UTF-8'), LIBXML_NOERROR, 'UTF-8');
        $self = new self(array_change_key_case($inside), $images, $marks);
        $css = '';
        foreach ($doc->getElementsByTagName('style') as $style) {
            // El de un SVG no es del correo.
            $css .= $style instanceof HTMLElement ? $self->css($style->textContent ?? '')."\n" : '';
        }
        $body = $doc->body;
        $inner = $body !== null ? $self->inside($body, 0) : '';
        $look = $body !== null ? $self->attributes($body, ['bgcolor', 'style', 'dir', 'lang', 'class', 'id']) : '';

        return ['html' => '<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="'.self::policy($images).'"><meta name="referrer" content="no-referrer">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1"><style>:root{color-scheme:light}body{margin:0;padding:16px;background:#fff;color:#1f2328;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;overflow-wrap:anywhere}'
            .'img{max-width:100%;height:auto}table{max-width:100%}pre{white-space:pre-wrap}</style>'.($css !== '' ? '<style>'.$css.'</style>' : '').'</head><body'.$look.'>'.$inner.'</body></html>', 'outside' => $self->outside];
    }

    /** Lo que puede hacer la página: pintarse, y nada más. Ni correr, ni enviar, ni pedir algo de afuera (las fotos, si la persona las pidió). */
    public static function policy(bool $images): string
    {
        return "default-src 'none'; style-src 'unsafe-inline'; img-src data:".($images ? ' https:' : '')."; form-action 'none'; base-uri 'none'";
    }

    private function inside(Node $node, int $depth): string
    {
        $out = '';
        foreach ($depth < self::DEPTH ? $node->childNodes : [] as $child) {
            if ($child instanceof Text) {
                $out .= self::e($child->data);
            } elseif ($child instanceof HTMLElement) {
                $out .= $this->element($child, $depth);
            }
            // Un comentario, un SVG o una fórmula no pasan.
        }

        return $out;
    }

    private function element(HTMLElement $el, int $depth): string
    {
        $tag = strtolower($el->localName);
        if (in_array($tag, self::GONE, true)) {
            return '';
        }
        if ($tag === 'img') {
            return $this->image($el);
        }
        $inner = $this->inside($el, $depth + 1);
        if (! in_array($tag, self::TAGS, true)) {
            return $inner;
        }
        if ($tag === 'a') {
            return $this->link($el, $inner);
        }
        $open = '<'.$tag.$this->attributes($el).'>';

        return in_array($tag, ['br', 'hr', 'wbr', 'col'], true) ? $open : $open.$inner.'</'.$tag.'>';
    }

    /** @param  list<string>|null  $only */
    private function attributes(Element $el, ?array $only = null): string
    {
        $out = '';
        foreach ($only ?? self::ATTRIBUTES as $name) {
            $value = $el->getAttribute($name);
            if ($value === null) {
                continue;
            }
            $value = $name === 'style' ? $this->css($value) : $value;
            $out .= $value === '' && $name !== 'alt' ? '' : ' '.$name.'="'.self::e($value).'"';
        }

        return $out;
    }

    private function image(HTMLElement $img): string
    {
        // Sin espacios ni letras de control: el navegador las ignora dentro de una dirección.
        $src = (string) preg_replace('/[\x00-\x20\x7F]+/', '', (string) $img->getAttribute('src'));
        $rest = $this->attributes($img);
        if (stripos($src, 'cid:') === 0) {
            $src = $this->inside[strtolower(rawurldecode(substr($src, 4)))] ?? $this->inside[strtolower(substr($src, 4))] ?? '';

            return $src !== '' ? '<img src="'.self::e($src).'"'.$rest.'>' : '';
        }
        if (preg_match(self::PICTURES, $src) === 1) {
            return '<img src="'.self::e($src).'"'.$rest.'>';
        }
        if (preg_match('#^(?:https?:)?//#i', $src) !== 1 || self::isDot($img)) {
            return '';
        }
        $this->outside++;
        if (! $this->images) { // en su lugar, qué dice que es
            $alt = trim((string) $img->getAttribute('alt'));

            return '<span style="'.self::PLACE.'">'.self::e($alt !== '' ? mb_substr($alt, 0, 120) : (string) __('Imagen')).'</span>';
        }

        return '<img src="'.self::e((string) preg_replace('#^(?:https?:)?//#i', 'https://', $src)).'" referrerpolicy="no-referrer"'.$rest.'>';
    }

    /** ¿Es el punto invisible que avisa que se abrió? */
    private static function isDot(HTMLElement $img): bool
    {
        foreach (['width', 'height'] as $side) {
            $size = $img->getAttribute($side);
            $size = is_numeric(rtrim((string) $size, 'px')) ? (float) rtrim((string) $size, 'px')
                : (preg_match('/(?:^|;)\s*(?:max-)?'.$side.'\s*:\s*([\d.]+)px/i', (string) $img->getAttribute('style'), $m) === 1 ? (float) $m[1] : null);
            if ($size !== null && $size <= 3) {
                return true;
            }
        }

        return preg_match('/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden|opacity\s*:\s*0(?:\.0+)?\s*(?:;|$|!))/i', (string) $img->getAttribute('style')) === 1;
    }

    private function link(HTMLElement $a, string $inner): string
    {
        $url = (string) preg_replace('/[\x00-\x20\x7F]+/', '', (string) $a->getAttribute('href'));
        if (preg_match(self::LINKS, $url) !== 1) {
            return $a->getAttribute('style') !== null ? '<span'.$this->attributes($a, ['class', 'style']).'>'.$inner.'</span>' : $inner;
        }
        $to = self::elsewhere((string) $a->textContent, $url);

        return '<a href="'.self::e($url).'" target="_blank" rel="noopener noreferrer nofollow" title="'.self::e($url).'"'.$this->attributes($a, ['class', 'style', 'dir', 'lang']).'>'.$inner.'</a>'
            .($to !== null && $this->marks ? ' <span style="'.self::WARNING.'">('.self::e((string) __('va a :site', ['site' => $to])).')</span>' : '');
    }

    /** El sitio al que va un enlace, si sus palabras nombran otro: «www.mibanco.com» que lleva a otra parte. */
    public static function elsewhere(string $words, string $url): ?string
    {
        $to = self::host($url);
        $words = trim((string) preg_replace('/[\x{200B}-\x{200F}\x{2060}\x{FEFF}\x{00AD}]/u', '', $words));
        if ($to === null || preg_match('#^(?:https?://)?((?:[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?\.)+\p{L}{2,})(?:[/:?\#]\S*)?$#iu', $words, $m) !== 1) {
            return null;
        }
        $said = (string) preg_replace('/^www\./', '', mb_strtolower($m[1]));

        return $said === $to || str_ends_with($to, '.'.$said) || str_ends_with($said, '.'.$to) ? null : $to;
    }

    /** El sitio de una dirección, sin «www.»; null si no es de una página. */
    public static function host(string $url): ?string
    {
        $host = preg_match('#^https?://#i', $url) === 1 ? parse_url($url, PHP_URL_HOST) : null;

        return is_string($host) && $host !== '' ? (string) preg_replace('/^www\./', '', mb_strtolower($host)) : null;
    }

    /** Los estilos, sin lo que trae algo de afuera, corre o se pone encima de lo demás (un enlace invisible sobre todo el correo). */
    private function css(string $css): string
    {
        // Con barras se puede escribir «url(» de mil maneras, y con comentarios partirla en dos.
        $css = (string) preg_replace('#/\*.*?(?:\*/|$)#s', ' ', str_replace(['\\', '<', "\0"], '', $css));
        $css = (string) preg_replace('/@(?:import|charset|namespace)\b[^;{}]*(?:;|$)/i', '', $css);
        $css = (string) preg_replace_callback('/(?:url|image-set|image|src|cross-fade|element)\s*\(\s*(["\']?)([^)]*?)\1\s*\)?/i',
            fn (array $m): string => $this->images && preg_match('#^url#i', $m[0]) === 1 && preg_match('#^(?:https?:)?//[^\s"\'()]+$#i', $m[2]) === 1 ? 'url("'.preg_replace('#^(?:https?:)?//#i', 'https://', $m[2]).'")' : 'none', $css);

        return trim((string) preg_replace(['/(?<![\w-])position\s*:\s*[\w-]+/i', '/(?:expression|-moz-binding|behaviou?r)\s*[:(][^;}]*/i'], ['position:static', ''], $css));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
