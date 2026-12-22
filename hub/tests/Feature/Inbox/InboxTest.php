<?php

use App\Domain\Connections\Actions\DisconnectConnection;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Minishlink\WebPush\VAPID;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/** El agente de IA de prueba: guarda las llamadas y sugiere un texto fijo. */
final class InboxAgentDouble implements ConversationAgent
{
    /** @var list<string> */
    public array $inbound = [];

    public function onInbound(Conversation $conversation, Message $inbound): void
    {
        $this->inbound[] = $inbound->id;
    }

    public function suggest(Conversation $conversation, ?Message $message = null): ?string
    {
        return 'Claro, ya te comparto el precio.';
    }
}

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    [$this->site] = $this->connectedSite($this->ws);
    $this->push = FakePushNotifier::install();
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->elementorThree = 'instock';
    Http::fake([
        'graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]),
        'tienda.co/wp-json/*' => function (HttpRequest $r) {
            $body = json_decode($r->body(), true);

            return Http::response(['ok' => true, 'data' => match ($body['command']) {
                'product.lookup' => ['products' => array_values(array_filter([
                    ['id' => '88', 'name' => 'Pintura Azul Galón', 'price' => '141000.00', 'sale_price' => '', 'stock_status' => 'instock', 'stock_qty' => 12, 'url' => 'https://tienda.co/p/azul'],
                    // Un producto con opciones (0.24.2): «Elementor Pro» con tres licencias, una agotada.
                    ['id' => '77', 'name' => 'Elementor Pro', 'price' => '21500.00', 'stock_status' => 'instock', 'url' => 'https://tienda.co/p/elementor', 'variations' => [
                        ['id' => '78', 'attributes' => ['Licencia' => '1 sitio'], 'price' => '21500.00', 'stock_status' => 'instock'],
                        ['id' => '79', 'attributes' => ['Licencia' => '3 sitios'], 'price' => '45000.00', 'stock_status' => $this->elementorThree],
                        ['id' => '80', 'attributes' => ['Licencia' => '1.000 sitios'], 'price' => '99000.00', 'stock_status' => 'outofstock'],
                    ]],
                    // Un servicio y una guía digital: la tienda dice que no se envían (0.75.0).
                    ['id' => '90', 'name' => 'Asesoría de color', 'price' => '80000.00', 'stock_status' => 'instock', 'url' => 'https://tienda.co/p/asesoria', 'needs_shipping' => false, 'variations' => []],
                    ['id' => '91', 'name' => 'Curso de pintura', 'price' => '60000.00', 'stock_status' => 'instock', 'url' => 'https://tienda.co/p/curso', 'needs_shipping' => true, 'variations' => [
                        ['id' => '92', 'attributes' => ['Formato' => 'En línea'], 'price' => '60000.00', 'stock_status' => 'instock', 'needs_shipping' => false],
                        ['id' => '93', 'attributes' => ['Formato' => 'Libro impreso'], 'price' => '90000.00', 'stock_status' => 'instock', 'needs_shipping' => true],
                    ]],
                ], fn (array $p) => in_array($p['id'], (array) ($body['args']['ids'] ?? ['88']), true)))],
                'order.create_payment_link' => ['order_id' => '991', 'url' => 'https://tienda.co/checkout/order-pay/991/?key=wc_order_x'],
                'coupon.create' => ['coupon_id' => 55, 'code' => $body['args']['code']],
                default => [],
            }]);
        },
    ]);
});

function inboxInbound($test, string $text, string $id = 'wamid.IN1')
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function inboxConversation($test): Conversation
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

it('un entrante abre el ciclo, cuenta no leídos, clasifica, asigna al disponible, avisa en tiempo real y por push', function () {
    Event::fake([InboxUpdated::class]);
    app(InboxPresence::class)->heartbeat($this->ws->id, $this->agent->id, true);

    inboxInbound($this, '¿Cuánto cuesta la pintura azul?')->assertOk();
    $c = inboxConversation($this);
    expect($c->unread_count)->toBe(1)->and($c->status)->toBe('open')->and($c->intent)->toBe('purchase')
        ->and($c->assignee_id)->toBe($this->agent->id)->and($c->opened_at)->not->toBeNull()->and($c->awaiting_since)->not->toBeNull()
        ->and(ConversationEvent::withoutWorkspaceScope()->where('conversation_id', $c->id)->pluck('kind')->all())->toBe(['opened', 'assigned']);
    expect($this->push->sent)->not->toBeEmpty()->and(end($this->push->sent)['user'])->toBe($this->agent->id)
        ->and(end($this->push->sent)['title'])->not->toContain('pintura');
    Event::assertDispatched(InboxUpdated::class, fn (InboxUpdated $e) => $e->reason === 'inbound' && $e->broadcastOn()[0]->name === 'private-workspace.'.$this->ws->publicId().'.inbox'
        && ! str_contains(json_encode($e->broadcastWith()), 'pintura'));

    inboxInbound($this, 'Hola?', 'wamid.IN2')->assertOk();
    expect(inboxConversation($this)->unread_count)->toBe(2);
});

it('el agente ve solo lo suyo; dueña y marketing ven todo; nadie ve lo de otro espacio de trabajo', function () {
    inboxInbound($this, 'Hola')->assertOk();
    $c = inboxConversation($this);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($this->agent)->getJson("{$this->api}/conversations")->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($this->agent)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertNotFound();
    $this->actingAs($this->agent)->postJson("{$this->api}/conversations/{$c->publicId()}/assign", ['user_id' => $this->agent->publicId()])->assertNotFound();

    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/assign", ['user_id' => $this->agent->publicId()])->assertOk()
        ->assertJsonPath('assignee.id', $this->agent->publicId());
    $this->actingAs($this->agent)->getJson("{$this->api}/conversations?view=mine")->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.contact.name', 'Ana')->assertJsonPath('counts.mine', 1);
    $detail = $this->actingAs($this->agent)->getJson("{$this->api}/conversations/{$c->publicId()}")->assertOk();
    expect($detail->json('messages.0.text'))->toBe('Hola')->and($detail->json('window_open'))->toBeTrue();
    // El agente no reasigna a otros.
    $this->actingAs($this->agent)->postJson("{$this->api}/conversations/{$c->publicId()}/assign", ['user_id' => $this->owner->publicId()])->assertForbidden();

    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson("{$this->api}/conversations")->assertForbidden();
    $otherOwner = $this->userWith2fa();
    $other = $this->workspaceFor($otherOwner, 'Otra');
    $this->actingAs($otherOwner)->getJson("/api/w/{$other->publicId()}/inbox/conversations/{$c->publicId()}")->assertNotFound();
    $this->actingAs($otherOwner)->getJson("/api/w/{$other->publicId()}/inbox/conversations?status=all")->assertOk()->assertJsonCount(0, 'data')
        ->assertJsonCount(0, 'accounts');
});

it('la lista dice el estado de cada cuenta que conversa, para avisar si hay que reconectarla', function () {
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk();
    // Solo WhatsApp, Messenger e Instagram: el correo no conversa en la bandeja.
    expect($list->json('accounts'))->toBe([['id' => $this->wa->publicId(), 'channel' => 'whatsapp', 'name' => 'WhatsApp', 'identity' => '+57 300 0000000', 'status' => 'active']]);

    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->wa->forceFill(['status' => 'disconnected'])->save());
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonPath('accounts.0.status', 'disconnected');
});

it('un canal que quitó una persona no se avisa como desconectado; uno que se cayó solo, sí (0.71.1)', function () {
    $this->actingAs($this->owner)->deleteJson("/api/w/{$this->ws->publicId()}/channels/{$this->wa->publicId()}")->assertOk();
    expect($this->wa->refresh()->status)->toBe('disconnected')->and($this->wa->removed_at)->not->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonCount(0, 'accounts');

    // Al volver a conectarlo se borra la marca: si después se cae solo, la bandeja avisa.
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->wa->forceFill(['status' => 'active'])->save());
    expect($this->wa->refresh()->removed_at)->toBeNull();
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->wa->forceFill(['status' => 'disconnected', 'last_error' => 'Meta soltó el número'])->save());
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonPath('accounts.0.status', 'disconnected');

    // Una conexión que se revoca sola (no la desconectó nadie del equipo) sí se avisa.
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $connection = OAuthConnection::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'meta_whatsapp', 'subject' => 'waba:waba-1', 'status' => 'active',
            'account_name' => 'Pinturas', 'credentials' => ['access_token' => 'EAA-token-1'], 'scopes' => ['whatsapp_business_messaging']]);
        $this->wa->forceFill(['status' => 'active', 'oauth_connection_id' => $connection->id])->save();
        app(DisconnectConnection::class)->handle($connection, revokeRemote: false);
    });
    expect($this->wa->refresh()->removed_at)->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonPath('accounts.0.status', 'disconnected');
});

it('al actualizar, los canales que ya había quitado una persona dejan de avisarse (0.71.1)', function () {
    $other = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger',
        'provider' => 'meta_messenger', 'display_name' => 'Messenger', 'status' => 'disconnected', 'external_id' => 'page-1', 'last_error' => 'Se desconectó la cuenta de Meta.']));
    app(CurrentWorkspace::class)->run($this->ws, fn () => $this->wa->forceFill(['status' => 'disconnected'])->save());
    // El número lo quitó alguien en Conexiones; la página se cayó sola (nadie desconectó nada a esa hora).
    DB::table('audit_logs')->insert(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'action' => 'channel.disconnected',
        'subject_type' => 'ChannelAccount', 'subject_id' => $this->wa->id, 'created_at' => now()]);
    DB::table('channel_accounts')->update(['removed_at' => null]);

    (require database_path('migrations/2027_08_09_711100_add_removed_at_to_channel_accounts.php'))->backfill();

    expect($this->wa->refresh()->removed_at)->not->toBeNull()->and($other->refresh()->removed_at)->toBeNull();
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertOk()->assertJsonCount(1, 'accounts')->assertJsonPath('accounts.0.id', $other->publicId());
});

it('responde dentro de la ventana de 24 h una sola vez por clic; afuera solo con plantilla aprobada', function () {
    inboxInbound($this, '¿Hacen envíos a Pereira?')->assertOk();
    $c = inboxConversation($this);
    $this->travel(3)->minutes();
    $clientId = (string) Str::uuid();
    $sent = $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'text', 'client_id' => $clientId, 'text' => 'Sí, llegamos en 2 días.'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'text', 'client_id' => $clientId, 'text' => 'Sí, llegamos en 2 días.'])->assertOk()
        ->assertJsonPath('message_id', $sent->json('message_id'));
    $c->refresh();
    $msg = Message::withoutWorkspaceScope()->where('direction', 'out')->firstOrFail();
    expect($msg->conversation_id)->toBe($c->id)->and($msg->source_type)->toBe('inbox')->and($msg->kind->value)->toBe('service')
        ->and($c->unread_count)->toBe(0)->and($c->first_response_seconds)->toBe(180)
        ->and(ConversationEvent::withoutWorkspaceScope()->where('kind', 'message')->value('actor'))->toBe($this->owner->id);
    expect(Message::withoutWorkspaceScope()->where('direction', 'out')->count())->toBe(1);

    $this->travel(25)->hours();
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => '¿Seguimos?'])
        ->assertUnprocessable()->assertJsonPath('reason', 'outside_24h_window');

    app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
    {
        public function render(string $templateId, RenderContext $context): RenderedMessage
        {
            return new RenderedMessage(waTemplateName: 'seguimiento', waLanguage: 'es', waComponents: [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => (string) ($context->vars['bandeja']['1'] ?? '')]]]]);
        }
    });
    $tpl = app(CurrentWorkspace::class)->run($this->ws, fn () => Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'Seguimiento', 'category' => 'utility', 'status' => 'ready', 'variables' => ['body' => ['1' => '{{ bandeja.1 }}']]]));
    $this->actingAs($this->owner)->getJson("{$this->api}/templates")->assertOk()->assertJsonPath('data.0.variables', ['1']);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'template', 'client_id' => (string) Str::uuid(), 'template_id' => $tpl->publicId(), 'variables' => ['1' => 'tu pedido']])
        ->assertCreated();
    $out = Message::withoutWorkspaceScope()->where('direction', 'out')->latest('created_at')->first();
    expect($out->kind->value)->toBe('utility')->and($out->payload['wa']['components'][0]['parameters'][0]['text'])->toBe('tu pedido');
});

it('lista las plantillas listas y las de la biblioteca enlazadas con una aprobada en Meta, sin las que el chat no puede llenar (0.59.0)', function () {
    [$ready, $linked, $withDefaults] = app(CurrentWorkspace::class)->run($this->ws, function () {
        $approved = WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => 'pedido_listo', 'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => []]);
        $pending = WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => 'promo', 'language' => 'es', 'category' => 'MARKETING', 'status' => 'PENDING', 'components' => []]);
        $make = fn (string $name, string $status, ?string $wa) => Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => $name, 'category' => 'utility', 'status' => $status, 'wa_template_id' => $wa]);

        $ready = $make('A lista', 'ready', null);
        $linked = $make('B de la biblioteca', 'draft', $approved->id);
        $make('C esperando a Meta', 'draft', $pending->id);
        $make('D sin enlazar', 'draft', null);
        $make('E archivada', 'archived', $approved->id);
        // Lee datos de una automatización sin valor por defecto: desde el chat no hay de dónde sacarlos.
        $make('F de la cita', 'ready', null)->forceFill(['variables' => ['body' => ['1' => "{{ contacto.nombre | default: 'hola' }}", '2' => '{{ cita.fecha }}']]])->save();
        $make('G con valores por defecto', 'ready', null)->forceFill(['variables' => ['body' => ['1' => '{{ tienda.nombre }}', '2' => "{{ pedido.numero | default: 'reciente' }}", '3' => '{{ bandeja.1 }}']]])->save();

        return [$ready, $linked, Template::query()->where('name', 'G con valores por defecto')->sole()];
    });

    $list = $this->actingAs($this->owner)->getJson("{$this->api}/templates")->assertOk();
    expect($list->json('data.*.id'))->toBe([$ready->publicId(), $linked->publicId(), $withDefaults->publicId()])
        ->and($list->json('data.2.variables'))->toBe(['1']);
});

it('vende desde el chat: producto con precio y stock en vivo, carrito restaurable, enlace de pago y cupón', function () {
    inboxInbound($this, 'Quiero la pintura azul')->assertOk();
    $c = inboxConversation($this);
    $send = fn (array $body) => $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", $body + ['client_id' => (string) Str::uuid()]);

    expect($send(['type' => 'product', 'product_id' => '88'])->assertCreated()->json('text'))->toContain('Pintura Azul Galón')->toContain('$141.000')->toContain('Disponible');
    expect($send(['type' => 'cart_link', 'items' => [['product_id' => '88', 'qty' => 2]]])->assertCreated()->json('text'))->toContain('https://tienda.co/?igr_cart=');
    // Un servicio se cobra con el enlace directo; la pintura se envía: va por el carrito (0.75.0).
    expect($send(['type' => 'payment_link', 'items' => [['product_id' => '90', 'qty' => 1]]])->assertCreated()->json('text'))->toContain('order-pay/991');
    $coupon = $send(['type' => 'coupon', 'kind' => 'percent', 'amount' => 10])->assertCreated()->json('text');
    expect($coupon)->toMatch('/CHAT-[A-Z0-9]+/')
        ->and(DB::table('coupons_issued')->where('source_type', 'inbox')->where('contact_id', $this->contact->id)->exists())->toBeTrue();
    $send(['type' => 'coupon', 'kind' => 'percent', 'amount' => 90])->assertUnprocessable();
    $send(['type' => 'product', 'product_id' => 'abc'])->assertUnprocessable();
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->body(), '"product.lookup"'));
});

it('el enlace de pago directo es solo para lo que no se envía; si no se sabe, se trata como físico (0.75.0)', function () {
    inboxInbound($this, 'Quiero la pintura azul')->assertOk();
    $c = inboxConversation($this);
    $pay = fn (array $items) => $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'payment_link', 'items' => $items, 'client_id' => (string) Str::uuid()]);
    $direct = fn (string $items) => $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}/direct-payment?items={$items}")->assertOk()->json('direct');

    // Un plugin de antes no dice si la pintura (88) se envía: físico. Con un servicio al lado, tampoco.
    expect($pay([['product_id' => '88', 'qty' => 1]])->assertUnprocessable()->json('message'))->toContain('Enviar carrito listo')->toContain('elige el envío');
    $pay([['product_id' => '90', 'qty' => 1], ['product_id' => '88', 'qty' => 1]])->assertUnprocessable();
    // La opción elegida manda: el curso en línea no se envía, el libro sí.
    $pay([['product_id' => '91', 'variation_id' => '93', 'qty' => 1]])->assertUnprocessable();
    $pay([['product_id' => '91', 'variation_id' => '92', 'qty' => 1]])->assertCreated();
    expect($direct('88'))->toBeFalse()->and($direct('90'))->toBeTrue()->and($direct('90,88'))->toBeFalse()->and($direct('91'))->toBeFalse()
        ->and($direct('90,91:92'))->toBeTrue()->and($direct('999'))->toBeFalse();
    $this->getJson("{$this->api}/conversations/{$c->publicId()}/direct-payment?items=abc")->assertUnprocessable();
    expect(collect(Http::recorded())->filter(fn ($r) => str_contains($r[0]->body(), 'create_payment_link')))->toHaveCount(1);
});

it('un producto con opciones va al carrito con su opción: la única disponible o la que se elige (0.24.2)', function () {
    DB::table('products')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '77',
        'type' => 'variable', 'name' => 'Elementor Pro', 'price' => 21500, 'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    inboxInbound($this, 'dame el elementor porfa')->assertOk();
    $c = inboxConversation($this);
    $send = fn (array $body) => $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", $body + ['client_id' => (string) Str::uuid()]);
    $items = function (string $text): array {
        parse_str((string) parse_url(trim((string) strrchr($text, "\n")), PHP_URL_QUERY), $q);

        return json_decode(base64_decode(strtr(explode('.', (string) $q['igr_cart'])[0], '-_', '+/')), true)['items'];
    };

    // La bandeja sabe que tiene opciones y las trae en vivo de la tienda.
    $this->actingAs($this->owner)->getJson("{$this->api}/products?q=elementor")->assertOk()->assertJsonPath('data.0.variable', true);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$c->publicId()}/products/77/options")->assertOk()
        ->assertJsonPath('data.0.label', 'Licencia: 1 sitio')->assertJsonPath('data.2.in_stock', false)->assertJsonCount(3, 'data');

    // Sin la opción y con varias disponibles: se pide elegirla (antes el enlace llevaba al inicio de la tienda).
    $send(['type' => 'cart_link', 'items' => [['product_id' => '77', 'qty' => 1]]])->assertUnprocessable()
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Elementor Pro') && str_contains($m, 'Licencia: 1 sitio'));

    // Con la opción elegida, el enlace la lleva; un producto sin opciones sigue igual.
    $text = $send(['type' => 'cart_link', 'items' => [['product_id' => '77', 'variation_id' => '79', 'qty' => 1], ['product_id' => '88', 'qty' => 2]]])->assertCreated()->json('text');
    expect($items($text))->toBe([['product_id' => '77', 'variation_id' => '79', 'qty' => 1], ['product_id' => '88', 'variation_id' => null, 'qty' => 2]]);

    // Con una sola opción disponible, va esa sin preguntar.
    $this->elementorThree = 'outofstock';
    $text = $send(['type' => 'cart_link', 'items' => [['product_id' => '77', 'qty' => 1]]])->assertCreated()->json('text');
    expect($items($text))->toBe([['product_id' => '77', 'variation_id' => '78', 'qty' => 1]]);
});

it('notas internas cifradas, etiquetas, estados con resolución y respuestas rápidas solo para quien administra', function () {
    inboxInbound($this, 'Hola')->assertOk();
    $c = inboxConversation($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/notes", ['body' => 'Cliente mayorista, ofrecer precio especial'])->assertCreated();
    expect((string) DB::table('conversation_notes')->value('body'))->not->toContain('mayorista')
        ->and(app(CurrentWorkspace::class)->run($this->ws, fn () => ConversationNote::query()->first()->body))->toBe('Cliente mayorista, ofrecer precio especial');

    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$c->publicId()}", ['labels' => ['mayorista', ' vip ', 'vip']])->assertOk()->assertJsonPath('labels', ['mayorista', 'vip']);
    $this->travel(10)->minutes();
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$c->publicId()}", ['status' => 'closed'])->assertOk()->assertJsonPath('status', 'closed');
    $closed = ConversationEvent::withoutWorkspaceScope()->where('kind', 'status')->first();
    expect($closed->data['resolution_seconds'])->toBe(600);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations?label=mayorista&status=closed")->assertJsonCount(1, 'data');

    $this->actingAs($this->agent)->postJson("{$this->api}/quick-replies", ['shortcut' => 'envio', 'title' => 'Envíos', 'body' => 'Enviamos a todo el país.'])->assertForbidden();
    $r = $this->actingAs($this->owner)->postJson("{$this->api}/quick-replies", ['shortcut' => 'envio', 'title' => 'Envíos', 'body' => 'Enviamos a todo el país.'])->assertCreated();
    $this->actingAs($this->owner)->postJson("{$this->api}/quick-replies", ['shortcut' => 'envio', 'title' => 'Otra', 'body' => 'x'])->assertUnprocessable();
    $this->actingAs($this->agent)->getJson("{$this->api}/quick-replies")->assertOk()->assertJsonPath('data.0.shortcut', 'envio');
    $this->actingAs($this->owner)->putJson("{$this->api}/quick-replies/{$r->json('id')}", ['shortcut' => 'envios', 'title' => 'Envíos', 'body' => 'Todo el país.'])->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/quick-replies/{$r->json('id')}")->assertOk();
});

it('con la IA encendida el entrante va al agente; la sugerencia y el traspaso a un humano', function () {
    $double = new InboxAgentDouble;
    app()->instance(ConversationAgent::class, $double);
    DB::table('ai_agent_settings')->insert(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'created_at' => now(), 'updated_at' => now()]);

    inboxInbound($this, '¿Tienen la pintura azul?')->assertOk();
    $c = inboxConversation($this);
    expect($c->ai_mode)->toBe('auto')->and($double->inbound)->toHaveCount(1);
    // Una baja nunca va al agente.
    inboxInbound($this, 'BAJA', 'wamid.IN2')->assertOk();
    expect($double->inbound)->toHaveCount(1);

    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/suggest")->assertOk()->assertJsonPath('suggestion', 'Claro, ya te comparto el precio.');
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/handoff", ['reason' => 'pide_humano'])->assertOk()
        ->assertJsonPath('ai_mode', 'off')->assertJsonPath('handoff_reason', 'pide_humano');
    inboxInbound($this, 'Hola de nuevo', 'wamid.IN3')->assertOk();
    expect($double->inbound)->toHaveCount(1);
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$c->publicId()}", ['ai_mode' => 'assist'])->assertOk()->assertJsonPath('ai_mode', 'assist');
});

it('métricas: primera respuesta, resolución, mensajes por agente y ventas atribuidas a la bandeja', function () {
    inboxInbound($this, 'Hola')->assertOk();
    $c = inboxConversation($this);
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/assign", ['user_id' => $this->agent->publicId()])->assertOk();
    $this->travel(2)->minutes();
    $id = $this->actingAs($this->agent)->postJson("{$this->api}/conversations/{$c->publicId()}/messages", ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => 'Hola, ¿en qué te ayudo?'])->assertCreated()->json('message_id');
    $this->travel(4)->minutes();
    $this->actingAs($this->agent)->patchJson("{$this->api}/conversations/{$c->publicId()}", ['status' => 'closed'])->assertOk();
    DB::table('orders')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => '5001', 'number' => '5001',
        'contact_id' => $this->contact->id, 'status' => 'processing', 'is_paid' => true, 'paid_at' => now(), 'currency' => 'COP', 'subtotal' => '250000.00', 'total' => '250000.00', 'total_ws' => '250000.00',
        'attributed_message_id' => substr((string) $id, 4), 'created_at' => now(), 'updated_at' => now()]);

    // Las ventas se cuentan como en el Inicio (0.26.1, E10): pedidos pagados en la ventana, por la fecha del pago.
    $this->actingAs($this->owner)->getJson("{$this->api}/metrics")->assertOk()->assertJsonPath('opened', 1);
    $m = $this->actingAs($this->owner)->getJson("{$this->api}/metrics?days=7")->assertOk();
    $agent = collect($m->json('agents'))->firstWhere('id', $this->agent->publicId());
    expect($m->json('opened'))->toBe(1)->and($m->json('first_response.avg'))->toBe(120)->and($m->json('resolution.median'))->toBe(360)
        ->and($m->json('sales.orders'))->toBe(1)->and($m->json('sales.revenue'))->toBe('250000.00')
        ->and($agent['messages'])->toBe(1)->and($agent['resolved'])->toBe(1)->and($agent['orders'])->toBe(1)->and($agent['first_response']['avg'])->toBe(120);
});

it('ajustes: reglas de asignación por intención y suscripción push del navegador', function () {
    $this->actingAs($this->agent)->putJson("{$this->api}/settings", ['auto_assign' => true, 'rules' => []])->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['auto_assign' => true, 'rules' => [['intent' => 'complaint', 'user' => $this->agent->publicId()]]])->assertOk()
        ->assertJsonPath('rules.0.when.intent', 'complaint')->assertJsonPath('rules.0.to.user', $this->agent->publicId());
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['auto_assign' => true, 'rules' => [['intent' => 'complaint', 'user' => 'usr_01JD3QG7Y2V8K6N4M5P9R0S1T2']]])->assertUnprocessable();

    inboxInbound($this, 'Pésimo servicio, mi pedido nunca llegó')->assertOk();
    expect(inboxConversation($this)->assignee_id)->toBe($this->agent->id);

    // Llaves de un navegador: P-256 sin comprimir (la de VAPID sirve) y 16 bytes de auth, en base64url.
    $keys = ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')];
    $endpoint = 'https://fcm.googleapis.com/fcm/send/abc';
    $this->actingAs($this->agent)->postJson("{$this->api}/push/subscriptions", ['endpoint' => $endpoint, 'keys' => $keys])->assertCreated();
    expect((string) DB::table('push_subscriptions')->value('endpoint'))->not->toContain('fcm.googleapis.com');

    // Solo los servicios de push de los navegadores (SSRF, revisión 2026-12) y llaves de verdad.
    foreach (['https://push.example.com/abc', 'https://169.254.169.254/latest/meta-data', 'https://fcm.googleapis.com:8443/fcm/send/abc', 'https://localhost/push'] as $bad) {
        $this->actingAs($this->agent)->postJson("{$this->api}/push/subscriptions", ['endpoint' => $bad, 'keys' => $keys])->assertUnprocessable()->assertJsonValidationErrors('endpoint');
    }
    $this->actingAs($this->agent)->postJson("{$this->api}/push/subscriptions", ['endpoint' => $endpoint.'2', 'keys' => ['p256dh' => 'BKey', 'auth' => 'auth1']])
        ->assertUnprocessable()->assertJsonValidationErrors('keys');
    $this->actingAs($this->agent)->postJson("{$this->api}/push/subscriptions", ['endpoint' => $endpoint.'3', 'keys' => ['p256dh' => $keys['p256dh'], 'auth' => $keys['p256dh']]])
        ->assertUnprocessable()->assertJsonValidationErrors('keys');
    expect(DB::table('push_subscriptions')->count())->toBe(1);

    $this->actingAs($this->agent)->deleteJson("{$this->api}/push/subscriptions", ['endpoint' => $endpoint])->assertOk();
    expect(DB::table('push_subscriptions')->count())->toBe(0);
});
