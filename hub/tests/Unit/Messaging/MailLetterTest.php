<?php

declare(strict_types=1);

use App\Domain\Messaging\Email\Inbound\MailText;
use App\Domain\Messaging\Email\Inbound\MimeReader;
use App\Domain\Messaging\Email\Mailbox\MailLetter;
use Symfony\Component\Mime\Email;

/* Cómo se arma un correo que se escribe en un chat (0.96.0): las marcas, la firma y lo citado. */

$bare = fn (string $html): string => (string) preg_replace('/ style="[^"]*"/', '', $html);

it('las marcas del editor se vuelven formato', function (string $text, string $html) use ($bare) {
    expect($bare(MailLetter::body($text)))->toBe($html);
})->with([
    'negrita, cursiva y tachado' => ['*Hola*, _mira_ ~esto~', '<p><strong>Hola</strong>, <em>mira</em> <s>esto</s></p>'],
    'juntas' => ['*_ya_*', '<p><strong><em>ya</em></strong></p>'],
    'párrafos y renglones' => ["Uno\ndos\r\n\r\n\n tres", '<p>Uno<br>dos</p><p> tres</p>'],
    'una lista' => ["Trae:\n- cédula\n- *carné*\nGracias", '<p>Trae:</p><ul><li>cédula</li><li><strong>carné</strong></li></ul><p>Gracias</p>'],
    'con números, desde el que diga' => ["3. tres\n4. cuatro", '<ol start="3"><li>tres</li><li>cuatro</li></ol>'],
    'dos listas seguidas' => ["- a\n1. b", '<ul><li>a</li></ul><ol><li>b</li></ol>'],
    'un enlace con palabras' => ['Mira [nuestro *menú*](https://x.co/a_b_c?d=1&e=2).', '<p>Mira <a href="https://x.co/a_b_c?d=1&amp;e=2">nuestro <strong>menú</strong></a>.</p>'],
    'uno pegado' => ['(https://x.co/a_(b)_c)', '<p>(<a href="https://x.co/a_(b)_c">https://x.co/a_(b)_c</a>)</p>'],
    'un enlace que no es de la web' => ['[toca](javascript:alert(1))', '<p>[toca](javascript:alert(1))</p>'],
    'nada que parezca una etiqueta' => ['<script>alert(1)</script> "a" & b', '<p>&lt;script&gt;alert(1)&lt;/script&gt; &quot;a&quot; &amp; b</p>'],
    'un asterisco suelto' => ['2 * 3 * 4 y snake_case_aqui', '<p>2 * 3 * 4 y snake_case_aqui</p>'],
    'comillas simples junto a una marca' => ["it's _ok_", '<p>it&#039;s <em>ok</em></p>'],
]);

it('la firma y lo citado van aparte, y nuestro lector los reconoce', function () {
    $quote = ['who' => 'Luisa Gómez <luisa@cliente.example>', 'at' => 'jue., 17 dic. 2026 a las 10:00', 'text' => "¿Cuánto cuesta?\n<b>Gracias</b>"];
    $html = MailLetter::page(MailLetter::body('Cuesta *$ 80.000*.'), "Laura Pérez\nAsesora", $quote);
    $text = MailLetter::plain('Cuesta *$ 80.000*. Mira [el menú](https://x.co/m)', "Laura Pérez\nAsesora", $quote);

    expect($html)->toContain('&lt;b&gt;Gracias&lt;/b&gt;')->toContain('escribió:')
        ->and($text)->toBe("Cuesta *$ 80.000*. Mira el menú (https://x.co/m)\n\n-- \nLaura Pérez\nAsesora\n\nEl jue., 17 dic. 2026 a las 10:00, Luisa Gómez <luisa@cliente.example> escribió:\n> ¿Cuánto cuesta?\n> <b>Gracias</b>");

    foreach ([fn (Email $m) => $m->html($html)->text($text), fn (Email $m) => $m->text($text)] as $body) {
        $raw = $body((new Email)->from('ventas@tienda.co')->to('luisa@cliente.example')->subject('Re: x'))->toString();
        $read = MailText::body(MimeReader::read($raw)->text);
        expect(trim($read->text))->toMatch('/^Cuesta \\*?\\$ 80\\.000/')->not->toContain('¿Cuánto cuesta?')->and($read->previous)->toContain('¿Cuánto cuesta?');
    }
});
