<?php

use App\Domain\Approvals\Support\WhatsAppHtml;

/* El texto de un WhatsApp como se ve en el celular (0.94.0): con su formato y sin que nada escrito ahí llegue a ser código. */

it('pone el formato de WhatsApp', function (string $text, string $html) {
    expect((string) WhatsAppHtml::of($text))->toBe($html);
})->with([
    'negrita, cursiva y tachado' => ['*Rebajas* de _enero_ ~antes $50~', '<strong>Rebajas</strong> de <em>enero</em> <s>antes $50</s>'],
    'una dentro de otra' => ['*_Hoy_*', '<strong><em>Hoy</em></strong>'],
    'letra fija' => ['Código ```ENERO20```', 'Código <code>ENERO20</code>'],
    'un asterisco suelto queda igual' => ['2 * 3 * 4 y 5*6*7', '2 * 3 * 4 y 5*6*7'],
    'no cruza de línea' => ["*uno\ndos*", "*uno\ndos*"],
    'el punto que cierra la frase no es del enlace' => ['Mira https://ejemplo.com/a_b_c.', 'Mira <a href="https://ejemplo.com/a_b_c" target="_blank" rel="noopener noreferrer nofollow">https://ejemplo.com/a_b_c</a>.'],
    'un enlace dentro de una negrita' => ['*https://ejemplo.com*', '<strong><a href="https://ejemplo.com" target="_blank" rel="noopener noreferrer nofollow">https://ejemplo.com</a></strong>'],
]);

it('lo que parece código queda como letras', function () {
    $html = (string) WhatsAppHtml::of('<script>alert(1)</script> *<b>x</b>* javascript:alert(2) https://ejemplo.com/"onmouseover="alert(3)'."\u{E000}9\u{E001}");
    expect($html)->not->toContain('<script')->not->toContain('<b>')->not->toContain('href="javascript')->toContain('&lt;script&gt;')->toContain('<strong>&lt;b&gt;x&lt;/b&gt;</strong>')
        ->and(preg_match('/<a [^>]*onmouseover/', $html))->toBe(0)->and($html)->toEndWith('9');
});
