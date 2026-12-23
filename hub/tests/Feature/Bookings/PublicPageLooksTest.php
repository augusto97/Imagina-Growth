<?php

use App\Domain\Notices\Jobs\DeliverTeamNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/BookingFixtures.php';

/*
 * Las páginas públicas se leen y se tocan bien en un celular (0.84.0, K18, K30 y K31): los campos miden 16 px (el iPhone hace
 * zoom al tocar uno más chico), los textos tienen contraste de 4,5:1 y nada que se toca mide menos de 24 px.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Queue::fake([DeliverTeamNotice::class]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site] = $this->connectedSite($this->ws);
    bookingFakeLeads();
    $this->service = bookingService($this->ws, ['slot_interval_min' => 60]);
    bookingHours($this->ws);
    $this->page = "/p/{$this->ws->publicId()}";
});

/** El estilo de la página, sin comentarios ni `@media` (las reglas de adentro cuentan igual). */
function looksCss(string $html): string
{
    preg_match_all('#<style>(.*?)</style>#s', $html, $m);

    return (string) preg_replace(['#/\*.*?\*/#s', '/@media[^{]*\{/', '/@keyframes[^{]*\{(?:[^{}]*\{[^{}]*\})*\s*\}/'], '', implode("\n", $m[1]));
}

/** @return list<string> el valor de una propiedad en cada regla cuyo selector contiene ese texto */
function looksRules(string $css, string $selector, string $property): array
{
    preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
    $out = [];
    foreach ($rules as [, $selectors, $body]) {
        $match = array_filter(array_map(trim(...), explode(',', $selectors)), fn (string $s) => $s === $selector || (str_starts_with($selector, '~') && preg_match(substr($selector, 1), $s) === 1));
        if ($match !== [] && preg_match('/(?:^|;|\s)'.preg_quote($property, '/').'\s*:\s*([^;]+)/', $body, $v) === 1) {
            $out[] = trim($v[1]);
        }
    }

    return $out;
}

/** El contraste entre dos colores de `:root` (WCAG 2.1). */
function looksContrast(string $css, string $a, string $b): float
{
    $luminance = function (string $name) use ($css): float {
        preg_match('/--'.$name.':\s*(#[0-9a-f]{3,6})/i', $css, $m);
        $hex = ltrim($m[1] ?? '#000', '#');
        $hex = strlen($hex) === 3 ? $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2] : $hex;
        $l = array_map(function (string $c): float {
            $v = hexdec($c) / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
    };
    [$x, $y] = [$luminance($a), $luminance($b)];

    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

it('los campos miden 16 px para que el iPhone no haga zoom, y «¿Con quién?» mide 44 px de alto', function () {
    bookingStaff($this->ws, ['name' => 'Laura Gómez']);
    bookingStaff($this->ws, ['name' => 'Andrés Restrepo']);
    $html = $this->get("{$this->page}/reservar/valoracion")->assertOk()->assertSee('¿Con quién?')->getContent();
    $css = looksCss($html);
    $sizes = looksRules($css, '~/(^|\s)(select|textarea|input\[type=(text|tel|email)\])$/', 'font-size');
    expect($sizes)->not->toBe([])->and(array_filter($sizes, fn (string $v) => (float) $v < 16))->toBe([])
        ->and((float) looksRules($css, '.staff select', 'min-height')[0])->toBeGreaterThanOrEqual(44.0);
});

it('los textos claros se leen: 4,5:1 sobre la tarjeta y sobre el fondo, también los días sin horarios y el pie', function () {
    $css = looksCss($this->get("{$this->page}/reservar/valoracion")->assertOk()->getContent());
    foreach (['card', 'bg', 'hover'] as $back) {
        expect(looksContrast($css, 'muted', $back))->toBeGreaterThanOrEqual(4.5, "gris sobre {$back}");
    }
    expect(looksRules($css, 'footer', 'color'))->toBe(['var(--muted)'])
        ->and(looksRules($css, '.d', 'color'))->toBe(['var(--muted)']);
});

it('los enlaces sueltos, las flechas del mes y las casillas se tocan sin apuntar', function () {
    $day = $this->get("{$this->page}/reservar/valoracion")->assertOk()->getContent();
    $css = looksCss($day);
    expect((float) looksRules($css, '.link', 'min-height')[0])->toBeGreaterThanOrEqual(40.0)
        ->and((float) looksRules($css, '.arrow', 'width')[0])->toBeGreaterThanOrEqual(40.0)
        ->and((float) looksRules($css, '.check input', 'width')[0])->toBeGreaterThanOrEqual(24.0);
    preg_match('#href="([^"]*hora=[^"]*)"#', $day, $slot);
    $this->get(html_entity_decode($slot[1]))->assertOk()->assertSee('class="link">Cambiar</a>', false);

    $res = $this->post("{$this->page}/reservar/valoracion", ['start' => '2026-12-01T15:00:00Z', 'name' => 'Ana Ruiz', 'phone' => '300 123 4567', 'email' => 'ana@example.com', 't' => bookingStamp($this->ws)]);
    $cita = strtok((string) $res->headers->get('Location'), '?');
    $this->get("{$cita}?reprogramar=1")->assertOk()->assertSee('class="link">Mantener mi horario</a>', false);
});
