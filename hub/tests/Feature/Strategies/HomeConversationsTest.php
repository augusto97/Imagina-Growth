<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\Flow;
use App\Domain\Home\Support\NightShift;
use App\Domain\Home\Support\TimeSaved;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Strategies\Support\StrategyCache;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Feature\Home\Support\BriefFixtures;
use Tests\Feature\Strategies\Support\StrategyFixtures;

uses(StrategyFixtures::class, BriefFixtures::class);

/*
 * El Inicio centrado en conversaciones (0.15.0 «Enfoque», docs/diseno/enfoque-v3.md §4): quién espera, lo que hizo
 * la IA hoy, las ventas desde conversaciones, el embudo corto, «Mientras no estabas», lo que necesita el agente, su
 * primera semana, lo que frena ventas, abrir cada cifra, descartar sugerencias y el resumen diario al dueño.
 */

beforeEach(function () {
    FakeAiGateway::install();
    // Viernes 20 de noviembre de 2026, 10:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));
    $this->strategyWorld(channels: ['whatsapp']);
    $this->wa = (string) DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
});

function homeAgentOn($test, array $extra = []): void
{
    $test->inWs(fn () => AgentSettings::query()->create(['workspace_id' => $test->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]] + $extra));
}

/** Un chat con su contacto; devuelve el ID interno. */
function homeChat($test, string $name, array $cols = []): string
{
    $contact = $test->inWs(fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'phone' => '+57300'.random_int(1000000, 9999999)]));
    $id = strtoupper((string) Str::ulid());
    DB::table('conversations')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa,
        'status' => 'open', 'ai_mode' => 'auto', 'last_inbound_at' => now()->subHour(), 'created_at' => now()->subHour(), 'updated_at' => now()]);

    return $id;
}

/** Las claves de «Para hoy», en orden. @param array<string, mixed> $home @return list<string> */
function homePoints(array $home): array
{
    return array_column([...$home['today']['points'], ...$home['today']['more']], 'key');
}

function homeTurn($test, ?string $conversation, string $status, array $cols = []): void
{
    DB::table('ai_agent_turns')->insert($cols + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $conversation,
        'mode' => 'auto', 'status' => $status, 'is_test' => false, 'created_at' => now(), 'updated_at' => now()]);
}

function homeOrder($test, int $amount, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => (string) Str::uuid(),
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'total' => $amount, 'total_ws' => $amount, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** Un pedido que cerró la IA: el carrito lo armó el agente en ese chat. */
function homeAiSale($test, string $conversation, int $amount, ?string $contactId = null): string
{
    $order = homeOrder($test, $amount, ['contact_id' => $contactId]);
    $cart = strtoupper((string) Str::ulid());
    DB::table('carts')->insert(['id' => $cart, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'token' => Str::random(20), 'status' => 'converted',
        'order_id' => $order, 'last_activity_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    homeTurn($test, $conversation, 'replied', ['cart_id' => $cart]);

    return $order;
}

function homeGet($test, $user = null): array
{
    return $test->actingAs($user ?? $test->owner)->getJson("/api/w/{$test->ws->publicId()}/home")->assertOk()->json();
}

/*
 * 0.26.1 (E10): una sola cifra de lo que vendió la IA. El Inicio («La cerró la IA»), el estudio del agente («Resumen» y
 * «Por revisar») y las métricas de la bandeja salen de MoneyGenerated: con los mismos datos dicen lo mismo, y una venta por
 * el enlace de un mensaje que escribió la IA es de la IA, no del equipo.
 */
it('el Inicio, el estudio del agente y las métricas de la bandeja dan la misma cifra de lo que vendió la IA', function () {
    homeAgentOn($this);
    $ana = homeChat($this, 'Ana');
    $beto = homeChat($this, 'Beto');
    homeAiSale($this, $ana, 70000);                                                    // carrito que armó la IA
    $inboxMessage = function (string $conversation, string $actor) {
        $id = strtoupper((string) Str::ulid());
        DB::table('messages')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'conversation_id' => $conversation, 'channel' => 'whatsapp', 'kind' => 'service',
            'source_type' => 'inbox', 'created_at' => now(), 'updated_at' => now()]);
        $this->inWs(fn () => ConversationEvent::record($this->ws->id, $conversation, 'message', $actor, ['message' => 'msg_'.$id, 'type' => 'text']));

        return $id;
    };
    $aiLink = $inboxMessage($beto, 'ai');                                              // enlace que mandó la IA
    homeTurn($this, $beto, 'replied', ['reply_message_id' => $aiLink]);
    homeOrder($this, 40000, ['attributed_message_id' => $aiLink]);
    homeOrder($this, 30000, ['attributed_message_id' => $inboxMessage($beto, (string) $this->owner->id)]); // enlace de una persona
    homeOrder($this, 900000);                                                          // venta de la tienda, no de un chat
    // Un carrito del agente que se pagó por un flujo: lo explica el flujo (primero en el orden), no la IA.
    homeAiSale($this, $ana, 25000);
    DB::table('orders')->where('total_ws', 25000)->update(['attributed_flow_id' => strtoupper((string) Str::ulid())]);

    $base = "/api/w/{$this->ws->publicId()}";
    $home = homeGet($this)['conversations']['sales'];
    $studio = $this->actingAs($this->owner)->getJson("{$base}/agent/performance?days=30")->assertOk()->json('sales');
    $main = $this->actingAs($this->owner)->getJson("{$base}/agent/performance?days=30&agent=main")->assertOk()->json('sales');
    $review = $this->actingAs($this->owner)->getJson("{$base}/agent/review?days=30")->assertOk()->json('summary');
    $inbox = $this->actingAs($this->owner)->getJson("{$base}/inbox/metrics?days=30")->assertOk()->json();

    $ai = ['revenue' => '110000.00', 'orders' => 2];
    expect($home['ai'])->toBe($ai)
        ->and($home['team'])->toBe(['revenue' => '30000.00', 'orders' => 1])
        ->and(['revenue' => $studio['revenue'], 'orders' => $studio['orders']])->toBe($ai)
        ->and(['revenue' => $main['revenue'], 'orders' => $main['orders']])->toBe($ai)
        ->and(['revenue' => $review['revenue'], 'orders' => $review['orders']])->toBe($ai)
        ->and($inbox['sales']['ai'])->toBe($ai)
        // «Ventas desde la bandeja»: lo de la IA y lo del equipo, cada pedido una vez; el del equipo, por quien mandó el enlace.
        ->and($inbox['sales'])->toMatchArray(['orders' => 3, 'revenue' => '140000.00'])
        ->and(collect($inbox['agents'])->firstWhere('id', $this->owner->publicId()))->toMatchArray(['orders' => 1, 'revenue' => '30000.00']);
});

it('quién espera a una persona, lo que la IA atendió y resolvió hoy, las ventas desde conversaciones y el embudo', function () {
    homeAgentOn($this);
    $handoff = homeChat($this, 'Ana', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subMinutes(30)]);
    $slow = homeChat($this, 'Beto', ['awaiting_since' => now()->subMinutes(10)]);
    $fresh = homeChat($this, 'Caro', ['awaiting_since' => now()->subMinute()]);     // la IA aún tiene su margen
    homeChat($this, 'Dani', ['status' => 'closed', 'ai_hold' => 'handoff', 'awaiting_since' => now()->subDay()]);
    $oldest = homeChat($this, 'Eva', ['awaiting_since' => now()->subHours(3)]);
    homeChat($this, 'Fer', ['awaiting_since' => now()->subMinutes(5)]);

    // Hoy la IA respondió en tres chats y pasó uno al equipo: resolvió sola dos.
    homeTurn($this, $slow, 'replied');
    homeTurn($this, $fresh, 'replied');
    homeTurn($this, $handoff, 'handoff');
    homeTurn($this, null, 'replied', ['is_test' => true]);                             // la prueba del estudio no cuenta
    homeTurn($this, $oldest, 'replied', ['created_at' => now()->subDays(2)]);          // de otro día: solo en el mes

    $contact = (string) DB::table('conversations')->where('id', $slow)->value('contact_id');
    homeAiSale($this, $slow, 70000, $contact);
    $msg = strtoupper((string) Str::ulid());
    DB::table('messages')->insert(['id' => $msg, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'kind' => 'service', 'source_type' => 'inbox', 'created_at' => now(), 'updated_at' => now()]);
    homeOrder($this, 30000, ['attributed_message_id' => $msg]);
    homeOrder($this, 900000);                                                          // venta de la tienda, no de un chat

    $c = homeGet($this)['conversations'];
    expect($c['available'])->toBeTrue()
        ->and($c['channel']['connected'])->toBeTrue()
        ->and($c['agent'])->toMatchArray(['enabled' => true, 'mode' => 'auto', 'on' => true, 'when' => 'always'])
        ->and($c['waiting']['count'])->toBe(4)
        ->and(collect($c['waiting']['top'])->pluck('name')->all())->toBe(['Eva', 'Ana', 'Beto'])
        ->and($c['waiting']['top'][1])->toMatchArray(['id' => 'cnv_'.$handoff, 'handoff' => true, 'channel' => 'whatsapp'])
        ->and($c['today'])->toBe(['attended' => 3, 'resolved_alone' => 2, 'replies' => 3])
        ->and($c['sales'])->toMatchArray(['total' => '100000.00', 'orders' => 2, 'window_days' => 5, 'share_pct' => 10.0])
        ->and($c['sales']['ai'])->toBe(['revenue' => '70000.00', 'orders' => 1])
        ->and($c['sales']['team'])->toBe(['revenue' => '30000.00', 'orders' => 1])
        ->and($c['sales']['change_pct'])->toBeNull()
        ->and($c['funnel'])->toBe(['chats' => 6, 'attended' => 4, 'resolved_alone' => 3, 'bought' => 2, 'revenue' => '100000.00'])
        // Sin respuestas del equipo para medir, el supuesto de un minuto por respuesta, dicho como supuesto (0.33.0, R10).
        ->and($c['time_saved'])->toBe(['minutes' => 4, 'replies' => 4, 'minutes_per_reply' => 1, 'measured' => false, 'samples' => 0])
        ->and($c['services'])->toBeNull();

    // Sin la IA, un chat espera desde el primer minuto.
    $this->inWs(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['enabled' => false]));
    expect(homeGet($this)['conversations']['waiting']['count'])->toBe(5);
});

it('«Esperan a una persona» es un solo número: el Inicio, Conversaciones, la lista de la bandeja y el del menú (0.84.0)', function () {
    homeAgentOn($this);
    $handoff = homeChat($this, 'Ana', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subMinutes(30)]);
    $review = homeChat($this, 'Beto', ['ai_hold' => 'review', 'awaiting_since' => now()->subMinutes(20)]);
    $silent = homeChat($this, 'Caro', ['awaiting_since' => now()->subMinutes(10)]);                   // nadie le ha respondido
    homeChat($this, 'Gil', ['awaiting_since' => now()->subMinute()]);                                 // acaba de escribir: le toca a la IA
    homeChat($this, 'Dani', ['status' => 'pending', 'ai_hold' => 'handoff', 'awaiting_since' => now()->subHour()]); // en espera
    homeChat($this, 'Eva', ['status' => 'closed', 'ai_hold' => 'handoff', 'awaiting_since' => now()->subDay()]);
    $family = homeChat($this, 'Fer', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subHour()]);
    DB::table('contacts')->where('id', DB::table('conversations')->where('id', $family)->value('contact_id'))->update(['relationship' => 'personal']);

    $home = homeGet($this);
    $waiting = $home['conversations']['waiting']['count'];
    expect($waiting)->toBe(3)
        // Lo dice el bloque de arriba, con «Atender»: «Para hoy» no lo repite.
        ->and(homePoints($home))->not->toContain('reply_conversations');

    // La lista de la bandeja abre los mismos, su número es el mismo y «Atender el siguiente» lleva al mismo chat.
    $inbox = "/api/w/{$this->ws->publicId()}/inbox";
    $list = $this->actingAs($this->owner)->getJson("{$inbox}/conversations?view=needs_person")->assertOk()->json();
    expect(collect($list['data'])->pluck('id')->sort()->values()->all())->toBe(collect(['cnv_'.$handoff, 'cnv_'.$review, 'cnv_'.$silent])->sort()->values()->all())
        ->and($list['counts']['needs_person'])->toBe($waiting)
        ->and($list['next_waiting'])->toBe($home['conversations']['waiting']['top'][0]['id'])
        ->and($list['counts']['ai_review'])->toBe(0);
    // El del menú (`waiting`); `needs_person` son los que pasó la IA, para avisar cuando pasa uno nuevo.
    expect($this->actingAs($this->owner)->getJson("{$inbox}/badge")->assertOk()->json())->toMatchArray(['waiting' => $waiting, 'needs_person' => 2]);
    // Y el de Conversaciones.
    $section = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/sections/conversations")->assertOk()->json();
    expect(collect($section['figures'])->firstWhere('key', 'waiting')['value'])->toBe($waiting);
});

it('lo que ya dice otro bloque del Inicio no ocupa un lugar en «Para hoy» (0.84.0)', function () {
    homeAgentOn($this);
    config(['igr-ai.monthly_budget_usd' => 0]); // el plan no trae IA: lo dice el aviso rojo de arriba
    homeChat($this, 'Ana', ['awaiting_since' => now()->subHour()]); // espera: lo dice el bloque de conversaciones
    foreach (range(1, 3) as $i) {
        DB::table('insights')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'detector_key' => 'd'.$i, 'severity' => 'warning',
            'title' => 'Recomendación '.$i, 'facts' => json_encode([]), 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => strtoupper((string) Str::ulid()),
        'origin' => 'manual', 'stage' => 'new', 'temperature' => 'hot', 'created_at' => now()->subHour(), 'updated_at' => now()]);
    DB::table('sites')->where('id', $this->site->id)->update(['backfill_state' => json_encode(['status' => 'failed', 'entities' => []])]);

    $home = homeGet($this);
    expect(collect($home['alerts'])->pluck('key')->all())->toContain('ai_plan')
        ->and($home['conversations']['waiting']['count'])->toBe(1)
        // Los avisos de stock sin su plantilla sí van: ningún otro bloque lo dice. Y nunca dos puntos del mismo grupo entre los primeros.
        ->and(array_column($home['today']['points'], 'key'))->toBe(['import_failed', 'contact_leads', 'strategy_attention:wa_template'])
        ->and(array_column($home['today']['more'], 'title'))->toBe(['Recomendación 1', 'Recomendación 2', 'Recomendación 3']);
});

it('sin un canal de conversación invita a conectar WhatsApp y un negocio de servicios ve leads y citas de hoy', function () {
    DB::table('channel_accounts')->where('id', $this->wa)->delete();
    $res = homeGet($this);
    expect($res['conversations'])->toMatchArray(['available' => false])
        ->and($res['conversations']['channel']['connected'])->toBeFalse()
        ->and($res['first_week'])->toBeNull();

    DB::table('workspace_onboarding')->updateOrInsert(['workspace_id' => $this->ws->id], ['business_type' => 'services', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => strtoupper((string) Str::ulid()),
        'origin' => 'whatsapp', 'stage' => 'new', 'created_at' => now(), 'updated_at' => now()]);
    expect(homeGet($this)['conversations']['services'])->toBe(['leads_today' => 1, 'appointments_today' => 0]);
});

it('abre los chats y las ventas de cada cifra con los permisos de cada rol', function () {
    homeAgentOn($this);
    $waiting = homeChat($this, 'Ana', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subMinutes(30)]);
    $sold = homeChat($this, 'Beto');
    $contact = (string) DB::table('conversations')->where('id', $sold)->value('contact_id');
    $order = homeAiSale($this, $sold, 70000, $contact);
    $url = fn (string $q) => "/api/w/{$this->ws->publicId()}/home/detail?{$q}";

    $chats = $this->actingAs($this->owner)->getJson($url('metric=waiting'))->assertOk()->json();
    expect($chats)->toMatchArray(['metric' => 'waiting', 'kind' => 'conversations', 'total' => 1])
        ->and($chats['rows'][0])->toMatchArray(['id' => 'cnv_'.$waiting, 'name' => 'Ana', 'handoff' => true]);

    // Los chats del mes y los que atendió la IA también se abren (la consulta se une con la cuenta del canal).
    expect($this->actingAs($this->owner)->getJson($url('metric=chats'))->assertOk()->json('total'))->toBe(2)
        ->and($this->actingAs($this->owner)->getJson($url('metric=attended&period=today'))->assertOk()->json('total'))->toBe(1);

    $sales = $this->actingAs($this->owner)->getJson($url('metric=ai_sales&period=month'))->assertOk()->json();
    expect($sales)->toMatchArray(['kind' => 'sales', 'total' => 1, 'currency' => 'COP'])
        ->and($sales['rows'][0])->toMatchArray(['id' => 'ord_'.$order, 'by' => 'ai', 'amount' => '70000.00'])
        ->and($sales['rows'][0]['contact'])->toBe(['id' => 'ct_'.$contact, 'name' => 'Beto']);

    // Quien solo ve tableros no abre chats ni ve nombres; un agente del equipo no ve tableros.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($url('metric=waiting'))->assertForbidden();
    expect($this->actingAs($viewer)->getJson($url('metric=ai_sales'))->assertOk()->json('rows.0.contact.name'))->toBeNull();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson($url('metric=ai_sales'))->assertForbidden();
    $this->actingAs($this->owner)->getJson($url('metric=nada'))->assertUnprocessable();

    // Otro negocio no ve nada de este.
    $other = $this->userWith2fa();
    $otherWs = $this->workspaceFor($other, 'Otro');
    $res = $this->actingAs($other)->getJson("/api/w/{$otherWs->publicId()}/home/detail?metric=waiting")->assertOk()->json();
    expect($res['total'])->toBe(0)->and($res['rows'])->toBe([]);
});

it('quien no puede ver los contactos ve cuántos esperan y desde cuándo, sin sus nombres ni sus chats (0.84.0)', function () {
    homeAgentOn($this);
    $chat = homeChat($this, 'Ana', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subMinutes(30)]);
    $top = fn ($user) => homeGet($this, $user)['conversations']['waiting']['top'][0];

    foreach ([WorkspaceRole::Owner, WorkspaceRole::Admin, WorkspaceRole::Marketing] as $role) {
        $user = $role === WorkspaceRole::Owner ? $this->owner : $this->addMember($this->ws, $role, $role === WorkspaceRole::Admin);
        expect($top($user))->toMatchArray(['id' => 'cnv_'.$chat, 'name' => 'Ana']);
    }
    $viewer = homeGet($this, $this->addMember($this->ws, WorkspaceRole::Viewer));
    expect($viewer['can']['see_names'])->toBeFalse()
        ->and($viewer['conversations']['waiting'])->toMatchArray(['count' => 1, 'top' => []])
        ->and(CarbonImmutable::parse($viewer['conversations']['waiting']['oldest_since'])->equalTo(now()->subMinutes(30)))->toBeTrue()
        ->and(json_encode($viewer))->not->toContain('Ana')->not->toContain($chat);
});

it('dice lo último que escribió cada persona que espera, solo a quien puede leer los chats (0.84.0)', function () {
    homeAgentOn($this);
    $wrote = fn (string $chat, array $payload, string $channel = 'whatsapp') => $this->inWs(fn () => Message::query()->create([
        'workspace_id' => $this->ws->id, 'conversation_id' => $chat, 'contact_id' => DB::table('conversations')->where('id', $chat)->value('contact_id'),
        'channel_account_id' => $this->wa, 'channel' => $channel, 'provider' => 'meta_cloud', 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox',
        'status' => 'received', 'payload' => $payload]));
    $ana = homeChat($this, 'Ana', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subHours(3)]);
    $beto = homeChat($this, 'Beto', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subHours(2)]);
    $caro = homeChat($this, 'Caro', ['ai_hold' => 'handoff', 'awaiting_since' => now()->subHour()]);
    $wrote($ana, ['type' => 'text', 'text' => "Hola,\n  ¿me cambian la talla?"]);
    $wrote($beto, ['type' => 'image']);
    // Lo último de Caro fue por otro canal: en este chat no se entendería.
    $wrote($caro, ['type' => 'text', 'text' => 'Escribí por Instagram'], 'instagram');

    $last = fn (array $home) => collect($home['conversations']['waiting']['top'])->pluck('last', 'name')->all();
    expect($last(homeGet($this)))->toBe(['Ana' => ['text' => 'Hola, ¿me cambian la talla?', 'type' => 'text'], 'Beto' => ['text' => null, 'type' => 'image'], 'Caro' => null]);

    // Quien ve los nombres pero no la bandeja (un perfil a la medida) no lee lo que escribieron.
    Gate::before(fn ($user, string $ability) => $ability === 'ws.useInbox' ? false : null);
    $noInbox = homeGet($this);
    expect($last($noInbox))->toBe(['Ana' => null, 'Beto' => null, 'Caro' => null])
        ->and(json_encode($noInbox, JSON_UNESCAPED_UNICODE))->not->toContain('la talla');
});

it('«No me interesa» quita un punto por persona durante 90 días y «Deshacer» lo devuelve', function () {
    foreach (range(1, 6) as $i) {
        DB::table('carts')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'token' => 'c'.$i,
            'status' => 'abandoned', 'subtotal' => 700000, 'subtotal_ws' => 700000, 'abandoned_at' => now()->subDays(2), 'last_activity_at' => now()->subDays(2),
            'created_at' => now(), 'updated_at' => now()]);
    }
    // Va entre «Los otros»: la estrategia que ya está prendida y no puede enviar es del mismo grupo y va primero.
    $item = collect(homeGet($this)['today']['more'])->firstWhere('key', 'activate_strategy:abandoned_cart');
    expect($item)->not->toBeNull()->and($item['dismissible'])->toBeTrue();
    $api = "/api/w/{$this->ws->publicId()}/home/today/dismiss";

    $res = $this->actingAs($this->owner)->postJson($api, ['key' => 'activate_strategy:abandoned_cart', 'reason' => 'not_relevant'])->assertOk();
    expect(now()->diffInDays(CarbonImmutable::parse($res->json('until'))))->toEqualWithDelta(90, 0.01)
        ->and(homePoints(homeGet($this)))->not->toContain('activate_strategy:abandoned_cart');
    // Otra persona del equipo la sigue viendo.
    $marketing = $this->addMember($this->ws, WorkspaceRole::Marketing);
    expect(homePoints(homeGet($this, $marketing)))->toContain('activate_strategy:abandoned_cart');

    // Lo que está fallando no se quita, tampoco lo que ya no está en la lista, y el motivo es de una lista.
    DB::table('sites')->where('id', $this->site->id)->update(['backfill_state' => json_encode(['status' => 'failed', 'entities' => []])]);
    $this->actingAs($this->owner)->postJson($api, ['key' => 'import_failed', 'reason' => 'done'])->assertUnprocessable()->assertJsonPath('errors.key.0', 'Este punto se quita solo cuando se arregla.');
    $this->actingAs($this->owner)->postJson($api, ['key' => 'connect_site', 'reason' => 'done'])->assertUnprocessable()->assertJsonPath('errors.key.0', 'Este punto ya no está en tu lista.');
    $this->actingAs($this->owner)->postJson($api, ['key' => 'insight:ins_x', 'reason' => 'odio'])->assertUnprocessable()->assertJsonValidationErrors('reason');

    $this->actingAs($this->owner)->deleteJson($api, ['key' => 'activate_strategy:abandoned_cart'])->assertOk();
    expect(homePoints(homeGet($this)))->toContain('activate_strategy:abandoned_cart');

    // Al llegar su fecha vuelve solo.
    $this->actingAs($this->owner)->postJson($api, ['key' => 'activate_strategy:abandoned_cart', 'reason' => 'later'])->assertOk();
    DB::table('home_dismissals')->where('workspace_id', $this->ws->id)->update(['until' => now()->subMinute()]);
    expect(homePoints(homeGet($this)))->toContain('activate_strategy:abandoned_cart');
});

it('«Mientras no estabas» cuenta desde la visita anterior; una recarga no lo reinicia y nunca pasa de 7 días', function () {
    homeAgentOn($this);
    $start = CarbonImmutable::parse('2026-11-20 00:00', 'America/Bogota');
    expect(CarbonImmutable::parse(homeGet($this)['away']['from'])->equalTo($start))->toBeTrue();

    $this->travel(10)->minutes();
    expect(CarbonImmutable::parse(homeGet($this)['away']['from'])->equalTo($start))->toBeTrue();

    $this->travel(2)->hours();
    $chat = homeChat($this, 'Ana', ['created_at' => now()->subMinutes(5), 'ai_hold' => 'handoff', 'awaiting_since' => now()->subMinutes(5)]);
    homeTurn($this, $chat, 'replied');
    $away = homeGet($this)['away'];
    expect(CarbonImmutable::parse($away['from'])->equalTo(CarbonImmutable::parse('2026-11-20 10:10', 'America/Bogota')))->toBeTrue()
        ->and($away)->toMatchArray(['attended' => 1, 'resolved_alone' => 1, 'waiting' => 1, 'new_chats' => 1])
        ->and($away['sales'])->toBe(['total' => '0.00', 'orders' => 0]);

    $this->travel(10)->days();
    expect(CarbonImmutable::parse(homeGet($this)['away']['from'])->equalTo(now()->subDays(7)))->toBeTrue();
});

it('pasar el puntero por «Inicio» en el menú (la precarga) no cuenta como visita', function () {
    homeAgentOn($this);
    homeGet($this);
    $visit = CarbonImmutable::now();

    // Dos horas después pasa el puntero por el menú y no entra; lo precargado ya trae el tramo correcto.
    $this->travel(2)->hours();
    $peek = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/home?prefetch=1")->assertOk()->json('away');
    expect(CarbonImmutable::parse($peek['from'])->equalTo($visit))->toBeTrue();

    // Tres horas más tarde sí lo abre: «Mientras no estabas» va desde la visita de verdad, no desde el puntero.
    $this->travel(3)->hours();
    expect(CarbonImmutable::parse(homeGet($this)['away']['from'])->equalTo($visit))->toBeTrue();
});

it('lo que el agente pregunta va en «Para hoy», y la primera semana del agente y lo que frena ventas en lo suyo', function () {
    homeAgentOn($this);
    $this->inWs(fn () => AgentQuestion::query()->create(['workspace_id' => $this->ws->id, 'question' => '¿Hacen envíos a Pasto?', 'kind' => 'unknown', 'target' => 'faq', 'origin' => 'unanswered', 'question_hash' => sha1('envios-pasto'), 'status' => 'pending']));
    $res = homeGet($this);
    expect(collect($res['today']['points'])->firstWhere('key', 'agent_questions'))->toMatchArray(['title' => 'Tu agente tiene 1 pregunta para ti', 'why' => '«¿Hacen envíos a Pasto?»', 'action' => 'Contestar aquí'])
        ->and($res)->not->toHaveKey('agent_needs')
        ->and($res['first_week'])->toMatchArray(['completed' => 1, 'total' => 3])
        ->and(collect($res['first_week']['steps'])->pluck('done', 'key')->all())->toBe(['channel' => true, 'profile' => false, 'reviews' => false])
        ->and($res['first_week']['steps'][1])->toMatchArray(['count' => 0, 'target' => 5])
        ->and($res['alerts'])->toBe([]);

    // Ficha con los temas de una tienda y 10 chats revisados: la primera semana termina.
    $this->inWs(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['profile' => json_encode(array_fill_keys(['about', 'offer', 'shipping', 'payment_methods', 'hours'], 'Texto.'))]));
    foreach (range(1, 10) as $i) {
        homeTurn($this, homeChat($this, 'C'.$i), 'replied', ['review_status' => 'good']);
    }
    expect(homeGet($this)['first_week'])->toBeNull();

    // WhatsApp caído, una plantilla rechazada por Meta y el cupo de IA del mes usado.
    DB::table('channel_accounts')->where('id', $this->wa)->update(['status' => 'disconnected']);
    $this->waTemplate('abandoned_cart_wa', 'REJECTED');
    config(['igr-ai.monthly_budget_usd' => 1]);
    DB::table('ai_usage')->insert(['workspace_id' => $this->ws->id, 'date' => now()->toDateString(), 'feature' => 'sales_agent', 'model' => 'm',
        'requests' => 1, 'tokens_in' => 1, 'tokens_out' => 1, 'cache_read' => 0, 'cache_write' => 0, 'cost_usd' => 2]);
    expect(collect(homeGet($this)['alerts'])->pluck('key')->all())->toBe(['whatsapp_down', 'templates_rejected', 'ai_budget']);
});

it('sin IA el agente prendido no sale como «atiende al instante»: el motivo con su acción y los chats esperan desde el primer minuto', function () {
    homeAgentOn($this);
    homeChat($this, 'Caro', ['awaiting_since' => now()->subMinute()]);                 // con IA, aún en su margen
    $c = homeGet($this)['conversations'];
    expect($c['agent']['ai_unavailable'])->toBeNull()->and($c['waiting']['count'])->toBe(0);

    // El plan no incluye IA (tope del mes en 0): al plan.
    config(['igr-ai.monthly_budget_usd' => 0]);
    $res = homeGet($this);
    expect($res['conversations']['agent']['ai_unavailable'])->toBe('plan')
        ->and($res['conversations']['waiting']['count'])->toBe(1)
        ->and(collect($res['alerts'])->firstWhere('key', 'ai_plan'))->toBe(['key' => 'ai_plan', 'to' => 'facturacion']);

    // La IA de la plataforma apagada: a sus ajustes (la SPA solo ofrece el botón a su administrador).
    config(['igr-ai.monthly_budget_usd' => 25, 'igr-ai.enabled' => false]);
    FakeAiGateway::install()->enabled = false;
    $res = homeGet($this);
    expect($res['conversations']['agent']['ai_unavailable'])->toBe('disabled')
        ->and(collect($res['alerts'])->firstWhere('key', 'ai_off'))->toBe(['key' => 'ai_off', 'to' => 'plataforma?pestana=ajustes&seccion=ai']);

    // Encendida, pero sin la clave de la plataforma (0.81.0): el negocio pone la suya en Ajustes → IA.
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => null]);
    expect(collect(homeGet($this)['alerts'])->firstWhere('key', 'ai_own_key'))->toBe(['key' => 'ai_own_key', 'to' => 'ia']);
    config(['igr-ai.enabled' => false]);

    // «Probar el agente» dice lo mismo.
    $show = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/agent/settings")->assertOk();
    expect($show->json('ai_available'))->toBeFalse()->and($show->json('ai_unavailable'))->toBe('disabled');

    // Con el agente apagado no hay aviso.
    $this->inWs(fn () => AgentSettings::query()->whereKey($this->ws->id)->update(['enabled' => false]));
    expect(collect(homeGet($this)['alerts'])->pluck('key')->all())->not->toContain('ai_off');
});

it('las estrategias activas dicen cuánto cambiaron frente al mes anterior', function () {
    $this->sellingSince('2026-08-03');
    $this->channel('email');
    $this->actingAs($this->owner)->postJson($this->strategies('/abandoned_cart/activate'))->assertOk();
    $flow = $this->inWs(fn () => Flow::query()->where('template_key', 'abandoned_cart')->value('id'));
    homeOrder($this, 300000, ['attributed_flow_id' => $flow]);
    $last = CarbonImmutable::parse('2026-10-15 12:00', 'America/Bogota');
    homeOrder($this, 100000, ['attributed_flow_id' => $flow, 'paid_at' => $last, 'created_at' => $last]);

    StrategyCache::bump($this->ws->id);                                               // los pedidos llegaron por fuera de la ingesta
    $active = collect(homeGet($this)['strategies']['active'])->firstWhere('key', 'abandoned_cart');
    expect($active['previous_revenue'])->toBe('100000.00')->and((float) $active['change_pct'])->toBe(200.0);
});

it('el resumen de la mañana sale una vez a dueños y administradores con su aviso prendido, y nada si no pasó nada', function () {
    $dispatcher = FakeMessageDispatcher::install();
    $this->onlyPoints([]);                                                            // los puntos de «Para hoy» los prueba DailySummaryTest
    homeAgentOn($this);
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->addMember($this->ws, WorkspaceRole::Marketing);
    $run = fn (string $at) => $this->artisan('igr:home:daily-summary', ['--now' => CarbonImmutable::parse($at, 'America/Bogota')->toIso8601String()])->assertSuccessful();

    // Sin chats, ventas ni nada por hacer, no sale nada.
    $run('2026-11-19 08:00');
    expect($dispatcher->dispatched)->toBe([]);

    $chat = homeChat($this, 'Ana', ['last_message_at' => now()->subHour(), 'ai_hold' => 'handoff', 'awaiting_since' => now()->subHour()]);
    homeTurn($this, $chat, 'handoff', ['created_at' => now()->subHour()]);
    $run('2026-11-20 06:00');                                                         // antes de las 7:00 locales
    expect($dispatcher->dispatched)->toBe([]);

    // El administrador apagó el resumen en «Mis avisos».
    $this->actingAs($admin)->putJson("/api/w/{$this->ws->publicId()}/notices/preferences", ['settings' => ['daily_summary' => ['email' => false]]])->assertOk();
    $run('2026-11-20 08:00');
    $run('2026-11-20 09:00');                                                         // la hora siguiente no repite
    expect($dispatcher->dispatched)->toHaveCount(1)
        ->and($dispatcher->dispatched[0]->to)->toBe($this->owner->email)
        ->and($dispatcher->dispatched[0]->context['aviso']['resumen'])->toContain('1 chat espera a una persona');

    // Otro espacio de trabajo con su propio chat no recibe el resumen de este.
    expect(collect($dispatcher->dispatched)->pluck('workspaceId')->unique()->all())->toBe([$this->ws->id]);

    // Ya salió para todos los que lo tienen prendido: las vueltas siguientes no calculan los hechos (0.42.0).
    $facts = 0;
    DB::listen(function ($q) use (&$facts): void {
        if (preg_match('/from `(orders|ai_agent_turns)`/', $q->sql) === 1) {
            $facts++;
        }
    });
    $run('2026-11-20 10:00');
    expect($facts)->toBe(0)->and($dispatcher->dispatched)->toHaveCount(1);
});

it('«Buenos días» solo sale en la mañana, y si no pudo salir se intenta otra vez (0.84.0, R14)', function () {
    $dispatcher = FakeMessageDispatcher::install();
    $this->onlyPoints([]);
    homeAgentOn($this);
    homeChat($this, 'Ana', ['last_message_at' => now()->subHour(), 'ai_hold' => 'handoff', 'awaiting_since' => now()->subHour()]);
    $run = fn (string $at) => $this->artisan('igr:home:daily-summary', ['--now' => CarbonImmutable::parse($at, 'America/Bogota')->toIso8601String()])->assertSuccessful();

    // El primer chat llegó por la tarde: el «Buenos días» espera a mañana.
    foreach (['2026-11-20 12:09', '2026-11-20 15:09', '2026-11-20 21:09'] as $late) {
        $run($late);
    }
    expect($dispatcher->dispatched)->toBe([]);

    // A las 7:09 el correo no salió (la cuenta de envío falló): no se da por enviado y sale a la hora siguiente.
    $dispatcher->respondWith(fn () => DispatchResult::denied('no_account'));
    $run('2026-11-21 07:09');
    expect($dispatcher->dispatched)->toBe([]);
    $dispatcher->respondWith(null);
    $run('2026-11-21 08:09');
    $run('2026-11-21 09:09');
    expect($dispatcher->dispatched)->toHaveCount(1)->and($dispatcher->dispatched[0]->context['aviso']['resumen'])->toStartWith('Buenos días');
});

/*
 * «Mientras dormías» y el tiempo ahorrado con el ritmo real del equipo (0.33.0, R10). Todas con la hora fija.
 */

it('«Mientras dormías» es el último tramo fuera del horario: la noche, el fin de semana y los festivos', function () {
    $at = fn (string $when) => CarbonImmutable::parse($when, 'America/Bogota');
    $window = fn (string $now) => $this->inWs(fn () => NightShift::window($this->ws->fresh(), $at($now)));
    $is = fn (?array $w, string $from, string $to) => expect($w)->not->toBeNull()
        ->and($w['from']->equalTo($at($from)))->toBeTrue()->and($w['to']->equalTo($at($to)))->toBeTrue();

    // Sin horario guardado, el de siempre: lunes a viernes de 8:00 a 18:00.
    $is($window('2026-11-20 10:00'), '2026-11-19 18:00', '2026-11-20 08:00');   // en horario: la noche de antes
    $is($window('2026-11-20 22:00'), '2026-11-20 18:00', '2026-11-20 22:00');   // de noche: desde el cierre hasta ahora
    $is($window('2026-11-23 07:00'), '2026-11-20 18:00', '2026-11-23 07:00');   // lunes antes de abrir: todo el fin de semana
    $is($window('2026-11-17 10:00'), '2026-11-13 18:00', '2026-11-17 08:00');   // el lunes 16 fue festivo en Colombia

    // Con el horario de Tu negocio.
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['business_hours' => ['days' => [1, 2, 3, 4, 5, 6], 'start' => '09:00', 'end' => '17:30']])])->save();
    $is($window('2026-11-23 10:00'), '2026-11-21 17:30', '2026-11-23 09:00');   // el sábado también se atiende
    // Un negocio que nunca abre no tiene «noche».
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['business_hours' => ['days' => [], 'start' => '08:00', 'end' => '18:00']])])->save();
    expect($window('2026-11-20 10:00'))->toBeNull();
});

it('«Mientras dormías» dice lo que atendió y vendió la IA fuera de horario, y cada cifra abre ese tramo', function () {
    homeAgentOn($this);
    $ana = homeChat($this, 'Ana');
    $beto = homeChat($this, 'Beto');
    $caro = homeChat($this, 'Caro');
    $this->travelTo(CarbonImmutable::parse('2026-11-19 21:00', 'America/Bogota'));     // jueves de noche
    homeTurn($this, $beto, 'handoff');
    $this->travelTo(CarbonImmutable::parse('2026-11-20 02:00', 'America/Bogota'));     // madrugada del viernes
    homeTurn($this, $ana, 'replied');
    homeAiSale($this, $ana, 70000);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'America/Bogota'));     // ya en horario: no cuenta
    homeTurn($this, $caro, 'replied');
    homeAiSale($this, $caro, 50000);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'America/Bogota'));

    $night = homeGet($this)['night'];
    expect(CarbonImmutable::parse($night['from'])->equalTo(CarbonImmutable::parse('2026-11-19 18:00', 'America/Bogota')))->toBeTrue()
        ->and(CarbonImmutable::parse($night['to'])->equalTo(CarbonImmutable::parse('2026-11-20 08:00', 'America/Bogota')))->toBeTrue()
        ->and($night)->toMatchArray(['attended' => 2, 'resolved_alone' => 1, 'minutes_saved' => 2])
        ->and($night['sales'])->toBe(['total' => '70000.00', 'orders' => 1]);

    $url = fn (string $metric) => "/api/w/{$this->ws->publicId()}/home/detail?metric={$metric}&period=night";
    expect($this->actingAs($this->owner)->getJson($url('attended'))->assertOk()->json('total'))->toBe(2)
        ->and($this->actingAs($this->owner)->getJson($url('resolved_alone'))->assertOk()->json('total'))->toBe(1)
        ->and($this->actingAs($this->owner)->getJson($url('ai_sales'))->assertOk()->json('total'))->toBe(1);

    // Sin nada de la IA fuera de horario, no aparece.
    $this->travelTo(CarbonImmutable::parse('2026-11-27 10:00', 'America/Bogota'));
    expect(homeGet($this)['night'])->toBeNull();
});

it('el tiempo ahorrado vale lo que tarda el equipo en responder, sin la IA ni las respuestas automáticas', function () {
    $chat = homeChat($this, 'Ana');
    $message = function (string $direction, ?string $actor, CarbonImmutable $at, string $status = 'sent') use ($chat) {
        $id = strtoupper((string) Str::ulid());
        DB::table('messages')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'conversation_id' => $chat, 'channel' => 'whatsapp', 'kind' => 'service',
            'direction' => $direction, 'status' => $status, 'source_type' => 'inbox', 'created_at' => $at, 'updated_at' => $at]);
        if ($actor !== null) {
            DB::table('conversation_events')->insert(['workspace_id' => $this->ws->id, 'conversation_id' => $chat,
                'kind' => 'message', 'actor' => $actor, 'data' => json_encode(['message' => 'msg_'.$id, 'type' => 'text']), 'created_at' => $at]);
        }
    };
    $person = (string) $this->owner->id;
    $start = CarbonImmutable::parse('2026-11-01 09:00', 'America/Bogota');
    // 19 respuestas del equipo: aún no alcanza para medir.
    for ($i = 0; $i < 19; $i++) {
        $at = $start->addHours($i);
        $message('in', null, $at);
        $message('out', $person, $at->addSeconds(90));
    }
    expect(TimeSaved::measure($this->ws->id))->toBe(['minutes' => 1.0, 'measured' => false, 'samples' => 19]);

    // Lo que no es una persona atendiendo no cuenta: la IA, la bienvenida automática, una automatización (0.93.0), un envío
    // fallido y una respuesta al otro día.
    $later = $start->addDays(2);
    $message('in', null, $later);
    $message('out', 'ai', $later->addSeconds(5));
    $message('out', 'auto', $later->addSeconds(6));
    $message('out', 'flow', $later->addSeconds(7));
    $message('out', $person, $later->addSeconds(30), 'failed');
    $message('in', null, $later->addHour());
    $message('out', $person, $later->addDay());
    expect(TimeSaved::measure($this->ws->id)['samples'])->toBe(19);

    // Con 21 respuestas medidas, la mediana: 90 s es 1,5 min por respuesta.
    $message('in', null, $later->addDays(2));
    $message('out', $person, $later->addDays(2)->addSeconds(90));
    $message('in', null, $later->addDays(3));
    $message('out', $person, $later->addDays(3)->addSeconds(240));
    expect(TimeSaved::measure($this->ws->id))->toBe(['minutes' => 1.5, 'measured' => true, 'samples' => 21]);

    // El Inicio y los informes usan el mismo ritmo.
    homeAgentOn($this);
    homeTurn($this, $chat, 'replied');
    homeTurn($this, $chat, 'replied');
    expect(homeGet($this)['conversations']['time_saved'])->toBe(['minutes' => 3, 'replies' => 2, 'minutes_per_reply' => 1.5, 'measured' => true, 'samples' => 21]);
});
