<?php

use App\Domain\Onsite\Support\ReadableColor;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFormFixtures.php';

uses(MessagingFixtures::class);

/*
 * Lo que ve el cliente de un caso se lee y se toca bien en un celular viejo (0.91.0, parte B): campos de 16 px (el iPhone acerca la pantalla con uno
 * más chico), textos de 4,5:1 en claro y en oscuro, nada que se toque de menos de 24 px, con cualquier color del negocio y sin nada de afuera.
 */

beforeEach(function () {
    casSetup($this);
    cfoOn($this);
});

/** Las páginas: el formulario, un caso nuevo y «perdí mi enlace». */
function cflPages($test): array
{
    return ['formulario' => $test->get(cfoBase($test).'/pqr'), 'caso' => $test->get(cfoPage($test, cfoCase($test))), 'perdido' => $test->get(cfoBase($test).'/pqr/mi-caso')];
}

/** @return list<array{string, string}> cada regla (selector, declaraciones), también las de adentro de un `@media` que no sea de impresión */
function cflRules(string $html): array
{
    preg_match_all('#<style>(.*?)</style>#s', $html, $m);
    $css = (string) preg_replace(['#/\*.*?\*/#s', '/@media print\s*\{(?:[^{}]*\{[^{}]*\})*\s*\}/', '/@media[^{]*\{/'], '', implode("\n", $m[1]));
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

    return array_map(fn (array $r): array => [trim($r[1]), $r[2]], $rules);
}

/** El valor en px de una propiedad en la regla de ese selector. */
function cflPx(string $html, string $selector, string $property): float
{
    foreach (cflRules($html) as [$selectors, $body]) {
        if (in_array($selector, array_map(trim(...), explode(',', $selectors)), true) && preg_match('/(?:^|;|\s)'.$property.':\s*([\d.]+)px/', $body, $v) === 1) {
            return (float) $v[1];
        }
    }

    return 0.0;
}

/** Los colores de `:root`: los de siempre y, encima, los del modo oscuro. */
function cflColors(string $html): array
{
    preg_match_all('/:root \{([^}]*)\}/', $html, $roots);
    $read = function (string $css): array {
        preg_match_all('/--([a-z-]+):\s*(#[0-9a-f]{6})/i', $css, $m);

        return array_combine($m[1], $m[2]);
    };

    return ['claro' => $light = $read($roots[1][0]), 'oscuro' => $read($roots[1][1]) + $light];
}

it('se llena sin que el celular acerque la pantalla y se toca sin apuntar', function () {
    foreach (cflPages($this) as $name => $res) {
        $html = (string) $res->assertOk()->getContent();
        foreach (['input[type=text]', 'input[type=email]', 'input[type=tel]', 'textarea'] as $field) {
            expect(cflPx($html, $field, 'font-size'))->toBeGreaterThanOrEqual(16.0, "{$name}: {$field}");
        }
        foreach (cflRules($html) as [$selector, $body]) {
            if (preg_match('/font-size:\s*([\d.]+)px/', $body, $size) === 1 && $selector !== '.pic') {
                expect((float) $size[1])->toBeGreaterThanOrEqual(13.0, "{$name}: {$selector}");
            }
        }
        expect(cflPx($html, '.btn', 'min-height'))->toBeGreaterThanOrEqual(44.0)->and(cflPx($html, '.link', 'min-height'))->toBeGreaterThanOrEqual(40.0)
            ->and(cflPx($html, '.foot li a', 'min-height'))->toBeGreaterThanOrEqual(40.0)
            ->and($html)->toContain('width=device-width, initial-scale=1')->not->toContain('user-scalable')->not->toContain('maximum-scale');
    }
    $form = (string) $this->get(cfoBase($this).'/pqr')->getContent();
    expect(cflPx($form, '.kind input', 'width'))->toBeGreaterThanOrEqual(24.0)->and(cflPx($form, '.kind .box', 'min-height'))->toBeGreaterThanOrEqual(44.0);

    // Cada campo tiene su nombre, y lo que se dice de él también se lee con un lector de pantalla.
    preg_match_all('/<(?:input|textarea)\b(?![^>]*type="(?:hidden|radio)")[^>]*\bid="([^"]+)"/', $form, $fields);
    expect($fields[1])->toBe(['website', 'what', 'order', 'photos', 'name', 'email', 'phone']);
    foreach ($fields[1] as $id) {
        expect($form)->toContain('for="'.$id.'"');
    }
    preg_match_all('/aria-describedby="([^"]+)"/', $form, $described);
    foreach (array_unique(explode(' ', implode(' ', $described[1]))) as $id) {
        expect($form)->toContain('id="'.$id.'"');
    }
});

it('se lee en claro, en oscuro y con cualquier color del negocio', function (?string $brand) {
    $this->ws->forceFill(['brand_kit' => ['color' => $brand]])->save();
    foreach (cflPages($this) as $name => $res) {
        foreach (cflColors((string) $res->assertOk()->getContent()) as $mode => $c) {
            $reads = ['fg card', 'fg bg', 'fg soft', 'muted card', 'muted bg', 'muted soft', 'ok ok-soft', 'warn warn-soft', 'err card', 'err err-soft', 'accent-fg accent'];
            foreach ($reads as $pair) {
                [$text, $back] = explode(' ', $pair);
                expect(ReadableColor::ratio($c[$text], $c[$back]))->toBeGreaterThanOrEqual(4.5, "{$name}, {$mode}: {$pair}");
            }
            // El borde de un campo, el del botón y la marca de lo elegido: 3:1, aunque el color del negocio se pierda contra la tarjeta.
            foreach (['field', 'edge', 'mark'] as $line) {
                expect(ReadableColor::ratio($c[$line], $c['card']))->toBeGreaterThanOrEqual(3.0, "{$name}, {$mode}: {$line}");
            }
        }
    }
})->with(['el de siempre' => null, 'amarillo claro' => '#FFF59D', 'casi blanco' => '#FAFAFA', 'casi negro' => '#0B0B0B', 'verde medio' => '#7ED957', 'gris medio' => '#808080']);

it('pesa poco, no trae nada de afuera y dice de quién es aunque no tenga logo', function () {
    foreach (cflPages($this) as $name => $res) {
        $html = (string) $res->assertOk()->getContent();
        expect(strlen((string) gzencode($html)))->toBeLessThan(15 * 1024, $name)
            ->and($html)->not->toContain('@import')->not->toContain('url(')->not->toContain('<link rel="stylesheet"')->not->toMatch('/<(?:script|img|iframe)[^>]+src=/')
            ->and($html)->toMatch('/<header class="brand">\s*<span class="mono noprint" aria-hidden="true">\S<\/span><span>[^<]+<\/span>/u')
            ->and(substr_count($html, '<script'))->toBe(substr_count($html, '<script nonce="'));
    }

    // Con logo, el nombre queda para quien no lo ve y el navegador no le cuenta al servidor del logo de dónde viene.
    $this->ws->forceFill(['settings' => ['business_profile' => ['name' => 'Pinturas La 14', 'logo_url' => 'https://tienda.test/logo.png']] + (array) $this->ws->refresh()->settings])->save();
    foreach (cflPages($this) as $res) {
        $res->assertOk()->assertSee('<img src="https://tienda.test/logo.png" alt="Pinturas La 14" referrerpolicy="no-referrer">', false);
    }
});
