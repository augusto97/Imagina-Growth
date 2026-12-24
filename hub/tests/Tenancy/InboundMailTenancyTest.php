<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Email\Mailbox\ReceiveEmail;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Support\Tenancy\CurrentWorkspace;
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

it('los dominios de un negocio no cuentan como propios en otro', function () {
    [$a, $b] = [$this->a, $this->b];
    $own = fn ($one) => app(CurrentWorkspace::class)->run($one->ws, fn () => Mailboxes::own($one->ws));

    expect($own($a))->toContain('a.example')->not->toContain('b.example')->and($own($b))->toContain('b.example')->not->toContain('a.example');
});
