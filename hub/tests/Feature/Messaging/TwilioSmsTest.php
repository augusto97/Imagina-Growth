<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Messaging\Channels\Drivers\TwilioSmsDriver;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\TwilioOptOut;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * SMS por Twilio (0.69.9): el remitente se revisa como en Infobip, la URL para las respuestas se muestra al conectar,
 * un entrante se reconoce por los campos que documenta Twilio y el error 21610 (respondió STOP) es una baja.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    app()->forgetInstance(TemplateRenderer::class);
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/** Una cuenta de Twilio activa y por defecto del canal SMS. */
function twstAccount($test): ChannelAccount
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $test->ws->id, 'channel' => 'sms', 'provider' => 'twilio', 'display_name' => 'SMS', 'status' => 'active',
        'is_default' => true, 'external_id' => '+15005550006', 'identity' => '+15005550006',
        'config' => ['account_sid' => 'AC'.str_repeat('a', 32), 'auth_token' => 'twilio-token-123456', 'from' => '+15005550006'],
    ]));
}

/**
 * Un aviso de Twilio firmado como lo firma Twilio (la URL y los parámetros ordenados, HMAC-SHA1 con el Auth Token).
 *
 * @param  array<string, string>  $params
 */
function twstPost($test, ChannelAccount $account, array $params): TestResponse
{
    $url = 'http://localhost/webhooks/twilio/'.$account->publicId();
    $sorted = $params;
    ksort($sorted);
    $data = $url;
    foreach ($sorted as $key => $value) {
        $data .= $key.$value;
    }

    return $test->post($url, $params, ['X-Twilio-Signature' => base64_encode(hash_hmac('sha1', $data, 'twilio-token-123456', true))]);
}

/** Un SMS de Twilio ya enviado al contacto. */
function twstSent($test, ChannelAccount $account, string $sid): Message
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($test, $account, $sid) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $account->id,
            'channel' => 'sms', 'provider' => 'twilio', 'provider_message_id' => $sid, 'direction' => 'out', 'kind' => 'marketing',
            'source_type' => 'campaign', 'source_id' => 'cmp_1', 'status' => 'sent', 'queued_at' => now()->subMinute(), 'sent_at' => now()->subMinute(), 'payload' => ['to' => 'x'],
        ])->save();

        return $m;
    });
}

function twstSmsConsent($test): ?string
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => ContactConsent::query()->where('contact_id', $test->contact->id)->where('channel', 'sms')->value('status'));
}

function twstCard($test): array
{
    return collect($test->actingAs($test->owner)->getJson("{$test->api}/channels")->assertOk()->json('data'))->firstWhere('provider', 'twilio');
}

// ---------------------------------------------------------------- Conexión

it('Twilio: el remitente es un número, un código corto o un nombre; si no se entiende, 422 en «from» sin guardar nada', function () {
    Http::fake(['api.twilio.com/2010-04-01/Accounts/*' => Http::response(['status' => 'active', 'balance' => '12.50', 'currency' => 'USD'])]);
    $body = ['account_sid' => 'AC'.str_repeat('b', 32), 'auth_token' => 'secreto-de-twilio-1'];
    foreach (['Moda Andina', '¡Hola!', 'AB', 'TIENDAMUYLARGA', '+57'] as $bad) {
        $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", $body + ['from' => $bad])
            ->assertUnprocessable()->assertJsonValidationErrors('from');
    }
    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", $body)->assertUnprocessable()->assertJsonValidationErrors('from');
    expect(ChannelAccount::withoutWorkspaceScope()->where('provider', 'twilio')->exists())->toBeFalse();

    $res = $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", $body + ['from' => 'ModaAndina'])->assertCreated();
    $named = ChannelAccount::withoutWorkspaceScope()->where('provider', 'twilio')->sole();
    expect($named->credential('from'))->toBe('ModaAndina')
        ->and($res->json('webhook.needs_manual'))->toBeTrue()
        ->and($res->json('webhook.url'))->toBe('https://go.test/webhooks/twilio/'.$named->publicId())
        ->and($res->json('webhook.url'))->toBe(TwilioSmsDriver::webhookUrl($named))
        ->and($res->json('data.webhook_url'))->toBe($res->json('webhook.url'))
        ->and($res->json('data.webhook_ready'))->toBeFalse()
        ->and($res->getContent())->not->toContain('secreto-de-twilio-1');

    $this->actingAs($this->owner)->postJson("{$this->api}/channels/sms/twilio", $body + ['from' => '89898'])->assertCreated();
    expect(ChannelAccount::withoutWorkspaceScope()->where('provider', 'twilio')->where('external_id', '89898')->sole()->credential('from'))->toBe('89898');
});

// ---------------------------------------------------------------- Entrantes y estados

it('Twilio: un SMS entrante sin SmsStatus ni MessageStatus entra a la bandeja y la tarjeta deja de pedir la URL', function () {
    $account = twstAccount($this);
    Http::fake();
    expect(twstCard($this)['webhook_ready'])->toBeFalse()
        ->and(twstCard($this)['webhook_url'])->toBe('https://go.test/webhooks/twilio/'.$account->publicId());

    twstPost($this, $account, [
        'MessageSid' => 'SM100', 'SmsMessageSid' => 'SM100', 'AccountSid' => 'AC'.str_repeat('a', 32), 'From' => '+573001234567',
        'To' => '+15005550006', 'Body' => '¿Tienen envío a Manizales?', 'NumMedia' => '0', 'NumSegments' => '1',
    ])->assertOk();

    $in = Message::withoutWorkspaceScope()->where('provider', 'twilio')->where('direction', 'in')->sole();
    expect($in->provider_message_id)->toBe('SM100')->and($in->contact_id)->toBe($this->contact->id)
        ->and(twstCard($this)['webhook_ready'])->toBeTrue()
        ->and(twstCard($this)['webhook_seen_at'])->not->toBeNull();
});

it('Twilio: un aviso de estado no es un entrante aunque traiga From y To, y no marca la URL como pegada', function () {
    $account = twstAccount($this);
    $sent = twstSent($this, $account, 'SM200');
    Http::fake();

    twstPost($this, $account, ['MessageSid' => 'SM200', 'SmsSid' => 'SM200', 'MessageStatus' => 'delivered', 'SmsStatus' => 'delivered',
        'From' => '+15005550006', 'To' => '+573001234567', 'AccountSid' => 'AC'.str_repeat('a', 32)])->assertOk();

    expect(Message::withoutWorkspaceScope()->find($sent->id)->status)->toBe('delivered')
        ->and(Message::withoutWorkspaceScope()->where('provider', 'twilio')->where('direction', 'in')->exists())->toBeFalse()
        ->and(twstCard($this)['webhook_ready'])->toBeFalse();
});

it('Twilio: con OptOutType=STOP (la baja avanzada de un Messaging Service) se revoca el SMS aunque la palabra no esté en la lista', function () {
    $account = twstAccount($this);
    Http::fake();
    expect(twstSmsConsent($this))->toBe('granted');

    twstPost($this, $account, ['MessageSid' => 'SM300', 'From' => '+573001234567', 'To' => '+15005550006', 'Body' => 'END', 'OptOutType' => 'STOP'])->assertOk();

    expect(twstSmsConsent($this))->toBe('revoked')
        ->and(Message::withoutWorkspaceScope()->where('provider', 'twilio')->where('direction', 'in')->count())->toBe(1);
});

// ---------------------------------------------------------------- 21610: respondió STOP

it('Twilio 21610 al enviar: el SMS falla sin reintento, con el motivo en palabras, y su marketing por SMS queda revocado', function () {
    twstAccount($this);
    Http::fake(['api.twilio.com/*' => Http::response(['code' => 21610, 'message' => 'Attempt to send to unsubscribed recipient',
        'more_info' => 'https://www.twilio.com/docs/errors/21610', 'status' => 400], 400)]);

    app(CurrentWorkspace::class)->run($this->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->contact->id, Channel::Sms, MessageKind::Transactional, 'flow', sourceId: 'fl_01', context: ['text' => 'Tu pedido va en camino'],
    )));

    $message = app(CurrentWorkspace::class)->run($this->ws, fn () => Message::query()->where('direction', 'out')->sole());
    expect($message->status)->toBe('failed')->and($message->error_code)->toBe(TwilioOptOut::ERROR_CODE)
        ->and($message->failed_reason)->toContain('respondió STOP')
        ->and(twstSmsConsent($this))->toBe('revoked');
    expect(collect(Http::recorded())->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.twilio.com'))->count())->toBe(1);
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'api.twilio.com')
        && $r['StatusCallback'] === 'https://go.test/webhooks/twilio/'.ChannelAccount::withoutWorkspaceScope()->where('provider', 'twilio')->sole()->publicId());
});

it('Twilio 21610 en el aviso de estado: el SMS queda fallido con el motivo y su marketing por SMS revocado', function () {
    $account = twstAccount($this);
    $sent = twstSent($this, $account, 'SM400');
    Http::fake();

    twstPost($this, $account, ['MessageSid' => 'SM400', 'MessageStatus' => 'undelivered', 'ErrorCode' => '21610', 'From' => '+15005550006', 'To' => '+573001234567'])->assertOk();

    $fresh = Message::withoutWorkspaceScope()->find($sent->id);
    expect($fresh->status)->toBe('failed')->and($fresh->error_code)->toBe('21610')->and($fresh->failed_reason)->toContain('respondió STOP')
        ->and(twstSmsConsent($this))->toBe('revoked');
});

it('Twilio: otro error de entrega no toca el permiso', function () {
    $account = twstAccount($this);
    $sent = twstSent($this, $account, 'SM500');
    Http::fake();

    twstPost($this, $account, ['MessageSid' => 'SM500', 'MessageStatus' => 'undelivered', 'ErrorCode' => '30003', 'From' => '+15005550006', 'To' => '+573001234567'])->assertOk();

    expect(Message::withoutWorkspaceScope()->find($sent->id)->error_code)->toBe('30003')
        ->and(twstSmsConsent($this))->toBe('granted');
});
