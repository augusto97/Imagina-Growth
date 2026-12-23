<?php

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Support\CommercialCalendar;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Insights\InsightEngine;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Onboarding\Support\Verticals;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * Calendario comercial por país (rediseño v2 §11.5, modulos.md M10): fechas por año y país, a quién aplica cada momento,
 * la campaña sugerida, las excepciones de Plataforma, el calendario del espacio de trabajo, la campaña en un clic y el
 * aviso en «Recomendaciones» unas semanas antes.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Clínica Sonrisa');
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'vertical' => 'health', 'industry' => 'salud_bienestar'])->save();
    $this->email = calendarAccount($this, 'email', 'smtp');
});

function calendarAccount($test, string $channel, string $provider, array $config = []): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => $channel, 'provider' => $provider, 'display_name' => 'Cuenta '.$provider,
        'status' => 'active', 'is_default' => true, 'external_id' => (string) random_int(1000, 999999), 'config' => $config,
    ]));
}

function calendarDates(int $year, string $country): array
{
    return collect(CommercialCalendar::forYear($year, $country))->pluck('date', 'key')->all();
}

it('calcula las fechas que cambian cada año en cada país', function () {
    $co26 = calendarDates(2026, 'CO');
    $co27 = calendarDates(2027, 'CO');
    expect($co26)->toMatchArray([
        'dia_madre' => '2026-05-10', 'dia_padre' => '2026-06-21', 'amor_amistad' => '2026-09-19', 'black_friday' => '2026-11-27',
        'cyberlunes' => '2026-11-30', 'semana_santa' => '2026-03-29', 'dia_nino_co' => '2026-04-25', 'prima_junio' => '2026-06-30',
        'prima_diciembre' => '2026-12-20', 'navidad' => '2026-12-24', 'halloween' => '2026-10-31', 'regreso_clases_a' => '2026-01-19',
    ])->and($co27)->toMatchArray([
        // Segundo domingo de mayo, tercer domingo de junio, tercer sábado de septiembre y el viernes después del cuarto jueves de noviembre.
        'dia_madre' => '2027-05-09', 'dia_padre' => '2027-06-20', 'amor_amistad' => '2027-09-18', 'black_friday' => '2027-11-26',
        'cyberlunes' => '2027-11-29', 'semana_santa' => '2027-03-21', 'dia_nino_co' => '2027-04-24',
    ])->and($co26)->not->toHaveKey('hot_sale')->not->toHaveKey('dia_madre_mx');

    $mx26 = calendarDates(2026, 'MX');
    expect($mx26)->toMatchArray(['dia_madre_mx' => '2026-05-10', 'dia_nino_mx' => '2026-04-30', 'hot_sale' => '2026-05-25', 'buen_fin' => '2026-11-13'])
        ->and(calendarDates(2027, 'MX'))->toMatchArray(['dia_madre_mx' => '2027-05-10', 'buen_fin' => '2027-11-12', 'regreso_clases_mx' => '2027-08-30', 'hot_sale' => '2027-05-31'])
        ->and($mx26)->not->toHaveKey('amor_amistad')->not->toHaveKey('cyberlunes')->not->toHaveKey('prima_junio');

    $ve26 = calendarDates(2026, 'VE');
    expect($ve26)->toMatchArray(['dia_madre' => '2026-05-10', 'dia_nino_ve' => '2026-07-19', 'regreso_clases_ve' => '2026-09-16', 'declaracion_islr_ve' => '2026-03-01'])
        ->and(calendarDates(2028, 'VE'))->toMatchArray(['dia_madre' => '2028-05-14', 'dia_nino_ve' => '2028-07-16', 'semana_santa' => '2028-04-09'])
        ->and($ve26)->not->toHaveKey('hot_sale');

    // El aviso es unas semanas antes del envío sugerido.
    $mother = collect(CommercialCalendar::forYear(2026, 'CO'))->firstWhere('key', 'dia_madre');
    expect($mother['starts_communicating'])->toBe('2026-04-25')->and($mother['notice_from'])->toBe('2026-04-11')->and($mother['overridden'])->toBeFalse();
});

it('cada momento aplica a la tienda, a los servicios o a sus verticales, con la campaña más específica', function () {
    $all = collect([...CommercialCalendar::forYear(2026, 'CO'), ...CommercialCalendar::forYear(2026, 'MX'), ...CommercialCalendar::forYear(2026, 'VE')]);
    foreach ($all as $m) {
        expect($m['audiences'])->not->toBeEmpty($m['key']);
        foreach ($m['campaigns'] as $c) {
            expect(in_array($c['for'], ['store', 'services', ...Verticals::keys()], true))->toBeTrue($m['key'])
                ->and(TemplateLibrary::entry($c['template']))->not->toBeNull("{$m['key']}: {$c['template']}");
        }
        foreach ($m['audiences'] as $audience) {
            // Toda audiencia tiene una campaña que le sirve.
            $type = $audience === 'store' ? 'store' : 'services';
            expect(CommercialCalendar::campaignFor($m['campaigns'], $type, $audience === 'services' ? 'other' : $audience))->not->toBeNull("{$m['key']} / {$audience}");
        }
    }
    $mother = $all->firstWhere('key', 'dia_madre');
    expect(CommercialCalendar::appliesTo($mother['audiences'], 'services', 'health'))->toBeTrue()
        ->and(CommercialCalendar::appliesTo($mother['audiences'], 'services', 'b2b'))->toBeFalse()
        ->and(CommercialCalendar::campaignFor($mother['campaigns'], 'services', 'health')['copy']['headline'])->toBe('Consiente a mamá')
        ->and(CommercialCalendar::campaignFor($mother['campaigns'], 'both', 'health')['for'])->toBe('health')
        ->and(CommercialCalendar::campaignFor($mother['campaigns'], 'store', null)['for'])->toBe('store');
    $taxes = $all->firstWhere('key', 'declaracion_renta_co');
    expect(CommercialCalendar::appliesTo($taxes['audiences'], 'services', 'professional'))->toBeTrue()
        ->and(CommercialCalendar::appliesTo($taxes['audiences'], 'store', 'store'))->toBeFalse();
});

it('Plataforma corrige las fechas sin regla fija (Hot Sale, El Buen Fin) y las apaga por año, con auditoría', function () {
    $admin = $this->userWith2fa(['is_platform_admin' => true]);
    $url = '/api/platform/calendar/MX/hot_sale/2027';
    $this->actingAs($this->owner)->putJson($url, ['starts_on' => '2027-06-01'])->assertForbidden();

    $res = $this->actingAs($admin)->putJson($url, ['starts_on' => '2027-06-01', 'ends_on' => '2027-06-09', 'note' => 'Anuncio de la AMVO'])->assertOk();
    $hot = collect($res->json('events'))->firstWhere('key', 'hot_sale');
    expect($hot)->toMatchArray(['rule_date' => '2027-05-31', 'date' => '2027-06-01', 'ends' => '2027-06-09'])
        ->and($hot['override'])->toMatchArray(['starts_on' => '2027-06-01', 'note' => 'Anuncio de la AMVO']);
    $live = collect(CommercialCalendar::forYear(2027, 'MX'))->firstWhere('key', 'hot_sale');
    expect($live)->toMatchArray(['date' => '2027-06-01', 'ends' => '2027-06-09', 'starts_communicating' => '2027-05-25', 'overridden' => true])
        // Solo ese año y ese país.
        ->and(calendarDates(2026, 'MX')['hot_sale'])->toBe('2026-05-25');

    $this->actingAs($admin)->putJson('/api/platform/calendar/MX/buen_fin/2027', ['disabled' => true])->assertOk();
    expect(calendarDates(2027, 'MX'))->not->toHaveKey('buen_fin');
    $this->actingAs($admin)->putJson('/api/platform/calendar/MX/hot_sale/2027', ['starts_on' => '2028-01-01'])->assertUnprocessable();
    $this->actingAs($admin)->putJson('/api/platform/calendar/CO/hot_sale/2027', ['starts_on' => '2027-06-01'])->assertNotFound();
    $this->actingAs($admin)->putJson('/api/platform/calendar/MX/no_existe/2027', ['starts_on' => '2027-06-01'])->assertNotFound();

    $this->actingAs($admin)->deleteJson($url)->assertOk();
    expect(calendarDates(2027, 'MX')['hot_sale'])->toBe('2027-05-31')
        ->and(DB::table('audit_logs')->whereIn('action', ['platform.calendar_override_set', 'platform.calendar_override_removed'])->count())->toBe(3);
    expect($this->actingAs($admin)->getJson('/api/platform/calendar?country=VE&year=2026')->assertOk()->json('events.0.key'))->toBe('ano_nuevo');
});

it('el calendario del espacio de trabajo muestra lo de su país, tipo de negocio y vertical, con la campaña sugerida', function () {
    $this->travelTo(CarbonImmutable::parse('2026-04-20 09:00:00', 'America/Bogota'));
    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/calendar?days=120")->assertOk();
    $keys = collect($res->json('data'))->pluck('key');
    expect($res->json())->toMatchArray(['country' => 'CO', 'business_type' => 'services', 'vertical' => 'health'])
        ->and($keys)->toContain('dia_madre', 'vacaciones_mitad_ano_co', 'prima_junio')
        ->not->toContain('hot_sale')->not->toContain('halloween')->not->toContain('declaracion_renta_co');
    $mother = collect($res->json('data'))->firstWhere('key', 'dia_madre');
    expect($mother)->toMatchArray(['date' => '2026-05-10', 'send_on' => '2026-04-25', 'days_left' => 20, 'campaign_id' => null])
        ->and($mother['campaign'])->toMatchArray(['for' => 'health', 'channel' => 'email', 'template_key' => 'gal_promotion', 'subject' => 'Regálale a mamá un momento para ella']);

    // Una tienda de México ve el Hot Sale y no las primas de Colombia.
    $store = $this->workspaceFor($this->owner, 'Tienda MX');
    $store->forceFill(['country' => 'MX', 'timezone' => 'America/Mexico_City', 'vertical' => 'store'])->save();
    $storeKeys = collect($this->actingAs($this->owner)->getJson("/api/w/{$store->publicId()}/calendar")->assertOk()->json('data'))->pluck('key');
    expect($storeKeys)->toContain('dia_madre_mx', 'hot_sale')->not->toContain('prima_junio')->not->toContain('dia_madre');
});

it('crea la campaña del momento en borrador, con la plantilla de la galería y sus textos, una sola vez', function () {
    $this->travelTo(CarbonImmutable::parse('2026-04-20 09:00:00', 'America/Bogota'));
    $url = "/api/w/{$this->ws->publicId()}/calendar/dia_madre/campaign";
    $first = $this->actingAs($this->owner)->postJson($url)->assertCreated();
    expect($first->json())->toMatchArray(['name' => 'Día de la Madre 2026', 'channel' => 'email', 'status' => 'draft', 'created' => true]);
    $campaign = app(CurrentWorkspace::class)->run($this->ws, fn () => Campaign::query()->sole());
    $template = app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->findOrFail($campaign->template_id));
    expect($campaign->audience['all_contacts'])->toBeTrue()
        ->and($campaign->send_at?->toImmutable()->setTimezone('America/Bogota')->toDateTimeString())->toBe('2026-04-25 10:00:00')
        ->and($template->subject)->toBe('Regálale a mamá un momento para ella')->and($template->name)->toBe('Día de la Madre 2026')
        // El correo es de la campaña (0.62.0): no queda en Plantillas.
        ->and($template->campaign_id)->toBe($campaign->id)->and($template->library_key)->toBeNull()
        ->and($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/templates")->json('data'))->toBe([])
        ->and($template->body_html)->toContain('Consiente a mamá');

    $again = $this->actingAs($this->owner)->postJson($url)->assertOk();
    expect($again->json('id'))->toBe($first->json('id'))->and($again->json('created'))->toBeFalse()
        ->and(collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/calendar")->json('data'))->firstWhere('key', 'dia_madre')['campaign_id'])->toBe($first->json('id'));

    // No aplica a la vertical o ya pasó.
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/calendar/declaracion_renta_co/campaign")->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/calendar/no_existe/campaign")->assertNotFound();
});

it('avisa unas semanas antes con la campaña lista y deja de avisar cuando ya la creó', function () {
    $now = CarbonImmutable::parse('2026-04-15 03:00:00', 'America/Bogota');
    $this->travelTo($now);
    app(InsightEngine::class)->run($this->ws, $now, only: ['commercial_moment']);
    $insight = app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->where('detector_key', 'commercial_moment')->where('fingerprint', 'commercial_moment:dia_madre:2026')->sole());
    // Con la fecha y no con los días que faltan: el título se guarda y mañana ya serían otros (0.84.0, R13).
    expect($insight->title)->toBe('Día de la Madre, 10 de mayo: tu campaña ya está lista para revisar')
        ->and($insight->facts)->toBe(['moment_name' => 'Día de la Madre', 'date' => '2026-05-10', 'send_on' => '2026-04-25', 'channel' => 'email'])
        ->and($insight->impact_assumptions['notes'])->toBe(['Sugerimos enviarla el 25 de abril. La campaña queda en borrador: revísala, ajusta el texto y apruébala.'])
        ->and($insight->recommended_action)->toMatchArray(['kind' => 'calendar_campaign', 'payload' => ['moment' => 'dia_madre', 'year' => 2026]])
        ->and($insight->estimated_impact_ws)->toBeNull();

    // Antes del aviso, nada; después de crear la campaña, nada.
    $act = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/insights/{$insight->publicId()}/act")->assertOk();
    expect($act->json('to'))->toStartWith('campanas/cmp_')->and($act->json('result'))->toBe('campaign_created');
    app(InsightEngine::class)->run($this->ws, $now->addDay(), only: ['commercial_moment']);
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->where('fingerprint', 'commercial_moment:dia_madre:2026')->whereIn('status', ['new', 'seen'])->count()))->toBe(0);

    $early = CarbonImmutable::parse('2026-02-01 03:00:00', 'America/Bogota');
    $this->travelTo($early);
    app(InsightEngine::class)->run($this->ws, $early, only: ['commercial_moment']);
    expect(app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->where('fingerprint', 'commercial_moment:dia_madre:2026')->where('status', 'new')->count()))->toBe(0);
});

it('el aviso sigue siendo cierto aunque una noche no se revise, y se va el día de la fecha (0.84.0, R13)', function () {
    $this->travelTo($now = CarbonImmutable::parse('2026-05-08 03:00:00', 'America/Bogota'));
    app(InsightEngine::class)->run($this->ws, $now, only: ['commercial_moment']);
    $list = fn (string $status = 'open') => collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/insights?status={$status}")->assertOk()->json('data'))
        ->firstWhere('title', 'Día de la Madre, 10 de mayo: tu campaña ya está lista para revisar');
    $first = $list();
    // El día que sugerimos (25 de abril) ya pasó: no se le propone una fecha vieja.
    expect($first['assumptions'])->toBe(['Ya es buen momento para enviarla. La campaña queda en borrador: revísala, ajusta el texto y apruébala.'])
        ->and($first['facts'])->toBe(['moment_name' => 'Día de la Madre', 'date' => '2026-05-10', 'send_on' => '2026-04-25', 'channel' => 'Correo']);

    // Al día siguiente, sin la revisión de la noche: dice lo mismo y sigue siendo verdad.
    $this->travelTo($now->addDay()->setTime(9, 0));
    expect($list())->not->toBeNull();

    // El Día de la Madre ya no se ofrece preparar la campaña: pasa a «Vencidas» aunque la revisión no haya corrido.
    $this->travelTo($now->addDays(2)->setTime(8, 0));
    expect($list())->toBeNull()->and($list('expired'))->not->toBeNull();
});

it('aislamiento y permisos: otro espacio de trabajo no ve el calendario ni crea campañas; un lector solo ve', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("/api/w/{$this->ws->publicId()}/calendar")->assertOk();
    $this->actingAs($viewer)->postJson("/api/w/{$this->ws->publicId()}/calendar/dia_madre/campaign")->assertForbidden();
    $stranger = $this->userWith2fa();
    $this->workspaceFor($stranger, 'Otro');
    $this->actingAs($stranger)->getJson("/api/w/{$this->ws->publicId()}/calendar")->assertNotFound();
    $this->actingAs($stranger)->postJson("/api/w/{$this->ws->publicId()}/calendar/dia_madre/campaign")->assertNotFound();
    expect(DB::table('campaigns')->where('workspace_id', $this->ws->id)->count())->toBe(0);
});

it('con un número oficial de WhatsApp las fechas proponen WhatsApp y la campaña sale con el texto de la galería a revisión de Meta (M7)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-04-20 09:00:00', 'America/Bogota'));
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => fn (HttpRequest $r) => $r->method() === 'POST' && str_contains($r->url(), '/message_templates')
        ? Http::response(['id' => '9911', 'status' => 'PENDING', 'category' => 'MARKETING'])
        : Http::response(['data' => []])]);
    calendarAccount($this, 'whatsapp', 'meta_cloud', ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'token-de-prueba']);

    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/calendar?days=120")->assertOk();
    $mother = collect($res->json('data'))->firstWhere('key', 'dia_madre');
    expect($res->json('sending'))->toMatchArray(['channel' => 'whatsapp', 'notice' => null])
        ->and($mother['campaign'])->toMatchArray(['channel' => 'whatsapp', 'template_key' => 'wa_gal_promotion', 'template_name' => 'Promoción', 'subject' => null]);

    $created = $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/calendar/dia_madre/campaign")->assertCreated();
    expect($created->json())->toMatchArray(['channel' => 'whatsapp', 'status' => 'draft', 'created' => true]);
    [$template, $wa] = app(CurrentWorkspace::class)->run($this->ws, function () {
        $t = Template::query()->findOrFail(Campaign::query()->sole()->template_id);

        return [$t, DB::table('wa_templates')->where('id', $t->wa_template_id)->first()];
    });
    // La campaña lleva su copia, enlazada a la misma revisión de Meta que la instalada en Plantillas (0.62.0).
    $installed = app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->inLibrary()->where('library_key', 'wa_gal_promotion')->sole());
    expect($template->campaign_id)->not->toBeNull()->and($template->library_key)->toBeNull()
        ->and($template->wa_template_id)->toBe($installed->wa_template_id)
        ->and($wa?->status)->toBe('PENDING')->and($wa?->name)->toBe('igr_gal_promotion');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'graph.test') && str_contains($r->url(), '/message_templates'));
});

it('un WhatsApp no oficial no manda campañas: correo si está conectado y, sin canal, lo dice y no crea nada (M7)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-04-15 03:00:00', 'America/Bogota'));
    calendarAccount($this, 'whatsapp', 'imagina_whats', ['api_key' => 'clave']);
    $url = "/api/w/{$this->ws->publicId()}/calendar?days=120";
    $res = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($res->json('sending'))->toMatchArray(['channel' => 'email', 'notice' => 'unofficial'])
        ->and(collect($res->json('data'))->firstWhere('key', 'dia_madre')['campaign'])->toMatchArray(['channel' => 'email', 'template_key' => 'gal_promotion']);

    // Sin correo: sin canal, con el motivo; la campaña no se crea y el aviso lleva a Conexiones.
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->email->forceFill(['status' => 'disconnected'])->save());
    $res = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($res->json('sending'))->toMatchArray(['channel' => null, 'notice' => 'unofficial'])
        ->and(collect($res->json('data'))->firstWhere('key', 'dia_madre')['campaign']['channel'])->toBeNull();
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/calendar/dia_madre/campaign")
        ->assertUnprocessable()->assertJsonPath('errors.channel.0', fn (string $m) => str_contains($m, 'número oficial de WhatsApp o un correo'));
    expect(DB::table('campaigns')->where('workspace_id', $this->ws->id)->count())->toBe(0);

    app(InsightEngine::class)->run($this->ws, CarbonImmutable::now(), only: ['commercial_moment']);
    $insight = app(CurrentWorkspace::class)->run($this->ws, fn () => Insight::query()->where('fingerprint', 'commercial_moment:dia_madre:2026')->sole());
    expect($insight->title)->toBe('Día de la Madre, 10 de mayo: conecta WhatsApp o un correo para enviar tu campaña')
        ->and($insight->impact_assumptions['notes'])->toBe(['Cuando lo conectes, te la dejamos en borrador para que la revises. Sugerimos enviarla el 25 de abril.'])
        ->and($insight->facts['channel'])->toBeNull()
        ->and($insight->recommended_action)->toMatchArray(['to' => 'conexiones?tarjeta=whatsapp'])
        ->and($insight->recommended_action)->not->toHaveKey('kind');

    // Sin WhatsApp ni correo: lo mismo, con el motivo de que no hay WhatsApp.
    app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->where('channel', 'whatsapp')->update(['status' => 'disconnected']));
    expect($this->actingAs($this->owner)->getJson($url)->json('sending'))->toMatchArray(['channel' => null, 'notice' => 'no_whatsapp']);
});

it('todas las fechas van a quienes aceptaron promociones y el calendario dice cuántas personas son (0.84.0, revisión M22)', function () {
    foreach (CommercialCalendar::COUNTRIES as $country) {
        foreach (CommercialCalendar::forYear(2026, $country) as $moment) {
            foreach ($moment['campaigns'] as $campaign) {
                expect($campaign['segment'] ?? null)->toBeNull("{$country} / {$moment['key']}");
            }
        }
    }
    $this->travelTo(CarbonImmutable::parse('2026-04-20 09:00:00', 'America/Bogota'));
    app(CurrentWorkspace::class)->run($this->ws, function () {
        foreach (['granted', 'granted', 'revoked'] as $status) {
            $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'country' => 'CO', 'lifecycle_stage' => 'customer']);
            DB::table('contact_consents')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact->id,
                'channel' => 'email', 'purpose' => 'marketing', 'status' => $status, 'source' => 'checkout', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
    });
    $sending = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/calendar")->assertOk()->json('sending');
    expect($sending)->toMatchArray(['channel' => 'email', 'people' => 2]);
});
