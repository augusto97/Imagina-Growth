<?php

declare(strict_types=1);

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Jobs\PushInboundMessage;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Support\AccountRoute;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailSender;
use App\Domain\Messaging\Support\OpenChat;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;
use Tests\Feature\Messaging\Support\MailboxFixtures;

/*
 * «Otros correos» (0.96.0, docs/diseno/correo-que-entra.md §3): lo que no es un chat se encuentra, se lee sin peligro y se puede volver un chat,
 * una vez o siempre. Y al revés: «No es un chat: que no vuelva a entrar».
 */

uses(MailboxFixtures::class);

beforeEach(function () {
    $this->travelTo('2026-12-17 15:00:00');
    $this->setUpMailbox();
    $this->others = fn (string $more = '', ?User $who = null) => $this->actingAs($who ?? $this->owner)->getJson("{$this->api}/inbox/other-mail{$more}")->assertOk();
    $this->rescues = fn (InboundEmail $email, array $data = [], ?User $who = null) => $this->actingAs($who ?? $this->owner)->postJson("{$this->api}/inbox/other-mail/{$email->publicId()}/chat", $data);
    $this->notChat = fn (string $chat, ?User $who = null) => $this->actingAs($who ?? $this->owner)->postJson("{$this->api}/inbox/conversations/{$chat}/not-chat");
    // Un correo de un programa, siempre de la misma dirección y con otro a quien responderle.
    $this->portal = fn (string $text, string $client = 'luisa@cliente.example', ?string $subject = null): string => $this->mail($text, from: 'Portal de avisos <avisos@portal.example>', subject: $subject ?? 'Alguien preguntó por tu anuncio', also: function (Email $m) use ($client): void {
        $m->replyTo($client)->getHeaders()->addTextHeader('List-Unsubscribe', '<https://portal.example/baja>');
    });
});

it('se encuentra quién lo mandó, de qué es y por qué no es un chat, sin contar como pendiente ni sonar', function () {
    Queue::fake([PushInboundMessage::class, RunConversationAgent::class]);
    $this->arrives(self::sample('boletin'));
    $this->travel(1)->minutes();
    $this->arrives(self::sample('fuera-de-oficina'));
    $this->travel(1)->minutes();
    $this->arrives($this->mail('Gana dinero ya', from: 'Premio <premio@raro.example>', subject: '¡Ganaste!'), spam: true);
    $rows = ($this->others)()->assertJsonCount(3, 'data')->json('data');

    expect(array_column($rows, 'reason'))->toBe(['spam', 'automatic', 'bulk'])->and($rows[2]['from'])->toBe(['email' => 'hola@boletin.example', 'name' => 'Tienda de Ejemplo'])
        ->and($rows[0]['subject'])->toBe('¡Ganaste!')->and($rows[0]['mailbox'])->toBe('Ventas')->and($rows[0]['at'])->toBe(now()->toIso8601String());
    Queue::assertNothingPushed();
    $this->getJson("{$this->api}/inbox/badge")->assertOk()->assertJsonPath('unread', 0);

    ($this->others)('?reason=bulk')->assertJsonCount(1, 'data')->assertJsonPath('reasons', ['automatic', 'bulk', 'spam']);
    ($this->others)('?q=ganaste')->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'spam');
    ($this->others)('?q='.urlencode('ruiz'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.reason', 'automatic');
    ($this->others)('?q=nadie')->assertJsonCount(0, 'data');
});

it('con muchos, se piden por páginas sin repetir ni saltarse ninguno', function () {
    foreach (range(1, 35) as $n) {
        $this->arrives($this->mail('Oferta', from: "Tienda {$n} <t{$n}@tiendas.example>", subject: "Oferta {$n}"), spam: true);
    }
    $first = ($this->others)()->json();
    $second = ($this->others)('?cursor='.urlencode($first['next']))->json();

    expect($first['data'])->toHaveCount(30)->and($second['data'])->toHaveCount(5)->and($second['next'])->toBeNull()
        ->and(array_unique([...array_column($first['data'], 'id'), ...array_column($second['data'], 'id')]))->toHaveCount(35);
});

it('al abrirlo se lee el texto, sin nada de afuera; del spam, ni eso', function () {
    $bulk = $this->arrives($this->mail("Mira lo nuevo en https://boletin.example/c/abc?u=1234567890 y\nmañana hay más.", from: 'Tienda <hola@boletin.example>', also: function (Email $m): void {
        $m->attach('%PDF-1.4', 'Catálogo.pdf', 'application/pdf')->getHeaders()->addTextHeader('List-Unsubscribe', '<https://boletin.example/baja>');
    }));
    $spam = $this->arrives($this->mail('Entra a http://estafa.example ya'), spam: true);
    $show = fn (InboundEmail $e): array => $this->actingAs($this->owner)->getJson("{$this->api}/inbox/other-mail/{$e->publicId()}")->assertOk()->json('data');

    $read = $show($bulk);
    expect($read['text'])->toBe("Mira lo nuevo en [boletin.example] y\nmañana hay más.")->and($read['links'])->toBe([['host' => 'boletin.example', 'url' => 'https://boletin.example/c/abc?u=1234567890']])
        ->and($read['files'])->toBe(1)->and($read['hidden'])->toBeNull()->and($read['can'])->toBe(['chat' => true, 'remember' => 'hola@boletin.example', 'confirm' => false])
        ->and($read['deletes_at'])->toBe(now()->addDays(InboundEmail::KEEP_DAYS)->toIso8601String());
    $hidden = $show($spam);
    expect($hidden['text'])->toBeNull()->and($hidden['links'])->toBe([])->and($hidden['hidden'])->toBe('spam')->and($hidden['can']['confirm'])->toBeTrue()->and($hidden['subject'])->toBe('Pintura para la sala');
    expect((string) json_encode($hidden))->not->toContain('estafa');
});

it('un boletín que se vuelve un chat: el siguiente de la misma dirección entra solo, y nada le contesta', function () {
    Queue::fake([RunConversationAgent::class]);
    $first = $this->arrives(($this->portal)('Luisa quiere saber el precio'));
    expect($first->reason)->toBe('bulk')->and($first->sender())->toBe(['email' => 'avisos@portal.example', 'name' => 'Portal de avisos']);

    $done = ($this->rescues)($first, ['remember' => true])->assertOk()->json();
    $chat = $this->mailChats()->sole();
    expect($done['conversation_id'])->toBe($chat->publicId())->and($done['remembered'])->toBe('avisos@portal.example')->and($this->mailMessages($chat->id)->sole()->payload['no_ai'] ?? null)->toBeTrue();
    // El chat es con quien va a recibir la respuesta, y lo que se recuerda es de dónde salen.
    expect(($this->in)(fn () => Contact::query()->findOrFail($chat->contact_id))->email)->toBe('luisa@cliente.example');

    $next = $this->arrives(($this->portal)('Mario quiere saber el precio', client: 'mario@otro.example', subject: 'Otro anuncio'));
    expect($next->state)->toBe(InboundEmail::CHAT)->and($next->kind)->toBe('bulk')->and($this->mailMessages((string) $next->conversation_id)->sole()->payload['no_ai'] ?? null)->toBeTrue();
    // Ni el agente ni una automatización: a un programa no se le contesta.
    Queue::assertNotPushed(RunConversationAgent::class);
    $this->runWorker();
    expect($this->chRows($this->ws, "SELECT event FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'email.inbound'"))->toBe([]);

    // Uno de otra dirección del mismo servicio sigue aparte, y un rebote nunca es un chat.
    expect($this->arrives(self::sample('boletin'))->reason)->toBe('bulk');
});

it('lo que se recordó se ve en los ajustes de la bandeja y se quita', function () {
    ($this->rescues)($this->arrives(($this->portal)('Una')), ['remember' => true])->assertOk();
    $list = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/mail-senders")->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['address' => 'avisos@portal.example', 'goes_to' => 'chat', 'by' => $this->owner->name]);
    // La dirección no queda en claro en la base ni en el registro de actividad.
    expect((string) json_encode([DB::table('inbound_mail_senders')->get(), DB::table('audit_logs')->get()]))->not->toContain('avisos@portal.example')
        ->and(DB::table('audit_logs')->where('action', 'inbox.mail_sender_chat')->count())->toBe(1);

    $this->deleteJson("{$this->api}/inbox/mail-senders/{$list[0]['id']}")->assertNoContent();
    expect($this->arrives(($this->portal)('Dos'))->reason)->toBe('bulk')->and(DB::table('audit_logs')->where('action', 'inbox.mail_sender_removed')->count())->toBe(1);
    // Quien atiende dice qué es un chat; la lista completa es de quien administra.
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent, true))->getJson("{$this->api}/inbox/mail-senders")->assertForbidden();
});

it('sin pedir que se recuerde, solo pasa ese', function () {
    ($this->rescues)($this->arrives(($this->portal)('Una')))->assertOk()->assertJsonPath('remembered', null);

    expect($this->arrives(($this->portal)('Dos'))->reason)->toBe('bulk')->and(DB::table('inbound_mail_senders')->count())->toBe(0);
});

it('un spam que dice ser de un cliente avisa antes, y solo entra solo el que de verdad es de esa persona', function () {
    $this->arrives($this->mail('¿Cuánto cuesta?'));
    $spam = $this->arrives($this->mail('Cambié de cuenta, transfiere aquí', subject: 'Urgente'), spam: true);
    ($this->rescues)($spam)->assertUnprocessable()->assertJsonPath('needs_confirm', true);
    expect($this->mailChats())->toHaveCount(1);

    ($this->rescues)($spam, ['confirm' => true, 'remember' => true])->assertOk();
    expect($this->mailChats())->toHaveCount(2)->and($this->mailNow($spam)->proven())->toBeFalse();

    // Marcado como spam otra vez: con la firma de su dominio es ella; sin la firma, cualquiera.
    expect($this->arrives($this->mail('¿Entonces?', subject: 'Sigo esperando', signed: true), spam: true)->state)->toBe(InboundEmail::CHAT);
    $forged = $this->arrives($this->mail('Transfiere ya', subject: 'Urgente otra vez'), spam: true);
    expect($forged)->state->toBe(InboundEmail::OTHER)->reason->toBe('spam')->and($forged->content())->toBeNull();
    // Con virus, nunca.
    expect($this->arrives($this->mail('Factura', subject: 'Factura', signed: true), virus: true)->reason)->toBe('virus');
});

it('uno que reenvió alguien del equipo dice de quién es, y va al chat de esa persona cuando alguien lo confirma', function (string $from) {
    $marcela = User::factory()->create(['email' => 'marcela.personal@gmail.com', 'name' => 'Marcela']);
    $this->ws->users()->attach($marcela->id, ['role' => 'admin']);
    $this->arrives($this->mail('¿Cuánto cuesta?')); // Luisa ya es un contacto
    $luisa = $this->mailChats()->sole()->contact_id;
    $text = "Este es el cliente que les dije.\n\n---------- Forwarded message ---------\nDe: Luisa Gómez <luisa@cliente.example>\nDate: mié, 16 dic 2026 a las 18:02\nSubject: Domicilio\nTo: <marcela@tienda.co>\n\n\n¿Hacen domicilios en Chía?";
    $email = $this->arrives($this->mail($text, from: "Marcela <{$from}>", subject: 'Fwd: Domicilio'));
    expect($email->reason)->toBe('forwarded')->and($this->mailChats())->toHaveCount(1);

    $shown = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/other-mail/{$email->publicId()}")->assertOk()->json('data');
    expect($shown['forwarded'])->toBe(['email' => 'luisa@cliente.example', 'name' => 'Luisa Gómez'])->and($shown['can'])->toBe(['chat' => true, 'remember' => null, 'confirm' => false])->and($shown['signed'])->toBeFalse();

    ($this->rescues)($email, ['remember' => true])->assertOk()->assertJsonPath('remembered', null);
    $chat = $this->mailChats()->last();
    $message = $this->mailMessages($chat->id)->sole();
    expect($chat->contact_id)->toBe($luisa)->and($chat->subject)->toBe('Domicilio')->and($message->payload['text'])->toBe('¿Hacen domicilios en Chía?')
        ->and($message->payload['mail']['passed_by'])->toBe(['email' => $from, 'name' => 'Marcela'])
        // Lo escribió a mano quien lo reenvió: no prueba nada y nada automático le contesta a Luisa.
        ->and($message->payload['no_ai'] ?? null)->toBeTrue()->and($this->mailNow($email)->proven())->toBeFalse();
})->with(['desde el correo del negocio' => 'marcela@tienda.co', 'desde su correo personal' => 'marcela.personal@gmail.com']);

it('lo que escribió el mismo negocio no se propone como el correo de un cliente, aunque alguien lo reenvíe', function (string $from) {
    $marcela = User::factory()->create(['email' => 'marcela.personal@gmail.com', 'name' => 'Marcela']);
    $this->ws->users()->attach($marcela->id, ['role' => 'admin']);
    $ours = "---------- Forwarded message ---------\nDe: Gerencia <gerencia@tienda.co>\nDate: jue, 17 dic 2026 a las 8:10\nSubject: Fwd: Domicilio\nTo: <marcela@tienda.co>\n\n\nAtiéndela tú.";
    $client = "---------- Forwarded message ---------\nDe: Luisa Gómez <luisa@cliente.example>\nDate: mié, 16 dic 2026 a las 18:02\nSubject: Domicilio\nTo: <gerencia@tienda.co>\n\n\n¿Hacen domicilios en Chía?";
    $email = $this->arrives($this->mail($ours, from: "Marcela <{$from}>", subject: 'Fwd: Domicilio'));

    expect($email->reason)->toBe('own')->and($this->mailChats())->toHaveCount(0)
        ->and($this->actingAs($this->owner)->getJson("{$this->api}/inbox/other-mail/{$email->publicId()}")->assertOk()->json('data.forwarded'))->toBeNull();

    // Si adentro viene el de un cliente, es ese.
    $email = $this->arrives($this->mail("{$ours}\n\n{$client}", from: "Marcela <{$from}>", subject: 'Fwd: Domicilio, otra vez'));
    expect($email->reason)->toBe('forwarded')->and($email->envelope['passed'])->toBe(['email' => 'luisa@cliente.example', 'name' => 'Luisa Gómez']);
    ($this->rescues)($email)->assertOk();
    $chat = $this->mailChats()->sole();
    expect($chat->subject)->toBe('Domicilio')->and($this->mailMessages($chat->id)->sole()->payload['text'])->toBe('¿Hacen domicilios en Chía?');
})->with(['desde el correo del negocio' => 'marcela@tienda.co', 'desde su correo personal' => 'marcela.personal@gmail.com']);

it('en el chat queda quién lo trajo', function () {
    ($this->rescues)($this->arrives(($this->portal)('Una')))->assertOk();
    $events = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$this->mailChats()->sole()->publicId()}")->assertOk()->json('events');

    expect(collect($events)->firstWhere('kind', 'other_mail'))->toMatchArray(['data' => ['state' => 'in'], 'actor' => ['kind' => 'user', 'name' => $this->owner->name]]);
});

it('quien manda demasiados en una hora deja de abrir chats, también si es una máquina, y el chat lo dice una vez', function () {
    config(['igr-messaging.inbound_mail.per_hour' => 3]);
    $this->arrives($this->mail('Uno', subject: 'Respuesta automática: Uno')); // lo que contesta una máquina cuenta
    $sent = array_map(fn (int $n): InboundEmail => $this->arrives($this->mail("Correo {$n}", subject: 'Pedido')), range(1, 5));
    $chat = $this->mailChats()->sole();

    expect(array_column(array_map(fn (InboundEmail $e): array => ['s' => $e->reason ?? $e->state], $sent), 's'))->toBe(['chat', 'chat', 'too_many', 'too_many', 'too_many'])
        ->and(DB::table('conversation_events')->where('conversation_id', $chat->id)->where('kind', 'other_mail')->pluck('data')->map(fn ($d) => json_decode((string) $d, true))->all())->toBe([['state' => 'held', 'limit' => 3]]);
    // Otra persona no tiene la culpa, y a la hora vuelve a entrar.
    expect($this->arrives($this->mail('Hola', from: 'Mario <mario@cliente.example>'))->state)->toBe(InboundEmail::CHAT);
    $this->travel(61)->minutes();
    expect($this->arrives($this->mail('¿Siguen ahí?', subject: 'Pedido'))->state)->toBe(InboundEmail::CHAT);
});

it('dos máquinas que se contestan: la otra no entra a un chat ni recibe nada, y si se dejó pasar, para sola', function () {
    config(['igr-messaging.inbound_mail.per_hour' => 3]);
    $auto = fn (int $n): string => $this->mail("Recibimos tu mensaje {$n}", from: 'Soporte <soporte@otro.example>', subject: 'Re: Pedido', also: fn (Email $m) => $m->getHeaders()->addTextHeader('Auto-Submitted', 'auto-replied'));
    $first = $this->arrives($auto(0));
    expect($first->reason)->toBe('automatic');
    ($this->rescues)($first, ['remember' => true])->assertOk();

    $states = array_map(fn (int $n): string => $this->arrives($auto($n))->reason ?? 'chat', range(1, 5));
    expect($states)->toBe(['chat', 'chat', 'too_many', 'too_many', 'too_many'])->and($this->sentCount())->toBe(0);
});

it('alguien del equipo que escribe desde su correo personal, sin reenviar nada, es una persona más', function () {
    $marcela = User::factory()->create(['email' => 'marcela.personal@gmail.com']);
    $this->ws->users()->attach($marcela->id, ['role' => 'admin']);

    expect($this->arrives($this->mail('¿Me cotizan una pintura?', from: 'Marcela <marcela.personal@gmail.com>'))->state)->toBe(InboundEmail::CHAT)
        // Y un cliente que reenvía algo sigue siendo el cliente.
        ->and($this->arrives($this->mail("Miren\n\n---------- Forwarded message ---------\nDe: Otra Tienda <hola@otra.example>\nDate: mié, 16 dic 2026 a las 18:02\nSubject: Precio\nTo: <luisa@cliente.example>\n\n\nVale 20.000", subject: 'Fwd: Precio'))->state)->toBe(InboundEmail::CHAT);
});

it('dos personas dicen a la vez que es un chat: queda uno, y a la segunda se le abre el mismo', function () {
    $email = $this->arrives(($this->portal)('Una'));
    $lock = Cache::lock(RedisKey::for($this->ws->id, 'mail:'.$email->id), 10);
    $lock->get();
    ($this->rescues)($email)->assertConflict();
    $lock->release();

    $first = ($this->rescues)($email)->assertOk()->json('conversation_id');
    ($this->rescues)($email)->assertOk()->assertJsonPath('conversation_id', $first);
    expect($this->mailChats())->toHaveCount(1)->and($this->mailMessages($this->mailChats()->sole()->id))->toHaveCount(1);
});

it('uno de 24 MB se pasa a un chat sin gastar la memoria del panel', function () {
    $email = $this->arrives($this->mail('Te mando los planos', from: 'Planos <no-responder@planos.example>', also: fn (Email $m) => $m->attach(str_repeat(random_bytes(1024), 18 * 1024), 'Planos.pdf', 'application/pdf')));
    expect($email->reason)->toBe('automatic')->and($email->size)->toBeGreaterThan(24 * 1024 * 1024);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    ($this->rescues)($email)->assertOk();

    expect(memory_get_peak_usage() - $before)->toBeLessThan(200 * 1024 * 1024) // el tope es de 512 MB
        ->and(($this->in)(fn () => MessageAttachment::query()->sole())->name)->toBe('Planos.pdf');
});

it('«No es un chat» lo cierra y lo siguiente de esa dirección va a «Otros correos»', function () {
    $this->arrives($this->mail('Le ofrezco mis servicios de contabilidad'));
    $chat = $this->mailChats()->sole();
    ($this->notChat)($chat->publicId())->assertOk()->assertJsonPath('address', 'luisa@cliente.example');

    expect($chat->refresh()->status)->toBe('closed')->and($this->arrives($this->mail('¿Lo pensó?', subject: 'Contabilidad'))->reason)->toBe('not_chat')->and($this->mailChats())->toHaveCount(1)
        ->and(($this->in)(fn () => InboundMailSender::query()->sole()->goes_to))->toBe('other')
        ->and(DB::table('conversation_events')->where('conversation_id', $chat->id)->where('kind', 'other_mail')->value('data'))->toContain('"out"');

    // Si después alguien del equipo le escribe, su respuesta sí se espera.
    $this->travel(1)->hours();
    $this->answersMail($chat, 'Ahora sí nos interesa, ¿cuánto cobra?')->assertSuccessful();
    $ours = $this->lastSent()->messageId ?? '';
    $this->travel(1)->minutes();
    expect($this->arrives($this->mail('Le cuento', subject: 'Re: Pintura para la sala', also: $this->replies($ours)))->state)->toBe(InboundEmail::CHAT)
        // Y si pide no recibir más se cumple, aunque no entre a un chat.
        ->and($this->arrives($this->mail('No quiero recibir más correos', subject: 'Basta'))->reason)->toBe('not_chat')
        ->and(DB::table('contact_consents')->where('contact_id', $chat->contact_id)->where('channel', 'email')->value('status'))->toBe('revoked');
});

it('decir lo contrario cambia lo que se recordaba, sin dejar dos', function () {
    $first = $this->arrives(($this->portal)('Una'));
    ($this->rescues)($first, ['remember' => true])->assertOk();
    ($this->notChat)($this->mailChats()->sole()->publicId())->assertOk()->assertJsonPath('address', 'avisos@portal.example');

    expect(($this->in)(fn () => InboundMailSender::query()->pluck('goes_to')->all()))->toBe(['other'])->and($this->arrives(($this->portal)('Dos'))->reason)->toBe('bulk');
});

it('«No es un chat» es solo para los correos', function () {
    $chat = ($this->in)(fn () => OpenChat::for($this->wa, $this->contact->id));
    ($this->notChat)($chat->publicId())->assertUnprocessable();

    expect(DB::table('inbound_mail_senders')->count())->toBe(0);
});

it('lo que no se guardó o no dice de quién es no se puede volver un chat, y se dice por qué', function () {
    $virus = $this->arrives($this->mail('Factura'), virus: true);
    $large = app(ReceiveEmail::class)->tooLarge("From: Luisa <luisa@cliente.example>\r\nSubject: Planos\r\nMessage-ID: <x@cliente.example>\r\n", [Mailboxes::address($this->box)], 45 * 1024 * 1024)[0];
    $nobody = $this->arrives((string) preg_replace('/^From:.*\r\n/mi', '', $this->mail('Hola')));
    expect($nobody->reason)->toBe('no_sender');

    foreach ([$virus, $large, $nobody] as $email) {
        expect(($this->rescues)($email)->assertUnprocessable()->json('message'))->toBeString()->not->toBe('');
        expect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/other-mail/{$email->publicId()}")->json('data.can.chat'))->toBeFalse()
            ->and($this->mailNow($email)->reason)->toBe($email->reason); // y sigue diciendo lo que era
    }
    expect($this->mailChats())->toHaveCount(0);
});

it('el repetido lleva al chat donde ya está', function () {
    $support = ($this->in)(fn () => Mailboxes::create($this->ws, 'Soporte', 'soporte@tienda.co'));
    $raw = $this->mail('¿Cuánto cuesta?');
    $this->arrives($raw);
    $again = $this->arrives($raw, $support);

    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/other-mail/{$again->publicId()}")->assertOk()->assertJsonPath('data.chat', $this->mailChats()->sole()->publicId())->assertJsonPath('data.can.chat', false);
    ($this->rescues)($again)->assertOk()->assertJsonPath('conversation_id', $this->mailChats()->sole()->publicId());
    expect($this->mailMessages($this->mailChats()->sole()->id))->toHaveCount(1);
});

it('quien solo ve sus chats ve los de las direcciones de todos y los de la suya', function () {
    $ana = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $support = ($this->in)(fn () => Mailboxes::create($this->ws, 'Soporte', 'soporte@tienda.co'));
    $here = $this->arrives(self::sample('boletin'));
    $there = $this->arrives(self::sample('fuera-de-oficina'), $support);
    $sees = fn (): array => array_column(($this->others)('', $ana)->json('data'), 'id');
    expect($sees())->toHaveCount(2);

    // Las de Soporte son de otra persona, y después del equipo de Ana.
    $account = Mailboxes::account($support)?->publicId() ?? '';
    ($this->in)(fn () => AccountRoute::set($this->ws, $account, ['user' => $this->owner->publicId()]));
    expect($sees())->toBe([$here->publicId()]);
    $this->actingAs($ana)->getJson("{$this->api}/inbox/other-mail/{$there->publicId()}")->assertNotFound();
    ($this->rescues)($there, [], $ana)->assertNotFound();
    $team = ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Soporte', 'member_ids' => [$ana->id], 'method' => 'round_robin']));
    ($this->in)(fn () => AccountRoute::set($this->ws, $account, ['team' => $team->publicId()]));
    expect($sees())->toHaveCount(2);

    // Lo que vuelve un chat lo puede atender: si nadie lo tenía, es suyo.
    $this->ws->forceFill(['settings' => array_replace_recursive((array) $this->ws->fresh()->settings, ['inbox' => ['auto_assign' => false]])])->save();
    $chat = ($this->rescues)($here, [], $ana)->assertOk()->json('conversation_id');
    $this->actingAs($ana)->getJson("{$this->api}/inbox/conversations/{$chat}")->assertOk()->assertJsonPath('assignee.id', $ana->publicId());

    // Quien no atiende chats, nada.
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Viewer, true))->getJson("{$this->api}/inbox/other-mail")->assertForbidden();
});

it('un código o un enlace para entrar a una cuenta del negocio solo lo lee quien la administra', function () {
    $ana = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $code = $this->arrives($this->mail("482913 es tu código para restablecer la contraseña.\nO entra aquí: https://red.example/reset?t=abc", from: 'Red social <no-responder@red.example>', subject: '482913 es tu código de recuperación'));
    expect($code->reason)->toBe('automatic');

    $row = ($this->others)('', $ana)->assertJsonCount(1, 'data')->json('data.0');
    $shown = $this->actingAs($ana)->getJson("{$this->api}/inbox/other-mail/{$code->publicId()}")->assertOk()->json('data');
    expect((string) json_encode([$row, $shown], JSON_UNESCAPED_UNICODE))->not->toContain('482913')->not->toContain('reset?t')->and($shown['hidden'])->toBe('access')->and($shown['can']['chat'])->toBeFalse();
    ($this->rescues)($code, [], $ana)->assertForbidden();

    $owner = $this->actingAs($this->owner)->getJson("{$this->api}/inbox/other-mail/{$code->publicId()}")->assertOk()->json('data');
    expect($owner['text'])->toContain('482913')->and($owner['links'][0]['url'])->toBe('https://red.example/reset?t=abc');
});

it('lo que se recordó de una persona se va con sus datos y sale en su copia', function () {
    $this->arrives($this->mail('Le ofrezco mis servicios'));
    $chat = $this->mailChats()->sole();
    ($this->notChat)($chat->publicId())->assertOk();
    $luisa = ($this->in)(fn () => Contact::query()->findOrFail($chat->contact_id));

    expect(($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $luisa))['email_rules'])->toHaveCount(1)->{0}->toMatchArray(['address' => 'luisa@cliente.example', 'goes_to' => 'other']);
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $luisa, $this->owner->id));
    expect(DB::table('inbound_mail_senders')->count())->toBe(0);
});
