<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * «Deshacer un envío» (0.88.0, `HeldSends`, hub/CLAUDE.md §4): nadie guarda, ve, suelta ni deshace lo que otra persona o otro negocio
 * tiene esperando, y el comando manda cada uno por la cuenta de su propio espacio de trabajo.
 */
beforeEach(function () {
    config(['igr-messaging.meta.graph_url' => 'https://graph.test']);
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.T'.Str::random(8)]]])]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    foreach (['a', 'b'] as $k) {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner, "Tienda {$k}");
        $ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        $chat = app(CurrentWorkspace::class)->run($ws, function () use ($ws, $k) {
            $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
                'display_name' => 'WA', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true, 'external_id' => "300{$k}",
                'config' => ['waba_id' => "w{$k}", 'phone_number_id' => "300{$k}", 'access_token' => 'EAAB-prueba']]);
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana', 'country' => 'CO',
                'phone' => '+573001234567', 'phone_bidx' => BlindIndex::phone($ws->id, '+573001234567')]);

            return Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
                'status' => 'open', 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(24)]);
        });
        $this->{$k} = (object) ['owner' => $owner, 'ws' => $ws, 'chat' => $chat, 'client' => (string) Str::uuid(), 'url' => "/api/w/{$ws->publicId()}/inbox/conversations/{$chat->publicId()}"];
    }
    $this->body = fn (string $client, string $text): array => ['client_id' => $client, 'seconds' => 5, 'items' => [['type' => 'text', 'client_id' => $client, 'text' => $text]]];
    foreach (['a', 'b'] as $k) {
        $x = $this->{$k};
        $this->actingAs($x->owner)->postJson("{$x->url}/held", ($this->body)($x->client, "Hola {$k}"))->assertCreated();
    }
});

it('no deja guardar, ver, soltar ni deshacer lo de otro espacio de trabajo', function () {
    [$a, $b] = [$this->a, $this->b];
    $cross = "/api/w/{$b->ws->publicId()}/inbox/conversations/{$a->chat->publicId()}";
    $this->actingAs($b->owner);
    $this->postJson("{$cross}/held", ($this->body)((string) Str::uuid(), 'x'))->assertNotFound();
    // Lo de A desde el chat de B, desde el de A por la ruta de B y por la ruta de A sin ser miembro.
    $this->postJson("{$b->url}/held/{$a->client}/release")->assertNotFound();
    $this->postJson("{$cross}/held/{$a->client}/release")->assertNotFound();
    $this->postJson("{$cross}/held/{$a->client}/undo")->assertNotFound();
    $this->postJson("{$a->url}/held/{$a->client}/undo")->assertNotFound();
    // Con el mismo identificador en su propio chat, la marca es suya y no toca la de A.
    $this->postJson("{$b->url}/held/{$a->client}/undo")->assertOk()->assertJsonPath('data.items', []);

    expect($this->getJson($b->url)->json('held.*.client_id'))->toBe([$b->client])
        ->and(HeldSend::withoutGlobalScopes()->where('workspace_id', $a->ws->id)->sole()->status)->toBe('held');
});

it('dentro del negocio, cada quien ve y maneja solo lo suyo, y hace falta ver el chat para escribir', function () {
    $a = $this->a;
    $admin = $this->addMember($a->ws, WorkspaceRole::Admin, true);
    expect($this->actingAs($admin)->getJson($a->url)->assertOk()->json('held'))->toBe([]);
    $this->postJson("{$a->url}/held/{$a->client}/release")->assertNotFound();
    $this->postJson("{$a->url}/held/{$a->client}/undo")->assertStatus(409);

    // Un asesor que no ve el chat (es de otra persona) no guarda nada en él; si se lo pasaron a otro en esos segundos, lo suyo sí lo maneja.
    $agent = $this->addMember($a->ws, WorkspaceRole::Agent);
    $chat = fn (?string $assignee) => app(CurrentWorkspace::class)->run($a->ws, fn () => $a->chat->forceFill(['assignee_id' => $assignee])->save());
    $chat($a->owner->id);
    $mine = (string) Str::uuid();
    $this->actingAs($agent)->postJson("{$a->url}/held", ($this->body)($mine, 'x'))->assertNotFound();
    $this->postJson("{$a->url}/held/{$mine}/undo")->assertNotFound();
    $chat($agent->id);
    $this->postJson("{$a->url}/held", ($this->body)($mine, 'Ya te ayudo'))->assertCreated();
    $chat($a->owner->id);
    // La pantalla no oyó la respuesta y repite el pedido: se le dice cómo va, no que no salió. Lo que nunca guardó, no entra.
    $this->postJson("{$a->url}/held", ($this->body)($mine, 'Ya te ayudo'))->assertCreated()->assertJsonPath('data.status', 'held')->assertJsonPath('data.items.0.text', 'Ya te ayudo');
    $this->postJson("{$a->url}/held", ($this->body)((string) Str::uuid(), 'Otra cosa'))->assertNotFound();
    $this->postJson("{$a->url}/held/{$mine}/undo")->assertOk()->assertJsonPath('data.status', 'undone')->assertJsonPath('data.items.0.text', 'Ya te ayudo');
});

it('quien solo fue nombrado responde por …/held y busca en el chat; quien no, ni lo uno ni lo otro, y cuando se le acaba tampoco', function () {
    $a = $this->a;
    app(CurrentWorkspace::class)->run($a->ws, fn () => $a->chat->forceFill(['assignee_id' => $a->owner->id])->save());
    [$laura, $mateo] = [$this->addMember($a->ws, WorkspaceRole::Agent), $this->addMember($a->ws, WorkspaceRole::Agent)];
    $laura->forceFill(['name' => 'Laura'])->save();
    $note = $this->actingAs($a->owner)->postJson("{$a->url}/notes", ['body' => '@Laura ¿puedes mirar este pedido?'])->assertCreated()->json('id');
    $closed = function (User $who) use ($a, $note): void {
        $this->actingAs($who)->postJson("{$a->url}/held", ($this->body)((string) Str::uuid(), 'x'))->assertNotFound();
        $this->postJson("{$a->url}/held/".Str::uuid().'/undo')->assertNotFound();
        $this->postJson("{$a->url}/search", ['q' => 'pedido'])->assertNotFound();
        $this->getJson("{$a->url}/stretch?item={$note}")->assertNotFound();
    };
    $closed($mateo);

    $mine = (string) Str::uuid();
    $this->actingAs($laura)->postJson("{$a->url}/held", ($this->body)($mine, 'Hola Ana, soy Laura.'))->assertCreated()->assertJsonPath('data.status', 'held');
    // Ve lo suyo que espera, no lo que está por mandar quien lleva el chat, y tampoco lo toca.
    expect($this->getJson($a->url)->assertOk()->json('held.*.client_id'))->toBe([$mine]);
    $this->postJson("{$a->url}/held/{$a->client}/release")->assertNotFound();
    $this->postJson("{$a->url}/held/{$mine}/release")->assertOk()->assertJsonPath('data.status', 'sent');
    $this->postJson("{$a->url}/search", ['q' => 'pedido'])->assertOk()->assertJsonPath('data.hits', [$note]);
    $this->postJson("{$a->url}/search", ['q' => 'soy laura'])->assertOk()->assertJsonCount(1, 'data.hits');
    expect($this->getJson("{$a->url}/stretch?item={$note}")->assertOk()->json('notes.*.id'))->toBe([$note]);
    // Salió a su nombre, y el chat sigue siendo de quien lo llevaba.
    expect(collect($this->getJson($a->url)->json('messages'))->where('direction', 'out')->map(fn (array $m): array => [$m['text'], $m['author']['name'] ?? null])->last())->toBe(['Hola Ana, soy Laura.', 'Laura'])
        ->and(app(CurrentWorkspace::class)->run($a->ws, fn () => $a->chat->refresh()->assignee_id))->toBe($a->owner->id);

    // Lo que dejó esperando lo sigue manejando ella; abrir el chat para algo más, ya no.
    $last = (string) Str::uuid();
    $this->postJson("{$a->url}/held", ($this->body)($last, 'Ya te confirmo.'))->assertCreated();
    $this->travel(31)->days();
    $closed($laura);
    $this->postJson("{$a->url}/held/{$last}/undo")->assertOk()->assertJsonPath('data.items.0.text', 'Ya te confirmo.');
});

it('quien no atiende la bandeja no puede guardar, soltar ni deshacer', function (WorkspaceRole $role) {
    $a = $this->a;
    $this->actingAs($this->addMember($a->ws, $role, true));
    $this->postJson("{$a->url}/held", ($this->body)((string) Str::uuid(), 'x'))->assertForbidden();
    $this->postJson("{$a->url}/held/{$a->client}/release")->assertForbidden();
    $this->postJson("{$a->url}/held/{$a->client}/undo")->assertForbidden();
})->with([WorkspaceRole::Viewer]);

it('el comando manda cada uno por la cuenta de su espacio de trabajo', function () {
    $this->travel(1)->minutes();
    $this->artisan('igr:inbox:held')->assertSuccessful();
    foreach (['a', 'b'] as $k) {
        $x = $this->{$k};
        $message = Message::withoutGlobalScopes()->where('conversation_id', $x->chat->id)->where('direction', 'out')->sole();
        expect($message->workspace_id)->toBe($x->ws->id)
            ->and($message->channel_account_id)->toBe($x->chat->channel_account_id)
            ->and(HeldSend::withoutGlobalScopes()->where('workspace_id', $x->ws->id)->sole()->status)->toBe('sent');
        Http::assertSent(fn ($r) => str_contains($r->url(), "/300{$k}/") && ($r['text']['body'] ?? null) === "Hola {$k}");
    }
});
