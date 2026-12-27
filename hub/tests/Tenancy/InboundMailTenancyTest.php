<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Models\InboundMailSender;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/*
 * El correo que entra (0.96.0): cada correo queda en el negocio de la dirección a la que llegó. La misma persona que les escribe a dos, o el
 * mismo correo con copia a los dos, no junta nada de uno con lo del otro.
 */
beforeEach(function () {
    $this->useIngestInfrastructure();
    Storage::fake('local');
    config(['igr-messaging.inbound_mail.domain' => 'correo.growth.test']);
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, 'Pinturas'); // el mismo nombre: la dirección no puede ser la misma
        $box = app(CurrentWorkspace::class)->run($ws, fn () => Mailboxes::create($ws, 'Ventas', "ventas@{$k}.example"));
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'box' => $box, 'to' => Mailboxes::address($box)];
    }
});

function mailTo(array $to, string $id = 'uno@cliente.example', string $references = ''): array
{
    return app(ReceiveEmail::class)->accept("From: Luisa <luisa@cliente.example>\r\nTo: ventas@a.example\r\nSubject: Pintura\r\nMessage-ID: <{$id}>\r\n{$references}\r\nHola\r\n", $to);
}

it('un correo con copia a dos negocios es uno en cada uno, sin nada en común', function () {
    [$a, $b] = [$this->a, $this->b];
    expect($a->to)->not->toBe($b->to);
    $emails = collect(mailTo([$a->to, $b->to]))->map(fn (InboundEmail $e) => InboundEmail::withoutWorkspaceScope()->findOrFail($e->id));

    expect($emails)->toHaveCount(2)->and($emails->pluck('state')->unique()->all())->toBe(['chat'])->and($emails->pluck('workspace_id')->sort()->values()->all())->toBe(collect([$a->ws->id, $b->ws->id])->sort()->values()->all());
    foreach ([$a, $b] as $one) {
        app(CurrentWorkspace::class)->run($one->ws, function () use ($one) {
            expect(InboundEmail::query()->count())->toBe(1)->and(Conversation::query()->count())->toBe(1)->and(Contact::query()->sole()->workspace_id)->toBe($one->ws->id)
                ->and(InboundMailbox::query()->sole()->id)->toBe($one->box->id);
        });
    }
});

it('contestar con el hilo de otro negocio no llega a su chat', function () {
    [$a, $b] = [$this->a, $this->b];
    mailTo([$a->to]);
    mailTo([$b->to], 'dos@cliente.example', "References: <uno@cliente.example>\r\n");

    $chats = Conversation::withoutWorkspaceScope()->orderBy('id')->get();
    expect($chats)->toHaveCount(2)->and($chats[0]->workspace_id)->toBe($a->ws->id)->and($chats[1]->workspace_id)->toBe($b->ws->id);
    // Y nadie ve ni responde el chat del otro.
    $this->actingAs($b->owner)->getJson("/api/w/{$b->ws->publicId()}/inbox/conversations/{$chats[0]->publicId()}")->assertNotFound();
    $this->actingAs($b->owner)->postJson("/api/w/{$b->ws->publicId()}/inbox/conversations/{$chats[0]->publicId()}/messages", ['type' => 'text', 'text' => 'Hola', 'client_id' => 'x'])->assertNotFound();
});

it('el correo original de un negocio no se abre desde otro', function () {
    [$a, $b] = [$this->a, $this->b];
    $email = mailTo([$a->to])[0]->refresh();
    $path = 'conversations/'.Conversation::withoutWorkspaceScope()->findOrFail($email->conversation_id)->publicId().'/messages/'.Message::withoutWorkspaceScope()->findOrFail($email->message_id)->publicId().'/original';

    $this->actingAs($a->owner)->getJson("/api/w/{$a->ws->publicId()}/inbox/{$path}")->assertOk();
    foreach (['', '.eml'] as $end) {
        $this->actingAs($b->owner)->getJson("/api/w/{$b->ws->publicId()}/inbox/{$path}{$end}")->assertNotFound();
    }
    // Ni con un mensaje ajeno dentro de un chat propio.
    mailTo([$b->to], 'dos@cliente.example');
    $own = Conversation::withoutWorkspaceScope()->where('workspace_id', $b->ws->id)->sole()->publicId();
    $this->getJson("/api/w/{$b->ws->publicId()}/inbox/conversations/{$own}/messages/".Message::withoutWorkspaceScope()->findOrFail($email->message_id)->publicId().'/original')->assertNotFound();
});

it('responder y empezar correos no sale del negocio: ni la vista previa, ni a quién se le escribe, ni los archivos ni la firma', function () {
    [$a, $b] = [$this->a, $this->b];
    mailTo([$a->to]);
    mailTo([$b->to], 'dos@cliente.example');
    $chat = fn ($one) => Conversation::withoutWorkspaceScope()->where('workspace_id', $one->ws->id)->sole();
    $api = fn ($one) => "/api/w/{$one->ws->publicId()}/inbox/conversations";
    $a->ws->forceFill(['name' => 'Pinturas de A'])->save();

    // El mismo dueño podría estar en los dos: aquí cada quien solo entra al suyo.
    $this->actingAs($b->owner)->postJson("{$api($b)}/{$chat($a)->publicId()}/mail-preview", ['text' => 'Hola'])->assertNotFound();
    $this->postJson("{$api($a)}/{$chat($a)->publicId()}/mail-preview", ['text' => 'Hola'])->assertNotFound();
    $mine = $this->postJson("{$api($b)}/{$chat($b)->publicId()}/mail-preview", ['text' => 'Hola'])->assertOk()->json('data.html');
    expect($mine)->toContain('Hola')->not->toContain('Pinturas de A');

    // Citar el mensaje de otro negocio no trae su texto.
    $theirs = Message::withoutWorkspaceScope()->where('workspace_id', $a->ws->id)->sole();
    $theirs->forceFill(['payload' => ['text' => 'Secreto de A'] + (array) $theirs->payload])->save();
    expect($this->postJson("{$api($b)}/{$chat($b)->publicId()}/mail-preview", ['text' => 'Hola', 'reply_to' => $theirs->publicId()])->assertOk()->getContent())->not->toContain('Secreto de A');

    $contact = Contact::withoutWorkspaceScope()->where('workspace_id', $a->ws->id)->sole();
    expect($this->postJson($api($b), ['contact_id' => $contact->publicId(), 'subject' => 'Tu cotización'])->status())->toBeIn([404, 422])
        ->and(Conversation::withoutWorkspaceScope()->where('workspace_id', $b->ws->id)->count())->toBe(1);
});

it('los dominios de un negocio no cuentan como propios en otro', function () {
    [$a, $b] = [$this->a, $this->b];
    $own = fn ($one) => app(CurrentWorkspace::class)->run($one->ws, fn () => Mailboxes::own($one->ws));

    expect($own($a))->toContain('a.example')->not->toContain('b.example')->and($own($b))->toContain('b.example')->not->toContain('a.example');
});

it('nadie ve, cambia ni espera correos en la dirección de otro negocio, aunque sepa cuál es', function () {
    config(['igr-messaging.inbound_mail.via' => 'door']);
    config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()]);
    [$a, $b] = [$this->a, $this->b];
    app(CurrentWorkspace::class)->run($a->ws, fn () => $a->box->forceFill(['confirmation' => ['url' => 'https://mail-settings.google.com/mail/vf-1', 'code' => '918273645', 'from' => 'ventas@a.example'], 'confirmation_at' => now()])->save());
    $api = "/api/w/{$b->ws->publicId()}";

    $mine = $this->actingAs($b->owner)->getJson("{$api}/mailboxes")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b->box->publicId());
    expect($mine->getContent())->not->toContain('918273645')->not->toContain($a->to);
    $this->getJson("{$api}/mailboxes/{$a->box->publicId()}/live")->assertNotFound();
    $this->patchJson("{$api}/mailboxes/{$a->box->publicId()}", ['name' => 'Mía'])->assertNotFound();
    $this->postJson("{$api}/mailboxes/{$a->box->publicId()}/confirmed")->assertNotFound();
    $account = Mailboxes::account($a->box)?->publicId();
    $this->deleteJson("{$api}/channels/{$account}")->assertNotFound();
    $this->getJson("/api/w/{$a->ws->publicId()}/mailboxes")->assertNotFound();
    expect($a->box->refresh()->confirmation)->not->toBeNull();

    // La misma dirección en dos negocios (una agencia, o un negocio que cambió de cuenta): cada uno con la suya, y volver a conectarla no trae la del otro.
    $new = $this->postJson("{$api}/mailboxes", ['public_address' => 'ventas@a.example', 'name' => 'Ventas de A', 'provider' => 'other'])->assertCreated()->json('data.address');
    expect($new)->not->toBe($a->to)->and($new)->not->toBe($b->to);
});

it('«Otros correos» de un negocio no los ve ni los pasa a un chat otro, y lo que uno dice de una dirección no cambia nada en el otro', function () {
    [$a, $b] = [$this->a, $this->b];
    $bulk = fn (object $one, int $n): InboundEmail => InboundEmail::withoutWorkspaceScope()->findOrFail(app(ReceiveEmail::class)->accept(
        "From: Tienda <hola@boletin.example>\r\nTo: ventas@a.example\r\nSubject: Oferta {$n}\r\nMessage-ID: <b{$n}@boletin.example>\r\nList-Unsubscribe: <https://boletin.example/baja>\r\n\r\nOferta\r\n", [$one->to])[0]->id);
    [$ofA, $ofB] = [$bulk($a, 1), $bulk($b, 1)];
    $api = "/api/w/{$b->ws->publicId()}/inbox";

    $this->actingAs($b->owner)->getJson("{$api}/other-mail")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ofB->publicId());
    $this->getJson("{$api}/other-mail/{$ofA->publicId()}")->assertNotFound();
    $this->postJson("{$api}/other-mail/{$ofA->publicId()}/chat")->assertNotFound();
    $this->getJson("/api/w/{$a->ws->publicId()}/inbox/other-mail")->assertNotFound();

    // Lo recuerda A: en B el siguiente sigue aparte, y B no puede ver ni quitar lo de A.
    $rule = $this->actingAs($a->owner)->postJson("/api/w/{$a->ws->publicId()}/inbox/other-mail/{$ofA->publicId()}/chat", ['remember' => true])->assertOk();
    $chat = $rule->json('conversation_id');
    $said = InboundMailSender::withoutWorkspaceScope()->sole();
    expect($bulk($a, 2)->state)->toBe('chat')->and($bulk($b, 2)->state)->toBe('other');
    $this->actingAs($b->owner)->getJson("{$api}/mail-senders")->assertOk()->assertJsonCount(0, 'data');
    $this->deleteJson("{$api}/mail-senders/{$said->publicId()}")->assertNotFound();
    $this->postJson("{$api}/conversations/{$chat}/not-chat")->assertNotFound();
    expect(InboundMailSender::withoutWorkspaceScope()->count())->toBe(1);
});

it('que a un negocio dejen de llegarle correos no lo sabe otro: cada uno se mide con lo suyo', function () {
    config(['igr-messaging.inbound_mail.via' => 'door', 'mail.default' => 'array', 'mail.from.address' => 'no-responder@growth.test', 'mail.from.name' => 'Imagina Growth']);
    config(['igr-messaging.inbound_mail.ready_for' => Reception::mark()]);
    Mail::fake();
    [$a, $b] = [$this->a, $this->b];
    // A los dos les llega algo cada día hábil de septiembre; al primero, solo hasta el lunes 21.
    foreach ([[$a->box, '2026-09-21'], [$b->box, '2026-09-24']] as [$box, $until]) {
        for ($day = CarbonImmutable::parse('2026-09-01 15:00', 'UTC'); $day->toDateString() <= $until; $day = $day->addDay()) {
            if ($day->isWeekday()) {
                InboundEmail::withoutWorkspaceScope()->forceCreate(['workspace_id' => $box->workspace_id, 'mailbox_id' => $box->id, 'mail_key' => hash('sha256', $box->id.$day), 'size' => 900, 'stored' => false,
                    'state' => InboundEmail::CHAT, 'received_at' => $day]);
                InboundMailbox::withoutWorkspaceScope()->whereKey($box->id)->update(['verified_at' => CarbonImmutable::parse('2026-09-01 15:00', 'UTC'), 'last_received_at' => $day]);
            }
        }
    }
    $this->travelTo(CarbonImmutable::parse('2026-09-24 15:30', 'UTC'));
    $this->artisan('igr:mail:silence')->assertSuccessful();

    expect(Mailboxes::account($a->box)?->problem)->toBe('quiet')->and(Mailboxes::account($b->box)?->problem)->toBeNull();
    Mail::assertSent(ConnectionAlertMail::class, 1);
    Mail::assertSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m): bool => $m->hasTo($a->owner->email) && ! $m->hasTo($b->owner->email));
    $this->actingAs($b->owner)->getJson("/api/w/{$b->ws->publicId()}/connections/alerts")->assertOk()->assertJsonPath('data', []);
    $this->getJson("/api/w/{$a->ws->publicId()}/connections/alerts")->assertNotFound();
});
