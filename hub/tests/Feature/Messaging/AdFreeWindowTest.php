<?php

use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * La ventana gratis de los anuncios de clic a WhatsApp (0.45.0): quien llega de un anuncio le da al negocio 24 h para
 * responder; si responde a tiempo, Meta no cobra los mensajes por `free_entry_hours` (7 días por defecto) desde esa respuesta.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Martes 17 de noviembre de 2026, 10:00 en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.REPLY'.uniqid()]]])]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
});

/** Un entrante por el webhook de Meta, desde un anuncio de clic a WhatsApp si `$ad`. */
function adInbound($test, string $id, bool $ad = true)
{
    $message = ['from' => '573001234567', 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => 'Hola, vi el anuncio']];
    if ($ad) {
        $message['referral'] = ['source_url' => 'https://fb.me/x', 'source_id' => '120000000001', 'source_type' => 'ad', 'ctwa_clid' => 'ARAkLk-clic'];
    }
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]], 'messages' => [$message],
    ]]]]]]);

    return $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body);
}

function adChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->where('channel_account_id', $test->wa->id)->firstOrFail());
}

/** Una respuesta del negocio en el chat (sale de verdad por el despachador y el job). */
function adReply($test, string $key, MessageKind $kind = MessageKind::Service): ?Message
{
    return ($test->in)(function () use ($test, $key, $kind) {
        $result = app(MessageDispatcher::class)->dispatch(new OutboundMessage(
            $test->ws->id, $test->contact->id, Channel::WhatsApp, $kind, 'inbox',
            sourceId: adChat($test)->id, context: ['text' => 'Hola Ana, ¿qué color buscas?'], idempotencyKey: $key, channelAccountId: $test->wa->id,
        ));

        return $result->messageId !== null ? Message::query()->find($result->messageId) : null;
    });
}

it('llega de un anuncio: responder dentro de 24 h abre la ventana gratis y esos mensajes cuestan 0', function () {
    adInbound($this, 'wamid.AD1')->assertOk();
    $chat = adChat($this);
    expect($chat->ad_entry_at?->getTimestamp())->toBe(now()->getTimestamp())
        ->and($chat->ad_free_until)->toBeNull()
        ->and(AdFreeWindow::state($chat))->toBe(['free_until' => null, 'reply_by' => now()->addHours(24)->toIso8601String(), 'hours' => 168]);

    // El panel del chat dice hasta cuándo responder.
    $panel = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$chat->publicId()}/panel")->assertOk();
    expect($panel->json('origin.ad'))->toBeTrue()
        ->and($panel->json('origin.ad_window.reply_by'))->toBe(now()->addHours(24)->toIso8601String());

    // La primera respuesta, a las 3 horas: gratis, y abre 7 días desde que sale.
    $this->travel(3)->hours();
    $reply = adReply($this, 'reply-1');
    expect((float) $reply->cost_estimated)->toBe(0.0)
        ->and($reply->payload['free_entry'] ?? null)->toBeTrue()
        ->and(Message::withoutWorkspaceScope()->find($reply->id)->status)->toBe('sent');
    $chat = adChat($this);
    expect($chat->ad_free_until?->getTimestamp())->toBe(now()->addHours(168)->getTimestamp())
        ->and(AdFreeWindow::state($chat)['free_until'])->toBe(now()->addHours(168)->toIso8601String());

    // A los 6 días sigue gratis (pasadas las 24 h, solo plantillas, que tampoco cuestan); pasados los 7, ya no.
    expect(AdFreeWindow::covers($chat, now()->addHours(144)))->toBeTrue()
        ->and(AdFreeWindow::covers($chat, now()->addHours(169)))->toBeFalse();

    // Otro clic al anuncio dentro de la ventana no la reinicia.
    $this->travel(10)->hours();
    adInbound($this, 'wamid.AD2')->assertOk();
    expect(adChat($this)->ad_free_until?->getTimestamp())->toBe($chat->ad_free_until->getTimestamp());
});

it('responder después de 24 h no abre la ventana y el mensaje cuesta lo normal; sin anuncio no hay ventana', function () {
    adInbound($this, 'wamid.AD3')->assertOk();
    $this->travel(25)->hours();
    // La ventana de 24 h para texto libre ya se cerró: el entrante nuevo (sin anuncio) la abre de nuevo.
    adInbound($this, 'wamid.IN4', false)->assertOk();
    $reply = adReply($this, 'reply-late');
    expect($reply->payload['free_entry'] ?? null)->toBeNull()
        ->and(adChat($this)->ad_free_until)->toBeNull()
        ->and(AdFreeWindow::state(adChat($this)))->toBeNull();

    // Un chat que no vino de un anuncio no tiene ventana.
    ($this->in)(fn () => adChat($this)->forceFill(['ad_entry_at' => null])->save());
    expect(AdFreeWindow::state(adChat($this)))->toBeNull()
        ->and(AdFreeWindow::covers(adChat($this)))->toBeFalse();
});

it('solo aplica al número oficial: Imagina Whats y Zender no pasan por la tarifa de Meta', function () {
    $iw = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats',
        'display_name' => 'IW', 'status' => 'active', 'external_id' => 'iw-1']));
    expect(AdFreeWindow::appliesTo($iw))->toBeFalse()
        ->and(AdFreeWindow::appliesTo($this->wa))->toBeTrue()
        ->and(AdFreeWindow::appliesTo($this->email))->toBeFalse();

    config(['igr-messaging.meta.free_entry_hours' => 999]);
    expect(AdFreeWindow::hours())->toBe(168);
    config(['igr-messaging.meta.free_entry_hours' => 1]);
    expect(AdFreeWindow::hours())->toBe(24);
});

it('si Meta cobra un mensaje que contábamos como gratis, se cuenta lo que vale y la ventana se cierra', function () {
    adInbound($this, 'wamid.AD9')->assertOk();
    $reply = adReply($this, 'reply-9');
    expect(adChat($this)->ad_free_until)->not->toBeNull()->and((float) $reply->cost_estimated)->toBe(0.0);

    $sent = Message::withoutWorkspaceScope()->find($reply->id);
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'statuses' => [['id' => $sent->provider_message_id, 'status' => 'sent',
            'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '573001234567', 'pricing' => ['billable' => true, 'pricing_model' => 'PMP', 'type' => 'regular', 'category' => 'service']]],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret')], $body)->assertOk();

    $after = Message::withoutWorkspaceScope()->find($reply->id);
    expect($after->payload)->not->toHaveKey('free_entry')->and($after->payload['pricing'])->toBe('regular')
        ->and(AdFreeWindow::freeUntil(adChat($this), now()->addMinute()))->toBeNull()
        ->and(AdFreeWindow::covers(adChat($this), now()->addMinute()))->toBeFalse();
});

it('la actualización alarga las ventanas abiertas de 72 horas a los 7 días', function () {
    adInbound($this, 'wamid.AD10')->assertOk();
    $chat = adChat($this);
    ($this->in)(fn () => $chat->forceFill(['ad_free_until' => now()->subHours(20)])->save());
    $migration = require database_path('migrations/2027_08_23_730100_extend_ad_free_windows.php');
    $migration->up();
    expect(adChat($this)->ad_free_until->getTimestamp())->toBe(now()->addHours(76)->getTimestamp());

    // Con otra duración en el servidor no cambia nada.
    config(['igr-messaging.meta.free_entry_hours' => 72]);
    $migration->up();
    expect(adChat($this)->ad_free_until->getTimestamp())->toBe(now()->addHours(76)->getTimestamp());
});
