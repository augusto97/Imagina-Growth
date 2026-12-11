<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class);

/*
 * «Ventas desde conversaciones» arriba de Resultados (0.29.0, R1): el total del periodo partido en IA y equipo, el
 * embudo chats → con respuesta → con enlace o carrito → venta, la nota promedio de los chats y, sin chats, qué hacer.
 * Una sola cifra: lo de Resultados con el periodo del mes es lo del Inicio y lo de su hoja de detalle, al peso.
 */

beforeEach(function () {
    FakeAiGateway::install();
    // Viernes 20 de noviembre de 2026, 10:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
});

function crWorld($test, array $channels = ['whatsapp']): void
{
    $test->strategyWorld(channels: $channels);
    $test->wa = (string) DB::table('channel_accounts')->where('workspace_id', $test->ws->id)->where('channel', 'whatsapp')->value('id');
}

function crChat($test, string $name): string
{
    $contact = $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'phone' => '+57300'.random_int(1000000, 9999999)]));
    $id = strtoupper((string) Str::ulid());
    DB::table('conversations')->insert(['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa,
        'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => now()->subHour(), 'created_at' => now()->subHour(), 'updated_at' => now()]);

    return $id;
}

function crMessage($test, string $conversation, string $direction, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('messages')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'conversation_id' => $conversation, 'channel' => 'whatsapp',
        'kind' => 'service', 'direction' => $direction, 'source_type' => 'inbox', 'status' => $direction === 'in' ? 'received' : 'sent',
        'created_at' => now()->subMinutes(30), 'updated_at' => now()]);

    return $id;
}

function crOrder($test, int $amount, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function crSummary($test, string $query = 'from=2026-11-01&to=2026-11-20&compare=previous'): array
{
    return $test->actingAs($test->owner)->getJson("/api/w/{$test->ws->publicId()}/analytics/summary?{$query}")->assertOk()->json('data');
}

it('da lo vendido por los chats del periodo, partido en IA y equipo, con el embudo y la nota promedio', function () {
    crWorld($this);
    $this->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));

    // Cuatro chats escribieron en el periodo; uno solo trae historial importado (no cuenta).
    [$ana, $beto, $caro, $dani, $old] = [crChat($this, 'Ana'), crChat($this, 'Beto'), crChat($this, 'Caro'), crChat($this, 'Dani'), crChat($this, 'Eva')];
    foreach ([$ana, $beto, $caro, $dani] as $chat) {
        crMessage($this, $chat, 'in');
    }
    crMessage($this, $old, 'in', ['source_type' => 'history']);

    // Tres con respuesta (la IA, el equipo y la app de WhatsApp); una que falló no cuenta.
    crMessage($this, $ana, 'out');
    $teamLink = crMessage($this, $beto, 'out');
    crMessage($this, $caro, 'out', ['source_type' => 'business_app', 'status' => 'received']);
    crMessage($this, $dani, 'out', ['status' => 'failed']);

    // Con enlace o carrito: Beto (enlace rastreado del equipo) y Ana (carrito de la IA).
    DB::table('tracked_links')->insert(['code' => Str::random(8), 'workspace_id' => $this->ws->id, 'message_id' => $teamLink,
        'url' => 'https://tienda.test/p', 'created_at' => now()]);
    $aiOrder = crOrder($this, 70000);
    $cart = strtoupper((string) Str::ulid());
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => Str::random(20), 'status' => 'converted',
        'order_id' => $aiOrder, 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $ana, 'cart_id' => $cart,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'created_at' => now()->subMinutes(20), 'updated_at' => now()]);
    $this->inWs(fn () => ConversationEvent::record($this->ws->id, $beto, 'message', (string) $this->owner->id, ['message' => 'msg_'.$teamLink, 'type' => 'text']));
    crOrder($this, 30000, ['attributed_message_id' => $teamLink]);
    crOrder($this, 900000);                                                     // la tienda sola: no es de un chat

    // Notas de los chats: 4 y 2 → 3.
    foreach ([[$ana, 4], [$beto, 2]] as [$chat, $score]) {
        DB::table('ai_conversation_scores')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'conversation_id' => $chat,
            'score' => $score, 'resolution' => 'ai', 'sentiment' => 'neutral', 'scored_at' => now()->subMinutes(5), 'created_at' => now(), 'updated_at' => now()]);
    }

    $conv = crSummary($this)['conversations'];

    expect($conv)->toMatchArray(['state' => 'live', 'total' => 100000, 'orders' => 2])
        ->and($conv['ai'])->toEqual(['revenue' => 70000, 'orders' => 1])
        ->and($conv['team'])->toEqual(['revenue' => 30000, 'orders' => 1])
        ->and($conv['funnel'])->toBe(['chats' => 4, 'replied' => 3, 'linked' => 2, 'bought' => 2])
        ->and($conv['quality'])->toEqual(['scored' => 2, 'average' => 3])
        ->and($conv['previous'])->toEqual(['total' => 0, 'orders' => 0])
        ->and($conv['change_pct'])->toBeNull();

    // Una sola cifra: el Inicio y su hoja de detalle dicen lo mismo, al peso.
    $base = "/api/w/{$this->ws->publicId()}";
    $home = $this->actingAs($this->owner)->getJson("{$base}/home")->assertOk()->json('conversations.sales');
    $detail = $this->actingAs($this->owner)->getJson("{$base}/home/detail?metric=conversation_sales")->assertOk()->json();
    expect((float) $home['total'])->toEqual($conv['total'])
        ->and((float) $home['ai']['revenue'])->toEqual($conv['ai']['revenue'])
        ->and((float) $home['team']['revenue'])->toEqual($conv['team']['revenue'])
        ->and(collect($detail['rows'])->sum(fn ($r) => (float) $r['amount']))->toEqual($conv['total']);
});

it('sin chats dice qué hacer: conectar WhatsApp, prender el agente o esperar, nunca ceros sueltos', function () {
    crWorld($this, []);
    expect(crSummary($this)['conversations'])->toMatchArray(['state' => 'connect', 'total' => 0]);

    $this->channel('whatsapp');
    $this->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => false, 'default_mode' => 'off', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    expect(crSummary($this, 'from=2026-11-02&to=2026-11-20&compare=none')['conversations'])->toMatchArray(['state' => 'agent_off', 'previous' => null]);

    DB::table('ai_agent_settings')->where('workspace_id', $this->ws->id)->update(['enabled' => true, 'default_mode' => 'auto']);
    expect(crSummary($this, 'from=2026-11-03&to=2026-11-20&compare=none')['conversations']['state'])->toBe('quiet');
});

it('no cuenta los chats ni las ventas de otro espacio de trabajo', function () {
    crWorld($this);
    $mine = $this->ws;
    $owner = $this->owner;
    $site = $this->site;
    crWorld($this);                                                            // otro negocio con sus chats
    $other = crChat($this, 'Otra');
    crMessage($this, $other, 'in');
    crOrder($this, 50000, ['attributed_message_id' => crMessage($this, $other, 'out')]);

    [$this->ws, $this->owner, $this->site] = [$mine, $owner, $site];
    $conv = crSummary($this)['conversations'];
    expect($conv['funnel'])->toBe(['chats' => 0, 'replied' => 0, 'linked' => 0, 'bought' => 0])
        ->and($conv['total'])->toEqual(0);
});
