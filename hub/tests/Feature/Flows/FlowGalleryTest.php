<?php

use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryCatalog;
use App\Domain\Flows\Models\Flow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Agency\AgencyWorld;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Mensajes → Automatizaciones (rediseño v2, frente de Mensajes): la galería de «Nueva automatización» por objetivo y tipo
 * de negocio, la vista previa del recorrido con sus mensajes y el resultado del mes de cada automatización en la lista.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->fakeCoupons();
});

it('cada flujo de la biblioteca tiene objetivo y audiencia, y los de una estrategia la enlazan', function () {
    foreach ([...FlowLibrary::all(), ...FlowLibrary::extras()] as $flow) {
        expect(LibraryCatalog::GOALS)->toContain(LibraryCatalog::goal($flow['key']))
            ->and(['store', 'services', 'both'])->toContain(LibraryCatalog::audience($flow['key']));
    }
    $library = collect($this->actingAs($this->owner)->getJson($this->api('/library'))->assertOk()->json('data'))->keyBy('key');
    expect($library['abandoned_cart'])->toMatchArray(['goal' => 'recover_sales', 'audience' => 'store', 'strategy' => 'abandoned_cart', 'channels' => ['whatsapp', 'email'], 'messages' => 4])
        ->and($library['service_lead'])->toMatchArray(['goal' => 'convert_leads', 'audience' => 'services', 'strategy' => 'service_lead'])
        ->and($library['appointment_confirmation']['goal'])->toBe('appointments')
        ->and($library['property_interest']['verticals'])->toBe(['real_estate'])
        // Los que apoyan una estrategia de varios bloques llevan a ella (VIP → Puntos y niveles).
        ->and($library['vip_welcome']['strategy'])->toBe('loyalty_points')
        ->and($library['post_purchase']['strategy'])->toBeNull()
        ->and($library['abandoned_cart']['goal_event'])->toBe('order.paid');

    // La vertical ordena: una clínica ve primero la confirmación de citas.
    $this->ws->forceFill(['vertical' => 'health'])->save();
    $health = collect($this->actingAs($this->owner)->getJson($this->api('/library'))->json('data'))->keyBy('key');
    expect($health['appointment_confirmation']['rank'])->toBe(1)->and($health['abandoned_cart']['rank'])->toBeNull();
});

it('las condiciones de cada recorrido listo traen todo lo que la pantalla muestra (0.84.0)', function () {
    // «Navegación abandonada» venía sin filtros ni medida: «Ver recorrido» y su constructor rompían la pantalla (M9).
    $walk = function (array $group, string $key) use (&$walk): void {
        foreach ($group['conditions'] as $c) {
            if (isset($c['conditions'])) {
                $walk($c, $key);
            } elseif (($c['type'] ?? null) === 'event') {
                expect($c)->toHaveKeys(['event', 'filters', 'measure', 'operator'], "Automatización «{$key}»: una condición de evento incompleta.");
            }
        }
    };
    foreach ([...FlowLibrary::all(), ...FlowLibrary::extras()] as $flow) {
        foreach ($flow['graph']['nodes'] ?? [] as $node) {
            if (is_array($node['config']['definition'] ?? null)) {
                $walk($node['config']['definition'], $flow['key']);
            }
        }
    }
});

it('muestra el recorrido y los mensajes de un flujo listo antes de crearlo', function () {
    $res = $this->actingAs($this->owner)->getJson($this->api('/library/appointment_confirmation'))->assertOk();
    $messages = collect($res->json('messages'))->keyBy('template_key');
    expect($res->json('graph.nodes'))->not->toBeEmpty()
        ->and($res->json('trigger.event'))->toBe('appointment.booked')
        ->and($messages['appointment_confirm']['channel'])->toBe('email')
        ->and($messages['appointment_confirm']['subject'])->not->toContain('{{')
        ->and($messages['wa_appointment_confirm']['buttons'])->toBe(['Confirmo', 'Reprogramar'])
        ->and($messages['wa_appointment_confirm']['text'])->toContain('cita')->not->toContain('{{')
        ->and($messages['wa_appointment_confirm']['kind'])->toBe('utility');

    // Sin WhatsApp conectado el recorrido ya viene sin sus pasos.
    DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['status' => 'disconnected']);
    $email = $this->actingAs($this->owner)->getJson($this->api('/library/appointment_confirmation'))->assertOk();
    expect(collect($email->json('messages'))->pluck('channel')->unique()->values()->all())->toBe(['email'])->and($email->json('whatsapp_connected'))->toBeFalse();

    $this->actingAs($this->owner)->getJson($this->api('/library/no_existe'))->assertNotFound();
    // Los que hace su módulo no tienen recorrido propio.
    expect($this->actingAs($this->owner)->getJson($this->api('/library/nps'))->assertOk()->json('graph'))->toBeNull();
});

it('la lista dice el resultado del mes de cada automatización y su grupo de control', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'America/Bogota'));
    $id = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true])->assertCreated()->json('id');
    $flow = Flow::findByPublicId($id);
    $run = fn (bool $holdout, ?string $exit) => DB::table('flow_runs')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'flow_id' => $flow->id, 'flow_version_id' => $flow->current_version_id,
        'contact_id' => $this->contact->id, 'status' => $exit === null ? 'waiting' : 'completed', 'is_holdout' => $holdout, 'exit_reason' => $exit,
        'trigger_key' => 'event:'.Str::ulid(), 'context' => '{}', 'started_at' => now()->subDays(3), 'ended_at' => $exit === null ? null : now()->subDay(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $run(false, 'goal_reached');
    $run(false, 'goal_reached');
    $run(false, null);
    $run(true, null);
    DB::table('orders')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '77', 'contact_id' => $this->contact->id,
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now()->subDay(), 'currency' => 'COP', 'total' => 180000, 'total_ws' => 180000,
        'attributed_flow_id' => $flow->id, 'created_at' => now()->subDay(), 'updated_at' => now()]);

    $res = $this->actingAs($this->owner)->getJson($this->api())->assertOk();
    $row = collect($res->json('data'))->firstWhere('id', $id);
    expect($row['month'])->toMatchArray(['revenue' => '180000.00', 'orders' => 1, 'conversions' => 2])
        ->and($row['month']['control'])->toMatchArray(['treatment_n' => 3, 'holdout_n' => 1, 'enough' => false, 'difference' => null])
        ->and($row['strategy'])->toBe('abandoned_cart')
        ->and($res->json('meta.month'))->toBe(['from' => '2026-11-01', 'to' => '2026-11-30'])
        ->and($res->json('meta.currency'))->toBe('COP');
});

it('la lista dice el recorrido del mes en personas: entraron → recibieron → compraron (0.34.0 M8)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'America/Bogota'));
    $id = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true])->assertCreated()->json('id');
    $flow = Flow::findByPublicId($id);
    $beto = $this->flowContact('beto@ejemplo.com', '+573001112233');
    $caro = $this->flowContact('caro@ejemplo.com', '+573004445566');
    $account = DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
    $run = fn (string $contact, bool $holdout, ?string $exit, string $trigger = 'event:', ?DateTimeInterface $at = null) => DB::table('flow_runs')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'flow_id' => $flow->id, 'flow_version_id' => $flow->current_version_id,
        'contact_id' => $contact, 'status' => $exit === null ? 'waiting' : 'completed', 'is_holdout' => $holdout, 'exit_reason' => $exit,
        'trigger_key' => $trigger.Str::ulid(), 'context' => '{}', 'started_at' => $at ?? now()->subDays(3), 'ended_at' => $exit === null ? null : now()->subDay(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $msg = fn (string $contact, string $status, ?DateTimeInterface $at = null) => DB::table('messages')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel_account_id' => $account, 'flow_id' => $flow->id,
        'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow', 'status' => $status,
        'sent_at' => in_array($status, ['sent', 'delivered', 'read'], true) ? ($at ?? now()->subDays(2)) : null, 'created_at' => $at ?? now()->subDays(2), 'updated_at' => now(),
    ]);
    // Ana entra dos veces (cuenta una), recibe y compra; Beto entra y recibe; Caro entra pero su mensaje se aplazó.
    $run($this->contact->id, false, 'goal_reached');
    $run($this->contact->id, false, null);
    $run($beto->id, false, null);
    $run($caro->id, false, null);
    $msg($this->contact->id, 'read');
    $msg($this->contact->id, 'delivered');
    $msg($beto->id, 'sent');
    $msg($caro->id, 'deferred');
    // No cuentan: el grupo de control, las pruebas desde el constructor ni lo del mes pasado.
    $other = $this->flowContact('dani@ejemplo.com', '+573007778899');
    $run($other->id, true, null);
    $run($other->id, false, 'goal_reached', 'test:');
    $run($other->id, false, null, 'event:', now()->subMonth());
    $msg($other->id, 'delivered', now()->subMonth());

    $row = collect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('data'))->firstWhere('id', $id);
    expect($row['month'])->toMatchArray(['entered' => 3, 'received' => 2, 'converted' => 1, 'conversions' => 1]);
});

it('la galería trae la forma de cada recorrido para su miniatura, sin la configuración (0.61.0)', function () {
    $library = collect($this->actingAs($this->owner)->getJson($this->api('/library'))->assertOk()->json('data'))->keyBy('key');
    $shape = $library['abandoned_cart']['shape'];
    $types = collect($shape['nodes'])->pluck('type');
    expect($types->first())->toBe('trigger')
        ->and($types)->toContain('send_whatsapp')->toContain('send_email')
        ->and($shape['nodes'][0])->not->toHaveKey('config')
        ->and(collect($shape['edges'])->pluck('branch')->filter()->values()->all())->toContain('failed')
        // Cada conexión une dos pasos que existen.
        ->and(collect($shape['edges'])->every(fn ($e) => $types->count() > 0 && collect($shape['nodes'])->pluck('id')->contains($e['from']) && collect($shape['nodes'])->pluck('id')->contains($e['to'])))->toBeTrue()
        // Los que hace su módulo no tienen recorrido.
        ->and($library['nps']['shape'])->toBeNull();
    // El seguimiento con IA dice el primer canal que prueba.
    $followup = collect($library['service_lead']['shape']['nodes'])->firstWhere('type', 'lead_followup');
    expect($followup['channel'] ?? null)->toBeIn(['whatsapp', 'email']);
});

it('la lista trae los canales, los pasos, la minigráfica de 30 días y el mismo tramo del mes anterior (0.61.0)', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'America/Bogota'));
    $id = $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true])->assertCreated()->json('id');
    $flow = Flow::findByPublicId($id);
    $beto = $this->flowContact('beto@ejemplo.com', '+573001112233');
    $run = fn (string $contact, bool $holdout, ?string $exit, DateTimeInterface $at, string $trigger = 'event:') => DB::table('flow_runs')->insert([
        'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'flow_id' => $flow->id, 'flow_version_id' => $flow->current_version_id,
        'contact_id' => $contact, 'status' => $exit === null ? 'waiting' : 'completed', 'is_holdout' => $holdout, 'exit_reason' => $exit,
        'trigger_key' => $trigger.Str::ulid(), 'context' => '{}', 'started_at' => $at, 'ended_at' => $exit === null ? null : $at,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    // Hoy entran dos personas; hace 3 días, una que compra. El grupo de control y las pruebas no cuentan.
    $run($this->contact->id, false, null, now()->subHour());
    $run($beto->id, false, null, now()->subMinutes(30));
    $run($beto->id, false, 'goal_reached', now()->subDays(3));
    $run($beto->id, true, null, now()->subHours(2));
    $run($beto->id, false, null, now()->subHours(2), 'test:');
    // El mismo tramo del mes anterior (del 1 al 20 de octubre a las 10:00): una meta lograda y una entrada; después del 20, no cuenta.
    $run($this->contact->id, false, 'goal_reached', CarbonImmutable::parse('2026-10-05 12:00:00', 'America/Bogota'));
    $run($beto->id, false, 'goal_reached', CarbonImmutable::parse('2026-10-25 12:00:00', 'America/Bogota'));

    $res = $this->actingAs($this->owner)->getJson($this->api())->assertOk();
    $row = collect($res->json('data'))->firstWhere('id', $id);
    expect($row['channels'])->toBe(['whatsapp', 'email'])
        ->and($row['steps'])->toBeGreaterThan(3)
        ->and($row['month']['daily'])->toHaveCount(30)
        ->and($row['month']['daily'][29])->toBe(2)
        ->and($row['month']['daily'][26])->toBe(1)
        // La del 25 de octubre está entre los últimos 30 días (no en el mes).
        ->and($row['month']['daily'][3])->toBe(1)
        ->and(array_sum($row['month']['daily']))->toBe(4);
    expect($res->json('meta.totals'))->toMatchArray(['conversions' => 1, 'entered' => 2])
        ->and($res->json('meta.totals.daily.29'))->toBe(2)
        ->and($res->json('meta.totals.previous'))->toMatchArray(['conversions' => 1, 'entered' => 1, 'revenue' => '0.00', 'orders' => 0]);
});

it('R18: un negocio que empezó a vender el 25 de octubre no compara contra un tramo en el que no existía', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00', 'America/Bogota'));
    AgencyWorld::order($this->ws, 90000, ['paid_at' => '2026-10-25 15:00:00']);
    $this->actingAs($this->owner)->postJson($this->api('/library/abandoned_cart'), ['activate' => true])->assertCreated();

    expect($this->actingAs($this->owner)->getJson($this->api())->assertOk()->json('meta.totals'))->toMatchArray(['previous' => null, 'conversions' => 0]);
});
