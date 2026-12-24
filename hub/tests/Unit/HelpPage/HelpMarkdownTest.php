<?php

use App\Domain\HelpPage\Support\HelpMarkdown;

/*
 * Cómo se pinta una respuesta en la página de ayuda (0.91.0): el Markdown de siempre, sin nada de HTML ajeno, y con lo que escribe una persona
 * que no sabe qué es Markdown (saltos de línea, viñetas pegadas de otro lado, *negrilla* de WhatsApp).
 */

it('nada del HTML que traiga el texto se vuelve HTML', function () {
    $html = HelpMarkdown::html("Hola <script>alert(1)</script> <img src=x onerror=alert(1)> <b>precio</b>\n\n<div onclick=\"x()\">Bloque</div>\n\n<!-- nota -->");
    expect($html)->not->toContain('<script')->not->toContain('<img')->not->toContain('<b>')->not->toContain('<div')->not->toContain('<!--')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')->toContain('&lt;b&gt;precio&lt;/b&gt;')->toContain('Bloque');
});

it('un enlace solo lleva a donde un navegador puede ir sin peligro, y una imagen de otro lado es un enlace', function () {
    $html = HelpMarkdown::html('[a](javascript:alert(1)) [b](data:text/html,x) [tienda](https://tienda.co/x?a=1&b=2) [llamar](tel:+573001112233) ![Tabla de tallas](https://otra.co/t.png) ![](https://otra.co/u.png)');
    expect($html)->not->toContain('javascript:')->not->toContain('data:text')->not->toContain('<img')
        ->toContain('href="https://tienda.co/x?a=1&amp;b=2"')->toContain('rel="nofollow noopener noreferrer"')->toContain('href="tel:+573001112233"')
        ->toContain('>Tabla de tallas</a>')->toContain('>Ver imagen</a>');
    expect(HelpMarkdown::html('Mira https://tienda.co/guia, www.tienda.co o escribe a hola@tienda.co.'))
        ->toContain('<a rel="nofollow noopener noreferrer" href="https://tienda.co/guia">')->toContain('href="https://www.tienda.co"')->toContain('href="mailto:hola@tienda.co"');
});

it('un enlace a medias no manda a la persona a una página de la plataforma', function () {
    expect(HelpMarkdown::html('[carta](/carta) [vacío]( ) [archivo](file:///etc/passwd) [chat](whatsapp://send?phone=1)'))->toBe('<p>carta vacío archivo chat</p>')
        ->and(HelpMarkdown::html('[tienda](tienda.co/carta) [otra](WWW.Tienda.co)'))->toContain('href="https://tienda.co/carta"')->toContain('href="https://WWW.Tienda.co"')
        ->and(HelpMarkdown::html("## Tallas\n[ver las tallas](#tallas)"))->toContain('<a href="#tallas">ver las tallas</a>');
});

it('una comilla o un atributo no se salen del enlace', function () {
    expect(HelpMarkdown::html('[x](https://a.co/"onmouseover="alert(1)) [y](<https://a.co/" onclick="alert(1)>)'))->not->toMatch('/<a[^>]*\son\w+=/i');
});

it('lo que escribió una persona se lee como lo escribió', function () {
    // Cada renglón es un renglón.
    expect(HelpMarkdown::html("Lunes a viernes: 8 a 6\nSábado: 9 a 1"))->toContain("8 a 6<br>\nSábado");
    // Sangrías de un texto pegado: no son código.
    expect(HelpMarkdown::html("Horario\n\n        Lunes a viernes de 8 a 6"))->not->toContain('<code')->not->toContain('<pre')->toContain('Lunes a viernes');
    // Viñetas de Word o de WhatsApp.
    expect(HelpMarkdown::html("Traes:\n• La factura\n· El producto"))->toContain('<li>La factura</li>')->toContain('<li>El producto</li>');
    // *Negrilla* como en WhatsApp, y los emojis quedan.
    expect(HelpMarkdown::html('*Importante* y **ojo**: _con calma_ 🎉'))->toContain('<strong>Importante</strong>')->toContain('<strong>ojo</strong>')->toContain('<em>con calma</em>')->toContain('🎉');
    // Un precio, un código o una multiplicación siguen iguales.
    expect(HelpMarkdown::html('Cuesta $1.250.000 (mi_codigo_1), 100% seguro. #1 en ventas'))->toContain('Cuesta $1.250.000 (mi_codigo_1), 100% seguro. #1 en ventas');
});

it('una raya para separar es una raya, y un título vacío o repetido no se pinta', function () {
    expect(HelpMarkdown::html("Primera parte\n---\nSegunda"))->toBe("<p>Primera parte</p>\n<hr />\n<p>Segunda</p>")
        ->and(HelpMarkdown::html("Uno\n=====\nDos"))->toBe("<p>Uno</p>\n<hr />\n<p>Dos</p>")
        ->and(HelpMarkdown::html("# \n\nTexto"))->toBe('<p>Texto</p>')
        ->and(HelpMarkdown::render("# ENVÍOS\n\nDos días", 'Envíos')['html'])->toBe('<p>Dos días</p>')
        ->and(HelpMarkdown::render("**¿Hacen envíos?**\n\nSí", '¿Hacen envíos?')['html'])->toBe('<p>Sí</p>');
});

it('una tabla se recorre de lado sin mover la página, también con el teclado', function () {
    $html = HelpMarkdown::html("| Talla | Pecho |\n|---|---:|\n| S | 90 |\n| M | 96 |");
    expect($html)->toContain('<div class="scroll" role="region" tabindex="0" aria-label="Tabla"><table>')->toContain('<th>Talla</th>')->toContain('<td class="num">96</td>')->not->toContain('align=');
});

it('los títulos quedan debajo del de la página y uno largo trae su lista', function () {
    $long = HelpMarkdown::render("# Envíos\nA\n## Medellín\nB\n## Bogotá\nC\n## Bogotá\nD");
    expect($long['html'])->toContain('<h2 id="envios">Envíos</h2>')->toContain('<h3 id="medellin">Medellín</h3>')->toContain('<h3 id="bogota">')->toContain('<h3 id="bogota-2">')->not->toContain('<h1');
    expect($long['toc'])->toBe([['id' => 'envios', 'text' => 'Envíos', 'level' => 2], ['id' => 'medellin', 'text' => 'Medellín', 'level' => 3], ['id' => 'bogota', 'text' => 'Bogotá', 'level' => 3], ['id' => 'bogota-2', 'text' => 'Bogotá', 'level' => 3]]);
    expect(HelpMarkdown::render("## Uno\nA")['toc'])->toBe([])->and(array_column(HelpMarkdown::render("## Uno\n### Uno y medio\n## Dos")['toc'], 'level'))->toBe([2, 3, 2])
        ->and(HelpMarkdown::render("### Uno\nA")['html'])->toStartWith('<h2 id="uno">')->and(HelpMarkdown::render('Otra')['toc'])->toBe([]);
});

it('el texto de una respuesta, sin marcas, para los resultados y para Google', function () {
    expect(HelpMarkdown::plain("## Envíos\n\n**Dos días** a [Medellín](https://a.co) &amp; más\n\n- Uno\n- Dos <b>x</b>"))->toBe('Envíos Dos días a Medellín & más Uno Dos <b>x</b>');
    expect(HelpMarkdown::lead(str_repeat('palabra ', 100), 60))->toBe(trim(str_repeat('palabra ', 7)).'…');
    // El resumen cuenta lo que dice, no los títulos ni las celdas pegadas; si solo hay eso, sirve.
    expect(HelpMarkdown::lead("Depende de **dónde** pintas.\n\n## Según el lugar\n\n| Lugar | Pintura |\n|---|---|\n| Sala | Mate |\n\nMide la pared.", 100))->toBe('Depende de dónde pintas. Mide la pared.')
        ->and(HelpMarkdown::lead("| Ciudad | Días |\n|---|---|\n| Pasto | 5 |", 100))->toBe('Ciudad Días Pasto 5');
});

it('una respuesta larguísima no se queda pintando', function () {
    $start = microtime(true);
    $html = HelpMarkdown::html(str_repeat("## Parte\n\nTexto con **negrilla**, [enlace](https://a.co) y emojis 🎉\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n- uno\n- dos\n\n", 1500));
    expect(strlen($html))->toBeGreaterThan(200000)->and(microtime(true) - $start)->toBeLessThan(6.0);
    // Listas dentro de listas sin fin: se corta, no se cae.
    expect(HelpMarkdown::html(str_repeat('> ', 5000).'x'))->toBeString();
});
