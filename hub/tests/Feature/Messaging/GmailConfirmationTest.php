<?php

declare(strict_types=1);

use App\Domain\Messaging\Email\Mailbox\GmailConfirmation;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Support\DnsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\MailboxFixtures;
use Tests\Feature\Messaging\Support\MailKeys;

/*
 * El código con el que Gmail confirma un reenvío (0.96.0, docs/diseno/correo-que-entra.md §2): Gmail lo manda a la dirección nueva, que nadie
 * puede abrir. La app lo reconoce solo si lo firma Google y se lo muestra a quien está conectando la dirección.
 */

uses(MailboxFixtures::class);

const GMAIL_ACCEPT = 'https://mail-settings.google.com/mail/vf-%5BANGjdJ8example%5D-abcDEF_123';

const GMAIL_CANCEL = 'https://mail-settings.google.com/mail/uf-%5BANGjdJ8example%5D-abcDEF_123';

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo('2026-12-17 15:00:00');
    app()->instance(DnsResolver::class, new class extends DnsResolver
    {
        public function txt(string $name): array
        {
            return in_array($name, ['s1._domainkey.google.com', 's1._domainkey.google.example', 's1._domainkey.cliente.example'], true) ? [MailKeys::record()] : [];
        }
    });
    $this->live = fn (): ?array => $this->actingAs($this->owner)->getJson("{$this->api}/mailboxes/{$this->box->publicId()}/live")->assertOk()->json('confirmation');
});

/** El mensaje de verificación de Gmail, con datos inventados. `$signs` es el dominio que lo firma, o null si nadie. */
function gmailAsks(string $to, ?string $signs = 'google.com', string $account = 'ventas@tienda.co', string $from = 'Equipo de Gmail <forwarding-noreply@google.com>', string $accept = GMAIL_ACCEPT, string $language = 'es'): string
{
    [$subject, $text] = $language === 'es'
        ? ["(#918273645) Confirmación de reenvío de Gmail: recibir correo de {$account}", "{$account} solicitó reenviar automáticamente el correo a tu dirección {$to}.\nCódigo de confirmación: 918273645\n\nPara permitirlo, haz clic en el enlace:\n\n{$accept}\n\nSi hiciste clic por error, cancela aquí:\n".GMAIL_CANCEL."\n"]
        : ["(#918273645) Gmail Forwarding Confirmation - Receive Mail from {$account}", "{$account} has requested to automatically forward mail to your email address {$to}.\nConfirmation code: 918273645\n\nIf you did not ask for this, cancel it here:\n".GMAIL_CANCEL."\n\nTo allow it, please click the link below to confirm the request:\n\n{$accept}\n"];
    $email = (new Email)->from(Address::create($from))->to($to)->subject($subject)->text($text)->date(now()->toImmutable());
    $email->getHeaders()->addIdHeader('Message-ID', 'confirma'.md5($account.$signs.$accept).'@mail.gmail.com');

    return ($signs !== null ? (new DkimSigner(MailKeys::private(), $signs, 's1'))->sign($email) : $email)->toString();
}

it('lo reconoce, lo muestra con su enlace y su código, y no queda en ninguna otra parte', function (string $language) {
    Log::spy();
    $email = $this->arrives(gmailAsks(Mailboxes::address($this->box), language: $language));

    expect($email)->state->toBe(InboundEmail::TAKEN)->reason->toBe(GmailConfirmation::REASON)->stored->toBeFalse()->subject->toBeNull()->and($email->content())->toBeNull()
        ->and($this->mailChats())->toHaveCount(0)->and(Storage::disk('local')->allFiles('mail'))->toBe([]);
    expect(($this->live)())->toBe(['url' => GMAIL_ACCEPT, 'code' => '918273645', 'from' => 'ventas@tienda.co', 'other' => false, 'at' => now()->toIso8601String(), 'expires_at' => now()->addDays(7)->toIso8601String()]);
    // Cifrado en la base, y nunca en los registros.
    expect((string) json_encode([DB::table('inbound_mailboxes')->get(), DB::table('inbound_emails')->get()]))->not->toContain('918273645')->not->toContain('vf-');
    foreach (['info', 'warning', 'error', 'debug', 'notice'] as $level) {
        Log::shouldNotHaveReceived($level, fn (string $message, array $context = []) => str_contains($message.json_encode($context), '918273645') || str_contains((string) json_encode($context), 'vf-'));
    }
    // Que llegara el código no quiere decir que ya se esté reenviando.
    expect($this->box->refresh())->verified_at->toBeNull()->last_received_at->toBeNull();
})->with(['es', 'en']);

it('el que no firma Google es un correo cualquiera: no se muestra ni su enlace ni su código', function (?string $signs, string $from) {
    $email = $this->arrives(gmailAsks(Mailboxes::address($this->box), $signs, from: $from));

    expect($email->state)->not->toBe(InboundEmail::TAKEN)->and(($this->live)())->toBeNull();
})->with([
    'sin firma' => [null, 'Equipo de Gmail <forwarding-noreply@google.com>'],
    'lo firma otro' => ['cliente.example', 'Equipo de Gmail <forwarding-noreply@google.com>'],
    'lo firma quien lo mandó, con el nombre de Google' => ['cliente.example', 'Equipo de Gmail <forwarding-noreply@cliente.example>'],
    'un dominio que se parece' => ['google.example', 'Equipo de Gmail <forwarding-noreply@google.example>'],
]);

it('un enlace que no lleva a Google nunca se ofrece; el código, sí', function (string $accept) {
    $this->arrives(gmailAsks(Mailboxes::address($this->box), accept: $accept));

    expect(($this->live)())->toMatchArray(['url' => null, 'code' => '918273645']);
})->with([
    'https://mail-settings.google.com.evil.example/mail/vf-abc', 'http://mail-settings.google.com/mail/vf-abc', 'https://google.com@evil.example/mail/vf-abc', 'https://evil.example/mail/vf-abc', GMAIL_CANCEL,
]);

it('avisa si lo pidió otra cuenta: confirmarlo metería aquí los correos de alguien más', function (string $account, bool $other) {
    $this->arrives(gmailAsks(Mailboxes::address($this->box), account: $account));

    expect(($this->live)())->toMatchArray(['from' => $account, 'other' => $other]);
})->with(['otra' => ['alguien@gmail.com', true], 'un compañero del mismo dominio' => ['juan@tienda.co', false]]);

it('en Gmail los puntos y el «+» son la misma cuenta', function () {
    ($this->in)(fn () => $this->box->forceFill(['public_address' => 'mi.negocio@gmail.com'])->save());
    $this->arrives(gmailAsks(Mailboxes::address($this->box), account: 'minegocio+web@gmail.com'));

    expect(($this->live)())->toMatchArray(['other' => false]);
});

it('vale siete días, y se borra al usarlo', function () {
    $this->arrives(gmailAsks(Mailboxes::address($this->box)));
    $this->actingAs($this->owner)->postJson("{$this->api}/mailboxes/{$this->box->publicId()}/confirmed")->assertOk();
    expect(($this->live)())->toBeNull()->and($this->box->refresh()->confirmation)->toBeNull();

    $this->arrives(gmailAsks(Mailboxes::address($this->box), account: 'juan@tienda.co'));
    $this->travel(7)->days();
    expect(($this->live)())->not->toBeNull();
    $this->travel(1)->minutes();
    expect(($this->live)())->toBeNull();
    $this->artisan('igr:retention:purge')->assertExitCode(0);
    expect(DB::table('inbound_mailboxes')->whereNotNull('confirmation')->count())->toBe(0);
});

it('cuando llega el primer correo reenviado ya se confirmó: el código se quita solo', function () {
    $this->arrives(gmailAsks(Mailboxes::address($this->box)));
    // Uno que se mandó directo a la dirección de la app no dice nada del reenvío.
    $this->arrives($this->mail('Prueba', also: fn (Email $m) => $m->to(Mailboxes::address($this->box))));
    expect(($this->live)())->not->toBeNull();

    $this->arrives($this->mail('¿Cuánto cuesta?', subject: 'Otro tema'));
    expect(($this->live)())->toBeNull()->and($this->box->refresh())->verified_at->not->toBeNull();
});

it('otro correo de Google no es la confirmación', function () {
    $email = (new Email)->from('no-reply@google.com')->to('ventas@tienda.co')->subject('Tu resumen del mes')->text('Tu perfil tuvo 123456789 vistas: https://business.google.com/mail/resumen')->date(now()->toImmutable());
    $email->getHeaders()->addIdHeader('Message-ID', 'resumen@mail.gmail.com');
    $kept = $this->arrives((new DkimSigner(MailKeys::private(), 'google.com', 's1'))->sign($email)->toString());

    expect($kept)->state->toBe(InboundEmail::OTHER)->reason->toBe('automatic')->and(($this->live)())->toBeNull();
});
