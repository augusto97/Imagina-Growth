<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSignature;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Un número de Imagina Whats que se desvincula (0.77.0, modulos.md M07): se revisa cada cinco minutos, se avisa, se vuelve a
 * vincular con el QR o el código sin salir de aquí y, al volver, entra lo que escribieron los clientes sin repetirlo y sin
 * despertar a la IA ni a las automatizaciones con lo viejo. Todo con respuestas simuladas.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    config(['igr-messaging.imagina_whats.url' => 'https://whats.test']);
    Mail::fake();
    Log::spy();
    $this->iw = new ArrayObject(['number' => ['id' => 7, 'phone' => '+573105550000', 'status' => 'connected', 'is_enabled' => true], 'messages' => [], 'me' => null, 'repair' => null, 'send' => null,
        'webhooks' => [['id' => 31, 'url' => '', 'is_active' => true]], 'calls' => []]);
    $iw = $this->iw;
    Http::fake(['whats.test/*' => function (HttpRequest $r) use ($iw) {
        $path = substr((string) parse_url($r->url(), PHP_URL_PATH), strlen('/api/v1'));
        $iw['calls'] = [...$iw['calls'], $r->method().' '.$path];
        if ($path === '/messages') {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $rows = array_values(array_filter($iw['messages'], fn (array $m) => CarbonImmutable::parse($m['created_at'])->greaterThanOrEqualTo(CarbonImmutable::parse((string) $q['since']))));
            $from = (int) ($q['cursor'] ?? 0);

            return Http::response(['data' => array_slice($rows, $from, 2), 'meta' => ['next_cursor' => count($rows) > $from + 2 ? (string) ($from + 2) : null]]);
        }

        return match (true) {
            $path === '/whatsapp/accounts/7' => $iw['me'] ?? Http::response(['data' => $iw['number']]),
            $path === '/whatsapp/accounts/7/repair' => $iw['repair'] ?? Http::response(['data' => ['id' => 7, 'status' => 'pending_pair']], 202),
            $path === '/webhooks' => Http::response(['data' => $iw['webhooks']]),
            $path === '/messages/whatsapp' => $iw['send'] ?? Http::response(['data' => ['id' => 501 + count($iw['calls']), 'status' => 'queued']], 202),
            default => Http::response(['data' => ['id' => 31, 'secret' => 'sec-iw']]),
        };
    }]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active',
        'external_id' => '7', 'identity' => '+573105550000', 'config' => ['api_key' => 'iw-clave-de-prueba', 'wa_account_id' => '7', 'webhook_id' => '31', 'webhook_secret' => 'sec-iw']]));
    $this->iw['webhooks'] = [['id' => 31, 'url' => 'https://go.test/webhooks/imagina-whats/'.$this->account->publicId(), 'is_active' => true]];
    $this->account->forceFill(['created_at' => now()->subMonth()])->save();
    $this->relink = "/api/w/{$this->ws->publicId()}/channels/{$this->account->publicId()}/relink";
    $this->check = fn () => $this->artisan('igr:imagina-whats:check')->assertSuccessful();
    $this->mails = fn (string $state) => Mail::sent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->state === $state)->count();
});

/** Un entrante de Imagina Whats. */
function iwIn(int $id, string $body, CarbonImmutable $at, string $from = '+573001234567'): array
{
    return ['id' => $id, 'channel' => 'wa', 'direction' => 'in', 'from' => $from, 'to' => '+573105550000', 'body' => $body, 'type' => 'text', 'status' => 'received', 'attachments' => [], 'created_at' => $at->toIso8601String()];
}

function iwHook($test, array $payload): void
{
    $body = json_encode(['event' => 'wa.message.received', 'payload' => $payload, 'id' => (string) Str::uuid(), 'sent_at' => now()->toIso8601String()]);
    $test->call('POST', '/webhooks/imagina-whats/'.$test->account->publicId(), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_SIGNATURE' => ImaginaWhatsSignature::sign($body, 'sec-iw')], $body)->assertOk();
}

it('el celular desvinculado se nota en la siguiente vuelta: con problemas, un aviso y lo automático espera; al volver sale', function () {
    ($this->check)();
    expect($this->account->refresh()->problem)->toBeNull();
    $this->iw['number'] = ['status' => 'logged_out'] + $this->iw['number'];
    ($this->check)();
    ($this->check)();
    expect($this->account->refresh())->problem->toBe(ChannelFault::PHONE)->status->toBe('active')->and(($this->mails)('problem'))->toBe(1);
    $row = collect($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/channels")->json('data'))->firstWhere('provider', 'imagina_whats');
    expect($row['problem'])->toMatchArray(['code' => 'phone', 'action' => 'link']);

    $this->iw['number'] = ['status' => 'connected'] + $this->iw['number'];
    ($this->check)();
    ($this->check)();
    expect($this->account->refresh()->problem)->toBeNull()->and(($this->mails)('problem_ok'))->toBe(1);
});

it('un corte de internet del celular cuenta a la segunda vuelta; que Imagina Whats no conteste no cuenta; la clave borrada sí', function () {
    $this->iw['me'] = Http::response(['error' => ['code' => 'server_error']], 503);
    ($this->check)();
    expect($this->account->refresh()->problem)->toBeNull();
    $this->iw['me'] = null;
    $this->iw['number'] = ['status' => 'disconnected'] + $this->iw['number'];
    ($this->check)();
    expect($this->account->refresh()->problem)->toBeNull();
    ($this->check)();
    expect($this->account->refresh()->problem)->toBe(ChannelFault::PHONE);
    $this->iw['me'] = Http::response(['error' => ['code' => 'unauthenticated', 'message' => 'x']], 401);
    ($this->check)();
    expect($this->account->refresh()->problem)->toBe(ChannelFault::AUTH);
});

it('«Comprobar conexión» también lo anota y lo limpia', function () {
    $sync = fn () => $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/channels/{$this->account->publicId()}/sync")->assertOk();
    $this->iw['number'] = ['status' => 'banned'] + $this->iw['number'];
    $sync()->assertJsonPath('data.problem.code', 'banned');
    $this->iw['number'] = ['status' => 'connected'] + $this->iw['number'];
    $sync()->assertJsonPath('data.problem', null);
    expect(($this->mails)('problem_ok'))->toBe(1);
});

it('muestra el QR o el código para volver a vincularlo y, al conectar, queda bien', function () {
    $this->iw['number'] = ['status' => 'logged_out'] + $this->iw['number'];
    ($this->check)();
    $this->actingAs($this->owner)->postJson($this->relink, ['method' => 'qr'])->assertOk()->assertJsonPath('data.state', 'waiting');
    $this->iw['number'] = ['status' => 'pending_pair', 'meta' => ['last_qr_image_base64' => 'aVZCT1J3MEtHZ28=']] + $this->iw['number'];
    $this->actingAs($this->owner)->getJson($this->relink)->assertOk()->assertJsonPath('data.qr', 'data:image/png;base64,aVZCT1J3MEtHZ28=')->assertJsonPath('data.failed', false);
    $this->actingAs($this->owner)->postJson($this->relink, ['method' => 'code'])->assertOk();
    expect(Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/repair'))->last()[0]->data())->toBe(['login_method' => 'pairing_code', 'phone' => '+573105550000']);
    $this->iw['number'] = ['status' => 'pending_pair', 'meta' => ['pairing_code' => 'ABCD-1234', 'last_qr_image_base64' => '"><script>']] + $this->iw['number'];
    $this->actingAs($this->owner)->getJson($this->relink)->assertJsonPath('data.code', 'ABCD-1234')->assertJsonPath('data.qr', null);

    $this->iw['number'] = ['status' => 'connected'] + $this->iw['number'];
    $this->actingAs($this->owner)->getJson($this->relink)->assertJsonPath('data.state', 'connected');
    expect($this->account->refresh()->problem)->toBeNull();
    // Ni el código, ni la clave, ni el teléfono quedan en la auditoría.
    expect(DB::table('audit_logs')->where('action', 'channel.relink_started')->pluck('changes')->implode(' '))->toContain('qr')->not->toContain('ABCD')->not->toContain('573105550000')->not->toContain('iw-clave');
});

it('sin el permiso dice qué hacer en Imagina Whats; solo quien administra, y nunca el número de otro negocio', function () {
    $this->iw['repair'] = Http::response(['error' => ['code' => 'missing_ability', 'message' => 'x', 'details' => ['ability' => 'wa.accounts.manage']]], 403);
    $this->actingAs($this->owner)->postJson($this->relink, ['method' => 'qr'])->assertOk()->assertJson(['data' => ['state' => 'no_permission', 'url' => 'https://whats.test']]);
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent, true))->postJson($this->relink, ['method' => 'qr'])->assertForbidden();
    $owner = $this->userWith2fa();
    $other = $this->workspaceFor($owner, 'Otro negocio');
    $this->actingAs($owner)->postJson("/api/w/{$other->publicId()}/channels/{$this->account->publicId()}/relink", ['method' => 'qr'])->assertNotFound();
    $this->actingAs($owner)->getJson("/api/w/{$other->publicId()}/channels/{$this->account->publicId()}/relink")->assertNotFound();
});

it('al volver trae lo que escribieron durante la caída, sin repetir, con su hora y sin despertar a nadie con lo viejo', function () {
    $now = CarbonImmutable::now();
    iwHook($this, iwIn(9000, 'Antes de la caída', $now));
    ($this->check)();
    $this->iw['number'] = ['status' => 'logged_out'] + $this->iw['number'];
    $this->travel(5)->minutes();
    ($this->check)();
    // Estuvo caído cinco horas: tres mensajes, del más nuevo al más viejo como los da Imagina Whats, y uno que ya estaba.
    $this->travelTo($now->addHours(5));
    $this->iw['messages'] = [iwIn(9003, '¿Hola?', $now->addHours(4)->addMinutes(35)), iwIn(9002, '¿Tienen en azul?', $now->addHours(2)), iwIn(9001, 'Hola, ¿cuánto vale?', $now->addHour(), '+573119998877'), iwIn(9000, 'Antes de la caída', $now)];
    $this->iw['number'] = ['status' => 'connected'] + $this->iw['number'];
    $woke = [];
    Event::listen(InboundMessageReceived::class, function (InboundMessageReceived $e) use (&$woke) {
        $woke[] = Message::withoutWorkspaceScope()->whereKey($e->messageId)->value('provider_message_id');
    });
    ($this->check)();
    ($this->check)();
    $rows = ($this->in)(fn () => Message::query()->where('direction', 'in')->orderBy('created_at')->get());
    expect($rows->pluck('provider_message_id')->all())->toBe(['9000', '9001', '9002', '9003'])
        ->and($rows[2]->created_at->equalTo($now->addHours(2)))->toBeTrue()->and($rows[2]->payload['late'] ?? false)->toBeTrue();
    // Solo el de hace 25 minutos avisa como siempre; los de hace horas entran callados.
    expect($woke)->toBe(['9003']);
    $chat = ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole());
    expect($chat->unread_count)->toBe(3)->and($chat->awaiting_since)->not->toBeNull();
    // Y un aviso atrasado del mismo mensaje no lo repite.
    iwHook($this, iwIn(9002, '¿Tienen en azul?', $now->addHours(2)));
    expect(($this->in)(fn () => Message::query()->where('direction', 'in')->count()))->toBe(4);
});

it('lo reciente que solo se perdió en el aviso entra en la siguiente vuelta; lo de hace un momento espera su aviso', function () {
    $now = CarbonImmutable::now();
    ($this->check)();
    $this->iw['messages'] = [iwIn(9101, 'Recién escrito', $now->addMinutes(18)), iwIn(9100, 'Se perdió el aviso', $now->addMinutes(3))];
    $this->travelTo($now->addMinutes(20));
    ($this->check)();
    expect(($this->in)(fn () => Message::query()->where('direction', 'in')->pluck('provider_message_id')->all()))->toBe(['9100']);
});

it('vuelve a encender el aviso (webhook) si Imagina Whats lo apagó', function () {
    ($this->check)();
    expect(collect($this->iw['calls'])->filter(fn (string $c) => str_contains($c, '/toggle')))->toBeEmpty();
    $this->iw['webhooks'] = [['is_active' => false] + $this->iw['webhooks'][0]];
    ($this->check)();
    expect(collect($this->iw['calls'])->filter(fn (string $c) => $c === 'POST /webhooks/31/toggle'))->toHaveCount(1);
});

it('la baja que escribieron durante la caída se cumple aunque llegue tarde, sin contestar', function () {
    $this->account->forceFill(['inbound_synced_at' => now()->subHours(6)])->save();
    $this->iw['messages'] = [iwIn(9200, 'STOP', CarbonImmutable::now()->subHours(3))];
    ($this->check)();
    expect(($this->in)(fn () => Message::query()->where('direction', 'in')->count()))->toBe(1)
        ->and(($this->in)(fn () => Message::query()->where('direction', 'out')->count()))->toBe(0)
        ->and(DB::table('contact_consents')->where('contact_id', $this->contact->id)->where('channel', 'whatsapp')->value('status'))->toBe('revoked');
});

it('un aviso de hace horas entra callado y uno de ahora no', function () {
    Event::fake([InboundMessageReceived::class]);
    iwHook($this, iwIn(9300, 'De anoche', CarbonImmutable::now()->subHours(9)));
    Event::assertNotDispatched(InboundMessageReceived::class);
    iwHook($this, iwIn(9301, 'De ahora', CarbonImmutable::now()));
    Event::assertDispatchedTimes(InboundMessageReceived::class, 1);
});

it('un aviso automático espera al celular y sale una vez cuando vuelve', function () {
    $this->iw['number'] = ['status' => 'logged_out'] + $this->iw['number'];
    $this->iw['send'] = Http::response(['error' => ['code' => 'wa_account_unavailable', 'message' => 'x']], 409);
    $id = ($this->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Utility, 'system',
        channelAccountId: $this->account->id, context: ['text' => 'Tu cita es mañana.'])))->messageId;
    $message = fn () => ($this->in)(fn () => Message::query()->findOrFail($id));
    expect($message())->status->toBe('deferred')->policy_reason->toBe('channel_problem')->and($this->account->refresh()->problem)->toBe(ChannelFault::PHONE);

    $this->iw['send'] = null;
    $this->iw['number'] = ['status' => 'connected'] + $this->iw['number'];
    ($this->check)();
    Redis::connection()->del("ws:{$this->ws->id}:send:{$this->account->id}"); // un envío por segundo, con el reloj de verdad
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($message()->status)->toBe('sent');
    $sends = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages/whatsapp'))->values();
    // Dos intentos con claves distintas: con la misma, Imagina Whats devolvería durante un día el rechazo guardado.
    expect($sends)->toHaveCount(2)->and($sends[0][0]->header('Idempotency-Key'))->not->toBe($sends[1][0]->header('Idempotency-Key'));
});
