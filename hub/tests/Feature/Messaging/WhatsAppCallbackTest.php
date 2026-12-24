<?php

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Calls\Actions\TrackOutboundCall;
use App\Domain\Messaging\Calls\Jobs\RejectUnansweredCall;
use App\Domain\Messaging\Calls\Jobs\RingEveryone;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Models\CallPermission;
use App\Domain\Messaging\Calls\Models\CallPermissionRequest;
use App\Domain\Messaging\Calls\Queries\CallStats;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Calls\Support\CallCost;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Calls\Support\CallOffer;
use App\Domain\Messaging\Calls\Support\CallPermissions;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Calls\Support\OutboundCalls;
use App\Domain\Messaging\Channels\Data\CallEvent;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use App\Domain\Templates\Rendering\WhatsAppComponents;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Money\ExchangeRates;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Llamadas de WhatsApp, segunda parte (0.36.0, docs/diseno/llamadas-whatsapp.md §3.2): devolver la llamada y llamar con
 * permiso, «¿Te podemos llamar?», el costo estimado y `SendPolicy` para las llamadas. Solo personas: la IA nunca llama ni
 * pide el permiso. Sin grabación ni transcripción. Los payloads siguen la referencia de Meta:
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/business-initiated-calls
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/calling/user-call-permissions
 */

uses(MessagingFixtures::class);

const CB_OFFER = "v=0\r\no=- 99 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=setup:actpass\r\n";

const CB_ANSWER = "v=0\r\no=- 5 2 IN IP4 157.240.0.1\r\ns=-\r\nt=0 0\r\nm=audio 3480 UDP/TLS/RTP/SAVPF 111\r\na=setup:passive\r\n";

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes, horario legal abierto
    config(['igr-messaging.meta.calls.enabled' => true]);
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    ($this->in)(function () {
        $this->wa->forceFill(['messaging_limit_tier' => 'TIER_2K'])->save();
        CallingAccount::remember($this->wa, ['enabled' => true]);
    });
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->metaError = null;
    $this->callSeq = 0;
    $this->beforeConnect = null;
    Http::fake(['graph.test/*' => function (Request $request) {
        if ($this->metaError !== null) {
            return Http::response(['error' => ['message' => $this->metaError, 'code' => 138006]], 400);
        }
        $data = (array) $request->data();
        if (str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/calls') && ($data['action'] ?? null) === 'connect') {
            $id = 'wacid.OUT'.(++$this->callSeq);
            if ($this->beforeConnect !== null) {
                ($this->beforeConnect)($id);
            }

            return Http::response(['messaging_product' => 'whatsapp', 'calls' => [['id' => $id]]]);
        }

        return Http::response(['success' => true, 'messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }]);
    Bus::fake([RingEveryone::class, RejectUnansweredCall::class, SendAutoReply::class]);
    Event::fake([CallSignal::class]);
    // Un chat con la ventana de 24 h abierta (la persona escribió hace un rato).
    $this->conversation = ($this->in)(fn () => Conversation::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
        'status' => 'open', 'last_message_at' => now(), 'window_expires_at' => now()->addHours(20),
    ]));
    $this->chat = "{$this->api}/inbox/conversations/{$this->conversation->publicId()}";
});

/** Un cambio del webhook de Meta del número 1111 (`calls` o `messages`), firmado. */
function cbHook($test, string $field, array $value)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [[
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'],
            'contacts' => [['profile' => ['name' => 'Ana'], 'wa_id' => '573001234567']]] + $value,
        'field' => $field,
    ]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body);
}

/** `connect` de una llamada del negocio con la respuesta SDP de Meta. */
function cbConnect(string $id): array
{
    return ['calls' => [['id' => $id, 'to' => '573001234567', 'from' => '573000000000', 'event' => 'connect', 'direction' => 'BUSINESS_INITIATED',
        'timestamp' => (string) now()->getTimestamp(), 'session' => ['sdp_type' => 'answer', 'sdp' => CB_ANSWER]]]];
}

function cbStatus(string $id, string $status): array
{
    return ['statuses' => [['id' => $id, 'type' => 'call', 'status' => $status, 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567']]];
}

function cbTerminate(string $id, string $status = 'COMPLETED', ?int $duration = null, ?array $pricing = null): array
{
    return ['calls' => [array_filter(['id' => $id, 'to' => '573001234567', 'from' => '573000000000', 'event' => 'terminate', 'direction' => 'BUSINESS_INITIATED',
        'timestamp' => (string) now()->getTimestamp(), 'status' => $status, 'duration' => $duration, 'pricing' => $pricing], fn ($v) => $v !== null)]];
}

/** La respuesta de la persona al permiso (`interactive.call_permission_reply`). */
function cbReply(string $response, bool $permanent = false, ?int $expires = null, string $source = 'user_action', string $context = 'wamid.REQ', string $id = 'wamid.REPLY1'): array
{
    return ['messages' => [['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'interactive',
        'context' => ['from' => '573000000000', 'id' => $context],
        'interactive' => ['type' => 'call_permission_reply', 'call_permission_reply' => array_filter([
            'response' => $response, 'is_permanent' => $permanent, 'expiration_timestamp' => $expires, 'response_source' => $source,
        ], fn ($v) => $v !== null)]]]];
}

/** Lo que se mandó a Meta a un borde del número 1111. @return list<array<string, mixed>> */
function cbSent(string $edge): array
{
    return array_values(array_map(fn (array $pair) => (array) $pair[0]->data(), array_filter(Http::recorded()->all(),
        fn (array $pair) => $pair[0]->method() === 'POST' && str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_PATH), '/1111/'.$edge))));
}

function cbGrant($test, string $kind = CallPermission::TEMPORARY, string $source = 'request'): CallPermission
{
    return ($test->in)(fn () => CallPermissions::grant($test->wa, $test->contact->id, $kind, $source));
}

function cbOutbound($test, string $status, int $seconds = 0, ?CarbonImmutable $at = null): Call
{
    $at ??= CarbonImmutable::now();

    return ($test->in)(fn () => Call::query()->create([
        'workspace_id' => $test->ws->id, 'channel_account_id' => $test->wa->id, 'conversation_id' => $test->conversation->id,
        'contact_id' => $test->contact->id, 'provider_call_id' => 'wacid.'.Str::random(8), 'direction' => 'out', 'status' => $status,
        'placed_by' => $test->owner->id, 'purpose' => 'sales', 'country' => 'CO', 'started_at' => $at,
        'answered_at' => in_array($status, ['answered', 'completed'], true) ? $at : null,
        'answered_by' => in_array($status, ['answered', 'completed'], true) ? $test->owner->id : null,
        'ended_at' => $status === 'answered' ? null : $at->addSeconds($seconds), 'duration_seconds' => $status === 'completed' ? $seconds : null,
        'end_reason' => $status === 'missed' ? 'unanswered' : null,
    ]));
}

function cbPolicy($test, string $purpose): PolicyDecision
{
    return ($test->in)(fn () => app(OutboundCalls::class)->policy($test->ws->fresh(), $test->contact, $test->wa, $purpose));
}

it('arma connect con la oferta del navegador y sin grabar ni transcribir', function () {
    $body = MetaCalling::connectPayload('+57 300 123 4567', "v=0\no=- 1 2 IN IP4 127.0.0.1\n", 'cnv_1');

    expect($body)->toBe([
        'messaging_product' => 'whatsapp',
        'to' => '573001234567',
        'action' => 'connect',
        'session' => ['sdp_type' => 'offer', 'sdp' => "v=0\r\no=- 1 2 IN IP4 127.0.0.1\r\n"],
        'recording' => ['status' => 'DISABLED'],
        'transcription' => ['status' => 'DISABLED'],
        'biz_opaque_callback_data' => 'cnv_1',
    ]);
});

it('quien acaba de llamar da el permiso temporal de 7 días y la llamada para devolverla es de servicio', function () {
    $this->conversation->delete();
    cbHook($this, 'calls', ['calls' => [['id' => 'wacid.IN1', 'to' => '573000000000', 'from' => '573001234567', 'event' => 'connect',
        'timestamp' => (string) now()->getTimestamp(), 'direction' => 'USER_INITIATED', 'session' => ['sdp_type' => 'offer', 'sdp' => CB_OFFER]]]])->assertOk();

    $permission = ($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id));
    expect($permission->status)->toBe('granted')->and($permission->kind)->toBe('temporary')->and($permission->source)->toBe('callback')
        ->and($permission->expires_at->equalTo(now()->addDays(7)))->toBeTrue();
    expect(($this->in)(fn () => OutboundCalls::purpose($this->wa->id, $this->contact->id)))->toBe('service');
    // Nada de datos personales en la tabla del permiso.
    foreach ((array) DB::table('call_permissions')->first() as $value) {
        expect((string) $value)->not->toContain('3001234567');
    }

    // Con el número sin «permiso al devolver la llamada», no se da.
    DB::table('call_permissions')->delete();
    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => true, 'callback_permission' => false]));
    cbHook($this, 'calls', ['calls' => [['id' => 'wacid.IN2', 'to' => '573000000000', 'from' => '573001234567', 'event' => 'connect',
        'timestamp' => (string) now()->getTimestamp(), 'direction' => 'USER_INITIATED', 'session' => ['sdp_type' => 'offer', 'sdp' => CB_OFFER]]]])->assertOk();
    expect(DB::table('call_permissions')->count())->toBe(0);
});

it('sin permiso no deja llamar ni le pregunta a Meta', function () {
    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()
        ->assertJsonPath('data.offered', true)->assertJsonPath('data.can_call', false)->assertJsonPath('data.reason', 'no_permission')
        ->assertJsonPath('data.permission.status', 'none')->assertJsonPath('data.purpose', 'sales')
        ->assertJsonPath('data.request.can', true)->assertJsonPath('data.request.via', 'interactive');

    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertStatus(409)->assertJsonPath('reason', 'no_permission');

    expect(cbSent('calls'))->toBe([])->and(Call::withoutWorkspaceScope()->count())->toBe(0);
});

it('llamar con permiso: connect a Meta, la respuesta por el webhook, contesta y cuelga con su costo', function () {
    cbGrant($this);
    $state = $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()
        ->assertJsonPath('data.can_call', true)->assertJsonPath('data.reason', null)->assertJsonPath('data.permission.status', 'temporary')
        ->assertJsonPath('data.cost.usd_per_minute', 0.008)->assertJsonPath('data.cost.verified', false)
        ->assertJsonPath('data.daily.used', 0)->assertJsonPath('data.daily.max', 100)->assertJsonPath('data.policy.allowed', true);
    expect($state->json('data.cost.source'))->toContain('developers.facebook.com');

    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => 'no es sdp'])->assertUnprocessable();
    $placed = $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertCreated()
        ->assertJsonPath('data.status', 'ringing')->assertJsonPath('data.direction', 'out')->assertJsonPath('data.purpose', 'sales');

    $sent = cbSent('calls');
    expect($sent)->toHaveCount(1)->and($sent[0]['action'])->toBe('connect')->and($sent[0]['to'])->toBe('573001234567')
        ->and($sent[0]['session'])->toBe(['sdp_type' => 'offer', 'sdp' => CB_OFFER])
        ->and($sent[0]['recording'])->toBe(['status' => 'DISABLED'])->and($sent[0]['transcription'])->toBe(['status' => 'DISABLED']);
    $call = Call::withoutWorkspaceScope()->sole();
    expect($call->provider_call_id)->toBe('wacid.OUT1')->and($call->placed_by)->toBe($this->owner->id)->and($call->country)->toBe('CO')
        ->and($call->conversation_id)->toBe($this->conversation->id)->and($placed->json('data.id'))->toBe($call->publicId());
    Bus::assertDispatched(RejectUnansweredCall::class, fn (RejectUnansweredCall $j) => $j->callId === $call->id);
    // Una segunda llamada en el mismo chat no se puede mientras la primera sigue.
    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertStatus(409)->assertJsonPath('reason', 'live');

    // Meta responde con su SDP: va cifrada a la caché y le avisa a quien llamó.
    cbHook($this, 'calls', cbConnect('wacid.OUT1'))->assertOk();
    expect(CallOffer::answer($this->ws->id, $call->id))->toBe(CB_ANSWER);
    foreach ((array) DB::table('calls')->first() as $value) {
        expect((string) $value)->not->toContain('v=0');
    }
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.connect' && $s->userId === $this->owner->id && $s->callId === $call->id);
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls/{$call->publicId()}")->assertOk()
        ->assertJsonPath('data.answer', CB_ANSWER)->assertJsonPath('data.mine', true)->assertJsonPath('data.can_answer', false)->assertJsonPath('data.offer', null);
    // La lista de la bandeja: la que estoy haciendo; a otra persona no le suena.
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls")->assertOk()->assertJsonPath('data.0.id', $call->publicId());
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    $this->actingAs($admin)->getJson("{$this->api}/inbox/calls")->assertOk()->assertJsonCount(0, 'data');

    cbHook($this, 'calls', cbStatus('wacid.OUT1', 'RINGING'))->assertOk();
    expect($call->fresh()->status)->toBe('ringing');
    cbHook($this, 'calls', cbStatus('wacid.OUT1', 'ACCEPTED'))->assertOk();
    expect($call->fresh()->status)->toBe('answered')->and($call->fresh()->answered_by)->toBe($this->owner->id);
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.accepted' && $s->userId === $this->owner->id);

    $this->travel(65)->seconds();
    cbHook($this, 'calls', cbTerminate('wacid.OUT1', 'COMPLETED', 65, ['amount' => '0.01', 'currency' => 'USD']))->assertOk();
    $call->refresh();
    expect($call->status)->toBe('completed')->and($call->duration_seconds)->toBe(65)
        ->and($call->cost_minor)->toBe(1)->and($call->currency)->toBe('USD')
        ->and(CallOffer::answer($this->ws->id, $call->id))->toBeNull();
    $event = ConversationEvent::withoutWorkspaceScope()->where('conversation_id', $this->conversation->id)->where('kind', 'call')->sole();
    expect($event->actor)->toBe($this->owner->id)->and($event->data)->toMatchArray(['status' => 'completed', 'purpose' => 'sales']);
    // Una llamada contestada deja la racha de sin contestar en cero.
    expect(($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id))->unanswered_streak)->toBe(0);
});

it('la respuesta de Meta que llega antes de guardar la llamada no se pierde', function () {
    cbGrant($this);
    // Meta manda el webhook connect antes de responder a POST /calls.
    $this->beforeConnect = fn (string $id) => app(TrackOutboundCall::class)
        ->handle($this->wa, new CallEvent($id, 'connect', CarbonImmutable::now(), 'out', '573001234567', answerSdp: CB_ANSWER));

    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertCreated();

    $call = Call::withoutWorkspaceScope()->sole();
    expect(CallOffer::answer($this->ws->id, $call->id))->toBe(CB_ANSWER);
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.connect' && $s->callId === $call->id);
});

it('Meta sin permiso (138006) deja el permiso sin efecto y no guarda la llamada', function () {
    cbGrant($this);
    $this->metaError = 'No call permission';

    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertUnprocessable()->assertJsonPath('reason', 'meta');

    expect(Call::withoutWorkspaceScope()->count())->toBe(0);
    $permission = ($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id));
    expect($permission->status)->toBe('none')->and($permission->ended_reason)->toBe('meta');
});

it('el cliente rechaza, no contesta o quien llama cuelga antes; 4 seguidas sin contestar quitan el permiso', function () {
    // Devolver la llamada de quien llamó ayer es de servicio: no gasta el cupo diario de marketing en cada intento.
    cbGrant($this, CallPermission::TEMPORARY, 'callback');
    ($this->in)(fn () => Call::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id,
        'conversation_id' => $this->conversation->id, 'contact_id' => $this->contact->id, 'provider_call_id' => 'wacid.IN0',
        'direction' => 'in', 'status' => 'missed', 'end_reason' => 'timeout', 'started_at' => now()->subDay(), 'ended_at' => now()->subDay()]));
    $place = function () {
        $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertCreated();

        return Call::withoutWorkspaceScope()->latest('started_at')->latest('id')->first();
    };

    // 1. La rechaza.
    $first = $place();
    cbHook($this, 'calls', cbStatus($first->provider_call_id, 'REJECTED'))->assertOk();
    expect($first->fresh()->status)->toBe('rejected')->and($first->fresh()->end_reason)->toBe('customer');
    // 2. Nadie contesta: el hub cuelga a los 75 s (terminate a Meta).
    $this->travel(2)->minutes();
    $second = $place();
    ($this->in)(fn () => (new RejectUnansweredCall($this->ws->id, $second->id))->handle(app(CallLifecycle::class), app(MetaCalling::class)));
    expect($second->fresh()->status)->toBe('missed')->and($second->fresh()->end_reason)->toBe('unanswered')
        ->and(collect(cbSent('calls'))->where('action', 'terminate')->pluck('call_id')->all())->toBe([$second->provider_call_id]);
    // 3. Quien llama cuelga antes de que conteste.
    $this->travel(2)->minutes();
    $third = $place();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/calls/{$third->publicId()}/hangup")->assertOk()->assertJsonPath('data.status', 'missed');
    expect($third->fresh()->end_reason)->toBe('agent');
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    // 4. Meta termina sin que conteste.
    $this->travel(2)->minutes();
    $fourth = $place();
    $this->actingAs($admin)->postJson("{$this->api}/inbox/calls/{$fourth->publicId()}/hangup")->assertStatus(409)->assertJsonPath('reason', 'not_yours');
    expect(($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id))->unanswered_streak)->toBe(3);
    cbHook($this, 'calls', cbTerminate($fourth->provider_call_id, 'COMPLETED'))->assertOk();
    expect($fourth->fresh()->status)->toBe('missed')->and($fourth->fresh()->end_reason)->toBe('unanswered');

    $permission = ($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id));
    expect($permission->status)->toBe('none')->and($permission->ended_reason)->toBe('unanswered');
    expect(ConversationEvent::withoutWorkspaceScope()->where('kind', 'call_permission')->where('data->state', 'revoked')->count())->toBe(1);
    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()->assertJsonPath('data.reason', 'unanswered');
});

it('una llamada contestada reinicia la racha de sin contestar', function () {
    $permission = cbGrant($this);
    $permission->forceFill(['unanswered_streak' => 3])->save();

    expect(($this->in)(fn () => CallPermissions::afterOutbound(cbOutbound($this, 'completed', 30))))->toBeFalse()
        ->and($permission->fresh()->unanswered_streak)->toBe(0);
});

it('respeta el tope de Meta de llamadas conectadas por número en 24 horas', function () {
    cbGrant($this);
    config(['igr-messaging.meta.calls.permission.connected_per_day' => 2]);
    cbOutbound($this, 'completed', 30, CarbonImmutable::now()->subHours(23));
    cbOutbound($this, 'completed', 30, CarbonImmutable::now()->subHours(2));
    cbOutbound($this, 'missed', 0, CarbonImmutable::now()->subHour()); // sin contestar no cuenta

    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()
        ->assertJsonPath('data.can_call', false)->assertJsonPath('data.reason', 'daily_cap')->assertJsonPath('data.daily.used', 2);
    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertStatus(409)->assertJsonPath('reason', 'daily_cap');

    $this->travel(2)->hours(); // la de hace 23 h sale de la ventana
    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()->assertJsonPath('data.can_call', true);
});

it('el permiso temporal vence a los 7 días y el permanente no', function () {
    cbGrant($this);
    $this->travel(8)->days();
    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()
        ->assertJsonPath('data.reason', 'expired')->assertJsonPath('data.permission.status', 'expired');

    cbGrant($this, CallPermission::PERMANENT);
    // Un temporal después de un permanente no lo rebaja.
    cbGrant($this, CallPermission::TEMPORARY, 'callback');
    $this->travel(30)->days();
    $permission = ($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id));
    expect($permission->kind)->toBe('permanent')->and(CallPermissions::valid($permission))->toBeTrue();
});

it('«¿Te podemos llamar?» con la ventana abierta: el mensaje interactivo de Meta, en la historia y con los topes de Meta', function () {
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", ['text' => '¿Te llamamos para ver tu pedido?'])->assertCreated()
        ->assertJsonPath('data.via', 'interactive');

    $sent = cbSent('messages');
    expect($sent)->toHaveCount(1)->and($sent[0]['type'])->toBe('interactive')
        ->and($sent[0]['interactive'])->toBe(['type' => 'call_permission_request', 'action' => ['name' => 'call_permission_request'], 'body' => ['text' => '¿Te llamamos para ver tu pedido?']]);
    $message = Message::withoutWorkspaceScope()->where('direction', 'out')->sole();
    expect($message->kind->value)->toBe('service')->and($message->conversation_id)->toBe($this->conversation->id);
    $request = CallPermissionRequest::withoutWorkspaceScope()->sole();
    expect($request->via)->toBe('interactive')->and($request->requested_by)->toBe($this->owner->id)->and($request->message_id)->toBe($message->publicId());
    $event = ConversationEvent::withoutWorkspaceScope()->where('kind', 'call_permission')->sole();
    expect($event->data)->toMatchArray(['state' => 'requested', 'via' => 'interactive'])->and($event->actor)->toBe($this->owner->id);
    // La IA sigue en el chat: pedir el permiso no la pausa.
    expect($this->conversation->fresh()->ai_hold)->toBeNull();

    // 1 cada 24 horas…
    $this->travel(3)->hours();
    $refused = $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertStatus(409)->assertJsonPath('reason', 'request_limit');
    expect(CarbonImmutable::parse($refused->json('until'))->equalTo(CarbonImmutable::parse($request->sent_at)->addDay()))->toBeTrue();
    // …y 2 cada 7 días.
    $this->travel(22)->hours();
    $this->conversation->forceFill(['window_expires_at' => now()->addHours(10)])->save();
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertCreated();
    expect(cbSent('messages')[1]['interactive']['body']['text'])->toContain('¿Te podemos llamar por WhatsApp');
    $this->travel(25)->hours();
    $this->conversation->forceFill(['window_expires_at' => now()->addHours(10)])->save();
    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()
        ->assertJsonPath('data.request.can', false)->assertJsonPath('data.request.reason', 'request_limit');
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertStatus(409)->assertJsonPath('reason', 'request_limit');

    // Una llamada conectada entre los dos reinicia los topes.
    cbOutbound($this, 'completed', 40);
    $this->travel(1)->minutes();
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertCreated();
    expect(CallPermissionRequest::withoutWorkspaceScope()->count())->toBe(3);
});

it('con la ventana cerrada pide el permiso con una plantilla aprobada que trae el componente, o explica qué falta', function () {
    $this->conversation->forceFill(['window_expires_at' => now()->subHour()])->save();
    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()
        ->assertJsonPath('data.request.via', 'template')->assertJsonPath('data.request.can', false)->assertJsonPath('data.request.reason', 'needs_template');
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertStatus(409)->assertJsonPath('reason', 'needs_template');

    $waId = strtoupper((string) Str::ulid());
    DB::table('wa_templates')->insert([
        'id' => $waId, 'workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => 'permiso_llamar',
        'language' => 'es_CO', 'category' => 'MARKETING', 'status' => 'APPROVED', 'created_at' => now(), 'updated_at' => now(),
        'components' => json_encode([['type' => 'BODY', 'text' => '¿Te podemos llamar?'], ['type' => 'CALL_PERMISSION_REQUEST']]),
    ]);
    // Otra aprobada sin el componente no sirve.
    $otherWa = strtoupper((string) Str::ulid());
    DB::table('wa_templates')->insert([
        'id' => $otherWa, 'workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'name' => 'oferta',
        'language' => 'es_CO', 'category' => 'MARKETING', 'status' => 'APPROVED', 'created_at' => now(), 'updated_at' => now(),
        'components' => json_encode([['type' => 'BODY', 'text' => 'Oferta']]),
    ]);
    $tplId = strtoupper((string) Str::ulid());
    // La de la biblioteca queda en borrador enlazada a la aprobada y sirve (0.59.0); una archivada no.
    foreach ([[$tplId, 'Permiso para llamar', $waId, 'draft'], [strtoupper((string) Str::ulid()), 'Oferta', $otherWa, 'ready'],
        [strtoupper((string) Str::ulid()), 'Permiso viejo', $waId, 'archived']] as [$id, $name, $wa, $status]) {
        DB::table('templates')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => $name, 'wa_template_id' => $wa,
            'category' => 'marketing', 'status' => $status, 'body_text' => '¿Te podemos llamar?', 'created_at' => now(), 'updated_at' => now()]);
    }
    app()->instance(TemplateRenderer::class, new class implements TemplateRenderer
    {
        public function render(string $templateId, RenderContext $context): RenderedMessage
        {
            return new RenderedMessage(waTemplateName: 'permiso_llamar', waLanguage: 'es_CO', waComponents: []);
        }
    });

    $state = $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()->assertJsonPath('data.request.can', true);
    expect(array_column($state->json('data.request.templates'), 'name'))->toBe(['Permiso para llamar']);
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", ['template_id' => 'tpl_'.$tplId])->assertCreated()->assertJsonPath('data.via', 'template');

    // Una plantilla de marketing sale por la ruta de Marketing Messages de Meta.
    $sent = [...cbSent('messages'), ...cbSent('marketing_messages')];
    expect($sent)->toHaveCount(1)->and($sent[0]['type'])->toBe('template')->and($sent[0]['template']['name'])->toBe('permiso_llamar');
    expect(CallPermissionRequest::withoutWorkspaceScope()->sole()->via)->toBe('template');
});

it('no pide permiso si ya lo tiene', function () {
    cbGrant($this);

    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertStatus(409)->assertJsonPath('reason', 'has_permission');

    expect(cbSent('messages'))->toBe([]);
});

it('la respuesta del cliente llega por el webhook: temporal, permanente, la niega o Meta la quita sola', function () {
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertCreated();
    $expires = now()->addDays(7)->getTimestamp();

    cbHook($this, 'messages', cbReply('accept', false, $expires))->assertOk();
    cbHook($this, 'messages', cbReply('accept', false, $expires))->assertOk(); // Meta repite el webhook

    $permission = ($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id));
    expect($permission->status)->toBe('granted')->and($permission->kind)->toBe('temporary')->and($permission->source)->toBe('request')
        ->and($permission->expires_at->getTimestamp())->toBe($expires);
    expect(CallPermissionRequest::withoutWorkspaceScope()->sole()->response)->toBe('accepted');
    $granted = ConversationEvent::withoutWorkspaceScope()->where('kind', 'call_permission')->where('data->state', 'granted')->sole();
    expect($granted->actor)->toBe('contact')->and($granted->data['kind'])->toBe('temporary');
    // No es un mensaje del chat ni lo contesta la IA.
    expect(Message::withoutWorkspaceScope()->where('direction', 'in')->count())->toBe(0);

    cbHook($this, 'messages', cbReply('accept', true, null, 'user_action', 'wamid.REQ', 'wamid.REPLY2'))->assertOk();
    expect(($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id))->kind)->toBe('permanent');

    cbHook($this, 'messages', cbReply('reject', false, null, 'user_action', 'wamid.REQ', 'wamid.REPLY3'))->assertOk();
    $permission = ($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id));
    expect($permission->status)->toBe('denied')->and(CallPermissions::valid($permission))->toBeFalse();
    expect(ConversationEvent::withoutWorkspaceScope()->where('kind', 'call_permission')->where('data->state', 'denied')->count())->toBe(1);
    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()->assertJsonPath('data.reason', 'denied');

    cbHook($this, 'messages', cbReply('accept', false, $expires, 'user_action', 'wamid.REQ', 'wamid.REPLY4'))->assertOk();
    cbHook($this, 'messages', cbReply('reject', false, null, 'automatic', 'wamid.REQ', 'wamid.REPLY5'))->assertOk();
    $permission = ($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id));
    expect($permission->status)->toBe('none')->and($permission->ended_reason)->toBe('unanswered');
    expect(ConversationEvent::withoutWorkspaceScope()->where('kind', 'call_permission')->where('data->state', 'revoked')->sole()->actor)->toBe('system');

    // La historia del chat lo dice.
    $timeline = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->conversation->publicId()}")->assertOk();
    $states = collect($timeline->json('events'))->where('kind', 'call_permission')->pluck('data.state')->all();
    expect($states)->toContain('requested', 'granted', 'denied', 'revoked');
});

it('SendPolicy: una llamada de ventas es comercial y una de servicio no, pero las dos respetan el horario legal', function () {
    expect(cbPolicy($this, 'sales')->allowed())->toBeTrue()->and(cbPolicy($this, 'service')->allowed())->toBeTrue();

    // Domingo en Colombia: ninguna de las dos.
    $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'America/Bogota'));
    foreach (['sales', 'service'] as $purpose) {
        $decision = cbPolicy($this, $purpose);
        expect($decision->deferred())->toBeTrue()->and($decision->reason)->toBe(PolicyDecision::SUNDAY)
            ->and($decision->until->setTimezone('America/Bogota')->toDateString())->toBe('2026-11-23');
    }

    // Festivo en Colombia (8 de diciembre, martes): ninguna.
    $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00:00', 'America/Bogota'));
    foreach (['sales', 'service'] as $purpose) {
        expect(cbPolicy($this, $purpose)->reason)->toBe(PolicyDecision::HOLIDAY);
    }

    // De noche: ninguna.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 21:30:00', 'America/Bogota'));
    expect(cbPolicy($this, 'service')->reason)->toBe(PolicyDecision::OUTSIDE_HOURS);

    // Frecuencia: la de ventas cuenta como un mensaje de marketing; la de servicio no.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $request = ($this->in)(fn () => app(OutboundCalls::class)->policyRequest($this->ws->fresh(), $this->contact, $this->wa, 'sales'));
    expect(app(SendPolicy::class)->call($request, reserve: true)->allowed())->toBeTrue();
    expect(cbPolicy($this, 'sales')->reason)->toBe(PolicyDecision::FREQUENCY_DAY)
        ->and(cbPolicy($this, 'service')->allowed())->toBeTrue();

    // De ventas, a quien se dio de baja o es de la familia: no.
    $this->travelTo(CarbonImmutable::parse('2026-11-19 10:00:00', 'America/Bogota'));
    DB::table('suppressions')->insert(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'value_bidx' => $this->contact->phone_bidx, 'reason' => 'unsubscribe']);
    expect(cbPolicy($this, 'sales')->reason)->toBe(PolicyDecision::UNSUBSCRIBED)->and(cbPolicy($this, 'service')->allowed())->toBeTrue();
});

it('el botón Llamar respeta el horario legal: un domingo dice cuándo se puede', function () {
    cbGrant($this);
    $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00:00', 'America/Bogota'));
    $this->conversation->forceFill(['window_expires_at' => now()->addHours(5)])->save();

    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()
        ->assertJsonPath('data.can_call', false)->assertJsonPath('data.reason', 'later')->assertJsonPath('data.policy.reason', 'sunday');
    $refused = $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertStatus(409)->assertJsonPath('reason', 'later');

    expect($refused->json('until'))->not->toBeNull()->and(cbSent('calls'))->toBe([]);
});

it('cifras: hechas, contestadas y costo (el real de Meta o el estimado)', function () {
    $real = cbOutbound($this, 'completed', 65, CarbonImmutable::now()->subHours(3));
    $real->forceFill(['cost_minor' => 2, 'currency' => 'USD'])->save();
    cbOutbound($this, 'completed', 56, CarbonImmutable::now()->subHours(2)); // 10 pulsos = 1 min a 0,008
    cbOutbound($this, 'missed', 0, CarbonImmutable::now()->subHour());

    $out = CallStats::outbound($this->ws->fresh(), now()->subDay(), now()->addSecond());

    expect($out['made'])->toBe(3)->and($out['answered'])->toBe(2)->and($out['talk_seconds'])->toBe(121)->and($out['estimated'])->toBeTrue();
    expect($this->ws->fresh()->currency)->toBe('COP');
    expect(CallCost::pulses(56))->toBe(10)->and(CallCost::estimateUsd('CO', 56))->toBe(0.008)->and(CallCost::estimateUsd('CO', 0))->toBe(0.0);
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls/stats")->assertOk()->assertJsonPath('data.outbound.made', 3)->assertJsonPath('data.outbound.answered', 2);
});

it('el costo en pesos de las llamadas cita la tasa de cambio y su fuente (revisión 2026-12)', function () {
    cbOutbound($this, 'completed', 56, CarbonImmutable::now()->subHours(2));
    $ws = $this->ws->fresh();

    // Sin tasa no hay monto en pesos ni nota.
    expect(CallStats::outbound($ws, now()->subDay(), now()->addSecond())['fx'])->toBeNull();

    ExchangeRates::store(now()->toDateString(), ['COP' => 4000.0], 'open.er-api.com');
    $out = CallStats::outbound($ws, now()->subDay(), now()->addSecond());
    expect($out['cost'])->toEqual(32)->and($out['fx']['currency'] ?? null)->toBe('COP')->and($out['fx']['fx']['rate'] ?? null)->toEqual(4000)
        ->and($out['fx']['attribution_url'] ?? null)->toBe(config('igr.fx.attribution_url'));

    $quote = CallCost::quote($ws, 'CO');
    expect($quote['fx']['currency'] ?? null)->toBe('COP')->and($quote['fx']['attribution_url'] ?? null)->toBe(config('igr.fx.attribution_url'));
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls/stats")->assertOk()->assertJsonPath('data.outbound.fx.currency', 'COP');
});

it('con el interruptor de la plataforma apagado no se ofrece nada', function () {
    cbGrant($this);
    config(['igr-messaging.meta.calls.enabled' => false]);

    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertNotFound();
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertNotFound();
    cbHook($this, 'messages', cbReply('reject'))->assertOk();

    expect(cbSent('calls'))->toBe([])->and(cbSent('messages'))->toBe([])
        ->and(($this->in)(fn () => CallPermissions::of($this->wa->id, $this->contact->id))->status)->toBe('granted');
});

it('el chat dice si su número tiene las llamadas activadas (el botón «Llamar»)', function () {
    $this->actingAs($this->owner)->getJson($this->chat)->assertOk()->assertJsonPath('account.calls', true);

    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => false]));
    $this->actingAs($this->owner)->getJson($this->chat)->assertOk()->assertJsonPath('account.calls', false);

    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => true]));
    config(['igr-messaging.meta.calls.enabled' => false]);
    $this->actingAs($this->owner)->getJson($this->chat)->assertOk()->assertJsonPath('account.calls', false);
});

it('un número sin las llamadas activadas no ofrece llamar', function () {
    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => false]));

    $this->actingAs($this->owner)->getJson("{$this->chat}/calling")->assertOk()->assertJsonPath('data.offered', false);
    $this->actingAs($this->owner)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertStatus(409)->assertJsonPath('reason', 'not_enabled');
});

it('solo quien puede contestar llamadas y ve el chat', function () {
    cbGrant($this);
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);

    $this->actingAs($viewer)->getJson("{$this->chat}/calling")->assertForbidden();
    $this->actingAs($viewer)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertForbidden();
    // Un agente sin el chat no lo ve.
    $this->actingAs($agent)->postJson("{$this->chat}/calls", ['sdp' => CB_OFFER])->assertNotFound();
    $this->actingAs($agent)->postJson("{$this->chat}/call-permission", [])->assertNotFound();

    expect(cbSent('calls'))->toBe([]);
});

it('plantillas: el botón «Llamar por WhatsApp» y el permiso para llamar van a Meta solo con las llamadas activas', function () {
    $base = ['account' => $this->wa->publicId(), 'language' => 'es', 'category' => 'MARKETING', 'body' => ['text' => '¿Hablamos?', 'examples' => []]];
    $call = $base + ['name' => 'llamanos', 'buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llamar por WhatsApp', 'ttl_days' => 7]]];

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $call)->assertCreated();
    $sent = collect(Http::recorded()->all())->first(fn ($p) => str_contains($p[0]->url(), 'message_templates'))[0]->data();
    expect(collect($sent['components'])->firstWhere('type', 'BUTTONS')['buttons'])->toBe([['type' => 'voice_call', 'text' => 'Llamar por WhatsApp', 'ttl_minutes' => 10080]])
        ->and($res->json('data.components.1.buttons.0.type'))->toBe('voice_call');

    // El permiso: cuerpo + `call_permission_request`, sin otros botones y solo de marketing o utilidad.
    $ask = $base + ['name' => 'te_llamamos', 'category' => 'UTILITY', 'call_permission' => true];
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $ask)->assertCreated()->assertJsonPath('data.components.1.type', 'call_permission_request');
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ['name' => 'te_llamamos_2', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sí']]] + $ask)
        ->assertUnprocessable()->assertJsonValidationErrors('buttons');
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ['name' => 'te_llamamos_3', 'category' => 'AUTHENTICATION'] + $ask)
        ->assertUnprocessable()->assertJsonValidationErrors(['category' => 'lo pone Meta']);
    // Un solo botón de llamar, con su texto corto y de 1 a 30 días.
    $two = ['name' => 'llamanos_2', 'buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llamar'], ['type' => 'VOICE_CALL', 'text' => 'Otra vez']]] + $call;
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $two)->assertUnprocessable()->assertJsonValidationErrors('buttons');
    $long = ['name' => 'llamanos_3', 'buttons' => [['type' => 'VOICE_CALL', 'text' => str_repeat('a', 21)]]] + $call;
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $long)->assertUnprocessable()->assertJsonValidationErrors('buttons');
    $days = ['name' => 'llamanos_4', 'buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llamar', 'ttl_days' => 31]]] + $call;
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $days)->assertUnprocessable()->assertJsonValidationErrors('buttons.0.ttl_days');

    // Al enviarla no pide nada para el botón de llamar ni para el permiso (Meta pone los suyos).
    $components = WhatsAppComponents::build([['type' => 'BODY', 'text' => 'Hola'], ['type' => 'call_permission_request'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'VOICE_CALL', 'text' => 'Llamar']]]], [], fn (string $s) => $s);
    expect($components)->toBe([]);

    // Sin las llamadas activas en el número (o con el interruptor apagado), no.
    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => false]));
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ['name' => 'llamanos_5'] + $call)->assertUnprocessable()->assertJsonValidationErrors('buttons');
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ['name' => 'te_llamamos_4'] + $ask)->assertUnprocessable()->assertJsonValidationErrors('buttons');
    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => true]));
    config(['igr-messaging.meta.calls.enabled' => false]);
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", ['name' => 'llamanos_6'] + $call)->assertUnprocessable()->assertJsonValidationErrors('buttons');
    // Una plantilla sin nada de llamadas sigue igual.
    $this->actingAs($this->owner)->postJson("{$this->api}/wa-templates", $base + ['name' => 'normal'])->assertCreated();
});

it('la exportación y el borrado de datos incluyen el permiso y los pedidos', function () {
    $this->actingAs($this->owner)->postJson("{$this->chat}/call-permission", [])->assertCreated();
    cbHook($this, 'messages', cbReply('accept', true))->assertOk();

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['call_permissions'][0]['status'])->toBe('granted')->and($export['call_permissions'][0]['kind'])->toBe('permanent')
        ->and($export['call_permission_requests'][0]['via'])->toBe('interactive');

    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));

    expect(DB::table('call_permissions')->count())->toBe(0)->and(DB::table('call_permission_requests')->count())->toBe(0);
});
