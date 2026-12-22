<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Actions\ConnectWhatsAppNumber;
use App\Domain\Messaging\Calls\Support\OutboundCalls;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppRestriction;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Meta restringe, suspende o devuelve una cuenta de WhatsApp (0.77.0, cumplimiento.md §5): se guarda lo que no puede hacer y hasta
 * cuándo, se frena solo eso (iniciar conversaciones no es responder), se avisa una vez y se quita al vencer o cuando Meta lo dice.
 * Forma del aviso: https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/account_update
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Mail::fake();
    $this->canSend = null; // sin respuesta de Meta sobre la salud
    $this->sends = 0;
    Http::fake(['graph.test/*' => function (HttpRequest $r) {
        if (str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages')) {
            return Http::response(['messages' => [['id' => 'wamid.R'.++$this->sends]]]);
        }
        if (str_contains($r->url(), 'health_status')) {
            return $this->canSend === null ? Http::response(['error' => ['code' => 2, 'message' => 'x']], 500) : Http::response(['health_status' => ['can_send_message' => $this->canSend]]);
        }

        return Http::response(['success' => true, 'data' => [], 'display_phone_number' => '+57 300 0000000', 'verified_name' => 'Tienda', 'quality_rating' => 'GREEN', 'platform_type' => 'CLOUD_API', 'status' => 'CONNECTED', 'id' => '1111']);
    }]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    $this->notify = function (array $value, int $times = 1, string $waba = '2222'): void {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $waba, 'time' => now()->getTimestamp(), 'changes' => [['field' => 'account_update', 'value' => $value]]]]]);
        foreach (range(1, $times) as $_) {
            $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();
        }
    };
    $this->template = fn (string $key) => ($this->in)(function () use ($key) {
        $phone = '+57310555'.str_pad((string) (crc32($key) % 10000), 4, '0', STR_PAD_LEFT);
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $key, 'country' => 'CO', 'phone' => $phone, 'phone_bidx' => BlindIndex::phone($this->ws->id, $phone)]);

        return Message::query()->findOrFail(app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $contact->id, Channel::WhatsApp, MessageKind::Utility, 'system', templateId: 'tpl_wa', idempotencyKey: $key))->messageId);
    });
    $this->reply = fn () => ($this->in)(function () {
        Conversation::query()->firstOrCreate(['channel_account_id' => $this->wa->id, 'contact_id' => $this->contact->id], ['workspace_id' => $this->ws->id, 'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addDay()]);

        return Message::query()->findOrFail(app(MessageDispatcher::class)->dispatch(new OutboundMessage($this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Service, 'inbox', context: ['text' => 'Hola, con gusto'], channelAccountId: $this->wa->id))->messageId);
    });
    $this->mails = fn (string $state) => Mail::sent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->state === $state)->count();
});

function restrictionInfo(string $type, ?int $expiration): array
{
    return ['event' => 'ACCOUNT_RESTRICTION', 'restriction_info' => [array_filter(['restriction_type' => $type, 'expiration' => $expiration])]];
}

it('si no puede iniciar conversaciones, las plantillas esperan y las respuestas salen; al vencer se quita sola', function () {
    ($this->notify)(restrictionInfo('RESTRICTED_BIZ_INITIATED_MESSAGING', now()->addHours(20)->getTimestamp()), times: 2);
    expect(WhatsAppRestriction::blocks($this->wa->refresh(), 'start'))->toBeTrue()->and(WhatsAppRestriction::blocks($this->wa, 'reply'))->toBeFalse()
        ->and(($this->mails)('restricted'))->toBe(1); // Meta repitió el aviso
    $waiting = ($this->template)('promo');
    expect($waiting)->status->toBe('deferred')->policy_reason->toBe('channel_restricted')->and(($this->reply)()->status)->toBe('sent')->and($this->sends)->toBe(1);

    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/channels")->assertOk()->json('data'))->firstWhere('provider', 'meta_cloud');
    expect($row['restriction'])->toMatchArray(['start' => true, 'reply' => false])->and($row['restriction']['message'])->toContain('iniciar conversaciones hasta el 18 de noviembre');
    $this->actingAs($this->owner)->getJson("{$this->api}/connections/alerts")->assertJsonPath('data.0.state', 'restricted');

    $this->travel(20)->hours();
    $this->artisan('igr:whatsapp:numbers')->assertSuccessful();
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect($this->wa->refresh()->restriction)->toBeNull()->and($waiting->refresh()->status)->toBe('sent')->and(($this->mails)('restricted_ok'))->toBe(1);
    expect(DB::table('audit_logs')->whereIn('action', ['channel.restricted', 'channel.restriction_lifted'])->count())->toBe(2);
});

it('suspendida no sale nada, y quien escribe en el chat ve el motivo; Meta la devuelve y vuelve a enviar', function () {
    ($this->notify)(['event' => 'DISABLED_UPDATE', 'ban_info' => ['waba_ban_state' => 'DISABLE', 'waba_ban_date' => 'November 17, 2026']]);
    $reply = ($this->reply)();
    expect($reply)->status->toBe('failed')->error_code->toBe('channel_restricted')->and($reply->failed_reason)->toContain('Meta suspendió')->and($this->sends)->toBe(0);
    ($this->notify)(['event' => 'DISABLED_UPDATE', 'ban_info' => ['waba_ban_state' => 'REINSTATE']]);
    expect($this->wa->refresh()->restriction)->toBeNull()->and(($this->mails)('restricted_ok'))->toBe(1);
});

it('una infracción y una suspensión anunciada avisan sin frenar nada; el aviso de otra cuenta no toca este número', function () {
    ($this->notify)(['event' => 'ACCOUNT_VIOLATION', 'violation_info' => ['violation_type' => 'ADULT']]);
    expect($this->wa->refresh()->restriction)->not->toBeNull()->and(json_encode($this->wa->restriction))->not->toContain('ADULT')->and(($this->template)('uno')->status)->toBe('sent');
    ($this->notify)(['event' => 'DISABLED_UPDATE', 'ban_info' => ['waba_ban_state' => 'SCHEDULE_FOR_DISABLE']]);
    expect(($this->template)('dos')->status)->toBe('sent')->and(($this->mails)('restricted'))->toBe(2);
    ($this->notify)(restrictionInfo('RESTRICTED_BIZ_INITIATED_MESSAGING', null), waba: '9999');
    expect(WhatsAppRestriction::blocks($this->wa->refresh(), 'start'))->toBeFalse();
});

it('«Comprobar conexión» quita la suspensión que Meta ya levantó y deja la que sigue', function () {
    ($this->notify)(['event' => 'DISABLED_UPDATE', 'ban_info' => ['waba_ban_state' => 'DISABLE']]);
    $sync = fn () => $this->actingAs($this->owner)->postJson("{$this->api}/channels/{$this->wa->publicId()}/sync")->assertOk();
    $sync(); // sin respuesta de Meta: no se supone nada
    $this->canSend = 'BLOCKED';
    $sync();
    expect($this->wa->refresh()->restriction)->not->toBeNull();
    $this->canSend = 'LIMITED';
    $sync()->assertJsonPath('data.restriction', null);
    expect($this->wa->refresh()->restriction)->toBeNull();
});

it('al volver a conectar, lo que no tiene fecha se quita si Meta no dice que sigue bloqueada', function (?string $health, bool $stays) {
    $blocks = ['start' => null, 'reply' => null, 'calls' => null];
    $this->wa->forceFill(['restriction' => ['event' => 'DISABLED_UPDATE', 'blocks' => $blocks, 'at' => now()->subDays(9)->getTimestamp()], 'status' => 'disconnected', 'is_default' => false])->save();
    $this->canSend = $health;
    $connect = fn () => ($this->in)(fn () => app(ConnectWhatsAppNumber::class)->handle(['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-otro'], null));
    expect($connect()->id)->toBe($this->wa->id)->and($this->wa->refresh()->restriction !== null)->toBe($stays);
    // Lo que tiene fecha se respeta aunque Meta no conteste.
    $this->wa->forceFill(['restriction' => ['event' => 'ACCOUNT_RESTRICTION', 'blocks' => ['start' => now()->addDays(2)->getTimestamp()], 'at' => now()->getTimestamp()], 'status' => 'disconnected'])->save();
    $this->canSend = null;
    $connect();
    expect(WhatsAppRestriction::blocks($this->wa->refresh(), 'start'))->toBeTrue();
})->with(['Meta no contesta' => [null, false], 'ya puede enviar' => ['AVAILABLE', false], 'sigue bloqueada' => ['BLOCKED', true]]);

it('si Meta le prohibió llamar, el chat lo dice en vez de intentarlo; los mensajes siguen', function () {
    config(['igr-messaging.meta.calls.enabled' => true]);
    $this->wa->mergeConfig(['calling' => ['enabled' => true]]);
    $this->wa->save();
    $why = fn () => ($this->in)(fn () => OutboundCalls::blocker($this->wa->refresh(), new Conversation(['workspace_id' => $this->ws->id]), '+573105550001', null)['reason'] ?? null);
    expect($why())->toBe('no_permission');
    ($this->notify)(restrictionInfo('RESTRICTED_BUSINESS_INITIATED_CALLING', now()->addDays(3)->getTimestamp()));
    expect($why())->toBe('restricted')->and(($this->template)('llamadas')->status)->toBe('sent');
    $this->travel(4)->days();
    expect($why())->toBe('no_permission');
});
