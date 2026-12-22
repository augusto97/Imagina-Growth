<?php

use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\SmtpDriver;
use App\Domain\Messaging\Channels\LostAnswer;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El proveedor recibió la petición y no contestó (0.78.0): repetirla le manda a la persona el mismo mensaje otra vez. «No pude
 * conectar» se sigue reintentando; «se envió y no contestó» no se repite en marketing y se repite una vez en lo demás.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->sends = 0;
    $this->cut = 'answer';
    Http::fake(function (HttpRequest $r) {
        if (str_starts_with($r->url(), 'http://127.0.0.1')) {
            return null; // ClickHouse, de verdad
        }
        $this->sends++;
        $psr = $r->toPsrRequest();

        return match ($this->cut) {
            'connect' => Create::rejectionFor(new ConnectTimeoutException('cURL error 28: Connection timed out after 10001 milliseconds', $psr)),
            'answer' => Create::rejectionFor(new NetworkTimeoutException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received', $psr)),
            'reset' => Create::rejectionFor(new NetworkException('cURL error 56: Recv failure: Connection reset by peer', $psr)),
            default => Http::response(['messages' => [['id' => 'wamid.OK']]]),
        };
    });
    $this->sendWa = function (MessageKind $kind, string $key): Message {
        $id = app(CurrentWorkspace::class)->run($this->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
            $this->ws->id, $this->contact->id, Channel::WhatsApp, $kind, 'system', templateId: 'tpl_wa', idempotencyKey: $key))->messageId);

        return Message::withoutWorkspaceScope()->findOrFail($id);
    };
    $this->again = function (Message $m): Message {
        Redis::connection()->del("ws:{$this->ws->id}:send:{$this->wa->id}");
        SendMessageJob::dispatchSync($this->ws->id, $m->id);

        return $m->refresh();
    };
});

it('un mensaje de marketing que Meta recibió y no contestó no se envía otra vez', function () {
    $m = ($this->sendWa)(MessageKind::Marketing, 'lost:1');
    expect($m->status)->toBe('failed')->and($m->error_code)->toBe('no_response')->and($m->failed_reason)->toContain('No se reintenta')
        ->and($this->sends)->toBe(1);

    ($this->again)($m);
    expect($this->sends)->toBe(1);
    // El cupo de la persona queda usado: pudo haberle llegado.
    $next = app(CurrentWorkspace::class)->run($this->ws, fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->contact->id, Channel::WhatsApp, MessageKind::Marketing, 'system', templateId: 'tpl_wa', idempotencyKey: 'lost:2')));
    expect($next->status)->toBe(DispatchResult::DEFERRED)->and($this->sends)->toBe(1);
});

it('uno de servicio se reintenta una sola vez', function () {
    $m = ($this->sendWa)(MessageKind::Utility, 'lost:3');
    expect($m->status)->toBe('queued')->and($m->failed_reason)->toContain('Se reintenta una vez');

    ($this->again)($m);
    expect($m->status)->toBe('failed')->and($m->error_code)->toBe('no_response')->and($this->sends)->toBe(2);
});

it('si la segunda vez sí contesta, queda enviado', function () {
    $m = ($this->sendWa)(MessageKind::Utility, 'lost:4');
    $this->cut = null;
    expect(($this->again)($m)->status)->toBe('sent')->and($m->failed_reason)->toBeNull();
});

it('si no pudo conectar, el de marketing se sigue reintentando: Meta nunca lo recibió', function () {
    $this->cut = 'connect';
    $m = ($this->sendWa)(MessageKind::Marketing, 'lost:5');
    expect($m->status)->toBe('queued')->and($m->error_code)->toBe('connection');
    $this->cut = null;
    expect(($this->again)($m)->status)->toBe('sent')->and($this->sends)->toBe(2);
});

it('los demás proveedores separan los dos cortes', function (string $provider, string $channel, array $config, array $cuts) {
    $account = (new ChannelAccount)->forceFill(['workspace_id' => $this->ws->id, 'channel' => $channel, 'provider' => $provider, 'config' => $config]);
    $account->id = '01J00000000000000000000009';
    foreach ($cuts as $cut => $expected) {
        $this->cut = $cut;
        $to = $channel === 'email' ? 'ana@ejemplo.com' : ($channel === 'messenger' ? '777' : '+573001234567');
        $r = app(DriverRegistry::class)->for($provider)->send($account, new OutgoingMessage('msg_1', $to, false, 'Hola', '<p>Hola</p>', 'Hola'));
        expect([$r->errorCode, $r->retryable, $r->unconfirmed])->toBe($expected, $provider.' '.$cut);
    }
})->with(function () {
    $retry = ['connection', true, false];
    $lost = ['no_response', false, true];
    $cuts = ['connect' => $retry, 'answer' => $lost, 'reset' => $lost];
    $mail = ['api_key' => 'clave', 'from_email' => 'hola@tienda.co', 'from_name' => 'Tienda', 'domain' => 'tienda.co', 'server_token' => 'clave', 'region' => 'us'];

    return [
        'Twilio' => ['twilio', 'sms', ['account_sid' => 'AC1', 'auth_token' => 't', 'from' => '+15005550006'], $cuts],
        'Messenger' => ['meta_messenger', 'messenger', ['page_id' => '9', 'page_access_token' => 't'], $cuts],
        'Brevo' => ['brevo', 'email', $mail, $cuts],
        'Mailgun' => ['mailgun', 'email', $mail, $cuts],
        'Postmark' => ['postmark', 'email', $mail, $cuts],
        'SendGrid' => ['sendgrid', 'email', $mail, $cuts],
        // Con clave de idempotencia: el proveedor descarta el repetido.
        'Resend' => ['resend', 'email', $mail, ['connect' => $retry, 'answer' => $retry]],
    ];
});

it('SMTP: solo es dudoso si se cortó después del punto final del correo', function () {
    $before = new TransportException('Connection to "smtp.tienda.co:587" timed out.');
    $before->appendDebug("[t] > RCPT TO:<ana@ejemplo.com>\n[t] < 250 OK\n[t] > DATA\n");
    $after = new TransportException('Connection to "smtp.tienda.co:587" timed out.');
    $after->appendDebug("[t] > DATA\n[t] < 354 Go ahead\n[t] > .\n");
    expect(LostAnswer::smtp($before))->toBeFalse()->and(LostAnswer::smtp($after))->toBeTrue();

    $driver = fn (TransportException $error) => new class($error) extends SmtpDriver
    {
        public function __construct(private TransportException $error) {}

        protected function transport(ChannelAccount $account): TransportInterface
        {
            return new class($this->error) implements TransportInterface
            {
                public function __construct(private TransportException $error) {}

                public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
                {
                    throw $this->error;
                }

                public function __toString(): string
                {
                    return 'smtp://prueba';
                }
            };
        }
    };
    $account = (new ChannelAccount)->forceFill(['workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'smtp', 'config' => ['from_email' => 'hola@tienda.co', 'from_name' => 'Tienda']]);
    $out = new OutgoingMessage('msg_1', 'ana@ejemplo.com', true, 'Hola', '<p>Hola</p>', 'Hola');
    expect($driver($after)->send($account, $out)->unconfirmed)->toBeTrue()
        ->and($driver($before)->send($account, $out)->retryable)->toBeTrue();
});
