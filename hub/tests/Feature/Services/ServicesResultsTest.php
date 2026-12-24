<?php

use App\Analytics\Semantic\Period;
use App\Domain\Agency\Reports\MonthlyReportFacts;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Queries\ServicesKpis;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Resultados de un negocio sin tienda (rediseño v2 §11.2, modulos.md M18): embudo, fuentes, primera respuesta, citas y
 * asistencia, cotizaciones, cierre, valor ganado y lo que trajo cada lead ganado, acotado por espacio de trabajo.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner, 'Clínica Sonrisa');
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota', 'vertical' => 'health'])->save();
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'America/Bogota'));
});

function resultsContact($test): string
{
    $id = (string) Str::ulid();
    DB::table('contacts')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function resultsLead($test, string $origin, array $attrs = []): Lead
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $origin, $attrs) {
        $lead = new Lead;
        $lead->forceFill($attrs + [
            'workspace_id' => $test->ws->id, 'pipeline_id' => Pipelines::default($test->ws->id)->id, 'contact_id' => resultsContact($test),
            'stage' => 'new', 'origin' => $origin, 'source' => ['channel' => $origin === 'form' ? 'paid_social' : 'whatsapp'], 'score' => 10, 'temperature' => 'cold', 'score_reasons' => [],
        ])->save();

        return $lead;
    });
}

function resultsWin($test, Lead $lead, string $value): void
{
    app(CurrentWorkspace::class)->run($test->ws, fn () => app(ChangeLeadStage::class)->handle($test->ws, $lead->refresh(), 'won', 'user', null, $value));
}

it('las fuentes que empatan salen siempre en el mismo orden', function () {
    foreach (['whatsapp', 'form', 'booking'] as $i => $origin) {
        resultsLead($this, $origin, ['created_at' => now()->subDays(5 - $i)]);
    }
    resultsLead($this, 'form', ['created_at' => now()->subDay()]);
    $sources = ServicesKpis::origins($this->ws->id, Period::make('America/Bogota', '2026-11-01', '2026-11-20'));
    expect(array_column($sources, 'origin'))->toBe(['form', 'booking', 'whatsapp']);
});

it('arma el embudo y las métricas del periodo con lo que trajo cada lead ganado', function () {
    // Cuatro leads: dos de formulario (uno ganado por un flujo), uno de WhatsApp ganado y uno de la agenda perdido.
    $flow = (string) Str::ulid();
    DB::table('flows')->insert(['id' => $flow, 'workspace_id' => $this->ws->id, 'name' => 'Cotización sin respuesta', 'status' => 'active', 'trigger' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $byFlow = resultsLead($this, 'form', ['created_at' => now()->subDays(5), 'first_response_at' => now()->subDays(5)->addMinutes(4)]);
    $plain = resultsLead($this, 'form', ['created_at' => now()->subDays(3)]);
    $chat = resultsLead($this, 'whatsapp', ['created_at' => now()->subDays(2), 'first_response_at' => now()->subDays(2)->addMinutes(20)]);
    $lost = resultsLead($this, 'booking', ['created_at' => now()->subDays(1)]);
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(ChangeLeadStage::class)->handle($this->ws, $byFlow, 'contacted', 'user'));
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lost, 'lost', 'user', null, null, 'Muy caro'));
    // Un mensaje del flujo con clic dos días antes de ganarse.
    DB::table('messages')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $byFlow->contact_id, 'channel' => 'whatsapp',
        'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow', 'source_id' => $flow, 'flow_id' => $flow, 'status' => 'read',
        'sent_at' => now()->subDays(2), 'clicked_at' => now()->subDays(2), 'created_at' => now()->subDays(2), 'updated_at' => now()]);
    resultsWin($this, $byFlow, '2400000');
    resultsWin($this, $chat, '600000');
    // Citas: una cumplida, una no asistida y una próxima.
    $service = (string) Str::ulid();
    DB::table('booking_services')->insert(['id' => $service, 'workspace_id' => $this->ws->id, 'name' => 'Limpieza', 'slug' => 'limpieza', 'duration_min' => 30, 'created_at' => now(), 'updated_at' => now()]);
    foreach ([['completed', -3], ['no_show', -2], ['booked', 2]] as [$status, $days]) {
        DB::table('appointments')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $plain->contact_id, 'service_id' => $service,
            'starts_at' => now()->addDays($days), 'ends_at' => now()->addDays($days)->addMinutes(30), 'status' => $status, 'channel' => 'page', 'created_at' => now()->subDays(4), 'updated_at' => now()]);
    }
    // Cotizaciones: una del cotizador (sin ganar) y una propuesta al lead de WhatsApp (que se ganó).
    DB::table('quotes')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'calculator_id' => (string) Str::ulid(), 'contact_id' => $plain->contact_id,
        'lead_id' => $plain->id, 'answers' => '{}', 'estimate_min' => '100000', 'estimate_max' => '200000', 'currency' => 'COP', 'created_at' => now()->subDays(3), 'updated_at' => now()]);
    DB::table('lead_activities')->insert(['workspace_id' => $this->ws->id, 'lead_id' => $chat->id, 'kind' => 'stage', 'actor' => 'user', 'data' => json_encode(['from' => 'contacted', 'to' => 'proposal']), 'created_at' => now()->subDay()]);

    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results?days=30")->assertOk()->json();
    expect($res['kpis']['leads']['value'])->toEqual(4.0)
        ->and($res['kpis']['won_value']['value'])->toEqual(3000000.0)
        ->and($res['kpis']['close_rate']['value'])->toEqual(66.7)
        ->and($res['kpis']['first_response_minutes']['value'])->toEqual(12.0)
        ->and($res['leads']['total'])->toBe(4)
        ->and(collect($res['leads']['by_origin'])->pluck('count', 'origin')->all())->toMatchArray(['form' => 2, 'whatsapp' => 1, 'booking' => 1])
        ->and(collect($res['leads']['by_source'])->firstWhere('channel', 'paid_social'))->toMatchArray(['leads' => 2, 'won' => 1, 'won_value' => '2400000.00'])
        ->and($res['leads']['funnel']['pipeline']['name'])->toBe('Pacientes')
        ->and(collect($res['leads']['funnel']['stages'])->pluck('leads', 'stage')->all())->toMatchArray(['new' => 4, 'contacted' => 2, 'won' => 2, 'lost' => 1])
        ->and(array_sum(array_column($res['leads']['series'], 'leads')))->toBe(4)
        ->and($res['appointments'])->toMatchArray(['booked' => 3, 'completed' => 1, 'no_show' => 1, 'pending' => 0, 'upcoming' => 1, 'attendance_rate' => 0.5])
        ->and($res['quotes'])->toMatchArray(['sent' => 2, 'from_calculator' => 1, 'proposals' => 1, 'accepted' => 1, 'accepted_value' => '600000.00', 'acceptance_rate' => 0.5])
        ->and($res['won'])->toMatchArray(['count' => 2, 'value' => '3000000.00']);
    // Cada venta va por donde llegó, como en el Inicio (0.84.0): la automatización que ayudó sale aparte, sin sumar otra vez.
    $groups = collect($res['attribution']['groups'])->keyBy('key');
    expect($groups['forms'])->toMatchArray(['count' => 1, 'value' => '2400000.00'])
        ->and($groups['chats'])->toMatchArray(['count' => 1, 'value' => '600000.00'])
        ->and($groups->has('flows'))->toBeFalse()
        ->and($res['attribution']['platform_value'])->toBe('3000000.00')
        ->and($res['attribution']['flows'][0])->toMatchArray(['name' => 'Cotización sin respuesta', 'count' => 1]);

    // Un periodo propio; el anterior para comparar.
    $custom = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results?from=2026-11-01&to=2026-11-20")->assertOk()->json();
    expect($custom['period'])->toMatchArray(['from' => '2026-11-01', 'to' => '2026-11-20'])->and($custom['kpis']['leads']['previous'])->toEqual(0.0);
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results?from=2025-01-01&to=2026-11-20")->assertUnprocessable();
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results?days=12")->assertUnprocessable();
    // 90 días van por semana (lunes) y un año por mes, con los mismos totales.
    foreach (['90' => 'week', '365' => 'month'] as $days => $granularity) {
        $long = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results?days={$days}")->assertOk()->json();
        expect($long['period']['granularity'])->toBe($granularity)
            ->and(array_sum(array_column($long['leads']['series'], 'leads')))->toBe(4)
            ->and(array_sum(array_column($long['leads']['series'], 'won')))->toBe(2);
    }
});

it('por fuente cuenta los ganados del periodo aunque hubieran llegado antes: suman lo mismo que el encabezado', function () {
    // Llegó hace 60 días y se ganó hoy; otro del mismo canal llegó y sigue abierto; uno de formulario se perdió.
    $old = resultsLead($this, 'whatsapp', ['created_at' => now()->subDays(60)]);
    resultsLead($this, 'whatsapp', ['created_at' => now()->subDays(2)]);
    $lost = resultsLead($this, 'form', ['created_at' => now()->subDays(4)]);
    resultsWin($this, $old, '900000');
    app(CurrentWorkspace::class)->run($this->ws, fn () => app(ChangeLeadStage::class)->handle($this->ws, $lost, 'lost', 'user', null, null, 'Muy caro'));

    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results?days=30")->assertOk()->json();
    $sources = collect($res['leads']['by_source'])->keyBy('channel');
    expect($res['won'])->toBe(['count' => 1, 'value' => '900000.00'])
        ->and($sources->sum('won'))->toBe($res['won']['count'])
        ->and($sources->sum(fn ($s) => (float) $s['won_value']))->toEqual((float) $res['won']['value'])
        ->and($sources['whatsapp'])->toMatchArray(['leads' => 1, 'won' => 1, 'won_value' => '900000.00', 'close_rate' => 1.0])
        ->and($sources['paid_social'])->toMatchArray(['leads' => 1, 'won' => 0, 'close_rate' => 0.0]);
});

it('lo que generó la plataforma es la misma cifra en Resultados, el Inicio y el informe mensual (0.76.0)', function () {
    $this->useIngestInfrastructure();
    FakeAiGateway::install();
    $win = function (string $origin, int $value, array $extra = []): Lead {
        return resultsLead($this, $origin, $extra + ['stage' => 'won', 'value_ws' => $value, 'won_at' => now()->subDays(2), 'created_at' => now()->subDays(9)]);
    };
    $win('landing', 100000);
    $win('meta_lead_ads', 200000);
    $win('google_lead_form', 300000);
    $win('linkedin_lead_form', 400000);
    // Creado a mano: es una venta, pero la plataforma no lo trajo aunque después le haya llegado una campaña con clic.
    $manual = $win('manual', 5000000);
    $campaign = (string) Str::ulid();
    DB::table('campaigns')->insert(['id' => $campaign, 'workspace_id' => $this->ws->id, 'name' => 'Promo', 'channel' => 'whatsapp', 'status' => 'sent', 'audience' => '[]', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('messages')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $manual->contact_id, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing',
        'source_type' => 'campaign', 'source_id' => $campaign, 'campaign_id' => $campaign, 'status' => 'read', 'sent_at' => now()->subDays(3), 'clicked_at' => now()->subDays(3), 'created_at' => now()->subDays(3), 'updated_at' => now()]);
    // Un cobro por enlace que no ganó un lead también es una venta que trajo la plataforma.
    DB::table('payment_links')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'payment_account_id' => (string) Str::ulid(), 'provider' => 'wompi', 'concept' => 'Consulta', 'amount' => 50000,
        'paid_amount' => 50000, 'currency' => 'COP', 'status' => 'paid', 'paid_at' => now()->subDay(), 'counts_in' => 'charge', 'created_via' => 'inbox', 'created_at' => now()->subDay(), 'updated_at' => now()]);

    $w = "/api/w/{$this->ws->publicId()}";
    $results = $this->actingAs($this->owner)->getJson("{$w}/services/results?from=2026-11-01&to=2026-11-20")->assertOk()->json();
    $summary = $this->actingAs($this->owner)->getJson("{$w}/analytics/summary?from=2026-11-01&to=2026-11-20")->assertOk()->json('data');
    $home = $this->actingAs($this->owner)->getJson("{$w}/home")->assertOk()->json();
    $report = app(MonthlyReportFacts::class)->build($this->ws, CarbonImmutable::now('America/Bogota'));

    expect($report['modo'])->toBe('servicios')
        ->and((float) $results['attribution']['platform_value'])->toBe(1050000.0)
        ->and((float) $summary['generated']['total'])->toBe(1050000.0)
        ->and((float) $home['money']['total'])->toBe(1050000.0)
        ->and((float) $report['dinero_generado']['total'])->toBe(1050000.0)
        ->and((float) $summary['generated']['store_total'])->toBe(6050000.0)
        ->and((float) collect($report['kpis'])->firstWhere('clave', 'ventas')['valor'])->toBe(6050000.0);
    // La tabla es el desglose de esa cifra: suma lo mismo.
    $groups = collect($results['attribution']['groups'])->pluck('value', 'key');
    expect($groups->only(['forms', 'ads', 'charges', 'other'])->all())->toEqual(['forms' => '100000.00', 'ads' => '900000.00', 'charges' => '50000.00', 'other' => '5000000.00'])
        ->and((float) $groups->except('other')->sum(fn ($v) => (float) $v))->toBe(1050000.0);
    // Los cuatro orígenes tienen su nombre, no «Otros».
    expect(collect($results['leads']['by_origin'])->pluck('label', 'origin')->only(['landing', 'meta_lead_ads', 'google_lead_form', 'linkedin_lead_form'])->all())
        ->toEqualCanonicalizing(['landing' => 'Páginas de captura', 'meta_lead_ads' => 'Formularios de Facebook e Instagram', 'google_lead_form' => 'Formularios de Google Ads', 'linkedin_lead_form' => 'Formularios de LinkedIn']);
});

it('«De dónde salió lo ganado» parte el dinero igual que la tarjeta de arriba y el Inicio (0.84.0, R6)', function () {
    FakeAiGateway::install();
    // Llegó por WhatsApp, tocó un mensaje de una automatización dos días antes y compró.
    $flow = (string) Str::ulid();
    DB::table('flows')->insert(['id' => $flow, 'workspace_id' => $this->ws->id, 'name' => 'Cotización sin respuesta', 'status' => 'active', 'trigger' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $chat = resultsLead($this, 'whatsapp', ['stage' => 'won', 'value_ws' => 1000000, 'won_at' => now()->subDay(), 'created_at' => now()->subDays(6)]);
    DB::table('messages')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $chat->contact_id, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing',
        'source_type' => 'flow', 'source_id' => $flow, 'flow_id' => $flow, 'status' => 'read', 'sent_at' => now()->subDays(3), 'clicked_at' => now()->subDays(3), 'created_at' => now()->subDays(3), 'updated_at' => now()]);
    $link = fn (array $extra) => DB::table('payment_links')->insert($extra + ['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'payment_account_id' => (string) Str::ulid(), 'provider' => 'wompi', 'concept' => 'Sesión',
        'currency' => 'COP', 'status' => 'paid', 'paid_at' => now()->subDay(), 'counts_in' => 'charge', 'created_via' => 'inbox', 'created_at' => now()->subDay(), 'updated_at' => now()]);
    // Un paquete que el equipo anotó (se pagó en el negocio): es una venta, pero no la trajo la plataforma.
    $link(['provider' => PaymentLink::MANUAL, 'package_purchase_id' => (string) Str::ulid(), 'created_via' => 'package', 'amount' => 450000, 'paid_amount' => 450000]);
    // Un cobro mandado dentro de un chat es de los chats; el que salió de «Cobros», un cobro por enlace.
    $talk = (string) Str::ulid();
    DB::table('conversations')->insert(['id' => $talk, 'workspace_id' => $this->ws->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => (string) Str::ulid(), 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    $link(['conversation_id' => $talk, 'amount' => 80000, 'paid_amount' => 80000]);
    $link(['amount' => 30000, 'paid_amount' => 30000]);

    $w = "/api/w/{$this->ws->publicId()}";
    $results = $this->actingAs($this->owner)->getJson("{$w}/services/results?from=2026-11-01&to=2026-11-20")->assertOk()->json();
    $summary = $this->actingAs($this->owner)->getJson("{$w}/analytics/summary?from=2026-11-01&to=2026-11-20")->assertOk()->json('data');
    $home = $this->actingAs($this->owner)->getJson("{$w}/home")->assertOk()->json('money');
    $groups = collect($results['attribution']['groups'])->where('count', '>', 0)->pluck('value', 'key');

    expect($groups->all())->toEqual(['chats' => '1080000.00', 'charges' => '30000.00', 'other' => '450000.00'])
        ->and($results['attribution']['platform_value'])->toBe('1110000.00')
        ->and($summary['generated']['total'])->toEqual(1110000)
        ->and($home['parts']['chats']['revenue'])->toBe($groups['chats'])
        ->and($home['parts']['flows']['revenue'])->toBe('0.00')
        // La automatización ayudó y se dice aparte, sin quitarle la venta al chat.
        ->and($results['attribution']['flows'])->toBe([['id' => 'fl_'.$flow, 'name' => 'Cotización sin respuesta', 'count' => 1, 'value' => '1000000.00']]);
});

it('va en caché corta y responde rápido', function () {
    resultsLead($this, 'form');
    $url = "/api/w/{$this->ws->publicId()}/services/results";
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('kpis.leads.value', 1);
    resultsLead($this, 'form');
    // En caché: el segundo lead aparece al vencer la caché (2 minutos).
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('kpis.leads.value', 1);
    $this->travel(3)->minutes();
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('kpis.leads.value', 2);
});

it('solo cuenta lo del espacio de trabajo y respeta los permisos', function () {
    resultsLead($this, 'form');
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra clínica');
    $theirs = (string) Str::ulid();
    DB::table('contacts')->insert(['id' => $theirs, 'workspace_id' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('leads')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $other->id, 'contact_id' => $theirs, 'stage' => 'won', 'origin' => 'form',
        'value_ws' => '9999999', 'won_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $res = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/services/results")->assertOk();
    expect($res->json('kpis.leads.value'))->toEqual(1)->and($res->json('won.count'))->toBe(0)->and($res->json('kpis.won_value.value'))->toEqual(0);

    $this->actingAs($this->owner)->getJson("/api/w/{$other->publicId()}/services/results")->assertNotFound();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("/api/w/{$this->ws->publicId()}/services/results")->assertOk();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("/api/w/{$this->ws->publicId()}/services/results")->assertForbidden();
});
