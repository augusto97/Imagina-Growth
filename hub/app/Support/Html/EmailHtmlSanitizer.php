<?php

declare(strict_types=1);

namespace App\Support\Html;

/**
 * **El** limpiador del HTML y el MJML de los correos (0.67.0, seguridad E1). El editor de correo (GrapesJS) pinta el
 * correo dentro de un iframe del mismo origen que el panel: un `<iframe srcdoc>`, un `onerror` o un `href="JavaScript:…"`
 * guardado en una plantilla corría con la sesión de quien la abría (el dueño), y el paquete de la agencia lo copiaba a
 * los negocios de sus clientes.
 *
 * Lista blanca, sin reescribir lo que ya está bien: recorre el texto como lo leería el navegador y deja **byte por byte**
 * lo permitido (el Liquid, los `mj-*`, los comentarios condicionales de Outlook y los espacios no cambian; un correo
 * limpio sale idéntico, `isClean`). Quita:
 *
 * - las etiquetas que ejecutan o incrustan otra página, con su contenido: `script`, `iframe`, `object`, `embed`,
 *   `applet`, `frameset`, `noscript`, `noembed`, `noframes`, `template`, `textarea`, `xmp`, `plaintext`, `select`,
 *   `svg` y `math` (en ellas el navegador lee el HTML de otra forma);
 * - las que no son de un correo (`embed`, `frame`, `form`, `input`, `base`, `button`…), dejando su texto;
 * - los atributos `on*`, `srcdoc`, `formaction`, un `http-equiv` que recarga o pone cookies, un `style` con
 *   `expression(`/`javascript:`/`-moz-binding`/`behavior:` y cualquier enlace (`href`, `src`, `background`,
 *   `…-url`…) con un esquema que no sea http, https, mailto, tel, sms, cid o una imagen en `data:` (se compara ya
 *   decodificado, en minúsculas y sin espacios ni caracteres de control: ` JavaScript&#58;…` tampoco pasa);
 * - un `<link>` que no sea una hoja de estilos por http(s), y un `<style>` con CSS que ejecuta código.
 *
 * Los comentarios quedan tal cual (son inertes; los condicionales de Outlook los lee Word, que no corre scripts), pero
 * terminan donde los termina el navegador (`-->` o `--!>`): lo que sigue se limpia.
 */
final class EmailHtmlSanitizer
{
    /** Se quitan con todo su contenido. */
    private const DROP_WITH_CONTENT = [
        'script', 'iframe', 'object', 'applet', 'frameset', 'noscript', 'noembed', 'noframes', 'template',
        'textarea', 'xmp', 'plaintext', 'select', 'svg', 'math', 'portal', 'fencedframe',
    ];

    /** Lo que nunca va en el proyecto guardado del editor (además de lo de `DROP_WITH_CONTENT`). */
    private const STATE_TAGS = ['embed', 'frame', 'base', 'link', 'meta', 'form', 'input', 'button', 'style'];

    /** Las etiquetas de un correo (más las `mj-*` de MJML y las de Office, `v:`, `o:`, `w:`, `x:`). */
    private const ALLOWED = [
        'html', 'head', 'body', 'meta', 'title', 'style', 'link', 'xml',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'col', 'colgroup',
        'div', 'span', 'p', 'br', 'hr', 'a', 'img', 'picture', 'source', 'map', 'area',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'del', 'ins', 'small', 'big',
        'sub', 'sup', 'font', 'center', 'blockquote', 'pre', 'code', 'tt', 'kbd', 'samp', 'var', 'q', 'cite', 'abbr',
        'mark', 'time', 'wbr', 'address', 'label', 'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'section', 'article', 'header', 'footer', 'main', 'nav', 'aside', 'figure', 'figcaption', 'details', 'summary',
        'mjml',
    ];

    /** Atributos que llevan una dirección (además de los que terminan en `-url`, `-src` o `-href`, como los de MJML). */
    private const URL_ATTRIBUTES = [
        'href', 'src', 'srcset', 'action', 'formaction', 'background', 'poster', 'data', 'cite', 'codebase', 'longdesc',
        'lowsrc', 'dynsrc', 'usemap', 'xlink:href', 'ping', 'manifest', 'profile', 'icon', 'archive', 'classid',
    ];

    private const DROP_ATTRIBUTES = ['srcdoc', 'formaction'];

    private const SAFE_SCHEMES = ['http', 'https', 'mailto', 'tel', 'sms', 'cid'];

    private const BAD_CSS = ['expression(', 'javascript:', 'vbscript:', '-moz-binding', 'behavior:', 'behaviour:'];

    /** Lo que el navegador ignora dentro de un enlace (espacios y controles) y lo que separa los atributos. */
    private const WS = " \t\n\f\r";

    public static function clean(?string $html): ?string
    {
        if ($html === null || $html === '' || ! str_contains($html, '<')) {
            return $html;
        }

        return self::markup($html);
    }

    public static function isClean(?string $html): bool
    {
        return self::clean($html) === $html;
    }

    /**
     * El proyecto guardado del editor (`editor_state`, JSON de GrapesJS) si no trae nada que corra en el lienzo; si no,
     * o si no es JSON, null. El editor ya no lo lee (abre siempre desde el MJML): se guarda solo si está limpio.
     */
    public static function editorState(?string $state): ?string
    {
        if ($state === null || trim($state) === '') {
            return null;
        }
        $data = json_decode($state, true);
        if (! is_array($data)) {
            return null;
        }

        return self::safeState($data) ? $state : null;
    }

    /** @param array<array-key, mixed> $node */
    private static function safeState(array $node): bool
    {
        foreach ($node as $key => $value) {
            $name = is_string($key) ? strtolower($key) : '';
            if ($name !== '' && (in_array($name, ['script', 'script-export', 'script-props', 'srcdoc', 'formaction'], true) || preg_match('/^on[a-z]/', $name) === 1)) {
                return false;
            }
            if (is_array($value)) {
                if (! self::safeState($value)) {
                    return false;
                }

                continue;
            }
            if (! is_string($value)) {
                continue;
            }
            if ($name === 'tagname' && in_array(strtolower(trim($value)), [...self::DROP_WITH_CONTENT, ...self::STATE_TAGS], true)) {
                return false;
            }
            if (str_contains($value, '<') && ! self::isClean($value)) {
                return false;
            }
            if (self::badScheme($value)) {
                return false;
            }
        }

        return true;
    }

    private static function markup(string $s): string
    {
        $out = '';
        $len = strlen($s);
        $i = 0;
        while ($i < $len) {
            $lt = strpos($s, '<', $i);
            if ($lt === false) {
                $out .= substr($s, $i);

                break;
            }
            $out .= substr($s, $i, $lt - $i);
            $i = $lt;
            $next = $s[$i + 1] ?? '';

            // Comentario: termina donde lo termina el navegador (`-->` o `--!>`); lo de adentro es inerte y queda tal cual
            // (los condicionales de Outlook, que solo lee Word, sin scripts).
            if (substr($s, $i, 4) === '<!--') {
                [$body, $close, $end] = self::comment($s, $i);
                $out .= '<!--'.$body.$close;
                $i = $end;

                continue;
            }
            // `<!DOCTYPE …>`, `<![endif]>` o una declaración `<?xml`: comentarios falsos hasta el primer `>` (inertes).
            if ($next === '!' || $next === '?') {
                $gt = strpos($s, '>', $i);
                $end = $gt === false ? $len : $gt + 1;
                $out .= substr($s, $i, $end - $i);
                $i = $end;

                continue;
            }
            $closing = $next === '/';
            $nameStart = $i + ($closing ? 2 : 1);
            if (! ctype_alpha($s[$nameStart] ?? '')) {
                // `< 3`, `</>`, `</ 3>`: texto o un comentario falso; no abre ninguna etiqueta.
                $out .= '<';
                $i++;

                continue;
            }
            $nameLen = strcspn($s, self::WS."/>\0", $nameStart);
            $rawName = substr($s, $nameStart, $nameLen);
            $name = strtolower($rawName);
            $tag = self::attributes($s, $nameStart + $nameLen);
            if ($tag === null) {
                // Sin `>` hasta el final: el navegador la descarta.
                break;
            }
            [$attributes, $tail, $end] = $tag;
            $i = $end;

            if ($closing) {
                if (self::allowed($name)) {
                    $out .= '</'.$rawName.'>';
                }

                continue;
            }
            if (in_array($name, self::DROP_WITH_CONTENT, true)) {
                $i = $name === 'plaintext' ? $len : self::afterClosing($s, $name, $i);

                continue;
            }
            if (! self::allowed($name)) {
                continue;
            }
            $kept = self::keptAttributes($name, $attributes);
            if ($kept === null) {
                continue;
            }
            $out .= '<'.$rawName.$kept.$tail;
            // `style` y `title`: su contenido es texto para el navegador hasta su cierre.
            if (in_array($name, ['style', 'title'], true)) {
                $close = self::closingAt($s, $name, $i);
                $content = substr($s, $i, $close - $i);
                $out .= $name === 'style' && self::badCss($content) ? '' : $content;
                $i = $close;
            }
        }

        return $out;
    }

    /**
     * El cuerpo de un comentario, cómo se cierra y dónde sigue.
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private static function comment(string $s, int $at): array
    {
        $start = $at + 4;
        if (($s[$start] ?? '') === '>') {
            return ['', '>', $start + 1];
        }
        if (substr($s, $start, 2) === '->') {
            return ['', '->', $start + 2];
        }
        $a = strpos($s, '-->', $start);
        $b = strpos($s, '--!>', $start);
        if ($a === false && $b === false) {
            return [substr($s, $start), '', strlen($s)];
        }
        if ($b !== false && ($a === false || $b < $a)) {
            // `--!>` también cierra; sale como `-->`.
            return [substr($s, $start, $b - $start), '-->', $b + 4];
        }

        return [substr($s, $start, (int) $a - $start), '-->', (int) $a + 3];
    }

    /**
     * Los atributos de una etiqueta como los lee el navegador (respetando las comillas) hasta su `>`.
     *
     * @return array{0: list<array{raw: string, name: string, value: string|null}>, 1: string, 2: int}|null
     */
    private static function attributes(string $s, int $i): ?array
    {
        $len = strlen($s);
        $attributes = [];
        while (true) {
            $lead = $i;
            $i += strspn($s, self::WS.'/', $i);
            if ($i >= $len) {
                return null;
            }
            if ($s[$i] === '>') {
                return [$attributes, substr($s, $lead, $i - $lead).'>', $i + 1];
            }
            // El nombre: hasta un espacio, `/`, `>` o `=` (un `=` al principio es parte del nombre).
            $nameStart = $i;
            $i++;
            $i += strcspn($s, self::WS.'/>=', $i);
            $name = substr($s, $nameStart, $i - $nameStart);
            $value = null;
            $afterName = $i + strspn($s, self::WS, $i);
            if (($s[$afterName] ?? '') === '=') {
                $i = $afterName + 1;
                $i += strspn($s, self::WS, $i);
                $quote = $s[$i] ?? '';
                if ($quote === '"' || $quote === "'") {
                    $close = strpos($s, $quote, $i + 1);
                    if ($close === false) {
                        return null;
                    }
                    $value = substr($s, $i + 1, $close - $i - 1);
                    $i = $close + 1;
                } else {
                    $valueLen = strcspn($s, self::WS.'>', $i);
                    $value = substr($s, $i, $valueLen);
                    $i += $valueLen;
                }
            }
            $attributes[] = ['raw' => substr($s, $lead, $i - $lead), 'name' => strtolower($name), 'value' => $value];
        }
    }

    /**
     * Los atributos que quedan, tal cual estaban; null si la etiqueta entera no va (un `<link>` que no es de estilos).
     *
     * @param  list<array{raw: string, name: string, value: string|null}>  $attributes
     */
    private static function keptAttributes(string $tag, array $attributes): ?string
    {
        if ($tag === 'link') {
            $rel = $href = null;
            foreach ($attributes as $a) {
                $rel = $a['name'] === 'rel' ? strtolower(trim((string) $a['value'])) : $rel;
                $href = $a['name'] === 'href' ? self::normalized((string) $a['value']) : $href;
            }
            if ($rel !== 'stylesheet' || $href === null || preg_match('#^(https?:)?//#', $href) !== 1) {
                return null;
            }
        }
        $out = '';
        $dropped = false;
        foreach ($attributes as $a) {
            if (! self::keep($tag, $a['name'], $a['value'])) {
                $dropped = true;

                continue;
            }
            // Pegado al que se quitó (`href="…"onclick="…"b="1"`): un espacio para que no se una al nombre de la etiqueta.
            $raw = $a['raw'];
            $out .= $dropped && strspn($raw, self::WS.'/') === 0 ? ' '.$raw : $raw;
            $dropped = false;
        }

        return $out;
    }

    private static function keep(string $tag, string $name, ?string $value): bool
    {
        if (str_starts_with($name, 'on') || in_array($name, self::DROP_ATTRIBUTES, true)) {
            return false;
        }
        if ($value === null) {
            return true;
        }
        if ($name === 'http-equiv') {
            return ! in_array(strtolower(trim($value)), ['refresh', 'set-cookie', 'content-security-policy'], true);
        }
        if ($name === 'style') {
            return ! self::badCss($value);
        }
        if ($tag === 'meta' && $name === 'content' && preg_match('/url\s*=/i', $value) === 1) {
            return ! self::badScheme((string) preg_replace('/^.*?url\s*=\s*[\'"]?/is', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        }
        if (in_array($name, self::URL_ATTRIBUTES, true) || preg_match('/(?:^|[-:])(?:url|src|href)$/', $name) === 1) {
            return ! self::unsafeUrl($value, $name === 'srcset');
        }

        return ! self::badScheme($value);
    }

    /** Un enlace con un esquema que no es de un correo. */
    private static function unsafeUrl(string $value, bool $list): bool
    {
        if ($list) {
            foreach (explode(',', $value) as $candidate) {
                // Cada candidato es «url ancho» («foto.jpg 2x»): se mira la dirección.
                $parts = preg_split('/\s+/', trim($candidate)) ?: [];
                if (self::unsafeUrl($parts[0] ?? '', false)) {
                    return true;
                }
            }

            return false;
        }
        $url = self::normalized($value);
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/', $url, $m) !== 1) {
            return false;
        }
        if ($m[1] === 'data') {
            return preg_match('#^data:image/(?:png|jpe?g|gif|webp);#', $url) !== 1;
        }

        return ! in_array($m[1], self::SAFE_SCHEMES, true);
    }

    /** Un valor que el navegador seguiría como código (`javascript:`, `vbscript:`, `data:text/html`…). */
    private static function badScheme(string $value): bool
    {
        $v = self::normalized($value);

        return preg_match('#^(?:javascript|vbscript|livescript|mocha):#', $v) === 1 || preg_match('#^data:(?!image/(?:png|jpe?g|gif|webp);)#', $v) === 1;
    }

    private static function badCss(string $css): bool
    {
        $plain = strtolower((string) preg_replace(['#/\*.*?\*/#s', '/[\s\\\\\x00]+/'], '', html_entity_decode($css, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        foreach (self::BAD_CSS as $bad) {
            if (str_contains($plain, $bad)) {
                return true;
            }
        }

        return false;
    }

    /** El valor como lo lee el navegador para un enlace: entidades decodificadas, sin espacios ni controles, en minúsculas. */
    private static function normalized(string $value): string
    {
        // `&#106` y `&#x6a` sin punto y coma también valen en HTML.
        $value = (string) preg_replace(['/&#(\d+)(?![\d;])/', '/&#(x[0-9a-f]+)(?![0-9a-f;])/i'], '&#$1;', $value);
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $value));
    }

    private static function allowed(string $name): bool
    {
        return in_array($name, self::ALLOWED, true) || preg_match('/^(?:mj-[a-z0-9-]+|[vowx]:[a-z0-9]+)$/', $name) === 1;
    }

    /** Dónde sigue después del cierre de `$name` (o el final, si no se cierra). */
    private static function afterClosing(string $s, string $name, int $from): int
    {
        $at = self::closingAt($s, $name, $from);
        if ($at >= strlen($s)) {
            return $at;
        }
        $gt = strpos($s, '>', $at);

        return $gt === false ? strlen($s) : $gt + 1;
    }

    /** Dónde empieza `</name` (seguido de espacio, `/` o `>`) desde `$from`; el final si no está. */
    private static function closingAt(string $s, string $name, int $from): int
    {
        if (preg_match('#</'.preg_quote($name, '#').'(?=[\s/>]|$)#i', $s, $m, PREG_OFFSET_CAPTURE, $from) === 1) {
            return (int) $m[0][1];
        }

        return strlen($s);
    }
}
