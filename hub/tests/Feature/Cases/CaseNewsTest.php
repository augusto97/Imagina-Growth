<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Messaging\Models\TrackedLink;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Library\InstallLibraryTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

/*
 * Lo que le llega al cliente de su caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §4 y §5): su enlace, que es una clave y no se guarda; la plantilla
 * «Novedad de tu caso», con su botón, y el correo con la marca del negocio. Ayudas con el prefijo `cnw`.
 */

uses(MessagingFixtures::class);

/** Con envíos de verdad a un Meta de mentira, que aprueba la plantilla apenas la recibe. */
function cnwSetup($test): void
{
    casSetup($test, real: true);
    app()->forgetInstance(TemplateRenderer::class);
    Http::fake([
        'graph.test/*/message_templates*' => Http::response(['id' => '777', 'status' => 'APPROVED', 'category' => 'UTILITY']),
        'graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]]),
    ]);
}

/** @return list<array<string, mixed>> los mensajes que se le pidieron a Meta */
function cnwMessages(): array
{
    return Http::recorded(fn ($request) => str_ends_with($request->url(), '/messages'))->map(fn (array $r) => $r[0]->data())->values()->all();
}

function cnwToken($test, SupportCase $case): string
{
    return casIn($test, fn () => CaseLink::token(casNow($test, $case)));
}

function cnwUrl($test, SupportCase $case): string
{
    return casIn($test, fn () => CaseLink::url($test->ws, casNow($test, $case)));
}

it('el enlace del caso sale corto con su propia clave, y esa clave no queda guardada', function () {
    cnwSetup($this);
    $case = casOpen($this, ['chat' => casChat($this)]);
    $short = 'https://go.test/c/'.cnwToken($this, $case);
    expect(cnwMessages()[0]['text']['body'])->toEndWith($short);

    // Por correo, igual.
    $this->travelTo(now()->addHours(25));
    $sent = $this->fakeSes();
    casDo($this, fn (CaseDesk $d) => $d->tell($case, 'Ya lo vimos. Mira https://tienda.test/envios', [], $this->owner->id));
    $mail = quoted_printable_decode((string) collect($sent)->firstWhere('name', 'SendEmail')['Content']['Raw']['Data']);
    expect($mail)->toContain('href="'.$short.'"')->toContain('Aquí ves en qué va: '.$short)->not->toContain('/caso/');
    expect(TrackedLink::withoutWorkspaceScope()->pluck('url')->unique()->values()->all())->toBe(['https://tienda.test/envios']);

    $this->get('/c/'.cnwToken($this, $case))->assertRedirect(cnwUrl($this, $case))->assertHeader('Referrer-Policy', 'no-referrer');
    $token = cnwToken($this, $case);
    $this->get('/c/'.substr($token, 0, 63).($token[63] === 'a' ? 'b' : 'a'))->assertNotFound();
    $this->get('/c/'.str_repeat('A', 40))->assertNotFound();
    casIn($this, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact, $this->owner->id));
    $this->get('/c/'.$token)->assertNotFound();
});

it('«Novedad de tu caso» sale de la biblioteca, se manda a aprobar y llega con un botón a la página del caso', function () {
    cnwSetup($this);
    $made = casIn($this, fn () => app(InstallLibraryTemplate::class)->handle($this->ws->refresh(), 'wa_case_update', null, $this->owner->id));
    $asked = Http::recorded(fn ($request) => str_ends_with($request->url(), '/message_templates'))->map(fn (array $r) => $r[0]->data())->first();
    expect($made['whatsapp']['status'])->toBe('submitted')->and([$asked['name'], $asked['language'], $asked['category']])->toBe(['igr_case_update', 'es', 'UTILITY'])
        ->and(collect($asked['components'])->firstWhere('type', 'BODY')['text'])->toBe('Novedad de tu caso {{1}} en {{2}}: {{3}}. Toca el botón para verlo completo y decirnos si falta algo.')
        ->and(collect($asked['components'])->firstWhere('type', 'BUTTONS')['buttons'])->toBe([['type' => 'URL', 'text' => 'Ver mi caso', 'url' => 'https://go.test/c/{{1}}', 'example' => ['https://go.test/c/Ab3dEf7h']]]);

    casSettings($this, ['template' => $made['template']->publicId()]);
    $case = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, "Te enviamos otra.\nLlega el martes.", [], true, $this->owner->id));
    $sent = array_map(fn (array $m) => array_map(fn (array $c) => array_column($c['parameters'], 'text'), $m['template']['components']), cnwMessages());
    expect(casLast($case, 'opened')->sent_by)->toBe('template')->and(casLast($case, 'resolved')->sent_by)->toBe('template')
        ->and($sent)->toBe([[['1001', $this->ws->name, 'lo recibimos'], [cnwToken($this, $case)]], [['1001', $this->ws->name, 'ya tiene respuesta'], [cnwToken($this, $case)]]]);
    $this->get('/c/'.$sent[1][1][0])->assertRedirect(cnwUrl($this, $case));
});

it('la plantilla dice algo cierto en cualquier paso y sirve en los tres países', function () {
    casSetup($this);
    $entry = (array) TemplateLibrary::entry('wa_case_update');
    $text = (string) TemplateLibrary::attributes('wa_case_update')['body_text'];
    // La fecha para responder no va: cuando el caso ya tiene respuesta, «te respondemos a más tardar» sería mentira.
    expect($entry['verticals'])->toBe(['all'])->and($text)->not->toContain('caso.fecha')->and(WhatsAppLibrary::language('MX'))->toBe('es_MX')
        ->and(WhatsAppLibrary::compile($entry, $text)['examples'][2])->toBe('ya tiene respuesta');
    foreach (['opened', 'reviewing', 'waiting', 'told', 'step', 'extended', 'resolved', 'reopened', 'cancelled', 'link'] as $kind) {
        expect(CaseTexts::news($kind))->not->toBe('')->not->toContain("\n");
    }
});

it('con un número no oficial el botón sale como un enlace dentro del texto', function () {
    casSetup($this);
    casIn($this, fn () => $this->wa->forceFill(['provider' => 'imagina_whats'])->save());
    $made = casIn($this, fn () => app(InstallLibraryTemplate::class)->handle($this->ws->refresh(), 'wa_case_update', null, $this->owner->id));

    expect($made['whatsapp']['status'])->toBe('linked')->and(casIn($this, fn () => WaTemplate::query()->findOrFail($made['template']->refresh()->wa_template_id))->status)->toBe('APPROVED');
});

it('el correo lleva la marca del negocio y se lee con cualquier color', function (string $color, string $on) {
    casSetup($this);
    $this->ws->forceFill(['brand_kit' => ['color' => $color], 'settings' => ['business_profile' => ['name' => 'Pinturas La 14', 'logo_url' => 'https://tienda.test/logo.png']] + (array) $this->ws->settings])->save();
    $case = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, "Te enviamos <b>otra</b>.\n=1+1", [], true, $this->owner->id));
    $html = end($this->mailer->dispatched)->context['html'];

    expect($html)->toContain('<img src="https://tienda.test/logo.png" alt="Pinturas La 14"')->toContain("background:{$color};color:{$on}")
        ->toContain('Te enviamos &lt;b&gt;otra&lt;/b&gt;.<br />')->toContain('Si no quedó resuelto, dilo aquí hasta el 11 de enero.')
        ->toContain('Si quieres contestarnos, hazlo en esa página: así queda en tu caso.')->not->toContain('<b>')
        ->and(ReadableColor::ratio($color, $on))->toBeGreaterThanOrEqual(4.5);
})->with([['#FDE68A', '#111827'], ['#0B1220', '#FFFFFF']]);

it('sin logo ni color dice el nombre del negocio', function () {
    casSetup($this);
    casOpen($this);

    expect($this->mailer->dispatched[0]->context['html'])->not->toContain('<img')->toContain($this->ws->name);
});
