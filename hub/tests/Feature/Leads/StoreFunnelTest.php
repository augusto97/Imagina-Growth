<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Commerce\Models\Order;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Services\Leads\Jobs\SendLeadConversion;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Embudo de ventas para todos (0.41.0, modulos.md M18 y M11): una tienda tiene su embudo «Posibles compradores», desde
 * el chat se agrega a la persona y se mueve de etapa, y un pedido pagado pasa el lead a «Compró» solo, sin contar la
 * venta dos veces en «Dinero generado» ni mandar la conversión offline.
 */
beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'America/Bogota'));
    [$this->site] = $this->connectedSite($this->ws);
    $this->ws->forceFill(['vertical' => 'store'])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    sfInbound($this, 'wamid.S1', 'Hola, buenas tardes');
    $this->chat = ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->latest('created_at')->firstOrFail());
});

function sfInbound($test, string $id, string $text)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['id' => $id, 'type' => 'text', 'text' => ['body' => $text], 'from' => '573001234567', 'timestamp' => (string) now()->getTimestamp()]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body);
}

function sfAdd($test, $user = null)
{
    return $test->actingAs($user ?? $test->owner)->postJson("{$test->api}/inbox/conversations/{$test->chat->publicId()}/lead");
}

/** Un pedido de la persona del chat, pagado o no. */
function sfOrder($test, string $external, array $attrs = []): Order
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Order::query()->create(array_merge([
        'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'external_id' => $external, 'number' => $external, 'contact_id' => $test->contact->id,
        'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'subtotal' => '180000.00', 'total' => '180000.00',
        'total_ws' => '180000.00', 'refunded' => '0.00',
    ], $attrs)));
}

/** El evento en vivo del pedido, como lo publica la ingesta después del commit. */
function sfOrderEvent($test, string $external, string $event = 'order.paid', string $source = 'server'): void
{
    $id = (string) Str::uuid7();
    event(new EventIngested($test->ws->id, $test->site->id, $event, $id, $test->contact->id, [
        'event_id' => $id, 'event' => $event, 'occurred_at' => now()->toIso8601String(),
        'source' => ['type' => $source, 'platform' => 'wordpress', 'site_id' => $test->site->publicId()],
        'properties' => ['order' => ['order_id' => $external]],
    ]));
}

function sfLead($test): ?Lead
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Lead::query()->where('contact_id', $test->contact->id)->latest('created_at')->first());
}

it('una tienda tiene su embudo «Posibles compradores» con «Compró» y «No compró»', function () {
    $pipeline = ($this->in)(fn () => Pipelines::default($this->ws->id));

    expect($pipeline->name)->toBe('Posibles compradores')
        ->and(array_column($pipeline->stages, 'label'))->toBe(['Nuevo', 'Conversando', 'Interesado', 'Le enviaste la oferta', 'Compró', 'No compró'])
        ->and(Pipelines::firstOfKind($pipeline, 'won'))->toBe('won');
});

it('una tienda sin vertical elegida también recibe el embudo de la tienda', function () {
    $this->ws->forceFill(['vertical' => null])->save();
    ($this->in)(fn () => WorkspaceOnboarding::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['business_type' => 'store']));

    expect(($this->in)(fn () => Pipelines::default($this->ws->id))->name)->toBe('Posibles compradores');
});

it('una tienda WooCommerce sin tipo declarado recibe el embudo de la tienda aunque ya tenga leads', function () {
    $this->ws->forceFill(['vertical' => null])->save();
    DB::table('lead_pipelines')->where('workspace_id', $this->ws->id)->delete();
    DB::table('leads')->insert([
        'id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'origin' => 'form', 'stage' => 'new', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Antes de la 0.41.0 los leads la volvían «de servicios» y recibía el embudo simple.
    expect(($this->in)(fn () => Pipelines::default($this->ws->id))->name)->toBe('Posibles compradores');
});

it('el panel del chat ofrece «Agregar al embudo» y lo agrega con el canal como origen', function () {
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect($panel->json('lead'))->toBeNull()->and($panel->json('lead_offer'))->toBeTrue();

    $res = sfAdd($this)->assertCreated();
    expect($res->json('lead.stage'))->toBe('new')
        ->and($res->json('lead.stage_label'))->toBe('Nuevo')
        ->and(array_column($res->json('lead.stages'), 'key'))->toBe(['new', 'contacted', 'qualified', 'offer', 'won', 'lost'])
        ->and($res->json('lead.can_open'))->toBeTrue()
        ->and($res->json('lead.won_order'))->toBeFalse();
    $lead = sfLead($this);
    expect($lead->origin)->toBe('whatsapp')->and($lead->source)->toBe(['channel' => 'whatsapp', 'via' => 'team']);

    // Otra vez: devuelve el mismo, sin duplicar; el panel ya lo muestra con sus etapas y no ofrece agregar.
    sfAdd($this)->assertOk()->assertJsonPath('lead.id', $lead->publicId());
    expect(($this->in)(fn () => Lead::query()->count()))->toBe(1);
    $panel = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->chat->publicId()}/panel")->assertOk();
    expect($panel->json('lead.id'))->toBe($lead->publicId())->and($panel->json('lead_offer'))->toBeFalse()
        ->and($panel->json('lead.stages'))->toHaveCount(6);

    // Moverlo de etapa desde el chat usa la misma ruta del embudo.
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$lead->publicId()}/stage", ['stage' => 'offer'])->assertOk()->assertJsonPath('stage', 'offer');
});

it('un agente agrega al embudo los chats que atiende y queda como dueño; uno que no ve el chat no puede', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());

    sfAdd($this, $agent)->assertCreated()->assertJsonPath('lead.can_open', true);
    expect(sfLead($this)->owner_id)->toBe($agent->id);

    $other = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    sfAdd($this, $other)->assertNotFound();
});

it('no agrega a una persona marcada como familia y no se ofrece sin el embudo en el plan', function () {
    ($this->in)(fn () => $this->contact->forceFill(['relationship' => 'personal'])->save());
    sfAdd($this)->assertUnprocessable()->assertJsonValidationErrors('contact');

    ($this->in)(fn () => $this->contact->forceFill(['relationship' => null])->save());
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio']);
    app(PlanResolver::class)->refresh($this->ws);
    sfAdd($this)->assertForbidden();
    expect(sfLead($this))->toBeNull();
});

it('un pedido pagado pasa el lead a «Compró» con su total, sin conversión offline y sin contar la venta dos veces', function () {
    Queue::fake([SendLeadConversion::class]);
    sfAdd($this)->assertCreated();
    $this->travel(1)->hours();
    $order = sfOrder($this, '2001');
    sfOrderEvent($this, '2001');

    $lead = sfLead($this);
    expect($lead->stage)->toBe('won')
        ->and($lead->won_at)->not->toBeNull()
        ->and($lead->won_order_id)->toBe($order->id)
        ->and($lead->value_ws)->toBe('180000.00');
    Queue::assertNotPushed(SendLeadConversion::class);
    $activity = ($this->in)(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'stage')->latest('created_at')->firstOrFail());
    expect($activity->data)->toMatchArray(['from' => 'new', 'to' => 'won', 'order' => '2001', 'value' => '180000.00']);

    // La venta cuenta una sola vez: como pedido, no como lead.
    $money = app(MoneyGenerated::class)->fromConversations($this->ws, now()->subDay()->toImmutable(), now()->addDay()->toImmutable());
    expect($money['store_total'])->toBe('180000.00')->and($money['leads']['revenue'])->toBe('0.00');

    // El mismo pedido otra vez (completado) no hace nada más.
    sfOrderEvent($this, '2001', 'order.completed');
    expect(($this->in)(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'stage')->count()))->toBe(1);
});

it('ganarlo a mano sigue mandando la conversión offline y contando como lead', function () {
    Queue::fake([SendLeadConversion::class]);
    sfAdd($this)->assertCreated();
    $lead = sfLead($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/{$lead->publicId()}/stage", ['stage' => 'won', 'value' => 50000])->assertOk();

    Queue::assertPushed(SendLeadConversion::class);
    expect(sfLead($this)->won_order_id)->toBeNull();
    $money = app(MoneyGenerated::class)->fromConversations($this->ws, now()->subDay()->toImmutable(), now()->addDay()->toImmutable());
    expect($money['leads']['revenue'])->toBe('50000.00');
});

it('el pedido pagado se enlaza al lead que ya se había ganado a mano: la venta suma una vez y sigue siendo del chat (0.76.0)', function () {
    Queue::fake([SendLeadConversion::class]);
    sfAdd($this)->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/".sfLead($this)->publicId().'/stage', ['stage' => 'won', 'value' => 200000])->assertOk();
    $wonAt = sfLead($this)->won_at;
    Queue::assertPushed(SendLeadConversion::class, 1);

    // Paga al otro día, cuando ya no queda ningún lead abierto.
    $this->travel(1)->days();
    $order = sfOrder($this, '2101');
    sfOrderEvent($this, '2101');

    $lead = sfLead($this);
    expect($lead->won_order_id)->toBe($order->id)
        ->and($lead->value_ws)->toBe('180000.00')
        ->and($lead->won_at?->toIso8601String())->toBe($wonAt?->toIso8601String());
    Queue::assertPushed(SendLeadConversion::class, 1);
    $activity = ($this->in)(fn () => LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'value')->sole());
    expect($activity->data)->toMatchArray(['value' => '180000.00', 'order' => '2101']);

    $money = app(MoneyGenerated::class)->fromConversations($this->ws, now()->subDays(3)->toImmutable(), now()->addDay()->toImmutable());
    expect($money['store_total'])->toBe('180000.00')
        ->and($money['total'])->toBe('180000.00')
        ->and($money['leads'])->toBe(['revenue' => '180000.00', 'orders' => 1]);

    // Un pedido, un lead: el siguiente es otra venta.
    sfOrder($this, '2102');
    sfOrderEvent($this, '2102');
    expect(sfLead($this)->won_order_id)->toBe($order->id);
});

it('no enlaza el pedido a un lead ganado a mano que no corresponde (0.76.0)', function (int $value, int $days, array $order) {
    sfAdd($this)->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/leads/".sfLead($this)->publicId().'/stage', ['stage' => 'won', 'value' => $value])->assertOk();
    $this->travel($days)->days();
    sfOrder($this, '2201', $order === [] ? [] : ['paid_at' => now()->subDays($order['paid_days_ago'])]);
    sfOrderEvent($this, '2201');

    expect(sfLead($this)->won_order_id)->toBeNull()->and((float) sfLead($this)->value_ws)->toBe((float) $value);
})->with([
    'un negocio mucho más grande que la compra' => [2000000, 1, []],
    'ganado hace más de 30 días' => [180000, 31, []],
    'el pedido se pagó antes de que existiera el lead' => [180000, 1, ['paid_days_ago' => 3]],
]);

it('no gana el lead con un pedido sin pagar, cancelado, de antes del lead, del navegador o con el ajuste apagado', function () {
    sfAdd($this)->assertCreated();
    $this->travel(1)->hours();

    sfOrder($this, '3001', ['is_paid' => false, 'paid_at' => null, 'status' => 'pending']);
    sfOrderEvent($this, '3001', 'order.status_changed');
    sfOrder($this, '3002', ['status' => 'cancelled']);
    sfOrderEvent($this, '3002', 'order.status_changed');
    sfOrder($this, '3003', ['paid_at' => now()->subDays(2)]);
    sfOrderEvent($this, '3003');
    sfOrder($this, '3004');
    sfOrderEvent($this, '3004', 'order.paid', 'browser');
    expect(sfLead($this)->stage)->toBe('new');

    ($this->in)(fn () => LeadSettings::for($this->ws->id)->forceFill(['workspace_id' => $this->ws->id, 'win_on_order' => false])->save());
    sfOrder($this, '3005');
    sfOrderEvent($this, '3005');
    expect(sfLead($this)->stage)->toBe('new');

    // Encendido otra vez, el siguiente pedido pagado sí lo gana.
    $this->actingAs($this->owner)->putJson("{$this->api}/leads/settings", ['win_on_order' => true])->assertOk()->assertJsonPath('win_on_order', true);
    sfOrder($this, '3006');
    sfOrderEvent($this, '3006');
    expect(sfLead($this)->stage)->toBe('won');
});

it('un embudo con otra etapa ganada usa la primera que haya', function () {
    ($this->in)(fn () => LeadPipeline::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'is_default' => true, 'stages' => [
        ['key' => 'nuevo', 'label' => 'Nuevo', 'kind' => 'open'],
        ['key' => 'cerrado', 'label' => 'Cerrado', 'kind' => 'won'],
        ['key' => 'perdido', 'label' => 'Perdido', 'kind' => 'lost'],
    ]]));
    sfAdd($this)->assertCreated()->assertJsonPath('lead.stage', 'nuevo');
    $this->travel(5)->minutes();
    sfOrder($this, '4001');
    sfOrderEvent($this, '4001');

    expect(sfLead($this)->stage)->toBe('cerrado')->and(sfLead($this)->won_at)->not->toBeNull();
});
