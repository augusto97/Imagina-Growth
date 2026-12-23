<?php

use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Intelligence\Ai\Copilot\Support\WhatsAppTemplateRules;
use App\Domain\Services\Verticals\VerticalCatalog;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/*
 * Un WhatsApp propio para cada fecha comercial grande (0.85.0, M22): las plantillas `wa_date_*` de la biblioteca nombran la fecha y se
 * aprueban una vez para todos los años. Por eso no llevan año, cifras ni promesas, y hay un texto para tiendas y otro para servicios.
 */

/** Las que nombran una fecha. */
function dateTemplates(): array
{
    return array_values(array_filter(TemplateLibrary::manifest()['templates'], fn (array $e): bool => TemplateLibrary::isDate((string) $e['key'])));
}

/** Los textos que puede tener una: el de siempre y, si lo trae, el de servicios. */
function dateTexts(array $entry): array
{
    return array_map(fn (array $copy): string => (string) $copy['text'], $entry['copy']);
}

it('cada fecha grande del calendario tiene su WhatsApp, y la misma fecha en varios países comparte uno', function () {
    $moments = CommercialCalendar::whatsapps();
    expect($moments)->toBe([
        'ano_nuevo' => 'wa_date_ano_nuevo',
        'regreso_clases_a' => 'wa_date_regreso_clases',
        'san_valentin' => 'wa_date_san_valentin',
        'semana_santa' => 'wa_date_semana_santa',
        'dia_nino_co' => 'wa_date_dia_nino',
        'dia_nino_mx' => 'wa_date_dia_nino',
        'dia_madre' => 'wa_date_dia_madre',
        'dia_madre_mx' => 'wa_date_dia_madre',
        'hot_sale' => 'wa_date_hot_sale',
        'dia_padre' => 'wa_date_dia_padre',
        'prima_junio' => 'wa_date_prima',
        'dia_nino_ve' => 'wa_date_dia_nino',
        'regreso_clases_mx' => 'wa_date_regreso_clases',
        'regreso_clases_ve' => 'wa_date_regreso_clases',
        'amor_amistad' => 'wa_date_amor_amistad',
        'halloween' => 'wa_date_halloween',
        'buen_fin' => 'wa_date_buen_fin',
        'black_friday' => 'wa_date_black_friday',
        'cyberlunes' => 'wa_date_cyberlunes',
        'prima_diciembre' => 'wa_date_prima',
        'navidad' => 'wa_date_navidad',
    ]);
    $used = array_values(array_unique($moments));
    $made = array_column(dateTemplates(), 'key');
    sort($used);
    sort($made);
    // Ninguna fecha apunta a una que no existe y ninguna plantilla queda sin fecha.
    expect($made)->toBe($used);
});

it('la plantilla se ofrece en los países y a los negocios de su fecha', function () {
    foreach (dateTemplates() as $entry) {
        $countries = [];
        $audiences = [];
        foreach (CommercialCalendar::COUNTRIES as $country) {
            foreach (CommercialCalendar::forYear(2027, $country) as $moment) {
                if ((CommercialCalendar::whatsapps()[$moment['key']] ?? null) === $entry['key']) {
                    $countries[] = $country;
                    $audiences = [...$audiences, ...$moment['audiences']];
                }
            }
        }
        $audiences = array_values(array_unique($audiences));
        // «services» es cualquier negocio de servicios; con la tienda, todos.
        $expected = in_array('services', $audiences, true) ? ['all'] : $audiences;
        expect(array_values(array_unique($countries)))->toBe($entry['countries'], $entry['key'])
            ->and($entry['verticals'])->toEqualCanonicalizing($expected, $entry['key'])
            ->and($entry['channel'])->toBe('whatsapp')->and($entry['category'])->toBe('marketing')->and($entry['goal'])->toBe('seasonal')->and($entry['flow'])->toBeNull()
            ->and($entry['whatsapp']['name'])->toBe('igr_'.substr($entry['key'], 3))
            ->and($entry['whatsapp']['footer'])->toContain('BAJA');
    }
});

it('sirven todos los años: sin año, cifras, precios ni promesas que el negocio no hizo, y dicen de qué negocio son', function () {
    expect(dateTemplates())->toHaveCount(15);
    $seen = [];
    foreach (dateTemplates() as $entry) {
        // La que aplica a tiendas y a servicios trae los dos textos; la de uno solo, uno.
        $store = in_array('all', $entry['verticals'], true) || in_array('store', $entry['verticals'], true);
        $services = array_diff($entry['verticals'], ['store']) !== [];
        expect(array_keys($entry['copy']))->toBe($store && $services ? ['default', 'services'] : ['default'], $entry['key']);
        foreach (dateTexts($entry) as $for => $text) {
            $label = "{$entry['key']} / {$for}";
            expect($text)->toStartWith("Hola {{ contacto.nombre | default: 'hola' }}, ", $label)
                ->and($text)->toContain('{{ tienda.nombre }}')
                // Nombra la fecha (el nombre de la plantilla) e invita a responder.
                ->and(str_contains(mb_strtolower($text), mb_strtolower($entry['name'])))->toBeTrue($label)
                ->and(str_contains($text, 'esponde a este mensaje'))->toBeTrue($label)
                ->and(preg_match('/\d|%|\$|https?:/u', (string) preg_replace('/\{\{.*?\}\}/', '', $text)))->toBe(0, $label)
                ->and(preg_match('/gratis|descuento|rebaja|oferta|promoci|cup[oó]n|mejor(es)? precio|hasta agotar|[uú]ltim[oa]s|2x1|cuotas|env[ií]o/iu', $text))->toBe(0, $label);
            // Las reglas de Meta que ya se aplican al enviarla, con cualquiera de los dos textos.
            $compiled = WhatsAppLibrary::compile($entry, $text);
            expect(WhatsAppTemplateRules::check($compiled['body']))->toBe([], $label)->and(count($compiled['examples']))->toBe(2);
            $seen[] = $text;
        }
        expect($entry['name'].$entry['description'])->not->toMatch('/\d/');
    }
    expect(array_unique($seen))->toHaveCount(count($seen));
});

it('cada negocio recibe el texto para el que el calendario le sugiere la campaña', function () {
    $today = CarbonImmutable::parse('2027-01-02', 'America/Bogota');
    foreach (CommercialCalendar::COUNTRIES as $country) {
        foreach (['store', 'services', 'both'] as $type) {
            foreach ([null, ...VerticalCatalog::keys()] as $vertical) {
                foreach (CommercialCalendar::upcoming($country, $type, $vertical, $today, 400) as $moment) {
                    $key = $moment['campaign']['whatsapp'];
                    if ($key === null) {
                        continue;
                    }
                    $entry = (array) TemplateLibrary::entry($key);
                    $services = TemplateLibrary::forServices($entry, $type, $vertical);
                    $label = "{$country} / {$type} / {$vertical} / {$moment['key']}";
                    expect($services)->toBe($moment['campaign']['for'] !== 'store' && isset($entry['copy']['services']), $label);
                    // El que solo tiene un texto lo tiene para quien aplica.
                    expect(in_array($country, $entry['countries'], true))->toBeTrue($label);
                }
            }
        }
    }
});

it('se instala con el texto de una tienda o el de un negocio de servicios', function () {
    $owner = $this->userWith2fa();
    $store = $this->workspaceFor($owner, 'Tienda');
    $store->forceFill(['vertical' => 'store'])->save();
    $spa = $this->workspaceFor($owner, 'Spa');
    $spa->forceFill(['vertical' => 'health'])->save();
    $install = app(InstallLibraryTemplate::class);

    $mine = $install->handle($store, 'wa_date_navidad')['template'];
    $theirs = $install->handle($spa, 'wa_date_navidad')['template'];
    expect($mine->body_text)->toContain('Si todavía te faltan regalos')
        ->and($theirs->body_text)->toContain('gracias por confiar en nosotros')
        ->and($theirs->library_key)->toBe('wa_date_navidad')->and($theirs->status)->toBe('draft')->and($theirs->category)->toBe('marketing');

    // La galería y la vista previa muestran el mismo texto que se instala.
    foreach ([[$store, 'regalos'], [$spa, 'confiar']] as [$ws, $word]) {
        $api = "/api/w/{$ws->publicId()}/templates";
        $gallery = collect($this->actingAs($owner)->getJson("{$api}/gallery")->assertOk()->json('data'))->firstWhere('key', 'wa_date_navidad');
        expect($gallery['text'])->toContain($word);
        expect($this->actingAs($owner)->getJson("{$api}/library/wa_date_navidad/preview")->assertOk()->json('text'))->toContain($word);
    }
    expect(app(CurrentWorkspace::class)->run($store, fn () => Template::query()->count()))->toBe(1);
});

it('la galería del negocio trae las fechas de su país; con todos los negocios, todas', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner, 'Tienda');
    $ws->forceFill(['vertical' => 'store', 'country' => 'CO'])->save();
    $keys = fn (string $query = '') => collect($this->actingAs($owner)->getJson("/api/w/{$ws->publicId()}/templates/gallery{$query}")->assertOk()->json('data'))->pluck('key');

    expect($keys()->all())->toContain('wa_date_amor_amistad', 'wa_date_black_friday')->not->toContain('wa_date_hot_sale')->not->toContain('wa_date_buen_fin')
        // Semana Santa es para hoteles, talleres y salud, no para tiendas.
        ->not->toContain('wa_date_semana_santa');
    expect($keys('?vertical=all')->filter(fn (string $k) => str_starts_with($k, 'wa_date_'))->count())->toBe(15);
    $ws->forceFill(['country' => 'MX'])->save();
    expect($keys()->all())->toContain('wa_date_hot_sale', 'wa_date_buen_fin')->not->toContain('wa_date_amor_amistad')->not->toContain('wa_date_prima');
});
