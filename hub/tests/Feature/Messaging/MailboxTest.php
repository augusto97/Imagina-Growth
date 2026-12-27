<?php

declare(strict_types=1);

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Email\Inbound\InboundMail;
use App\Domain\Messaging\Email\Inbound\MailAddress;
use App\Domain\Messaging\Email\Inbound\MailText;
use App\Domain\Messaging\Email\Inbound\MimeReader;
use App\Domain\Messaging\Email\Mailbox\HandleInboundEmail;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\MailTaker;
use App\Domain\Messaging\Email\Mailbox\MailVault;
use App\Domain\Messaging\Email\Mailbox\ReadInboundEmail;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * El correo que entra (0.96.0, docs/diseno/correo-que-entra.md §3): el de una persona es un chat, el de una máquina va a «Otros correos» y
 * ninguno se pierde ni entra dos veces.
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo('2026-12-17 15:00:00');
});

it('el correo de una persona es un chat con su asunto, y queda como lead sin permiso para publicidad', function () {
    $email = $this->arrives($this->mail("Buenas tardes, ¿cuánto cuesta pintar una sala de 20 m²?\n\n--\nLuisa Gómez\nArquitecta"));

    expect($email->state)->toBe(InboundEmail::CHAT)->and($email->kind)->toBe('person')->and($email->stored)->toBeFalse()
        ->and(Storage::disk('local')->allFiles('mail'))->toBe([])
        ->and($email->content()['text'] ?? null)->toContain('Arquitecta'); // «Ver el correo original» lo tiene entero

    $chat = $this->mailChats()->sole();
    $message = $this->mailMessages($chat->id)->sole();
    expect($chat->subject)->toBe('Pintura para la sala')->and($chat->status)->toBe('open')->and($chat->thread_key)->not->toBe('')
        ->and($message->payload['text'])->toBe('Buenas tardes, ¿cuánto cuesta pintar una sala de 20 m²?')
        ->and($message->payload['mail']['from'])->toBe('luisa@cliente.example')->and($message->channel->value)->toBe('email')->and($message->status)->toBe('received')
        ->and($email->conversation_id)->toBe($chat->id)->and($email->message_id)->toBe($message->id);

    $luisa = ($this->in)(fn () => Contact::query()->findOrFail($chat->contact_id));
    expect($luisa->first_name)->toBe('Luisa')->and($luisa->last_name)->toBe('Gómez')->and($luisa->email)->toBe('luisa@cliente.example')->and($luisa->lifecycle_stage)->toBe('lead')
        ->and(DB::table('contact_consents')->where('contact_id', $luisa->id)->count())->toBe(0);
    // Nada de lo que escribió queda en claro en la base.
    expect((string) json_encode([DB::table('inbound_emails')->get(), DB::table('conversations')->where('id', $chat->id)->get()]))->not->toContain('luisa@')->not->toContain('Pintura para la sala');

    $this->runWorker();
    $events = $this->chRows($this->ws, "SELECT toString(properties.reply) AS reply, toString(properties.attachments) AS files, contact_id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'email.inbound'");
    expect($events)->toHaveCount(1)->and($events[0]['files'])->toBe('0')->and($events[0]['reply'])->toBe('false')->and($events[0]['contact_id'])->toBe($luisa->id);
});

it('a quien ya es cliente se le reconoce por su correo', function () {
    $this->arrives($this->mail('Quiero otro galón', from: 'Ana <ANA@ejemplo.com>'));

    expect($this->mailChats()->sole()->contact_id)->toBe($this->contact->id)
        ->and(DB::table('contacts')->where('workspace_id', $this->ws->id)->count())->toBe(1);
});

it('cada tema es un chat, y lo que contesta va al suyo', function () {
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $this->arrives($this->mail('¿Hacen domicilios?', subject: 'Domicilio en Chía'));
    [$sala, $chia] = $this->mailChats()->all();

    // Con la cadena del hilo.
    $this->travel(40)->days();
    $this->arrives($this->mail('¿Y con dos manos?', subject: 'RE: Pintura para la sala', also: $this->replies('m1@cliente.example')));
    // Sin ella, por el asunto; pero solo si es de hace poco.
    $this->arrives($this->mail('Sigo pendiente', subject: 'Re: pintura  para la sala'));
    expect($this->mailChats())->toHaveCount(2)->and($this->mailMessages($sala->id))->toHaveCount(3)->and($this->mailMessages($chia->id))->toHaveCount(1);

    $this->arrives($this->mail('¿Siguen haciendo domicilios?', subject: 'Domicilio en Chía')); // cuarenta días después es otro tema
    expect($this->mailChats())->toHaveCount(3);
});

it('quien contesta copiado en el hilo de otra persona tiene su propio chat', function () {
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $this->arrives($this->mail('Yo también quiero saber', from: 'Mario <mario@cliente.example>', subject: 'RE: Pintura para la sala', also: $this->replies('m1@cliente.example')));

    expect($this->mailChats())->toHaveCount(2)->and($this->mailChats()->pluck('contact_id')->unique())->toHaveCount(2);
});

it('el mismo correo dos veces es uno solo, aunque no traiga su número', function (bool $id) {
    $raw = $this->mail('¿Cuánto cuesta?');
    $raw = $id ? $raw : (string) preg_replace('/^Message-ID:.*\r\n/mi', '', $raw);

    expect($this->arrives($raw)->id)->toBe($this->arrives($raw)->id)
        ->and($this->mailMessages($this->mailChats()->sole()->id))->toHaveCount(1);
})->with(['con su número' => true, 'sin él' => false]);

it('quien escribe a dos direcciones del negocio mandó un solo correo', function () {
    $support = ($this->in)(fn () => Mailboxes::create($this->ws, 'Soporte', 'soporte@tienda.co'));
    $raw = $this->mail('¿Cuánto cuesta?');
    $this->arrives($raw);

    expect($this->arrives($raw, $support))->state->toBe(InboundEmail::OTHER)->reason->toBe('duplicate')
        ->and(Conversation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(1);
});

it('lo que no escribió una persona va a «Otros correos», con el porqué', function (string $sample, string $reason) {
    $email = $this->arrives(self::sample($sample));

    expect($email->state)->toBe(InboundEmail::OTHER)->and($email->reason)->toBe($reason)->and($this->mailChats())->toHaveCount(0)
        ->and($email->stored)->toBeTrue()->and(MailVault::read($this->ws->id, $email->id))->toBe(self::sample($sample));
})->with([['boletin', 'bulk'], ['rebote', 'bounce'], ['fuera-de-oficina', 'automatic'], ['invitacion', 'automatic']]);

it('lo que escribió alguien del negocio no es un cliente; si reenvió el de uno, se pregunta de quién es', function () {
    expect($this->arrives($this->mail('Prueba', from: 'Marcela <marcela@tienda.co>'))->reason)->toBe('own');
    $forward = "Este es el cliente que les dije.\n\n---------- Forwarded message ---------\nDe: Paola Vega <paola@cliente.example>\nDate: mié, 16 dic 2026 a las 18:02\nSubject: Presupuesto para una fiesta\nTo: <marcela@tienda.co>\n\n\nSomos 40 personas. ¿Qué incluye el paquete?";
    $email = $this->arrives($raw = $this->mail($forward, from: 'Marcela <marcela@tienda.co>', subject: 'Fwd: Presupuesto para una fiesta'));
    expect($email->reason)->toBe('forwarded')->and($this->mailChats())->toHaveCount(0);

    // «Este sí es un chat», con quien lo escribió.
    $writer = MailText::forwarded(MimeReader::read($raw))?->from ?? throw new RuntimeException('No se supo de quién era.');
    app(HandleInboundEmail::class)->asChat($email, $writer);
    $chat = $this->mailChats()->sole();
    expect($chat->subject)->toBe('Presupuesto para una fiesta')->and($this->mailMessages($chat->id)->sole()->payload['text'])->toBe('Somos 40 personas. ¿Qué incluye el paquete?')
        ->and($this->mailNow($email))->state->toBe(InboundEmail::CHAT)->proven()->toBeFalse();
    app(HandleInboundEmail::class)->asChat($email, $writer); // otra vez no es otro mensaje
    expect($this->mailMessages($chat->id))->toHaveCount(1);
});

it('un correo automático que sí importa se puede volver un chat', function () {
    $email = $this->arrives(self::sample('boletin'));
    app(HandleInboundEmail::class)->asChat($email);

    expect($this->mailNow($email)->state)->toBe(InboundEmail::CHAT)->and($this->mailChats())->toHaveCount(1)->and(Storage::disk('local')->allFiles('mail'))->toBe([]);
});

it('el spam queda aparte y de uno con virus solo se sabe que llegó', function () {
    $spam = $this->arrives($this->mail('Gana dinero'), spam: true);
    $virus = $this->arrives($this->mail('Factura adjunta'), virus: true);

    expect($spam)->state->toBe(InboundEmail::OTHER)->reason->toBe('spam')->stored->toBeTrue()
        ->and($virus)->reason->toBe('virus')->stored->toBeFalse()
        ->and(Storage::disk('local')->allFiles('mail'))->toBe([MailVault::path($this->ws->id, $spam->id)])
        ->and($this->mailChats())->toHaveCount(0);
});

it('lo guardado mientras se lee va cifrado', function () {
    Queue::fake([ReadInboundEmail::class]);
    $email = $this->arrives($raw = $this->mail('Mi dirección es Calle 80 # 20-15'));

    expect((string) Storage::disk('local')->get(MailVault::path($this->ws->id, $email->id)))->not->toContain('Calle 80')->and(MailVault::read($this->ws->id, $email->id))->toBe($raw);
    Queue::assertPushedOn('triggers', ReadInboundEmail::class);
});

it('una dirección que no es de nadie, que se quitó o de un negocio cerrado no recibe', function () {
    $accept = fn (string $to): array => app(ReceiveEmail::class)->accept($this->mail('Hola'), [$to]);
    $mine = Mailboxes::address($this->box);
    expect($accept('otra-9z9z@correo.growth.test'))->toBe([])->and($accept(str_replace('@correo.growth.test', '@otra.test', $mine)))->toBe([])
        ->and($accept(strtoupper(str_replace('@', '+ventas@', $mine))))->toHaveCount(1); // «+algo» y las mayúsculas llegan a la misma

    $this->mailbox->forceFill(['status' => 'disconnected'])->save();
    $removed = $accept($mine);
    $this->mailbox->forceFill(['status' => 'active'])->save();
    $this->ws->forceFill(['status' => WorkspaceClosure::STATUS, 'closed_at' => now()])->save();

    expect($removed)->toBe([])->and($accept($mine))->toBe([]);
});

it('si otra parte de la app lo esperaba, se lo queda', function () {
    $taker = new class implements MailTaker
    {
        public function take(Workspace $workspace, InboundMailbox $box, InboundEmail $email, InboundMail $mail): ?string
        {
            return str_contains($mail->subject, 'transferencia') ? 'bank_notice' : null;
        }
    };
    app()->instance($taker::class, $taker);
    app()->tag([$taker::class], MailTaker::TAG);

    expect($this->arrives($this->mail('Recibiste $120.000', subject: 'Recibiste una transferencia')))->state->toBe(InboundEmail::TAKEN)->reason->toBe('bank_notice')
        ->and($this->arrives($this->mail('¿Cuánto cuesta?')))->state->toBe(InboundEmail::CHAT)
        ->and($this->mailChats())->toHaveCount(1);
});

it('a quien se bloqueó no se le vuelve a ver, ni con otro tema', function () {
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $chat = $this->mailChats()->sole();
    $chat->forceFill(['blocked_at' => now(), 'status' => 'closed'])->save();
    $this->arrives($this->mail('Contesten', subject: 'Otro asunto'));

    expect($this->mailChats())->toHaveCount(1)->and($this->mailChats()->sole()->status)->toBe('closed')
        ->and($this->mailMessages($chat->id)->last()->payload['quiet'] ?? null)->toBeTrue();
});

it('«no me escriban más» por correo quita el permiso del correo, y se le sigue atendiendo', function () {
    $this->arrives($this->mail('No quiero recibir más correos', from: 'Ana <ana@ejemplo.com>'));

    $status = fn (string $channel): string => (string) DB::table('contact_consents')->where('contact_id', $this->contact->id)->where('channel', $channel)->orderByDesc('id')->value('status');
    expect($status('email'))->toBe('revoked')->and($status('whatsapp'))->toBe('granted')->and($this->mailChats())->toHaveCount(1);
});

it('sus archivos quedan en el mensaje; lo peligroso y lo muy pesado, solo con su nombre', function () {
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $email = $this->arrives($this->mail('Te mando el plano', also: function (Email $m) use ($pdf, $png): void {
        $m->html('<p>Te mando el plano <img src="cid:logo"></p>')->embed($png, 'logo', 'image/png');
        $m->attach($pdf, 'Plano de la sala.pdf', 'application/pdf')->attach('MZ'.str_repeat('x', 200), 'factura.exe', 'application/octet-stream');
    }));

    $files = DB::table('message_attachments')->where('message_id', $email->message_id)->get();
    expect($files)->toHaveCount(3)->and((string) json_encode($files))->not->toContain('Plano de la sala');
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->mailChats()->sole()->publicId()}")->assertOk()->json('messages.0.attachments');
    // El logo de la firma no es un archivo que mandó.
    expect(array_column($list, 'name'))->toBe(['Plano de la sala.pdf', 'factura.exe'])->and(array_column($list, 'problem'))->toBe([null, ['code' => 'unsafe']]);
});

it('un correo que quedó a medias se vuelve a leer, y el que no se puede leer queda a la vista', function () {
    Queue::fake([ReadInboundEmail::class]);
    $email = $this->arrives($this->mail('¿Cuánto cuesta?'));
    $this->artisan('igr:mail:pending')->assertSuccessful();
    Queue::assertPushed(ReadInboundEmail::class, 1); // acaba de llegar: la cola lo tiene

    $this->travel(11)->minutes();
    $this->artisan('igr:mail:pending')->assertSuccessful();
    $this->artisan('igr:mail:pending')->assertSuccessful(); // y no se encola en cada vuelta
    Queue::assertPushed(ReadInboundEmail::class, 2);

    DB::table('inbound_emails')->where('id', $email->id)->update(['attempts' => HandleInboundEmail::MAX_ATTEMPTS]);
    $this->travel(11)->minutes();
    $this->artisan('igr:mail:pending')->assertSuccessful();
    expect($this->mailNow($email))->state->toBe(InboundEmail::OTHER)->reason->toBe('unreadable')->stored->toBeTrue();
});

it('si falla después de guardarlo, al repetirlo no queda dos veces', function () {
    Queue::fake([ReadInboundEmail::class]);
    $email = $this->arrives($this->mail('¿Cuánto cuesta?'));
    Message::creating(function () {
        throw new RuntimeException('se cayó la base');
    });
    expect(fn () => app(HandleInboundEmail::class)->handle($email))->toThrow(RuntimeException::class, 'se cayó la base');
    Message::flushEventListeners();
    Message::clearBootedModels();

    app(HandleInboundEmail::class)->handle($this->mailNow($email));
    expect($this->mailNow($email)->state)->toBe(InboundEmail::CHAT)->and($this->mailMessages($this->mailChats()->sole()->id))->toHaveCount(1);
});

it('la firma del dominio de quien escribe prueba que es esa persona', function () {
    $signed = $this->arrives($this->mail('¿Cuánto cuesta?', signed: true));
    $plain = $this->arrives($this->mail('¿Cuánto cuesta?', subject: 'Otra cosa'));
    $forged = $this->arrives(str_replace('luisa@', 'ana@', $this->mail('¿Cuánto cuesta?', subject: 'Una más', signed: true)));

    expect($signed->proven())->toBeTrue()->and($signed->signed_by)->toBe('cliente.example')->and($plain->proven())->toBeFalse()->and($forged->proven())->toBeFalse();
});

it('la dirección es del negocio, no se repite y dice a quién se le escribe', function () {
    $address = Mailboxes::address($this->box);
    expect($address)->toMatch('/^[a-z0-9-]+-[a-hjkmnp-z2-9]{4}@correo\.growth\.test$/')->and(Mailboxes::find($address)?->id)->toBe($this->box->id)
        ->and($this->mailbox->isMailbox())->toBeTrue()->and($this->mailbox->receives())->toBeTrue();

    // Recibe, no envía: nadie la elige para mandar un correo aunque sea la única.
    $default = ($this->in)(fn () => ChannelAccount::defaultFor(Channel::Email));
    expect($default?->id)->toBe($this->email->id);
    $this->email->forceFill(['status' => 'disabled'])->save();
    expect(($this->in)(fn () => ChannelAccount::defaultFor(Channel::Email)))->toBeNull();
});

it('los correos de la plataforma y del negocio no abren un chat', function () {
    config(['mail.from.address' => 'avisos@growth.test']);
    expect(($this->in)(fn () => Mailboxes::own($this->ws)))->toContain('ventas@tienda.co', 'hola@tienda.co', 'tienda.co', 'growth.test', 'correo.growth.test')
        ->and($this->arrives($this->mail('Te escribieron', from: 'Imagina Growth <avisos@growth.test>', subject: 'Tienes un mensaje nuevo'))->reason)->toBe('automatic')
        ->and($this->arrives($this->mail('¿Todo bien?', from: 'Laura <laura@growth.test>', subject: 'Una pregunta'))->reason)->toBe('own')
        ->and(($this->in)(fn () => (new MailAddress('hola@tienda.co'))->domain()))->toBe('tienda.co');
});
