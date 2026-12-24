<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El dueño cambia de celular o reinstala WhatsApp Business (0.75.0): Meta manda `ACCOUNT_OFFBOARDED` y, casi siempre en
 * minutos, `ACCOUNT_RECONNECTED`. El número no se desconecta: recibe, los envíos esperan y vuelve solo.
 * https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/reconnect-offboarded-coexistence-clients/
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Mail::fake();
    $this->platform = 'ON_PREMISE';
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/subscribed_apps') => Http::response(['success' => true, 'data' => [['whatsapp_business_api_data' => ['id' => '1']]]]),
            str_ends_with($path, '/messages') => Http::response(['messages' => [['id' => 'wamid.OUT1']]]),
            default => Http::response(['platform_type' => $this->platform, 'status' => 'CONNECTED', 'id' => '1111']),
        };
    }]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/** `account_update` como lo manda Meta: la cuenta es `entry.id` y el aviso solo trae `event`. */
function wrcUpdate($test, string $event, ?int $time = null, string $waba = '2222')
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $waba, 'time' => $time ?? now()->getTimestamp(),
        'changes' => [['field' => 'account_update', 'value' => ['event' => $event]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body);
}

function wrcInbound($test, string $id)
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'metadata' => ['phone_number_id' => '1111'], 'messages' => [['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola']]],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body);
}

it('mientras Meta lo reconecta recibe, guarda los envíos y sigue siendo el principal; al volver salen solos', function () {
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED')->assertOk();
    $wa = $this->wa->refresh();
    expect($wa->status)->toBe('reconnecting')->and($wa->is_default)->toBeTrue()->and($wa->isConnected())->toBeTrue()->and($wa->isActive())->toBeFalse();

    wrcInbound($this, 'wamid.IN1')->assertOk();
    expect(($this->in)(fn () => Message::query()->where('direction', 'in')->count()))->toBe(1);

    $sent = ($this->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Service, 'inbox',
        context: ['text' => 'Hola Ana, sí tenemos'], idempotencyKey: 'k1')));
    expect($sent->status)->toBe('queued');
    $message = fn () => ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect($message()->status)->toBe('deferred')->and($message()->policy_reason)->toBe('channel_reconnecting');
    Http::assertNotSent(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages'));

    // No se avisa: casi siempre vuelve en minutos. La tarjeta sí lo dice.
    Mail::assertNothingSent();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->json('data'))->toBe([])
        ->and(collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->json('data'))->firstWhere('channel', 'whatsapp')['status'] ?? null)->toBe('reconnecting');

    $this->travel(4)->minutes();
    wrcUpdate($this, 'ACCOUNT_RECONNECTED')->assertOk();
    $wa = $this->wa->refresh();
    expect($wa->status)->toBe('active')->and($wa->is_default)->toBeTrue()->and($wa->reconnectingSince())->toBeNull();
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/2222/subscribed_apps'));
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($message()->status)->toBe('sent');
    expect(DB::table('audit_logs')->whereIn('action', ['channel.reconnecting', 'channel.reconnected'])->orderBy('id')->pluck('action')->all())->toBe(['channel.reconnecting', 'channel.reconnected']);
});

it('un aviso viejo que llega después de reconectar no lo vuelve a sacar, y uno repetido no cuenta dos veces', function () {
    $start = now()->getTimestamp();
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED', $start)->assertOk();
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED', $start)->assertOk();
    wrcUpdate($this, 'ACCOUNT_RECONNECTED', $start + 60)->assertOk();
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED', $start)->assertOk();
    expect($this->wa->refresh()->status)->toBe('active')
        ->and(DB::table('audit_logs')->where('action', 'channel.reconnecting')->count())->toBe(1);
});

it('un número en pausa sigue en pausa cuando Meta lo reconecta, y prenderlo antes de tiempo lo deja esperando', function () {
    $this->wa->forceFill(['status' => 'paused'])->save();
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED')->assertOk();
    expect($this->wa->refresh()->status)->toBe('paused')->and($this->wa->reconnectingSince())->not->toBeNull();
    $this->actingAs($this->owner)->patchJson("{$this->api}/channels/{$this->wa->publicId()}", ['status' => 'active'])->assertOk();
    expect($this->wa->refresh()->status)->toBe('reconnecting');

    $this->wa->forceFill(['status' => 'paused'])->save();
    wrcUpdate($this, 'ACCOUNT_RECONNECTED')->assertOk();
    expect($this->wa->refresh()->status)->toBe('paused')->and($this->wa->reconnectingSince())->toBeNull();
});

it('al dueño se le avisa una sola vez y solo si pasan varias horas; si se perdió el aviso de Meta, el hub se entera solo', function () {
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED')->assertOk();
    $this->travel(2)->hours();
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    Mail::assertNothingSent();

    $this->travel(5)->hours();
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    Mail::assertSent(ConnectionAlertMail::class, 1);
    Mail::assertSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->state === 'reconnecting' && $m->hasTo($this->owner->email));
    expect($this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->json('data.0.state'))->toBe('reconnecting');

    // Meta ya lo tiene en la API, pero su aviso no llegó.
    $this->platform = 'CLOUD_API';
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    expect($this->wa->refresh()->status)->toBe('active')
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->json('data'))->toBe([]);
});

it('si no vuelve en un día, los envíos dejan de esperar y dicen por qué', function () {
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED')->assertOk();
    ($this->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Utility, 'system',
        templateId: 'tpl_wa', idempotencyKey: 'k1')));
    $message = ($this->in)(fn () => Message::query()->where('direction', 'out')->sole());
    expect($message->status)->toBe('deferred');

    $this->travel(25)->hours();
    ($this->in)(fn () => Message::query()->whereKey($message->id)->update(['status' => 'queued', 'deferred_until' => null]));
    SendMessageJob::dispatchSync($this->ws->id, $message->id);
    expect(($this->in)(fn () => $message->refresh()->only(['status', 'error_code', 'policy_reason'])))->toMatchArray(['status' => 'failed']);
    $denied = ($this->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Utility, 'system',
        templateId: 'tpl_wa', idempotencyKey: 'k2')));
    expect($denied->status)->toBe('denied')->and($denied->reason)->toBe('channel_unavailable');
});

it('quitar el permiso de la app sí lo desconecta, y el aviso de una cuenta no toca el número de otro negocio', function () {
    $other = $this->userWith2fa();
    $wsB = $this->workspaceFor($other, 'Ferretería B');
    $waB = app(CurrentWorkspace::class)->run($wsB, fn () => ChannelAccount::query()->create(['workspace_id' => $wsB->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp B',
        'status' => 'active', 'is_default' => true, 'external_id' => '3333', 'config' => ['waba_id' => '4444', 'phone_number_id' => '3333', 'access_token' => 'EAAB-b']]));
    wrcUpdate($this, 'ACCOUNT_OFFBOARDED')->assertOk();
    expect($this->wa->refresh()->status)->toBe('reconnecting')->and($waB->refresh()->status)->toBe('active');
    wrcUpdate($this, 'PARTNER_REMOVED', waba: '4444')->assertOk();
    expect($waB->refresh()->status)->toBe('disconnected');
});
