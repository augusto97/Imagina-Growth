<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Nuevo chat» y «Escribir» (C1, 0.27.0): POST inbox/conversations abre el chat de una persona o lo crea vacío, sin
 * enviar nada, con los permisos de la bandeja.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->agentUser = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox/conversations";
});

function startedChat(string $publicId): Conversation
{
    return Conversation::withoutGlobalScopes()->findOrFail(substr($publicId, 4));
}

it('crea el chat vacío de una persona y lo asigna a quien lo empieza', function () {
    $res = $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $this->contact->publicId()])
        ->assertCreated()->assertJson(['created' => true, 'contact_created' => false]);

    $c = startedChat($res->json('conversation_id'));
    expect($c->contact_id)->toBe($this->contact->id)
        ->and($c->channel_account_id)->toBe($this->wa->id)
        ->and($c->status)->toBe('open')
        ->and($c->assignee_id)->toBe($this->owner->id)
        ->and($c->window_expires_at)->toBeNull()
        ->and(Message::withoutGlobalScopes()->where('conversation_id', $c->id)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'conversation.started')->where('workspace_id', $this->ws->id)->count())->toBe(1);

    // La segunda vez abre el mismo chat, sin crear otro ni auditar de nuevo.
    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $this->contact->publicId()])
        ->assertOk()->assertJson(['conversation_id' => $c->publicId(), 'created' => false]);
    expect(Conversation::withoutGlobalScopes()->where('contact_id', $this->contact->id)->count())->toBe(1);

    // El chat se abre como cualquier otro: ventana cerrada, así el editor ofrece una plantilla.
    $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}")->assertOk();
});

it('reutiliza el chat de WhatsApp que ya existe', function () {
    $existing = app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'closed',
        'last_message_at' => now()->subDays(3),
    ]));

    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $this->contact->publicId()])
        ->assertOk()->assertJson(['conversation_id' => $existing->publicId(), 'created' => false]);
});

it('crea a la persona con el número y el nombre que escribió el equipo', function () {
    $res = $this->actingAs($this->owner)->postJson($this->api, ['phone' => '+57 310 555 1234', 'name' => 'Carlos  Pérez Gómez'])
        ->assertCreated()->assertJson(['created' => true, 'contact_created' => true]);

    $c = startedChat($res->json('conversation_id'));
    $contact = Contact::withoutGlobalScopes()->findOrFail($c->contact_id);
    expect($contact->workspace_id)->toBe($this->ws->id)
        ->and($contact->phone)->toBe('+573105551234')
        ->and($contact->phone_bidx)->toBe(BlindIndex::phone($this->ws->id, '+573105551234'))
        ->and($contact->first_name)->toBe('Carlos')
        ->and($contact->last_name)->toBe('Pérez Gómez')
        ->and($contact->lifecycle_stage)->toBe('lead')
        ->and($contact->country)->toBe('CO')
        ->and(DB::table('contact_identities')->where('contact_id', $contact->id)->where('type', 'phone_hash')->count())->toBe(1)
        // Sin consentimiento: escribirle no lo crea.
        ->and(DB::table('contact_consents')->where('contact_id', $contact->id)->count())->toBe(0);
});

it('encuentra a la persona por su número sin cambiarle el nombre', function () {
    $res = $this->actingAs($this->owner)->postJson($this->api, ['phone' => '300 123 4567', 'name' => 'Otra'])
        ->assertCreated()->assertJson(['contact_created' => false]);

    expect(startedChat($res->json('conversation_id'))->contact_id)->toBe($this->contact->id)
        ->and($this->contact->refresh()->first_name)->toBe('Ana');
});

it('dice qué falta en palabras', function () {
    $this->actingAs($this->owner)->postJson($this->api, ['phone' => '123'])
        ->assertUnprocessable()->assertJsonPath('errors.phone.0', 'Escribe un número de WhatsApp válido, con el indicativo del país.');
    $this->actingAs($this->owner)->postJson($this->api, [])->assertUnprocessable()->assertJsonValidationErrors(['contact_id', 'phone']);

    $sinTelefono = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Sin número']));
    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $sinTelefono->publicId()])
        ->assertUnprocessable()->assertJsonPath('message', 'Esta persona no tiene un WhatsApp guardado. Agrégalo en su perfil para escribirle.');

    $this->wa->forceFill(['status' => 'disconnected'])->save();
    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $this->contact->publicId()])
        ->assertUnprocessable()->assertJsonPath('message', 'Conecta un WhatsApp en Configuración → Conexiones para empezar chats.');
    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $this->contact->publicId(), 'channel_account_id' => $this->wa->publicId()])
        ->assertUnprocessable()->assertJsonPath('message', 'Ese número no está conectado. Revísalo en Configuración → Conexiones.');
});

it('no empieza chats por un canal que necesita que la persona escriba primero', function () {
    $messenger = app(CurrentWorkspace::class)->run($this->ws, fn () => ChannelAccount::query()->create([
        'workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger', 'display_name' => 'Página',
        'status' => 'active', 'external_id' => 'page-1',
    ]));

    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $this->contact->publicId(), 'channel_account_id' => $messenger->publicId()])
        ->assertUnprocessable()->assertJsonPath('message', 'Por ese canal solo puedes responder cuando la persona te escribe primero.');
});

it('sin WhatsApp ni teléfono abre el chat que ya tiene por otro canal', function () {
    $messenger = app(CurrentWorkspace::class)->run($this->ws, function () {
        $page = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
            'display_name' => 'Página', 'status' => 'active', 'external_id' => 'page-1']);
        $person = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luz']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $person->id, 'channel_account_id' => $page->id, 'status' => 'open']);
    });

    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => Contact::withoutGlobalScopes()->findOrFail($messenger->contact_id)->publicId()])
        ->assertOk()->assertJson(['conversation_id' => $messenger->publicId(), 'created' => false]);
});

it('el rol agente empieza sus chats y no entra a los de otra persona', function () {
    // Ana ya tiene un chat que atiende la dueña: el agente no la ve ni por su ID ni por su número.
    app(CurrentWorkspace::class)->run($this->ws, fn () => Conversation::query()->create([
        'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'assignee_id' => $this->owner->id,
    ]));
    $this->actingAs($this->agentUser)->postJson($this->api, ['contact_id' => $this->contact->publicId()])->assertNotFound();
    $this->actingAs($this->agentUser)->postJson($this->api, ['phone' => '+573001234567'])
        ->assertForbidden()->assertJsonPath('message', 'Este chat lo atiende otra persona del equipo. Pídele que te lo asigne.');

    // Un número nuevo: el chat queda suyo y lo puede abrir.
    $res = $this->actingAs($this->agentUser)->postJson($this->api, ['phone' => '+573209998877', 'name' => 'Pedro'])->assertCreated();
    $c = startedChat($res->json('conversation_id'));
    expect($c->assignee_id)->toBe($this->agentUser->id);
    $this->actingAs($this->agentUser)->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations/{$c->publicId()}")->assertOk();
});

it('el agente no abre un chat con el número de una persona que no ve (0.67.0)', function () {
    // Ana existe y no tiene ningún chat: con su número, un agente no se queda con su perfil.
    $this->actingAs($this->agentUser)->postJson($this->api, ['phone' => '+573001234567', 'name' => 'Otro nombre'])
        ->assertForbidden()->assertJsonPath('message', 'Este chat lo atiende otra persona del equipo. Pídele que te lo asigne.');
    expect(Conversation::withoutGlobalScopes()->where('contact_id', $this->contact->id)->count())->toBe(0)
        ->and(Contact::withoutGlobalScopes()->findOrFail($this->contact->id)->first_name)->not->toBe('Otro');

    // Si ya atiende un chat suyo (por otro canal), sí sigue.
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $page = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
            'display_name' => 'Página', 'status' => 'active', 'external_id' => 'page-9']);
        Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $page->id,
            'status' => 'open', 'assignee_id' => $this->agentUser->id]);
    });
    $this->actingAs($this->agentUser)->postJson($this->api, ['phone' => '+573001234567'])->assertSuccessful();

    // La dueña ve a todos: siempre puede.
    $this->actingAs($this->owner)->postJson($this->api, ['phone' => '+573001234567'])->assertSuccessful();
});

it('si el último chat de la persona lo atiende otra persona, abre el más reciente que sí ve (C8)', function () {
    // Ana: el WhatsApp principal lo atiende la dueña (lo más reciente); el agente atiende su Messenger y otro WhatsApp.
    [$messenger, $wa2] = app(CurrentWorkspace::class)->run($this->ws, function () {
        Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
            'status' => 'open', 'assignee_id' => $this->owner->id, 'last_message_at' => now()]);
        $page = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'messenger', 'provider' => 'meta_messenger',
            'display_name' => 'Página', 'status' => 'active', 'external_id' => 'page-1']);
        $second = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'Ventas 2', 'status' => 'active', 'external_id' => 'phone-2']);

        return [
            Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $page->id,
                'status' => 'open', 'assignee_id' => $this->agentUser->id, 'last_message_at' => now()->subHour()]),
            Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $second->id,
                'status' => 'closed', 'assignee_id' => $this->agentUser->id, 'last_message_at' => now()->subDays(2)]),
        ];
    });
    $ask = fn () => $this->actingAs($this->agentUser)->postJson($this->api, ['contact_id' => $this->contact->publicId()]);

    // De WhatsApp primero, aunque su Messenger sea más reciente.
    $ask()->assertOk()->assertJson(['conversation_id' => $wa2->publicId(), 'created' => false]);
    $wa2->forceFill(['assignee_id' => $this->owner->id])->save();
    $ask()->assertOk()->assertJson(['conversation_id' => $messenger->publicId(), 'created' => false]);
    // La dueña sigue abriendo su WhatsApp.
    $this->actingAs($this->owner)->postJson($this->api, ['contact_id' => $this->contact->publicId()])
        ->assertOk()->assertJsonPath('created', false);
    // Si no ve ninguno, el mensaje de siempre (y no le crea otro chat).
    $messenger->forceFill(['assignee_id' => $this->owner->id])->save();
    $this->actingAs($this->agentUser)->postJson($this->api, ['phone' => '+573001234567'])
        ->assertForbidden()->assertJsonPath('message', 'Este chat lo atiende otra persona del equipo. Pídele que te lo asigne.');
    expect(Conversation::withoutGlobalScopes()->where('contact_id', $this->contact->id)->count())->toBe(3);
});

it('pide permiso de la bandeja', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->postJson($this->api, ['phone' => '+573209998877'])->assertForbidden();
});
