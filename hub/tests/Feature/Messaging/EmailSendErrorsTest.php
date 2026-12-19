<?php

use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Drivers\SesDriver;
use App\Domain\Messaging\Channels\Drivers\SmtpDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Suppression;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
});

/** Una cuenta SMTP en memoria del espacio de trabajo de la prueba. */
function smtpAccount($test): ChannelAccount
{
    return (new ChannelAccount)->forceFill(['workspace_id' => $test->ws->id, 'channel' => 'email', 'provider' => 'smtp',
        'config' => ['host' => 'smtp.tienda.co', 'port' => 587, 'from_email' => 'hola@tienda.co', 'from_name' => 'Tienda', 'username' => 'hola@tienda.co', 'password' => 'clave']]);
}

/** SmtpDriver con un servidor que responde con `$error` (sin red). */
function smtpFailing(TransportException $error): SmtpDriver
{
    return new class($error) extends SmtpDriver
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
}

function smtpSuppressed($test, string $email): ?string
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Suppression::query()->where('channel', 'email')
        ->where('value_bidx', BlindIndex::email($test->ws->id, $email))->value('reason'));
}

it('SES: el remitente del sobre es solo la dirección aunque el nombre lleve tildes; el nombre va codificado en el MIME', function () {
    $sent = $this->fakeSes();
    $account = (new ChannelAccount)->forceFill(['workspace_id' => $this->ws->id, 'channel' => 'email', 'provider' => 'ses',
        'config' => ['domain' => 'panaderia.co', 'from_email' => 'pedidos@panaderia.co', 'from_name' => 'Panadería Ñandú']]);
    $result = app(SesDriver::class)->send($account, new OutgoingMessage('msg_1', 'ana@ejemplo.com', false, 'Tu pedido', '<p>Hola</p>', 'Hola'));

    expect($result->ok)->toBeTrue()->and($sent)->toHaveCount(1);
    $command = $sent[0];
    $raw = (string) $command['Content']['Raw']['Data'];
    expect($command['name'])->toBe('SendEmail')
        ->and($command['FromEmailAddress'])->toBe('pedidos@panaderia.co')
        ->and(mb_check_encoding($command['FromEmailAddress'], 'ASCII'))->toBeTrue()
        ->and($raw)->toMatch('/^From: =\?utf-8\?[QB]\?/mi')
        ->and($raw)->toContain('<pedidos@panaderia.co>')
        ->and($raw)->not->toContain('Panadería Ñandú');
});

it('SMTP: el buzón que no existe (550 5.1.1) no se reintenta, se suprime y el error no guarda la dirección', function () {
    $error = new TransportException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <ana@ejemplo.com>: Recipient address rejected: User unknown in virtual mailbox table".', 550);
    $result = smtpFailing($error)->send(smtpAccount($this), new OutgoingMessage('msg_1', 'ana@ejemplo.com', true, 'Hola', '<p>Hola</p>', 'Hola'));

    expect($result->ok)->toBeFalse()->and($result->retryable)->toBeFalse()->and($result->errorCode)->toBe('smtp_550')
        ->and($result->error)->toContain('5.1.1')->and($result->error)->not->toContain('ana@ejemplo.com')
        ->and(smtpSuppressed($this, 'ana@ejemplo.com'))->toBe('bounce');
});

it('SMTP: el usuario o la clave malos (535) no se reintentan ni suprimen a nadie, y el usuario va enmascarado', function () {
    $error = new TransportException('Failed to authenticate on SMTP server with username "hola@tienda.co" using the following authenticators: "LOGIN", "PLAIN".', 535);
    $result = smtpFailing($error)->send(smtpAccount($this), new OutgoingMessage('msg_1', 'ana@ejemplo.com', false, 'Hola', '<p>Hola</p>', 'Hola'));

    expect($result->retryable)->toBeFalse()->and($result->errorCode)->toBe('smtp_535')
        ->and($result->error)->not->toContain('hola@tienda.co')
        ->and(smtpSuppressed($this, 'ana@ejemplo.com'))->toBeNull();
});

it('SMTP: un 550 que no es del buzón (5.7.1, relay o política) no se reintenta pero tampoco suprime la dirección', function () {
    $error = new TransportException('Expected response code "250/251/252" but got code "550", with message "550 5.7.1 Relaying denied".', 550);
    $result = smtpFailing($error)->send(smtpAccount($this), new OutgoingMessage('msg_1', 'ana@ejemplo.com', false, 'Hola', '<p>Hola</p>', 'Hola'));

    expect($result->retryable)->toBeFalse()->and($result->errorCode)->toBe('smtp_550')
        ->and(smtpSuppressed($this, 'ana@ejemplo.com'))->toBeNull();
});

it('SMTP: un 4xx, la red o el tiempo de espera sí se reintentan', function () {
    $greylist = smtpFailing(new TransportException('Expected response code "250/251/252" but got code "451", with message "451 4.7.1 Greylisted, try again later".', 451))
        ->send(smtpAccount($this), new OutgoingMessage('msg_1', 'ana@ejemplo.com', false, 'Hola', '<p>Hola</p>', 'Hola'));
    $network = smtpFailing(new TransportException('Connection could not be established with host "smtp.tienda.co:587": timed out'))
        ->send(smtpAccount($this), new OutgoingMessage('msg_2', 'ana@ejemplo.com', false, 'Hola', '<p>Hola</p>', 'Hola'));

    expect($greylist->retryable)->toBeTrue()->and($greylist->errorCode)->toBe('smtp_451')
        ->and($network->retryable)->toBeTrue()->and($network->errorCode)->toBe('smtp')
        ->and(smtpSuppressed($this, 'ana@ejemplo.com'))->toBeNull();
});

it('SMTP: el rebote duro suprime en el espacio de trabajo de la cuenta aunque el envío corra sin contexto', function () {
    $error = new TransportException('Expected response code "250/251/252" but got code "550", with message "550 5.1.1 User unknown".', 550);
    app(CurrentWorkspace::class)->clear();
    $result = smtpFailing($error)->send(smtpAccount($this), new OutgoingMessage('msg_1', 'luis@ejemplo.com', false, 'Hola', '<p>Hola</p>', 'Hola'));

    expect($result->retryable)->toBeFalse()->and(smtpSuppressed($this, 'luis@ejemplo.com'))->toBe('bounce');
});
