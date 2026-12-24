<?php

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Jobs\SendAutoReply;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Queries\InboxMetrics;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Intelligence\Insights\Detectors\MissedCallsDetector;
use App\Domain\Messaging\Calls\Jobs\RejectUnansweredCall;
use App\Domain\Messaging\Calls\Jobs\RingEveryone;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallingRequirements;
use App\Domain\Messaging\Calls\Support\CallLifecycle;
use App\Domain\Messaging\Calls\Support\CallOffer;
use App\Domain\Messaging\Calls\Support\CallRinging;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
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
 * Llamadas de WhatsApp, primera parte (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1, §4, §5 y §6): el cliente llama al
 * número oficial y una persona del equipo contesta desde la bandeja. Solo la API oficial; sin grabación, sin
 * transcripción, sin buzón de voz y sin IA por voz. Los payloads siguen la referencia de Meta:
 * https://developers.facebook.com/docs/whatsapp/cloud-api/calling/user-initiated-calls
 * https://developers.facebook.com/docs/whatsapp/cloud-api/calling/reference
 */

uses(MessagingFixtures::class);

const CALLS_OFFER = "v=0\r\no=- 4611731400430051336 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\n";

const CALLS_ANSWER = "v=0\r\no=- 7 2 IN IP4 127.0.0.1\r\ns=-\r\nt=0 0\r\nm=audio 9 UDP/TLS/RTP/SAVPF 111\r\na=setup:active\r\n";

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota')); // martes, abierto
    config(['igr-messaging.meta.calls.enabled' => true]);
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    ($this->in)(function () {
        $this->wa->forceFill(['messaging_limit_tier' => 'TIER_2K'])->save();
        CallingAccount::remember($this->wa, ['enabled' => true]);
    });
    $this->api = "/api/w/{$this->ws->publicId()}";
    // Solo Meta (graph.test): ClickHouse sigue siendo el de verdad. `metaError` simula un rechazo de Meta.
    $this->metaError = null;
    Http::fake(['graph.test/*' => function (Request $request) {
        if ($this->metaError !== null) {
            return Http::response(['error' => ['message' => $this->metaError, 'code' => 138006]], 400);
        }
        if ($request->method() === 'GET' && str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/settings')) {
            return Http::response(['calling' => ['status' => 'DISABLED']]);
        }

        return Http::response(['success' => true, 'messages' => [['id' => 'wamid.OUT'.Str::random(6)]]]);
    }]);
    Bus::fake([RingEveryone::class, RejectUnansweredCall::class, SendAutoReply::class, WatchResponseTime::class]);
    Event::fake([CallSignal::class]);
});

/** Un cambio `calls` del webhook del número 1111, firmado como lo firma Meta. */
function callsHook($test, array $call, string $secret = 'meta-app-secret')
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [[
        'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'],
            'contacts' => [['profile' => ['name' => 'Ana'], 'wa_id' => '573001234567']], 'calls' => [$call]],
        'field' => 'calls',
    ]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, $secret),
    ], $body);
}

/** @return array<string, mixed> */
function callsConnect(string $id = 'wacid.1'): array
{
    return ['id' => $id, 'to' => '573000000000', 'from' => '573001234567', 'event' => 'connect', 'timestamp' => (string) now()->getTimestamp(),
        'direction' => 'USER_INITIATED', 'session' => ['sdp_type' => 'offer', 'sdp' => CALLS_OFFER]];
}

/** @return array<string, mixed> */
function callsTerminate(string $id = 'wacid.1', string $status = 'COMPLETED', ?int $duration = null): array
{
    return array_filter(['id' => $id, 'to' => '573000000000', 'from' => '573001234567', 'event' => 'terminate', 'direction' => 'USER_INITIATED',
        'timestamp' => (string) now()->getTimestamp(), 'status' => $status, 'start_time' => (string) now()->subSeconds($duration ?? 0)->getTimestamp(),
        'end_time' => (string) now()->getTimestamp(), 'duration' => $duration], fn ($v) => $v !== null);
}

/**
 * Lo que se mandó a Meta a un borde (`calls` o `settings`), en orden.
 *
 * @return list<array<string, mixed>>
 */
function callsSent(string $edge, string $method = 'POST'): array
{
    return array_values(array_map(fn (array $pair) => (array) $pair[0]->data(), array_filter(Http::recorded()->all(),
        fn (array $pair) => $pair[0]->method() === $method && str_ends_with((string) parse_url($pair[0]->url(), PHP_URL_PATH), '/1111/'.$edge))));
}

/** Cuántas peticiones se le hicieron a Meta (ClickHouse también va por HTTP). */
function callsToMeta(): int
{
    return count(array_filter(Http::recorded()->all(), fn (array $pair) => str_contains($pair[0]->url(), 'graph.test')));
}

/** Nada de lo que se mandó a Meta enciende la grabación, la transcripción o el buzón de voz. */
function callsNothingRecorded(): void
{
    $check = function (array $data) use (&$check): void {
        foreach ($data as $key => $value) {
            if (in_array($key, ['recording', 'transcription', 'voicemail'], true)) {
                expect($value)->toBe(['status' => 'DISABLED']);
            } elseif (is_array($value)) {
                $check($value);
            }
        }
    };
    foreach (Http::recorded() as [$request]) {
        $check((array) $request->data());
    }
}

function callsOnline($test, string ...$userIds): void
{
    foreach ($userIds as $id) {
        app(InboxPresence::class)->heartbeat($test->ws->id, $id, true);
    }
}

function callsFirst(): Call
{
    return Call::withoutWorkspaceScope()->firstOrFail();
}

it('una llamada firmada suena a quien está disponible, ligada al contacto y a su chat, una sola vez', function () {
    callsOnline($this, $this->owner->id);

    callsHook($this, callsConnect())->assertOk();
    callsHook($this, callsConnect())->assertOk(); // Meta repite el webhook

    expect(Call::withoutWorkspaceScope()->count())->toBe(1);
    $call = callsFirst();
    expect($call->status)->toBe('ringing')->and($call->direction)->toBe('in')
        ->and($call->contact_id)->toBe($this->contact->id)->and($call->conversation_id)->not->toBeNull();
    $conversation = Conversation::withoutWorkspaceScope()->find($call->conversation_id);
    expect($conversation->contact_id)->toBe($this->contact->id)->and($conversation->channel_account_id)->toBe($this->wa->id)
        ->and($conversation->window_expires_at)->not->toBeNull();
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.ringing' && $s->userId === $this->owner->id && $s->callId === $call->id);
    Bus::assertDispatched(RejectUnansweredCall::class, fn (RejectUnansweredCall $j) => $j->callId === $call->id);

    // La oferta SDP va cifrada a la caché; nunca a MariaDB. A Meta no se le manda nada mientras suena.
    expect(CallOffer::get($this->ws->id, $call->id))->toBe(CALLS_OFFER);
    foreach ((array) DB::table('calls')->first() as $value) {
        expect((string) $value)->not->toContain('v=0');
    }
    expect(callsSent('calls'))->toBe([]);
});

it('rechaza el webhook con una firma inválida', function () {
    callsOnline($this, $this->owner->id);

    callsHook($this, callsConnect(), 'otro-secreto')->assertForbidden();

    expect(Call::withoutWorkspaceScope()->count())->toBe(0);
});

it('con el interruptor de la plataforma apagado no atiende nada ni ofrece las llamadas', function () {
    config(['igr-messaging.meta.calls.enabled' => false]);
    callsOnline($this, $this->owner->id);

    callsHook($this, callsConnect())->assertOk();

    expect(Call::withoutWorkspaceScope()->count())->toBe(0)
        ->and(CallingAccount::summary($this->wa))->toBeNull()
        ->and(CallingAccount::forWorkspace($this->ws->id))->toBeNull();
    expect(callsToMeta())->toBe(0);
    Event::assertNotDispatched(CallSignal::class);
    $this->actingAs($this->owner)->getJson("{$this->api}/channels/{$this->wa->publicId()}/calling")->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls")->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls/stats")->assertNotFound();
});

it('un número sin las llamadas activadas no suena', function () {
    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => false]));
    callsOnline($this, $this->owner->id);

    callsHook($this, callsConnect())->assertOk();

    expect(Call::withoutWorkspaceScope()->count())->toBe(0);
    expect(callsToMeta())->toBe(0);
});

it('sin nadie disponible la rechaza al instante, deja el chat esperando y manda la bienvenida automática', function () {
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['auto_reply' => ['welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30],
        'service' => ServiceLevel::normalize(['response' => ['enabled' => true, 'minutes' => 15, 'hours_only' => false]])];
    $this->ws->forceFill(['settings' => $settings])->save();

    callsHook($this, callsConnect())->assertOk();
    // El tiempo máximo de respuesta también corre para quien llamó y nadie contestó (0.88.0).
    Bus::assertDispatched(WatchResponseTime::class, fn (WatchResponseTime $j) => $j->since === now()->getTimestamp() && now()->diffInMinutes($j->delay) === 15.0);

    $call = callsFirst();
    expect($call->status)->toBe('missed')->and($call->end_reason)->toBe('no_one_available')
        ->and(array_column(callsSent('calls'), 'action'))->toBe(['reject']);
    $conversation = Conversation::withoutWorkspaceScope()->find($call->conversation_id);
    expect($conversation->awaiting_since)->not->toBeNull()->and($conversation->status)->toBe('open');
    $event = ConversationEvent::withoutWorkspaceScope()->where('conversation_id', $conversation->id)->where('kind', 'call')->sole();
    expect($event->data)->toMatchArray(['call' => $call->publicId(), 'status' => 'missed', 'reason' => 'no_one_available']);
    Bus::assertDispatched(SendAutoReply::class, fn (SendAutoReply $j) => $j->kind === 'welcome' && $j->conversationId === $conversation->id);
    expect(CallOffer::get($this->ws->id, $call->id))->toBeNull();
});

it('fuera del horario la rechaza al instante con la ausencia', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00:00', 'America/Bogota')); // sábado, cerrado
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['auto_reply' => ['welcome' => ['enabled' => false, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30]];
    $this->ws->forceFill(['settings' => $settings])->save();
    callsOnline($this, $this->owner->id);

    callsHook($this, callsConnect())->assertOk();

    $call = callsFirst();
    expect($call->status)->toBe('missed')->and($call->end_reason)->toBe('out_of_hours')
        ->and(array_column(callsSent('calls'), 'action'))->toBe(['reject']);
    Event::assertNotDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.ringing');
    Bus::assertDispatched(SendAutoReply::class, fn (SendAutoReply $j) => $j->kind === 'away');
});

it('contestar: gana el primero, sin grabar ni transcribir, y la IA se pausa en ese chat', function () {
    // Sin reparto automático el chat no tiene dueño: suena a los dos a la vez.
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['auto_assign' => false];
    $this->ws->forceFill(['settings' => $settings])->save();
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    callsOnline($this, $this->owner->id, $admin->id);
    callsHook($this, callsConnect())->assertOk();
    $call = callsFirst();
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.ringing' && $s->userId === $admin->id);
    $url = "{$this->api}/inbox/calls/{$call->publicId()}";

    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('data.offer', CALLS_OFFER)->assertJsonPath('data.status', 'ringing');
    $this->actingAs($this->owner)->postJson("{$url}/answer", ['sdp' => 'sin sdp'])->assertUnprocessable();
    $this->actingAs($this->owner)->postJson("{$url}/answer", ['sdp' => CALLS_ANSWER])->assertOk()
        ->assertJsonPath('data.status', 'answered')->assertJsonPath('data.mine', true);
    $this->actingAs($admin)->postJson("{$url}/answer", ['sdp' => CALLS_ANSWER])->assertStatus(409)->assertJsonPath('reason', 'taken');

    $sent = callsSent('calls');
    expect(array_column($sent, 'action'))->toBe(['pre_accept', 'accept'])
        ->and($sent[1]['recording'])->toBe(['status' => 'DISABLED'])
        ->and($sent[1]['transcription'])->toBe(['status' => 'DISABLED'])
        ->and($sent[1]['session'])->toBe(['sdp_type' => 'answer', 'sdp' => CALLS_ANSWER])
        ->and($sent[0]['call_id'])->toBe('wacid.1');
    callsNothingRecorded();
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.stopped' && $s->userId === $admin->id);
    Event::assertNotDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.stopped' && $s->userId === $this->owner->id);

    $call->refresh();
    expect($call->answered_by)->toBe($this->owner->id)->and($call->answered_at)->not->toBeNull()
        ->and(CallOffer::get($this->ws->id, $call->id))->toBeNull();
    $conversation = Conversation::withoutWorkspaceScope()->find($call->conversation_id);
    expect($conversation->ai_mode)->toBe('off')->and($conversation->ai_hold)->toBe('team')
        ->and($conversation->awaiting_since)->toBeNull()->and($conversation->assignee_id)->toBe($this->owner->id);

    // La lista de la bandeja: la que contestó esa persona.
    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls")->assertOk()->assertJsonPath('data.0.id', $call->publicId());
});

it('no suena a quien no tiene permiso ni le deja pedir la oferta; un agente solo con su chat', function () {
    $settings = (array) ($this->ws->fresh()->settings ?? []);
    $settings['inbox'] = ['auto_assign' => false];
    $this->ws->forceFill(['settings' => $settings])->save();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    callsOnline($this, $this->owner->id, $viewer->id, $agent->id);

    callsHook($this, callsConnect())->assertOk();
    $call = callsFirst();
    $url = "{$this->api}/inbox/calls/{$call->publicId()}";

    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.ringing' && $s->userId === $this->owner->id);
    Event::assertNotDispatched(CallSignal::class, fn (CallSignal $s) => in_array($s->userId, [$viewer->id, $agent->id], true));
    $this->actingAs($viewer)->getJson($url)->assertForbidden();
    $this->actingAs($viewer)->postJson("{$url}/answer", ['sdp' => CALLS_ANSWER])->assertForbidden();
    $this->actingAs($agent)->getJson($url)->assertNotFound();
    $this->actingAs($agent)->postJson("{$url}/answer", ['sdp' => CALLS_ANSWER])->assertNotFound();
    expect(callsSent('calls'))->toBe([])->and($call->fresh()->status)->toBe('ringing');
});

it('a los 15 segundos suena a todos y si nadie contesta a tiempo se rechaza', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    callsOnline($this, $this->owner->id);
    callsHook($this, callsConnect())->assertOk();
    $call = callsFirst();

    // Alguien más se conecta mientras suena: le suena con la segunda vuelta.
    callsOnline($this, $admin->id);
    ($this->in)(fn () => (new RingEveryone($this->ws->id, $call->id))->handle(app(CallRinging::class)));
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.ringing' && $s->userId === $admin->id);

    $timeout = new RejectUnansweredCall($this->ws->id, $call->id);
    ($this->in)(fn () => $timeout->handle(app(CallLifecycle::class), app(MetaCalling::class)));
    ($this->in)(fn () => $timeout->handle(app(CallLifecycle::class), app(MetaCalling::class))); // una sola vez

    $call->refresh();
    expect($call->status)->toBe('missed')->and($call->end_reason)->toBe('timeout')
        ->and(array_column(callsSent('calls'), 'action'))->toBe(['reject'])
        ->and(Conversation::withoutWorkspaceScope()->find($call->conversation_id)->awaiting_since)->not->toBeNull();
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.stopped' && $s->userId === $this->owner->id);
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.stopped' && $s->userId === $admin->id);
    Bus::assertNotDispatched(SendAutoReply::class);
});

it('el cliente cuelga: terminate cierra la llamada con la duración de Meta y deja la línea en la historia', function () {
    callsOnline($this, $this->owner->id);
    callsHook($this, callsConnect())->assertOk();
    $call = callsFirst();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/calls/{$call->publicId()}/answer", ['sdp' => CALLS_ANSWER])->assertOk();
    $this->travel(4)->minutes();

    callsHook($this, callsTerminate('wacid.1', 'COMPLETED', 240))->assertOk();
    callsHook($this, callsTerminate('wacid.1', 'COMPLETED', 240))->assertOk();

    $call->refresh();
    expect($call->status)->toBe('completed')->and($call->duration_seconds)->toBe(240)->and($call->end_reason)->toBe('customer');
    $event = ConversationEvent::withoutWorkspaceScope()->where('conversation_id', $call->conversation_id)->where('kind', 'call')->sole();
    expect($event->actor)->toBe($this->owner->id)
        ->and($event->data)->toMatchArray(['status' => 'completed', 'seconds' => 240, 'user' => $this->owner->publicId()]);
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.ended' && $s->userId === $this->owner->id);

    // La historia del chat la pinta.
    $cnv = Conversation::withoutWorkspaceScope()->find($call->conversation_id);
    $show = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$cnv->publicId()}")->assertOk();
    expect(json_encode($show->json()))->toContain('"call_status":"completed"')->toContain('"seconds":240');
});

it('terminate de una llamada que sonaba sin contestar queda perdida y el chat espera', function () {
    callsOnline($this, $this->owner->id);
    callsHook($this, callsConnect())->assertOk();

    callsHook($this, callsTerminate())->assertOk();

    $call = callsFirst();
    expect($call->status)->toBe('missed')->and($call->end_reason)->toBe('customer')->and($call->answered_at)->toBeNull()
        ->and(Conversation::withoutWorkspaceScope()->find($call->conversation_id)->awaiting_since)->not->toBeNull()
        ->and(callsSent('calls'))->toBe([]);
    Event::assertDispatched(CallSignal::class, fn (CallSignal $s) => $s->event === 'call.stopped' && $s->userId === $this->owner->id);
});

it('rechazar y colgar desde la bandeja', function () {
    $admin = $this->addMember($this->ws, WorkspaceRole::Admin, true);
    callsOnline($this, $this->owner->id, $admin->id);
    callsHook($this, callsConnect('wacid.1'))->assertOk();
    $first = callsFirst();

    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/calls/{$first->publicId()}/reject")->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->actingAs($admin)->postJson("{$this->api}/inbox/calls/{$first->publicId()}/reject")->assertStatus(409)->assertJsonPath('reason', 'ended');
    expect($first->fresh()->rejected_by)->toBe($this->owner->id)->and(array_column(callsSent('calls'), 'action'))->toBe(['reject']);

    $this->travel(1)->minutes();
    callsHook($this, callsConnect('wacid.2'))->assertOk();
    $second = Call::withoutWorkspaceScope()->where('provider_call_id', 'wacid.2')->firstOrFail();
    $url = "{$this->api}/inbox/calls/{$second->publicId()}";
    $this->actingAs($this->owner)->postJson("{$url}/answer", ['sdp' => CALLS_ANSWER])->assertOk();
    $this->travel(90)->seconds();
    $this->actingAs($admin)->postJson("{$url}/hangup")->assertStatus(409)->assertJsonPath('reason', 'not_yours');
    $this->actingAs($this->owner)->postJson("{$url}/hangup")->assertOk()->assertJsonPath('data.status', 'completed');

    expect($second->fresh()->duration_seconds)->toBe(90)->and($second->fresh()->end_reason)->toBe('agent')
        ->and(array_column(callsSent('calls'), 'action'))->toBe(['reject', 'pre_accept', 'accept', 'terminate']);
    callsNothingRecorded();
});

it('activar las llamadas manda el horario, los festivos y el buzón apagado; sin el límite de 2.000 no deja', function () {
    ($this->in)(function () {
        CallingAccount::remember($this->wa, ['enabled' => false]);
        $this->wa->forceFill(['messaging_limit_tier' => 'TIER_250'])->save();
    });
    $url = "{$this->api}/channels/{$this->wa->publicId()}/calling";

    $show = $this->actingAs($this->owner)->getJson($url)->assertOk();
    expect($show->json('data.enabled'))->toBeFalse()->and($show->json('data.ready'))->toBeFalse()
        ->and(collect($show->json('data.requirements'))->firstWhere('key', 'limit')['state'])->toBe('missing')
        ->and($show->json('data.meta_status'))->toBe('DISABLED');
    $this->actingAs($this->owner)->putJson($url, ['enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('requirements');
    expect(callsSent('settings'))->toBe([]);

    ($this->in)(fn () => $this->wa->forceFill(['messaging_limit_tier' => 'TIER_2K'])->save());
    $this->actingAs($this->owner)->putJson($url, ['enabled' => true, 'show_icon' => true])->assertOk()->assertJsonPath('data.enabled', true);

    $calling = callsSent('settings')[0]['calling'];
    expect($calling['status'])->toBe('ENABLED')
        ->and($calling['call_icon_visibility'])->toBe('DEFAULT')
        ->and($calling['callback_permission_status'])->toBe('ENABLED')
        ->and($calling['voicemail'])->toBe(['status' => 'DISABLED'])
        ->and($calling['call_hours']['timezone_id'])->toBe('America/Bogota')
        ->and($calling['call_hours']['weekly_operating_hours'])->toHaveCount(5)
        ->and($calling['call_hours']['weekly_operating_hours'][0])->toBe(['day_of_week' => 'MONDAY', 'open_time' => '0800', 'close_time' => '1800'])
        ->and($calling['call_hours']['holiday_schedule'][0]['date'] > '2026-11-17')->toBeTrue()
        ->and($calling['call_hours']['holiday_schedule'][0]['start_time'])->toBe('0000');
    expect(($this->in)(fn () => AuditLog::query()->where('action', 'channel.calling_saved')->count()))->toBe(1);

    // Cambiar el horario de Tu negocio lo vuelve a mandar.
    $week = ['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-18:00', 'sat' => '09:00-13:00', 'sun' => null, 'closed_holidays' => true];
    $this->actingAs($this->owner)->patchJson($this->api, ['business_hours' => $week])->assertOk();
    $sent = callsSent('settings');
    expect($sent)->toHaveCount(2)->and($sent[1]['calling']['call_hours']['weekly_operating_hours'])->toHaveCount(6);

    // Apagar: Meta lo deja apagado y el buzón sigue apagado.
    $this->actingAs($this->owner)->putJson($url, ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
    expect(callsSent('settings')[2]['calling'])->toBe(['status' => 'DISABLED', 'voicemail' => ['status' => 'DISABLED']]);
    callsNothingRecorded();

    // Solo quien administra el espacio de trabajo.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->getJson($url)->assertForbidden();
});

it('si Meta no acepta los ajustes, el número queda sin llamadas y se dice por qué', function () {
    ($this->in)(fn () => CallingAccount::remember($this->wa, ['enabled' => false]));
    $this->metaError = 'Calling is not available for this phone number';
    $url = "{$this->api}/channels/{$this->wa->publicId()}/calling";

    $this->actingAs($this->owner)->putJson($url, ['enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('meta');

    $saved = CallingAccount::of($this->wa->fresh());
    expect($saved['enabled'])->toBeFalse()->and($saved['last_error']['message'])->toContain('Calling is not available');
});

it('los requisitos y lo que se manda a Meta, en unidades', function () {
    expect(CallingRequirements::limitOf('TIER_250'))->toBe(250)
        ->and(CallingRequirements::limitOf('TIER_2K'))->toBe(2000)
        ->and(CallingRequirements::limitOf('TIER_100K'))->toBe(100000)
        ->and(CallingRequirements::limitOf('TIER_UNLIMITED'))->toBe(PHP_INT_MAX)
        ->and(CallingRequirements::limitOf(null))->toBeNull()
        ->and(CallingRequirements::limitOf('raro'))->toBeNull();

    $accept = MetaCalling::payload('wacid.9', 'accept', CALLS_ANSWER);
    expect($accept['recording'])->toBe(['status' => 'DISABLED'])->and($accept['transcription'])->toBe(['status' => 'DISABLED'])
        ->and(MetaCalling::payload('wacid.9', 'pre_accept', CALLS_ANSWER))->not->toHaveKey('recording')
        ->and(MetaCalling::payload('wacid.9', 'reject'))->toBe(['messaging_product' => 'whatsapp', 'call_id' => 'wacid.9', 'action' => 'reject'])
        ->and(fn () => MetaCalling::payload('wacid.9', 'accept'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => MetaCalling::payload('wacid.9', 'record'))->toThrow(InvalidArgumentException::class);
});

it('las cifras: recibidas, contestadas, perdidas y por persona, en la bandeja y en sus métricas', function () {
    callsOnline($this, $this->owner->id);
    callsHook($this, callsConnect('wacid.1'))->assertOk();
    $call = callsFirst();
    $this->travel(5)->seconds();
    $this->actingAs($this->owner)->postJson("{$this->api}/inbox/calls/{$call->publicId()}/answer", ['sdp' => CALLS_ANSWER])->assertOk();
    $this->travel(2)->minutes();
    callsHook($this, callsTerminate('wacid.1', 'COMPLETED', 120))->assertOk();
    callsHook($this, callsConnect('wacid.2'))->assertOk();
    callsHook($this, callsTerminate('wacid.2'))->assertOk();

    $stats = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/calls/stats?days=7")->assertOk()->json('data');
    expect($stats)->toMatchArray(['received' => 2, 'answered' => 1, 'missed' => 1, 'missed_rate' => 0.5, 'answer_seconds' => 5, 'duration_seconds' => 120, 'talk_seconds' => 120])
        ->and($stats['by_person'][0])->toMatchArray(['id' => $this->owner->publicId(), 'answered' => 1, 'answer_seconds' => 5])
        ->and($stats['by_day'][0])->toMatchArray(['date' => '2026-11-17', 'received' => 2, 'answered' => 1, 'missed' => 1]);

    $metrics = ($this->in)(fn () => app(InboxMetrics::class)->handle($this->ws, 7));
    expect($metrics['calls']['received'])->toBe(2);
    config(['igr-messaging.meta.calls.enabled' => false]);
    expect(($this->in)(fn () => app(InboxMetrics::class)->handle($this->ws, 7))['calls'])->toBeNull();
});

it('exportar, fusionar y borrar los datos de una persona incluyen sus llamadas', function () {
    callsHook($this, callsConnect())->assertOk(); // perdida: nadie disponible
    expect(Call::withoutWorkspaceScope()->count())->toBe(1);

    $export = ($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $this->contact));
    expect($export['calls'])->toHaveCount(1)->and($export['calls'][0])->toMatchArray(['direction' => 'in', 'status' => 'missed', 'end_reason' => 'no_one_available'])
        ->and(json_encode($export['calls']))->not->toContain('v=0');

    $counts = ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact));
    expect($counts['calls'])->toBe(1)->and(Call::withoutWorkspaceScope()->count())->toBe(0);
});

it('la recomendación de llamadas perdidas sale cuando sube la parte perdida', function () {
    $insert = function (int $daysAgo, bool $answered, ?string $reason = null) {
        $at = now()->subDays($daysAgo);
        DB::table('calls')->insert([
            'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id,
            'contact_id' => $this->contact->id, 'provider_call_id' => 'wacid.'.Str::random(10), 'direction' => 'in',
            'status' => $answered ? 'completed' : 'missed', 'started_at' => $at, 'answered_at' => $answered ? $at : null,
            'ended_at' => $at, 'duration_seconds' => $answered ? 60 : null, 'end_reason' => $answered ? 'customer' : $reason,
            'answered_by' => $answered ? $this->owner->id : null, 'created_at' => $at, 'updated_at' => $at,
        ]);
    };
    foreach (range(1, 10) as $i) {
        $insert(10 + $i, $i !== 1, 'timeout'); // 4 semanas antes: 1 de 10 perdida
    }
    foreach (range(1, 6) as $i) {
        $insert($i, $i > 4, 'out_of_hours'); // esta semana: 4 de 6 perdidas
    }

    $found = ($this->in)(fn () => app(MissedCallsDetector::class)->detect($this->ws, CarbonImmutable::now()));
    expect($found)->toHaveCount(1)
        ->and($found[0]->facts)->toMatchArray(['calls' => 6, 'missed' => 4, 'base_calls' => 10, 'base_missed' => 1, 'reasons' => ['out_of_hours' => 4]])
        ->and($found[0]->action['to'])->toBe('ajustes')
        ->and($found[0]->severity)->toBe('warning');

    config(['igr-messaging.meta.calls.enabled' => false]);
    expect(($this->in)(fn () => app(MissedCallsDetector::class)->detect($this->ws, CarbonImmutable::now())))->toBe([]);
});
