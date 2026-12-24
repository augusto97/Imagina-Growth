<?php

use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

require_once __DIR__.'/ApiHelpers.php';

// Los chats y los enlaces de pago desde otro sistema (0.80.0, docs/api-publica.md §7): las mismas reglas de la bandeja.
beforeEach(function () {
    apiEntitlements();
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->sent = [];
    $this->mp = 0;
    Http::fake(function (HttpRequest $r) {
        if (str_starts_with($r->url(), 'https://graph.test/')) {
            $this->sent[] = $r->data();

            return Http::response(['messages' => [['id' => 'wamid.OUT'.count($this->sent)]]]);
        }
        if (str_starts_with($r->url(), 'https://api.mercadopago.com/checkout/preferences')) {
            $this->mp++;

            return Http::response(['id' => 'pref-'.$this->mp, 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=pref-'.$this->mp], 201);
        }

        return null; // ClickHouse, de verdad
    });
    $this->write = function (string $text, string $id = 'wamid.W1'): void {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
    };
    $this->chat = fn (): Conversation => ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->firstOrFail());
});

it('lee los chats y sus mensajes; sin contacts:pii los correos y teléfonos del texto van tapados', function () {
    ($this->write)('Hola, mi correo es luz@ejemplo.com y mi número 300 555 1234');
    [$read] = apiToken($this->ws, ['conversations:read']);
    [$full] = apiToken($this->ws, ['conversations:read', 'contacts:pii']);
    $id = ($this->chat)()->publicId();

    $list = $this->getJson('/api/v1/conversations?status=open&channel=whatsapp&contact_id='.$this->contact->publicId(), apiHeaders($read))->assertOk()->assertJsonCount(1, 'data');
    expect($list->json('data.0'))->toMatchArray(['id' => $id, 'contact_id' => $this->contact->publicId(), 'channel' => 'whatsapp', 'status' => 'open', 'can_reply' => true, 'unread_count' => 1])
        ->and($list->json('data.0.window_expires_at'))->toStartWith('2026-12-16T15:00:00');
    $this->getJson('/api/v1/conversations?channel=instagram', apiHeaders($read))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/conversations?updated_since=2026-12-15T16:00:00Z', apiHeaders($read))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/conversations/{$id}", apiHeaders($read))->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.outcome', null)->assertJsonPath('data.closed_at', null);
    // Cómo terminó (0.88.0), con el nombre que le tiene el negocio.
    ($this->in)(function () {
        app(UpdateConversation::class)->status(($this->chat)(), 'closed', $this->owner->id, outcome: 'expensive');
        app(UpdateConversation::class)->status(($this->chat)(), 'open', $this->owner->id);
    });
    $this->getJson("/api/v1/conversations/{$id}", apiHeaders($read))->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.outcome', 'expensive')->assertJsonPath('data.outcome_name', 'Muy caro');

    $text = $this->getJson("/api/v1/conversations/{$id}/messages", apiHeaders($read))->assertOk()->assertJsonPath('data.0.from', 'contact')->json('data.0.text');
    expect($text)->toStartWith('Hola, mi correo es')->not->toContain('luz@ejemplo.com')->not->toContain('555 1234');
    $this->getJson("/api/v1/conversations/{$id}/messages", apiHeaders($full))->assertOk()->assertJsonPath('data.0.text', 'Hola, mi correo es luz@ejemplo.com y mi número 300 555 1234');

    // De a páginas, del más nuevo al más viejo.
    $this->travel(1)->minutes();
    ($this->write)('¿Siguen ahí?', 'wamid.W2');
    $page = $this->getJson("/api/v1/conversations/{$id}/messages?limit=1", apiHeaders($read))->assertOk()->assertJsonPath('data.0.text', '¿Siguen ahí?');
    $this->getJson("/api/v1/conversations/{$id}/messages?limit=1&cursor=".$page->json('next_cursor'), apiHeaders($read))->assertOk()->assertJsonPath('data.0.text', $text)->assertJsonPath('next_cursor', null);
});

it('responde dentro de las 24 horas una sola vez, pausa la IA y se ve en la bandeja como otro sistema', function () {
    ($this->write)('¿Tienen pintura azul?');
    ($this->in)(fn () => ($this->chat)()->forceFill(['ai_mode' => 'auto'])->save());
    [$token, $client] = apiToken($this->ws, ['conversations:read', 'conversations:write']);
    $url = '/api/v1/conversations/'.($this->chat)()->publicId().'/messages';

    $res = $this->postJson($url, ['text' => 'Sí, tenemos azul.'], apiHeaders($token, ['Idempotency-Key' => 'crm-1']))->assertCreated()
        ->assertJsonPath('data.direction', 'out')->assertJsonPath('data.from', 'api')->assertJsonPath('data.text', 'Sí, tenemos azul.');
    $this->postJson($url, ['text' => 'Sí, tenemos azul.'], apiHeaders($token, ['Idempotency-Key' => 'crm-1']))->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    Cache::flush(); // aunque la respuesta guardada ya no esté, la misma clave no manda dos veces
    $this->postJson($url, ['text' => 'Sí, tenemos azul.'], apiHeaders($token, ['Idempotency-Key' => 'crm-1']))->assertOk()->assertJsonPath('data.id', $res->json('data.id'));

    expect(array_map(fn ($b) => $b['text']['body'] ?? null, $this->sent))->toBe(['Sí, tenemos azul.']);
    $chat = ($this->chat)();
    expect($chat->ai_mode)->toBe('off')->and($chat->ai_hold)->toBe('team')->and($chat->first_response_seconds)->toBeNull() // no cuenta como respuesta de una persona
        ->and(ConversationEvent::withoutWorkspaceScope()->where('kind', 'message')->pluck('actor')->all())->toBe(['api']);
    $messages = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}")->assertOk()->json('messages'));
    expect($messages->firstWhere('direction', 'out')['author'])->toBe(['kind' => 'user', 'name' => 'Otro sistema (API)']);

    ($this->in)(fn () => ($this->chat)()->forceFill(['ai_mode' => 'auto', 'ai_hold' => null])->save());
    $this->postJson($url, ['text' => 'Tu pedido va en camino.', 'keep_ai' => true], apiHeaders($token))->assertCreated();
    expect(($this->chat)()->ai_mode)->toBe('auto');
    $this->postJson($url, [], apiHeaders($token))->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
});

it('no se salta las reglas: ventana cerrada, bajas y número en pausa dicen por qué', function () {
    ($this->write)('Hola');
    [$token] = apiToken($this->ws, ['conversations:read', 'conversations:write']);
    $url = '/api/v1/conversations/'.($this->chat)()->publicId();

    ($this->in)(fn () => $this->wa->forceFill(['status' => 'paused'])->save());
    $this->getJson($url, apiHeaders($token))->assertJsonPath('data.can_reply', false);
    $this->postJson("{$url}/messages", ['text' => 'Hola'], apiHeaders($token))->assertUnprocessable()->assertJsonPath('error.code', 'channel_unavailable');
    ($this->in)(fn () => $this->wa->forceFill(['status' => 'active'])->save());

    $this->travel(25)->hours();
    $this->getJson($url, apiHeaders($token))->assertJsonPath('data.can_reply', false);
    $this->postJson("{$url}/messages", ['text' => '¿Seguimos?'], apiHeaders($token))->assertUnprocessable()->assertJsonPath('error.code', 'window_closed')
        ->assertJsonPath('error.message', 'Pasaron más de 24 horas desde el último mensaje del cliente: solo puedes enviar una plantilla aprobada.');

    // Una plantilla de utilidad sí sale fuera de las 24 horas; una de marketing de noche espera al horario legal.
    app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
    {
        public function render(string $templateId, RenderContext $context): RenderedMessage
        {
            return new RenderedMessage(waTemplateName: 'aviso', waLanguage: 'es', waComponents: [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => (string) ($context->vars['bandeja']['pedido'] ?? '')]]]]);
        }
    });
    [$utility, $marketing] = ($this->in)(fn () => array_map(function (string $category) {
        $wa = WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => $category, 'language' => 'es', 'category' => strtoupper($category), 'status' => 'APPROVED', 'components' => []]);

        return Template::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => $category, 'category' => $category, 'status' => 'ready',
            'wa_template_id' => $wa->id, 'variables' => ['body' => ['1' => '{{ bandeja.pedido }}']]]);
    }, ['utility', 'marketing']));
    $this->getJson("{$url}/templates", apiHeaders($token))->assertOk()->assertJsonPath('data.1.id', $utility->publicId())->assertJsonPath('data.1.variables', ['pedido']);
    $this->postJson("{$url}/messages", ['template_id' => $utility->publicId(), 'variables' => ['pedido' => '#1234']], apiHeaders($token))->assertCreated();
    $this->postJson("{$url}/messages", ['template_id' => 'tpl_01J00000000000000000000000'], apiHeaders($token))->assertUnprocessable()->assertJsonPath('error.message', 'Elige una plantilla de WhatsApp.');
    $this->travelTo(CarbonImmutable::parse('2026-12-16 22:30:00', 'America/Bogota'));
    $late = $this->postJson("{$url}/messages", ['template_id' => $marketing->publicId()], apiHeaders($token))->assertStatus(409)->assertJsonPath('error.code', 'outside_hours');
    expect((int) $late->headers->get('Retry-After'))->toBeGreaterThan(3600);
    // De día, pero está conversando con el negocio: el motivo no es la hora.
    $this->travelTo(CarbonImmutable::parse('2026-12-17 09:00:00', 'America/Bogota'));
    DB::table('conversations')->where('id', ($this->chat)()->id)->update(['last_inbound_at' => now()->subHour()->utc()]);
    DB::table('workspaces')->where('id', $this->ws->id)->update(['settings' => json_encode(['frequency' => ['pause_active_chat' => true]])]);
    $this->postJson("{$url}/messages", ['template_id' => $marketing->publicId()], apiHeaders($token))->assertStatus(409)->assertJsonPath('error.code', 'try_later')->assertHeader('Retry-After');
    // Pidió no recibir más mensajes: no le sale marketing ni en el horario legal.
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00:00', 'America/Bogota'));
    DB::table('suppressions')->insert(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'value_bidx' => $this->contact->phone_bidx, 'reason' => 'unsubscribe', 'created_at' => now()]);
    $this->postJson("{$url}/messages", ['template_id' => $marketing->publicId()], apiHeaders($token))->assertUnprocessable()->assertJsonPath('error.code', 'opted_out');
    expect($this->sent)->toHaveCount(1)->and($this->sent[0]['template']['components'][0]['parameters'][0]['text'])->toBe('#1234');
});

it('cada permiso del token se comprueba, y ni los chats personales ni los de otro negocio existen', function () {
    ($this->write)('Hola');
    $id = ($this->chat)()->publicId();
    [$other] = apiToken($this->ws, ['contacts:read', 'leads:write']);
    [$read] = apiToken($this->ws, ['conversations:read', 'payments:read', 'appointments:read']);
    foreach (['conversations', "conversations/{$id}", "conversations/{$id}/messages", "conversations/{$id}/templates", 'payment-links', 'appointments', 'booking-services'] as $path) {
        $this->getJson("/api/v1/{$path}", apiHeaders($other))->assertForbidden();
    }
    foreach (["conversations/{$id}/messages", 'payment-links', 'appointments', 'appointments/ap_X/cancel', 'appointments/ap_X/reschedule'] as $path) {
        $this->postJson("/api/v1/{$path}", ['text' => 'Hola'], apiHeaders($read))->assertForbidden();
    }

    $foreign = $this->workspaceFor($this->userWith2fa());
    [$stranger] = apiToken($foreign, ['conversations:read', 'conversations:write', 'payments:read', 'payments:write']);
    $this->getJson('/api/v1/conversations', apiHeaders($stranger))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/conversations/{$id}/messages", apiHeaders($stranger))->assertNotFound();
    $this->postJson("/api/v1/conversations/{$id}/messages", ['text' => 'Hola'], apiHeaders($stranger))->assertNotFound();
    $this->postJson('/api/v1/payment-links', ['conversation_id' => $id, 'concept' => 'X', 'amount' => 1000], apiHeaders($stranger))->assertUnprocessable()->assertJsonPath('error.fields.conversation_id.0', 'No existe esa conversación.');

    ($this->in)(fn () => $this->contact->forceFill(['relationship' => 'personal'])->save());
    [$write] = apiToken($this->ws, ['conversations:read', 'conversations:write', 'payments:write']);
    $this->getJson('/api/v1/conversations', apiHeaders($write))->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/conversations/{$id}/messages", apiHeaders($write))->assertNotFound();
    $this->postJson("/api/v1/conversations/{$id}/messages", ['text' => 'Hola'], apiHeaders($write))->assertNotFound();
    expect($this->sent)->toBe([]);
});

it('crea un enlace de pago y lo manda por el chat; si no puede salir, el enlace queda y dice por qué', function () {
    ($this->write)('¿Cómo pago?');
    $id = ($this->chat)()->publicId();
    [$token] = apiToken($this->ws, ['payments:read', 'payments:write', 'conversations:write']);
    [$alone] = apiToken($this->ws, ['payments:write']);
    $body = ['conversation_id' => $id, 'concept' => 'Diseño del logo', 'amount' => 150000, 'kind' => 'deposit', 'send' => true];
    $this->postJson('/api/v1/payment-links', $body, apiHeaders($token))->assertUnprocessable()->assertJsonPath('error.code', 'no_payment_account');

    ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => PaymentAccount::MERCADO_PAGO, 'name' => 'TIENDA', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'APP_USR-secreto'], 'external_id' => '1']));
    $this->postJson('/api/v1/payment-links', $body, apiHeaders($alone))->assertForbidden();
    $res = $this->postJson('/api/v1/payment-links', $body, apiHeaders($token, ['Idempotency-Key' => 'cobro-1']))->assertCreated()
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.amount', '150000.00')->assertJsonPath('data.currency', 'COP')->assertJsonPath('data.kind', 'deposit')
        ->assertJsonPath('data.contact_id', $this->contact->publicId())->assertJsonPath('data.url', 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id=pref-1');
    $this->postJson('/api/v1/payment-links', $body, apiHeaders($token, ['Idempotency-Key' => 'cobro-1']))->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
    expect($this->mp)->toBe(1)->and($this->sent)->toHaveCount(1)->and($res->getContent())->not->toContain('APP_USR');
    $link = PaymentLink::withoutWorkspaceScope()->sole();
    expect($link->created_via)->toBe('api')->and($link->message_id)->toBe(Message::withoutWorkspaceScope()->where('direction', 'out')->sole()->id)
        ->and(AuditLog::query()->where('action', 'payments.link_created')->sole()->changes['via'])->toBe('api');

    $this->travel(25)->hours();
    $this->postJson('/api/v1/payment-links', ['kind' => 'payment'] + $body, apiHeaders($token))->assertCreated()->assertJsonPath('not_sent.code', 'window_closed')->assertJsonPath('data.status', 'pending');
    $this->postJson('/api/v1/payment-links', ['contact_id' => $this->contact->publicId(), 'concept' => 'Saldo', 'amount' => 90000], apiHeaders($token))->assertCreated()
        ->assertJsonPath('data.conversation_id', null)->assertJsonMissingPath('not_sent');
    $this->postJson('/api/v1/payment-links', ['contact_id' => $this->contact->publicId(), 'concept' => 'Saldo', 'amount' => 0], apiHeaders($token))->assertUnprocessable();
    $this->getJson('/api/v1/payment-links?status=pending', apiHeaders($token))->assertOk()->assertJsonCount(3, 'data');
    $this->getJson('/api/v1/payment-links/'.$link->publicId(), apiHeaders($token))->assertOk()->assertJsonPath('data.concept', 'Diseño del logo');
    expect($this->sent)->toHaveCount(1);
});
