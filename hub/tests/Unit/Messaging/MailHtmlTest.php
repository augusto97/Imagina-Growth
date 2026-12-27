<?php

declare(strict_types=1);

use App\Domain\Messaging\Email\Inbound\MailHtml;
use App\Domain\Messaging\Email\Inbound\MimeReader;
use Dom\HTMLDocument;

/*
 * «Ver el correo original» (0.96.0, docs/diseno/correo-que-entra.md §4): el HTML lo escribió cualquiera. Nada corre, nada sale a internet sin
 * que la persona lo pida y un enlace dice a dónde va.
 */

/** Todo lo que un navegador podría correr, pedir o enviar en una página ya limpia. */
function dangers(string $page): array
{
    $doc = HTMLDocument::createFromString($page, LIBXML_NOERROR, 'UTF-8');
    $found = [];
    foreach ($doc->getElementsByTagName('*') as $el) {
        $tag = strtolower($el->localName);
        if (in_array($tag, ['script', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'base', 'link', 'svg', 'math', 'video', 'audio', 'source', 'template', 'textarea'], true)) {
            $found[] = $tag;
        }
        foreach ($el->attributes as $attribute) {
            $name = strtolower($attribute->name);
            if (str_starts_with($name, 'on') || in_array($name, ['srcdoc', 'srcset', 'formaction', 'action', 'background', 'ping', 'xlink:href'], true)) {
                $found[] = $name;
            }
            if (in_array($name, ['href', 'src'], true) && preg_match('/^(?:https?:|mailto:|tel:|data:image\/(?:png|jpe?g|gif|webp|bmp);)/i', $attribute->value) !== 1) {
                $found[] = $attribute->value;
            }
            if ($name === 'style' && preg_match('/url\s*\(|expression|fixed/i', $attribute->value) === 1) {
                $found[] = $attribute->value;
            }
        }
        if ($tag === 'style' && preg_match('/@import|url\s*\(|expression|position\s*:\s*(?:fixed|absolute)/i', $el->textContent) === 1) {
            $found[] = $el->textContent;
        }
    }

    return $found;
}

it('de un HTML hecho para hacer daño no queda nada que corra, envíe o salga a internet', function (string $html) {
    foreach ([false, true] as $images) {
        $page = MailHtml::page($html, images: $images)['html'];
        $bad = array_filter(dangers($page), fn (string $d): bool => ! ($images && str_starts_with($d, 'https://')) && ! ($images && str_contains($d, 'url("https://')));
        expect($bad)->toBe([])->and($page)->toContain("default-src 'none'")->toContain("form-action 'none'");
    }
})->with([
    'un guion' => '<p>Hola</p><script>alert(1)</script><SCRIPT SRC=//malo.example/x.js></SCRIPT>',
    'un evento' => '<img src=x onerror=alert(1)><body onload=alert(1)><div onclick="x()">a</div>',
    'una dirección que corre' => '<a href="javascript:alert(1)">a</a><a href="java&#10;script:alert(1)">b</a><a href=" &#1;JaVaScRiPt:alert(1)">c</a><a href="data:text/html,<script>alert(1)</script>">d</a><a href="vbscript:x">e</a>',
    'otra base' => '<base href="https://malo.example/"><a href="/entrar">Entrar</a><img src="/p.png">',
    'un formulario' => '<form action="https://malo.example"><input name="clave"><button formaction="//malo.example">Entrar</button><textarea>x</textarea></form>',
    'algo que tapa la app' => '<style>body *{position:fixed;top:0}</style><div style="position:fixed;inset:0;z-index:9999">Tu sesión venció</div><a href="https://malo.example" style="position : absolute;inset:0;opacity:0">x</a>',
    'estilos de afuera' => '<style>@import url("https://malo.example/a.css");@import "//malo.example/b.css";p{background:url(https://malo.example/p.png)}</style><p style="background-image:u\72l(https://malo.example/x.png)">a</p><p style="background:url(//malo.example/y)">b</p><p style="background:u/**/rl(https://malo.example/z)">c</p>',
    'un dibujo con programa' => '<svg onload=alert(1)><script>alert(1)</script><a href="javascript:x">x</a><foreignObject><iframe src="//malo.example"></iframe></foreignObject></svg><img src="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=">',
    'un marco' => '<iframe srcdoc="<script>alert(1)</script>"></iframe><object data="//malo.example"></object><embed src="//malo.example"><video src="//malo.example"></video><link rel=stylesheet href="//malo.example"><meta http-equiv=refresh content="0;url=//malo.example">',
    'etiquetas mal cerradas' => '<math><mtext><table><mglyph><style><!--</style><img title="--&gt;&lt;img src=1 onerror=alert(1)&gt;"></table></mtext></math><noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript><style></style/><img src=x onerror=alert(1)></style>',
    'imágenes por otra puerta' => '<img srcset="//malo.example/a 2x"><picture><source srcset="//malo.example/b"><img src="//malo.example/c"></picture><table background="//malo.example/d"><tr><td>a</td></tr></table><input type=image src="//malo.example/e">',
]);

it('las imágenes de afuera esperan a que la persona las pida, y el punto que avisa que se abrió nunca se carga', function () {
    $html = '<p>Hola</p><img src="http://tienda.example/foto.jpg" width="300" alt="La foto"><img src="https://rastro.example/abrio.gif?q=1" width="1" height="1"><img src="https://rastro.example/b.gif" style="width:1px;height:1px">'
        .'<div style="background-image:url(\'https://tienda.example/fondo.png\')">x</div>';
    ['html' => $closed, 'outside' => $outside] = MailHtml::page($html);
    expect($outside)->toBe(1)->and($closed)->not->toContain('tienda.example')->not->toContain('rastro.example')->toContain('>La foto</span>')->toContain('img-src data:;');

    $open = MailHtml::page($html, images: true)['html'];
    expect($open)->toContain('https://tienda.example/foto.jpg')->toContain('https://tienda.example/fondo.png')->not->toContain('http://')->not->toContain('rastro.example')
        ->toContain('no-referrer')->toContain('img-src data: https:;');
});

it('lo que venía adentro del correo sí se ve, y lo que no llegó no deja un hueco', function () {
    $page = MailHtml::page('<p>Firma <img src="CID:Logo%40x" alt="Logo"><img src="cid:otro"></p>', ['logo@x' => 'data:image/png;base64,AAAA'])['html'];
    expect($page)->toContain('<img src="data:image/png;base64,AAAA" alt="Logo">')->not->toContain('cid:');
});

it('un enlace que nombra un sitio y va a otro lo dice', function (string $words, string $url, ?string $to) {
    $page = MailHtml::page('<a href="'.$url.'">'.$words.'</a>')['html'];

    expect(MailHtml::elsewhere($words, $url))->toBe($to)->and(str_contains($page, 'va a '))->toBe($to !== null)->and($page)->toContain('rel="noopener noreferrer nofollow"')->toContain('target="_blank"');
})->with([
    'otro sitio' => ['www.mibanco.example', 'https://mibanco.example.malo.example/entrar', 'mibanco.example.malo.example'],
    'con la dirección entera' => ['https://mibanco.example/entrar', 'http://malo.example/x', 'malo.example'],
    'el mismo' => ['www.tienda.example', 'https://tienda.example/', null],
    'una parte del mismo' => ['tienda.example', 'https://clics.tienda.example/a', null],
    'palabras' => ['Ver mi pedido', 'https://tienda.example/pedido', null],
]);

it('los correos de verdad se ven sin perder lo que dicen', function (string $file) {
    $mail = MimeReader::read((string) file_get_contents(base_path("tests/fixtures/mail/{$file}.eml")));
    expect($mail->html)->not->toBeNull();
    $page = MailHtml::page((string) $mail->html)['html'];
    $words = fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', (string) HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->body?->textContent));

    expect(dangers($page))->toBe([])->and(str_replace(' ', '', $words($page)))->toContain(str_replace(' ', '', mb_substr($words((string) $mail->html), 0, 40)));
})->with(['boletin', 'gmail-respuesta', 'outlook-escritorio', 'outlook-movil', 'zoho', 'proton', 'yahoo', 'samsung']);
