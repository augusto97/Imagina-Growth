<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Agency\Support\ClientHealth;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use Tests\Feature\Agency\AgencyWorld;

/*
 * La salud de cada cliente por sus conversaciones (0.31.0, A4): WhatsApp, el agente y su IA, los chats que esperan a
 * una persona y desde cuándo, el asistente de bienvenida y las ventas desde conversaciones del mes, con un estado que
 * pone las conversaciones primero y la lista ordenada por urgencia.
 */

beforeEach(function () {
    FakeAiGateway::install();
    // Jueves 10 de diciembre de 2026, 11:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00', 'America/Bogota'));
    $this->w = AgencyWorld::make($this);
});

/** Un cliente más de la agencia «Imagina La Web». */
function agnClient($test, string $name): Workspace
{
    $ws = $test->workspaceFor($test->userWith2fa(), $name);
    $old = $ws->account_id;
    $ws->forceFill(['account_id' => $test->w->agency->id])->save();
    DB::table('accounts')->where('id', $old)->delete();

    return $ws->refresh();
}

function agnWhatsapp(Workspace $ws, string $status = 'active', array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('channel_accounts')->insert($cols + ['id' => $id, 'workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WhatsApp', 'identity' => '+57 300 '.random_int(1000000, 9999999), 'status' => $status, 'is_default' => true,
        'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function agnAgentOn(Workspace $ws): void
{
    app(CurrentWorkspace::class)->run($ws, fn () => AgentSettings::query()->create(['workspace_id' => $ws->id, 'enabled' => true, 'default_mode' => 'auto',
        'max_steps' => 6, 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
}

function agnSetupDone(Workspace $ws): void
{
    DB::table('workspace_onboarding')->insert(['workspace_id' => $ws->id, 'business_type' => 'store', 'current_step' => 'done',
        'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
}

/** Un chat abierto que espera respuesta desde hace `$minutes`; devuelve el contacto. */
function agnWaitingChat(Workspace $ws, string $account, int $minutes, array $contact = []): Contact
{
    $person = app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create($contact + ['workspace_id' => $ws->id, 'first_name' => 'Cliente',
        'phone' => '+57301'.random_int(1000000, 9999999)]));
    DB::table('conversations')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'contact_id' => $person->id,
        'channel_account_id' => $account, 'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => now()->subMinutes($minutes),
        'awaiting_since' => now()->subMinutes($minutes), 'created_at' => now()->subMinutes($minutes), 'updated_at' => now()]);

    return $person;
}

function agnOverview($test, $user = null): array
{
    return $test->actingAs($user ?? $test->w->member)->getJson($test->w->api($test->w->a, 'agency/overview'))->assertOk()->json();
}

function agnClientRow(array $overview, Workspace $ws): array
{
    return collect($overview['clients'])->firstWhere('id', $ws->publicId());
}

it('el estado pone las conversaciones primero, dice el motivo y la lista sale por urgencia', function () {
    $w = $this->w;
    $dulces = agnClient($this, 'Dulces Ana');
    $estudio = agnClient($this, 'Estudio Luz');

    // Pinturas: atiende con la IA, pero un chat espera a una persona hace 3 horas.
    $wa = agnWhatsapp($w->a);
    agnAgentOn($w->a);
    agnSetupDone($w->a);
    agnWaitingChat($w->a, $wa, 180);
    // Café Sierra: el WhatsApp se cayó, el agente está apagado y no terminó la bienvenida.
    agnWhatsapp($w->b, 'disconnected');
    // Estudio Luz: un chat espera desde hace 10 minutos.
    $waLuz = agnWhatsapp($estudio);
    agnAgentOn($estudio);
    agnSetupDone($estudio);
    agnWaitingChat($estudio, $waLuz, 10);
    // Dulces Ana: todo bien (con la IA respondiendo, un chat de hace un minuto aún está en su margen).
    $waAna = agnWhatsapp($dulces);
    agnAgentOn($dulces);
    agnSetupDone($dulces);
    agnWaitingChat($dulces, $waAna, 1);

    $res = agnOverview($this);
    expect(collect($res['clients'])->pluck('name')->all())->toBe(['Café Sierra', 'Pinturas La 14', 'Estudio Luz', 'Dulces Ana']);

    $cafe = agnClientRow($res, $w->b);
    expect($cafe['state'])->toBe(['level' => 'critical', 'reason' => 'whatsapp_down', 'signals' => ['whatsapp_down', 'agent_off', 'setup'], 'urgency' => 0])
        ->and($cafe['conversations']['whatsapp'])->toBe(['state' => 'down', 'accounts' => 1, 'active' => 0])
        ->and($cafe['conversations']['agent'])->toBe(['state' => 'off', 'mode' => 'off', 'ai_reason' => null])
        ->and($cafe['conversations']['setup']['finished'])->toBeFalse()
        ->and($cafe['conversations']['waiting'])->toBe(['count' => 0, 'oldest_since' => null, 'minutes' => null]);

    $pinturas = agnClientRow($res, $w->a);
    expect($pinturas['state']['level'])->toBe('critical')
        ->and($pinturas['state']['reason'])->toBe('waiting_long')
        ->and($pinturas['state']['signals'])->toBe(['waiting_long'])
        ->and($pinturas['conversations']['waiting']['count'])->toBe(1)
        ->and($pinturas['conversations']['waiting']['minutes'])->toBe(180)
        ->and($pinturas['conversations']['waiting']['oldest_since'])->toBe(now()->subMinutes(180)->toIso8601String())
        ->and($pinturas['conversations']['agent'])->toBe(['state' => 'on', 'mode' => 'auto', 'ai_reason' => null])
        ->and($pinturas['conversations']['setup'])->toBe(['finished' => true, 'completed' => $pinturas['conversations']['setup']['completed'], 'total' => $pinturas['conversations']['setup']['total']]);

    $luz = agnClientRow($res, $estudio);
    expect($luz['state']['level'])->toBe('attention')->and($luz['state']['reason'])->toBe('waiting')
        ->and($luz['conversations']['waiting']['minutes'])->toBe(10);

    $ana = agnClientRow($res, $dulces);
    expect($ana['state'])->toBe(['level' => 'ok', 'reason' => null, 'signals' => [], 'urgency' => count(ClientHealth::SIGNALS)])
        ->and($ana['conversations']['waiting']['count'])->toBe(0);

    expect($res['totals']['needs_attention'])->toBe(3)
        ->and($res['totals']['waiting'])->toBe(2)
        ->and($res['totals']['clients'])->toBe(4);
});

it('sin IA el agente prendido es urgente y sus chats esperan desde el primer minuto; WhatsApp con problemas, sin WhatsApp y fuera del plan', function () {
    $w = $this->w;
    $dulces = agnClient($this, 'Dulces Ana');
    $estudio = agnClient($this, 'Estudio Luz');
    foreach ([$w->a, $w->b, $dulces, $estudio] as $ws) {
        agnSetupDone($ws);
    }
    // Pinturas: el agente prendido, pero la IA de la plataforma está apagada.
    config(['igr-ai.enabled' => false]);
    FakeAiGateway::install()->enabled = false;
    $wa = agnWhatsapp($w->a);
    agnAgentOn($w->a);
    agnWaitingChat($w->a, $wa, 1);
    // Café Sierra: atiende por un número, el otro está con error y la calidad de Meta está en rojo.
    agnWhatsapp($w->b, 'active', ['quality_rating' => 'RED']);
    agnWhatsapp($w->b, 'error', ['is_default' => false]);
    // Dulces Ana: sin WhatsApp. Estudio Luz: su plan no trae la bandeja ni el agente.
    Feature::for($estudio)->deactivate(PlanResolver::feature('inbox'));
    Feature::for($estudio)->deactivate(PlanResolver::feature('ai_agent'));

    $res = agnOverview($this);
    $pinturas = agnClientRow($res, $w->a);
    expect($pinturas['conversations']['agent'])->toBe(['state' => 'no_ai', 'mode' => 'auto', 'ai_reason' => 'disabled'])
        ->and($pinturas['conversations']['waiting']['count'])->toBe(1)
        ->and($pinturas['state']['reason'])->toBe('ai_unavailable')
        ->and($pinturas['state']['signals'])->toBe(['ai_unavailable', 'waiting']);

    $cafe = agnClientRow($res, $w->b);
    expect($cafe['conversations']['whatsapp'])->toBe(['state' => 'problem', 'accounts' => 2, 'active' => 1])
        ->and($cafe['state']['signals'])->toBe(['whatsapp_problem', 'agent_off'])
        ->and($cafe['state']['level'])->toBe('attention');

    expect(agnClientRow($res, $dulces)['state']['signals'])->toBe(['agent_off', 'no_whatsapp'])
        ->and(agnClientRow($res, $dulces)['conversations']['whatsapp']['state'])->toBe('none');

    $luz = agnClientRow($res, $estudio);
    expect($luz['conversations']['whatsapp']['state'])->toBe('not_in_plan')
        ->and($luz['conversations']['agent']['state'])->toBe('not_in_plan')
        ->and($luz['state']['level'])->toBe('ok');
    expect(collect($res['clients'])->pluck('name')->all())->toBe(['Pinturas La 14', 'Café Sierra', 'Dulces Ana', 'Estudio Luz']);
});

it('un número activo que no puede enviar también es una falla de WhatsApp (0.87.0)', function () {
    $w = $this->w;
    agnSetupDone($w->a);
    agnAgentOn($w->a);
    // Desde antes de actualizar: nadie anotó la caída para la agencia y el estado sale de la cuenta.
    agnWhatsapp($w->a, 'active', ['problem' => 'billing', 'problem_since' => now()->subWeek()]);
    $row = agnClientRow(agnOverview($this), $w->a);
    expect($row['conversations']['whatsapp'])->toBe(['state' => 'problem', 'accounts' => 1, 'active' => 1])
        ->and($row['state']['signals'])->toContain('whatsapp_problem')->and($row['fallen'])->toBe([]);
});

it('las ventas desde conversaciones del mes son la misma cifra del Inicio del cliente', function () {
    $w = $this->w;
    agnWhatsapp($w->a);
    DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $w->a->id, 'contact_id' => strtoupper((string) Str::ulid()),
        'origin' => 'whatsapp', 'stage' => 'won', 'won_at' => now(), 'value_ws' => 90000, 'created_at' => now(), 'updated_at' => now()]);
    AgencyWorld::order($w->a, 50000);                                                        // una venta de la tienda, no de un chat

    $res = agnOverview($this);
    [$from, $to] = MoneyGenerated::month($w->a);
    $expected = app(MoneyGenerated::class)->fromConversations($w->a, $from, $to);
    $home = $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'home'))->assertOk()->json('conversations.sales');
    $sales = agnClientRow($res, $w->a)['conversations']['sales'];

    expect($sales)->toBe(['currency' => 'COP', 'total' => '90000.00', 'orders' => 1])
        ->and($sales['total'])->toBe($expected['total'])
        ->and($sales['total'])->toBe($home['total'])
        ->and(agnClientRow($res, $w->b)['conversations']['sales']['total'])->toBe('0.00');
});

it('lee todos los clientes en lote: una consulta de cuentas de WhatsApp y una de ajustes del agente, sean dos o cinco', function () {
    $w = $this->w;
    $counting = false;
    $tables = [];
    DB::listen(function ($query) use (&$counting, &$tables) {
        foreach (array_keys($counting ? $tables : []) as $table) {
            $tables[$table] += str_contains($query->sql, 'from `'.$table.'`') ? 1 : 0;
        }
    });
    $measure = function () use (&$counting, &$tables): array {
        agnOverview($this);                                                                  // calienta la caché corta
        $tables = ['channel_accounts' => 0, 'ai_agent_settings' => 0];
        $counting = true;
        agnOverview($this);
        $counting = false;

        return $tables;
    };
    agnWhatsapp($w->a);
    agnAgentOn($w->a);
    $two = $measure();
    foreach (['Dulces Ana', 'Estudio Luz', 'Hotel Mar'] as $name) {
        $ws = agnClient($this, $name);
        agnWhatsapp($ws);
        agnAgentOn($ws);
    }

    expect($two)->toBe(['channel_accounts' => 1, 'ai_agent_settings' => 1])
        ->and($measure())->toBe(['channel_accounts' => 1, 'ai_agent_settings' => 1]);
});

it('solo personas de la agencia ven la salud de sus clientes', function () {
    $w = $this->w;
    $this->actingAs($w->clientOwnerA)->getJson($w->api($w->a, 'agency/overview'))->assertForbidden();
    $this->actingAs($w->foreignOwner)->getJson($w->api($w->a, 'agency/overview'))->assertNotFound();
    $owner = agnOverview($this, $w->owner);
    expect(collect($owner['clients'])->pluck('conversations')->filter()->count())->toBe(2)
        ->and(collect($owner['clients'])->pluck('state')->filter()->count())->toBe(2);
});
