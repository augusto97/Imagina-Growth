<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Inbox\LostSales\LostSales;
use App\Domain\Intelligence\Ai\Features\Classifiers\ClassifyInboundMessage;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * «Ventas que se quedaron en los chats» (0.50.0, modulos.md M11): los chats con intención de compra (la del
 * clasificador, un carrito del agente o un pedido sin pagar) que no terminaron en un pedido pagado, con su causa y su
 * valor, cruzados con los pedidos reales; el informe y recuperarlas con «Escribirles uno por uno».
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->wa = ($this->in)(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail());
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/**
 * Un chat de WhatsApp de la persona, con lo que diga `$cols` (por defecto, el cliente escribió hace 2 días).
 *
 * @param  array<string, mixed>  $cols
 */
function lssChat($test, Contact $contact, array $cols = []): Conversation
{
    return ($test->in)(fn () => Conversation::query()->create($cols + [
        'workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'open', 'labels' => [],
        'last_inbound_at' => now()->subDays(2), 'last_message_at' => now()->subDays(2),
    ]));
}

/** @param  array<string, mixed>  $cols */
function lssOrder($test, Contact $contact, int $total, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('orders')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'contact_id' => $contact->id,
        'external_id' => (string) random_int(1000, 99999), 'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP',
        'total' => $total, 'total_ws' => $total, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param  array<string, mixed>  $cols */
function lssCart($test, Contact $contact, int $subtotal, array $cols = []): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('carts')->insert($cols + ['id' => $id, 'workspace_id' => $test->ws->id, 'site_id' => $test->site->id, 'contact_id' => $contact->id,
        'token' => Str::random(20), 'status' => 'abandoned', 'subtotal_ws' => $subtotal, 'last_activity_at' => now()->subDays(2), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/**
 * Las personas de la lista (en su orden) y su fila.
 *
 * @return array<string, array<string, mixed>>
 */
function lssList($test, string $source = 'lost_sales:30'): array
{
    return collect($test->actingAs($test->owner)->getJson($test->api.'/one-by-one?source='.$source)->assertOk()->json('items'))
        ->mapWithKeys(fn ($i) => [$i['contact']['id'] => $i['lost']])->all();
}

/** Un mundo con cuatro ventas que se quedaron y seis que no cuentan. */
function lssWorld($test): array
{
    $now = CarbonImmutable::now();
    $w = [];
    // Ana: escribió para comprar, nadie le respondió y tiene un carrito.
    $w['ana'] = $test->contact;
    lssChat($test, $w['ana'], ['purchase_intent_at' => $now->subDays(2), 'intent' => 'purchase', 'awaiting_since' => $now->subDays(2)]);
    lssCart($test, $w['ana'], 120000);
    // Beto: pedido sin pagar mientras escribía por el chat (sin intención marcada).
    $w['beto'] = $test->flowContact('beto@tienda.co', '+573005550101');
    lssChat($test, $w['beto'], ['last_inbound_at' => $now->subDays(3), 'last_message_at' => $now->subDays(3)]);
    $w['beto_order'] = lssOrder($test, $w['beto'], 300000, ['status' => 'on-hold', 'is_paid' => false, 'paid_at' => null, 'number' => '1042',
        'pay_url' => Crypt::encryptString('https://tienda.co/pagar/1042'), 'created_at' => $now->subDays(3)]);
    // Carla: le respondimos tarde y dejó de escribir; vale el pedido promedio.
    $w['carla'] = $test->flowContact('carla@tienda.co', '+573005550102');
    lssChat($test, $w['carla'], ['purchase_intent_at' => $now->subDays(5), 'intent' => 'purchase', 'first_response_seconds' => 7200,
        'last_inbound_at' => $now->subDays(5), 'last_message_at' => $now->subDays(5)]);
    // Juan: el agente le armó un carrito y no compró; tiene un lead abierto de 50.000.
    $w['juan'] = $test->flowContact('juan@tienda.co', '+573005550103');
    $juanChat = lssChat($test, $w['juan']);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $juanChat->id,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => false, 'cart_id' => strtoupper((string) Str::ulid()), 'created_at' => $now->subDays(2), 'updated_at' => $now->subDays(2)]);
    DB::table('leads')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'contact_id' => $w['juan']->id, 'stage' => 'new',
        'origin' => 'whatsapp', 'value_ws' => 50000, 'created_at' => $now->subDays(2), 'updated_at' => $now->subDays(2)]);

    // No cuentan: compró después (y su pedido da el promedio), muy reciente, sigue escribiendo, familia, chat personal y
    // una prueba del agente.
    $w['paid'] = $test->flowContact('pago@tienda.co', '+573005550104');
    lssChat($test, $w['paid'], ['purchase_intent_at' => $now->subDays(4), 'intent' => 'purchase', 'last_inbound_at' => $now->subDays(4)]);
    lssOrder($test, $w['paid'], 200000, ['paid_at' => $now->subDays(3)]);
    $w['fresh'] = $test->flowContact('nuevo@tienda.co', '+573005550105');
    lssChat($test, $w['fresh'], ['purchase_intent_at' => $now->subHours(10), 'last_inbound_at' => $now->subHours(10)]);
    $w['talking'] = $test->flowContact('hablando@tienda.co', '+573005550106');
    lssChat($test, $w['talking'], ['purchase_intent_at' => $now->subDays(3), 'last_inbound_at' => $now->subHours(2)]);
    $w['family'] = $test->flowContact('mama@tienda.co', '+573005550107');
    DB::table('contacts')->where('id', $w['family']->id)->update(['relationship' => 'personal']);
    lssChat($test, $w['family'], ['purchase_intent_at' => $now->subDays(2)]);
    $w['personal'] = $test->flowContact('amigo@tienda.co', '+573005550108');
    lssChat($test, $w['personal'], ['purchase_intent_at' => $now->subDays(2), 'labels' => [ClassifyInboundMessage::PERSONAL_LABEL]]);
    $w['old'] = $test->flowContact('viejo@tienda.co', '+573005550109');
    lssChat($test, $w['old'], ['purchase_intent_at' => $now->subDays(40), 'last_inbound_at' => $now->subDays(40)]);
    $testChat = lssChat($test, $test->flowContact('prueba@tienda.co', '+573005550110'), ['last_inbound_at' => $now->subDays(2)]);
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $testChat->id,
        'mode' => 'auto', 'status' => 'replied', 'is_test' => true, 'cart_id' => strtoupper((string) Str::ulid()), 'created_at' => $now->subDays(2), 'updated_at' => $now->subDays(2)]);

    return $w;
}

it('lista las ventas que se quedaron con su causa y su valor, de más a menos valor, cruzadas con los pedidos pagados', function () {
    $w = lssWorld($this);

    $rows = lssList($this);
    expect(array_keys($rows))->toBe([$w['beto']->publicId(), $w['carla']->publicId(), $w['ana']->publicId(), $w['juan']->publicId()])
        ->and($rows[$w['beto']->publicId()])->toMatchArray(['cause' => 'unpaid_order', 'value' => '300000.00', 'value_source' => 'order', 'order_number' => '1042', 'pay_url' => true])
        ->and($rows[$w['carla']->publicId()])->toMatchArray(['cause' => 'slow_reply', 'value' => '200000.00', 'value_source' => 'average'])
        ->and($rows[$w['ana']->publicId()])->toMatchArray(['cause' => 'no_reply', 'value' => '120000.00', 'value_source' => 'cart'])
        ->and($rows[$w['juan']->publicId()])->toMatchArray(['cause' => 'cart_sent', 'value' => '50000.00', 'value_source' => 'lead'])
        ->and($rows[$w['ana']->publicId()]['conversation_id'])->toStartWith('cnv_');

    // Una causa sola, y a 90 días entra la de hace 40.
    expect(array_keys(lssList($this, 'lost_sales:30:unpaid_order')))->toBe([$w['beto']->publicId()])
        ->and(array_keys(lssList($this, 'lost_sales:90')))->toContain($w['old']->publicId());
    foreach (['lost_sales:15', 'lost_sales:30:otra', 'lost_sales:30:no_reply:x', 'lost_sales:030'] as $bad) {
        $this->actingAs($this->owner)->getJson($this->api.'/one-by-one?source='.$bad)->assertNotFound();
    }
});

it('el informe dice cuántas, cuánto valían y por qué, con cuántas valen el promedio', function () {
    lssWorld($this);

    $data = $this->actingAs($this->owner)->getJson($this->api.'/inbox/lost-sales?days=30')->assertOk()->json('data');
    expect($data)->toMatchArray(['days' => 30, 'currency' => 'COP', 'chats' => 4, 'value' => '670000.00', 'estimated' => 1, 'average_order_value' => '200000.00',
        'quiet_hours' => LostSales::QUIET_HOURS, 'recovery_days' => LostSales::RECOVERY_DAYS, 'ranges' => LostSales::RANGES])
        ->and(collect($data['by_cause'])->pluck('value', 'cause')->all())->toBe(['unpaid_order' => '300000.00', 'slow_reply' => '200000.00', 'no_reply' => '120000.00', 'cart_sent' => '50000.00'])
        ->and($data['recovered'])->toBe(['sent' => 0, 'chats' => 0, 'revenue' => '0.00']);
    $this->actingAs($this->owner)->getJson($this->api.'/inbox/lost-sales?days=15')->assertUnprocessable();

    // Sin datos: todo en cero, sin errores.
    DB::table('conversations')->where('workspace_id', $this->ws->id)->delete();
    $this->actingAs($this->owner)->getJson($this->api.'/inbox/lost-sales')->assertOk()->assertJsonPath('data.chats', 0)->assertJsonPath('data.value', '0.00');
});

it('con más de 500, el informe las suma todas; la lista trae las 500 de más valor, también por causa', function () {
    $now = CarbonImmutable::now();
    [$contacts, $chats, $leads] = [[], [], []];
    for ($i = 0; $i < 620; $i++) {
        // 540 que nadie respondió, de 100.000; 80 que dejaron de escribir, de 10.000: por valor quedan al final.
        $waiting = $i < 540;
        $contact = strtoupper((string) Str::ulid());
        $at = $now->subDays(3)->subMinutes($i);
        $contacts[] = ['id' => $contact, 'workspace_id' => $this->ws->id, 'lifecycle_stage' => 'lead', 'first_seen_at' => $at, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at];
        $chats[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel_account_id' => $this->wa->id, 'status' => 'open',
            'purchase_intent_at' => $at, 'last_inbound_at' => $at, 'last_message_at' => $at, 'awaiting_since' => $waiting ? $at : null, 'created_at' => $at, 'updated_at' => $at];
        $leads[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'stage' => 'new', 'origin' => 'whatsapp',
            'value_ws' => $waiting ? 100000 : 10000, 'created_at' => $at, 'updated_at' => $at];
    }
    foreach (['contacts' => $contacts, 'conversations' => $chats, 'leads' => $leads] as $table => $rows) {
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    $data = $this->actingAs($this->owner)->getJson($this->api.'/inbox/lost-sales?days=30')->assertOk()->json('data');
    expect($data['chats'])->toBe(620)->and($data['value'])->toBe('54800000.00')->and($data['list_max'])->toBe(500)->and($data['capped'])->toBeFalse()
        ->and(collect($data['by_cause'])->pluck('chats', 'cause')->all())->toBe(['no_reply' => 540, 'went_quiet' => 80]);

    $total = fn (string $source) => $this->getJson($this->api.'/one-by-one?source='.$source)->assertOk()->json('total');
    expect($total('lost_sales:30'))->toBe(500)->and($total('lost_sales:30:went_quiet'))->toBe(80);
});

it('un chat leído como personal con poca seguridad, o de alguien que el equipo marcó como cliente, sí cuenta', function () {
    $chat = fn (string $email, array $cols, ?string $relationship = null) => tap($this->flowContact($email, '+5730055502'.random_int(10, 99)), function (Contact $c) use ($cols, $relationship) {
        lssChat($this, $c, $cols + ['purchase_intent_at' => now()->subDays(2), 'intent' => 'personal']);
        DB::table('contacts')->where('id', $c->id)->update(['relationship' => $relationship]);
    });
    $doubt = $chat('duda@tienda.co', ['intent_confidence' => 0.5]);
    $customer = $chat('cliente@tienda.co', ['intent_confidence' => 0.95, 'labels' => [ClassifyInboundMessage::PERSONAL_LABEL]], 'customer');
    $chat('seguro@tienda.co', ['intent_confidence' => 0.95]);

    expect(array_keys(lssList($this)))->toEqualCanonicalizing([$doubt->publicId(), $customer->publicId()]);
});

it('el mensaje sugerido sigue la causa y lleva el enlace de pago del pedido al final', function () {
    $w = lssWorld($this);
    $ai = FakeAiGateway::install();
    $ai->enabled = false;

    $res = $this->actingAs($this->owner)->postJson($this->api.'/one-by-one/suggest', ['source' => 'lost_sales:30', 'contact' => $w['beto']->publicId()])->assertOk();
    expect($res->json('source'))->toBe('fallback')
        ->and($res->json('text'))->toContain('1042')->toContain('pendiente de pago')->toEndWith('https://tienda.co/pagar/1042');
    $ana = $this->actingAs($this->owner)->postJson($this->api.'/one-by-one/suggest', ['source' => 'lost_sales:30', 'contact' => $w['ana']->publicId()])->assertOk();
    expect($ana->json('text'))->toContain('perdona')->not->toContain('https://');

    // Con IA: la IA no ve el enlace de pago y el texto lo lleva igual.
    $ai = FakeAiGateway::install()->replyJson(['resumen' => 'Quería pagar su pedido.', 'mensaje' => 'Hola Ana, ¿te ayudo a terminar tu pedido 1042?']);
    $res = $this->actingAs($this->owner)->postJson($this->api.'/one-by-one/suggest', ['source' => 'lost_sales:30', 'contact' => $w['beto']->publicId()])->assertOk();
    expect($res->json('source'))->toBe('ai')->and($res->json('text'))->toEndWith('https://tienda.co/pagar/1042')
        ->and(json_encode($ai->requests))->not->toContain('tienda.co/pagar');
});

it('recuperar: el envío queda anotado, la persona sigue en la lista como escrita y cuenta como recuperada si paga', function () {
    $w = lssWorld($this);
    FakeMessageDispatcher::install();

    $this->actingAs($this->owner)->postJson($this->api.'/one-by-one/send', ['source' => 'lost_sales:30:no_reply', 'contact' => $w['ana']->publicId(),
        'text' => 'Hola Ana, perdona la demora. ¿Todavía buscas la pintura?', 'client_id' => (string) Str::uuid()])->assertCreated();
    $recovery = DB::table('chat_recoveries')->where('workspace_id', $this->ws->id)->first();
    expect($recovery)->not->toBeNull()->and($recovery->cause)->toBe('no_reply')->and((string) $recovery->value_ws)->toBe('120000.00')
        ->and($recovery->channel)->toBe('whatsapp')->and($recovery->user_id)->toBe($this->owner->id);
    // La marca de «ya le escribiste» es de toda la lista, no solo del filtro: desde «Todas» no se le vuelve a escribir.
    $item = collect($this->actingAs($this->owner)->getJson($this->api.'/one-by-one?source=lost_sales:30')->json('items'))->firstWhere('contact.id', $w['ana']->publicId());
    expect($item['sent']['channel'])->toBe('whatsapp');
    $this->actingAs($this->owner)->postJson($this->api.'/one-by-one/send', ['source' => 'lost_sales:30', 'contact' => $w['ana']->publicId(),
        'text' => 'Otra vez', 'client_id' => (string) Str::uuid()])->assertStatus(409);

    // Paga al día siguiente: sale de la lista y cuenta como recuperada (el pedido una sola vez).
    $this->travel(1)->days();
    lssOrder($this, $w['ana'], 135000);
    expect(array_keys(lssList($this)))->not->toContain($w['ana']->publicId());
    $data = $this->actingAs($this->owner)->getJson($this->api.'/inbox/lost-sales?days=30')->assertOk()->json('data');
    expect($data['recovered'])->toBe(['sent' => 1, 'chats' => 1, 'revenue' => '135000.00']);
    // Otro pedido después de los días de recuperación no suma: cuenta el primero.
    $this->travel(LostSales::RECOVERY_DAYS + 1)->days();
    lssOrder($this, $w['ana'], 99000);
    expect(app(LostSales::class)->recovered($this->ws, CarbonImmutable::now()->subDays(30), CarbonImmutable::now()))->toBe(['sent' => 1, 'chats' => 1, 'revenue' => '135000.00']);
});

it('el clasificador marca cuándo escribió para comprar, solo con confianza suficiente', function () {
    $chat = lssChat($this, $this->contact, ['last_inbound_at' => now()]);
    $inbound = function (string $text) use ($chat): InboundMessageReceived {
        return ($this->in)(function () use ($chat, $text) {
            $m = new Message;
            $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
                'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox',
                'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text], 'queued_at' => now(), 'conversation_id' => $chat->id])->save();

            return new InboundMessageReceived($this->ws->id, $m->id, $chat->id, $this->contact->id, false);
        });
    };

    FakeAiGateway::install()->replyJson(['intent' => 'purchase', 'sentiment' => 'neutral', 'confidence' => 0.5]);
    app(ClassifyInboundMessage::class)->handle($inbound('¿y eso cuánto vale?'));
    expect(($this->in)(fn () => $chat->fresh()?->purchase_intent_at))->toBeNull();

    FakeAiGateway::install()->replyJson(['intent' => 'purchase', 'sentiment' => 'positive', 'confidence' => 0.9]);
    app(ClassifyInboundMessage::class)->handle($inbound('Quiero comprar dos galones de la azul'));
    expect(($this->in)(fn () => $chat->fresh()?->purchase_intent_at?->toIso8601String()))->toBe(now()->toIso8601String());

    // Una queja después no la borra: la señal se queda con su fecha.
    $this->travel(1)->hours();
    FakeAiGateway::install()->replyJson(['intent' => 'complaint', 'sentiment' => 'negative', 'confidence' => 0.9]);
    app(ClassifyInboundMessage::class)->handle($inbound('No me gustó la respuesta'));
    expect(($this->in)(fn () => $chat->fresh()?->purchase_intent_at))->not->toBeNull()
        ->and(($this->in)(fn () => $chat->fresh()?->intent))->toBe('complaint');
});

it('solo la ve quien ve toda la base y usa la bandeja', function () {
    lssWorld($this);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson($this->api.'/inbox/lost-sales')->assertForbidden();
    $this->actingAs($agent)->getJson($this->api.'/one-by-one?source=lost_sales:30')->assertForbidden();
});

it('privacidad: exportar, borrar y fusionar llevan los mensajes de recuperación', function () {
    $w = lssWorld($this);
    FakeMessageDispatcher::install();
    $this->actingAs($this->owner)->postJson($this->api.'/one-by-one/send', ['source' => 'lost_sales:30', 'contact' => $w['beto']->publicId(),
        'text' => 'Hola, ¿te ayudo con tu pedido?', 'client_id' => (string) Str::uuid()])->assertCreated();
    expect(DB::table('chat_recoveries')->where('contact_id', $w['beto']->id)->count())->toBe(1);

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $w['beto']));
    expect($export['chat_recoveries'] ?? null)->toHaveCount(1);

    ($this->in)(fn () => app(MergeContacts::class)->handle($w['ana'], $w['beto'], 'manual'));
    expect(DB::table('chat_recoveries')->where('contact_id', $w['ana']->id)->count())->toBe(1);

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $w['ana']));
    expect(DB::table('chat_recoveries')->where('workspace_id', $this->ws->id)->count())->toBe(0);
});
