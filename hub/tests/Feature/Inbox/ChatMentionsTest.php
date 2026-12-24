<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationMention;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\InboxReminder;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Quality\QualityRules;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\NoteMentions;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Messaging\Calls\Support\CallRinging;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Nombrar a un compañero con «@» en una nota (0.88.0, docs/diseno/equipo-en-orden.md §3): a quién nombra el texto, un solo aviso a cada
 * quien, ese chat (y nada más) abierto por 30 días, la vista «Te nombraron» y qué pasa cuando sale del equipo o cambia de perfil.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->push = FakePushNotifier::install();
    $this->ana = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    foreach ([[$this->owner, 'Pedro Dueñas'], [$this->ana, 'Ana Ruiz'], [$this->laura, 'Laura Gómez'], [$this->mateo, 'Mateo Peña'], [$this->viewer, 'Vera Solís']] as [$user, $name]) {
        $user->forceFill(['name' => $name])->save();
    }
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->in = fn (callable $cb) => app(CurrentWorkspace::class)->run($this->ws, $cb);
    $this->chat = mentionsChat($this, 'Carlos', 'Rojas', $this->ana);
    $this->other = mentionsChat($this, 'Marta', 'Díaz', $this->ana);
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.'.Str::random(6)]]])]);
});

function mentionsChat($test, string $first, string $last, ?User $owner, array $more = []): Conversation
{
    return ($test->in)(function () use ($test, $first, $last, $owner, $more) {
        $phone = '+57300'.random_int(1000000, 9999999);
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $first, 'last_name' => $last, 'country' => 'CO', 'phone' => $phone, 'phone_bidx' => BlindIndex::phone($test->ws->id, $phone)]);
        $contact->forceFill(['name_prefix_bidx' => IdentityResolver::namePrefixes($test->ws->id, "{$first} {$last}")])->save();

        return Conversation::query()->create($more + ['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id, 'status' => 'open',
            'assignee_id' => $owner?->id, 'last_message_at' => now(), 'last_inbound_at' => now()->subMinutes(3), 'window_expires_at' => now()->addHours(20)]);
    });
}

/** Una nota en el chat de Carlos, como la escribe el equipo. */
function mentionsNote($test, string $body, ?User $by = null, array $picked = [], ?Conversation $chat = null): array
{
    return $test->actingAs($by ?? $test->ana)->postJson("{$test->api}/conversations/".($chat ?? $test->chat)->publicId().'/notes', ['body' => $body] + ($picked !== [] ? ['mentions' => $picked] : []))
        ->assertCreated()->json();
}

/** @return list<string> los chats de la lista */
function mentionsList($test, User $as, string $query = ''): array
{
    return array_column($test->actingAs($as)->getJson("{$test->api}/conversations{$query}")->assertOk()->json('data'), 'id');
}

it('lee a quién nombra el texto: nombre completo, primer nombre, equipos, tildes y mayúsculas', function () {
    ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas Bogotá', 'member_ids' => [$this->mateo->id], 'method' => 'round_robin']));
    $read = fn (string $body, array $picked = []) => ($this->in)(fn () => NoteMentions::read($this->ws->id, $body, $picked));
    $names = fn (string $body): array => array_column($read($body)['found'], 'label');

    expect($names('@Laura Gómez ¿le damos el 10%?'))->toBe(['Laura Gómez'])
        ->and($names('@laura gomez, mira'))->toBe(['laura gomez'])
        ->and($names('mira esto (@LAURA)'))->toBe(['LAURA'])
        ->and($names('@Ventas Bogotá y @Mateo Peña.'))->toBe(['Ventas Bogotá', 'Mateo Peña'])
        ->and($names("Va:\n@Mateo\n@Laura"))->toBe(['Mateo', 'Laura'])
        // Nada de esto nombra a alguien del equipo.
        ->and($names('escribe a ventas@laura.com o a @tienda_oficial, y @Lauraa no es'))->toBe([])
        ->and($names('@Vera Solís no atiende la bandeja'))->toBe([])
        ->and($names('laura@Laura @@Laura'))->toBe([])
        ->and($names('sin nadie'))->toBe([]);
    // Nombrar dos veces a la misma persona es una vez.
    expect($read('@Laura y @Laura Gómez')['found'])->toHaveCount(1);
});

it('el usuario de una red social no nombra a nadie, y un nombre de dos palabras se entiende sin el apellido', function () {
    ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas y soporte', 'member_ids' => [$this->mateo->id], 'method' => 'round_robin']));
    $this->mateo->forceFill(['name' => 'Juan Pablo Ríos'])->save();
    $this->ana->forceFill(['name' => 'Juan Camilo de la Peña'])->save();
    $names = fn (string $body): array => ($this->in)(fn () => NoteMentions::read($this->ws->id, $body));

    foreach (['escribe desde @laura.gomez', 'es @laura_gomez en Instagram', '@ventas.sonrisa y @laura-2', '@laura.gomez.oficial'] as $handle) {
        expect($names($handle))->toBe(['found' => [], 'which' => []], $handle);
    }
    expect(array_column($names('ya hablé con @Laura. Falta @Laura Gómez.')['found'], 'label'))->toBe(['Laura'])
        // Con dos que empiezan igual, el segundo nombre dice cuál es.
        ->and($names('@Juan Pablo ¿lo llamas?')['found'])->toBe([['label' => 'Juan Pablo', 'user' => $this->mateo->id]])
        ->and($names('@juan camilo de la otra sede')['found'])->toBe([['label' => 'juan camilo', 'user' => $this->ana->id]])
        ->and($names('@Juan ¿lo llamas?'))->toBe(['found' => [], 'which' => ['Juan']])
        ->and(array_column($names('@Ventas y @Laura')['found'], 'label'))->toBe(['Ventas', 'Laura']);
});

it('con dos que se llaman igual manda la que se eligió en la lista, y si no se eligió se dice', function () {
    $this->mateo->forceFill(['name' => 'Laura Gómez'])->save();
    $done = mentionsNote($this, '@Laura Gómez ¿la llamas?');
    expect($done)->toMatchArray(['told' => [], 'which' => ['Laura Gómez']])->and(ConversationMention::query()->withoutGlobalScopes()->count())->toBe(0);

    $done = mentionsNote($this, '@Laura Gómez ¿la llamas?', null, [$this->mateo->publicId()]);
    expect($done)->toMatchArray(['told' => ['Laura Gómez'], 'which' => []])
        ->and(ConversationMention::query()->withoutGlobalScopes()->pluck('user_id')->all())->toBe([$this->mateo->id]);
    // Las dos, cada una por su lado.
    mentionsNote($this, '@Laura Gómez y @Laura Gómez', null, [$this->laura->publicId(), $this->mateo->publicId()]);
    expect(ConversationMention::query()->withoutGlobalScopes()->where('user_id', $this->laura->id)->count())->toBe(1);
});

it('nombrar le abre ese chat y ningún otro: lo lee, deja notas y responde, y el chat no cambia de dueño', function () {
    $url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $this->actingAs($this->laura)->getJson($url)->assertNotFound();
    $note = mentionsNote($this, '@Laura Gómez ¿le damos el 10%?');
    expect($note)->toMatchArray(['told' => ['Laura Gómez'], 'which' => []]);

    $chat = $this->actingAs($this->laura)->getJson($url)->assertOk()->json();
    expect($chat['mention'])->toMatchArray(['note' => $note['id'], 'by' => 'Ana Ruiz', 'seen' => false, 'guest' => true, 'until' => now()->addDays(30)->toIso8601String()])
        ->and($chat['notes'][0]['mentions'])->toBe([['label' => 'Laura Gómez', 'me' => true]])
        ->and($chat['assignee']['id'])->toBe($this->ana->publicId());
    // Para quien lo escribió es el mismo chat, sin nada de «te nombraron».
    $own = $this->actingAs($this->ana)->getJson($url)->assertOk()->json();
    expect($own['mention'])->toBeNull()->and($own['notes'][0]['mentions'])->toBe([['label' => 'Laura Gómez', 'me' => false]]);

    mentionsNote($this, 'Sí, hasta el 10%', $this->laura);
    $this->actingAs($this->laura)->postJson("{$url}/messages", ['client_id' => (string) Str::uuid(), 'type' => 'text', 'text' => 'Hola, soy Laura. Te damos el 10%.'])->assertSuccessful();
    foreach (['peek', 'history?before='.urlencode((string) ($chat['next_before'] ?? 'x')), 'later', 'recap', 'forms'] as $read) {
        expect($this->actingAs($this->laura)->getJson("{$url}/{$read}")->status())->not->toBe(404)->not->toBe(403);
    }
    expect(($this->in)(fn () => $this->chat->refresh())->assignee_id)->toBe($this->ana->id);

    // El otro chat de Ana, y otro chat de la misma persona, siguen cerrados.
    $second = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->chat->contact_id, 'channel_account_id' => $this->email->id, 'status' => 'open',
        'assignee_id' => $this->ana->id, 'last_message_at' => now()]));
    foreach ([$this->other, $second] as $closed) {
        $this->actingAs($this->laura)->getJson("{$this->api}/conversations/{$closed->publicId()}")->assertNotFound();
        $this->actingAs($this->laura)->postJson("{$this->api}/conversations/{$closed->publicId()}/notes", ['body' => 'hola'])->assertNotFound();
    }
    expect(mentionsList($this, $this->laura))->toBe([$this->chat->publicId()])
        ->and(mentionsList($this, $this->laura, '?q=Carlos'))->toBe([$this->chat->publicId()])
        ->and(mentionsList($this, $this->laura, '?q=Marta'))->toBe([]);
});

it('a quien solo nombraron no le abre el perfil, los datos ni los archivos de otros, y no puede cambiar el chat', function () {
    mentionsNote($this, '@Laura Gómez mira');
    $contact = ($this->in)(fn () => Contact::query()->findOrFail($this->chat->contact_id));
    $w = "/api/w/{$this->ws->publicId()}";
    $this->actingAs($this->laura)->getJson("{$w}/contacts/{$contact->publicId()}")->assertNotFound();
    // El panel al lado del chat: lo justo para responder.
    $panel = $this->actingAs($this->laura)->getJson("{$this->api}/conversations/{$this->chat->publicId()}/panel")->assertOk()->json();
    expect(array_keys($panel))->toBe(['guest', 'contact', 'orders', 'cart'])->and(array_diff(array_keys($panel['contact']), ['name', 'phone', 'city', 'orders_count']))->toBe([]);
    $full = $this->actingAs($this->ana)->getJson("{$this->api}/conversations/{$this->chat->publicId()}/panel")->assertOk()->json();
    expect($full)->not->toHaveKey('guest')->and(count($full))->toBeGreaterThan(4);

    // Lo que cambia el chat es de quien lo lleva: 403 con lo que sí puede hacer.
    $url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $calls = [['patch', '', ['status' => 'closed']], ['patch', '', ['labels' => ['vip']]], ['post', '/assign', ['user_id' => $this->laura->publicId()]], ['post', '/take', []], ['post', '/handoff', []],
        ['post', '/team', ['team_id' => null]], ['patch', '/contact', ['first_name' => 'Otro']], ['post', '/unread', []], ['post', '/block', []],
        ['post', '/undo', ['kind' => 'status', 'expect' => 'open', 'restore' => 'closed']], ['post', '/notes', ['body' => 'dile que no', 'for_ai' => true]],
        ['post', '/reminders', ['preset' => 'tomorrow']], ['get', '/highlights', []], ['get', '/contact-suggestions', []]];
    foreach ($calls as [$verb, $path, $data]) {
        $response = $verb === 'get' ? $this->actingAs($this->laura)->getJson($url.$path) : $this->actingAs($this->laura)->{$verb.'Json'}($url.$path, $data);
        expect([$path ?: $verb, $response->status()])->toBe([$path ?: $verb, 403])->and($response->json('message'))->toContain('Te nombraron en este chat');
    }
    expect(($this->in)(fn () => $this->chat->refresh())->only(['status', 'assignee_id']))->toBe(['status' => 'open', 'assignee_id' => $this->ana->id]);

    // Los archivos de ese chat sí; los de otro, no.
    Storage::fake(InboxMedia::DISK);
    $file = fn (Conversation $c): MessageAttachment => ($this->in)(function () use ($c) {
        $message = Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $c->contact_id, 'conversation_id' => $c->id, 'channel' => 'whatsapp', 'channel_account_id' => $this->wa->id,
            'direction' => 'in', 'kind' => MessageKind::Service, 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'image']]);
        $message->forceFill(['conversation_id' => $c->id])->save();
        $path = "inbox/{$this->ws->id}/{$message->id}.jpg";
        Storage::disk(InboxMedia::DISK)->put($path, 'x');

        return MessageAttachment::query()->create(['workspace_id' => $this->ws->id, 'message_id' => $message->id, 'kind' => 'image', 'mime' => 'image/jpeg', 'size' => 1, 'disk_path' => $path, 'created_at' => now()]);
    });
    $this->actingAs($this->laura)->get("{$this->api}/attachments/{$file($this->chat)->publicId()}")->assertOk();
    $this->actingAs($this->laura)->get("{$this->api}/attachments/{$file($this->other)->publicId()}")->assertNotFound();
});

it('no lo puede tomar aunque el chat no tenga dueño, y programa y cancela lo suyo pero no lo de otros', function () {
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => null])->save());
    mentionsNote($this, '@Laura Gómez mira', $this->owner);
    $url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $this->actingAs($this->laura)->postJson("{$url}/take")->assertForbidden();
    $mine = $this->actingAs($this->laura)->postJson("{$url}/scheduled", ['at' => '2026-11-17T15:00', 'type' => 'text', 'text' => 'Te confirmo a las 3'])->assertCreated()->json('data.id');
    $theirs = $this->actingAs($this->owner)->postJson("{$url}/scheduled", ['at' => '2026-11-17T16:00', 'type' => 'text', 'text' => 'Lo del dueño'])->assertCreated()->json('data.id');
    $this->actingAs($this->laura)->deleteJson("{$url}/scheduled/{$theirs}")->assertForbidden();
    $this->actingAs($this->laura)->patchJson("{$url}/scheduled/{$theirs}", ['text' => 'cambiado'])->assertForbidden();
    $this->actingAs($this->laura)->deleteJson("{$url}/scheduled/{$mine}")->assertOk();
});

it('lo que no le sirve para responder no le llega: ni la nota que sacó el chat ni el otro chat de la persona; su recordatorio sí lo quita', function () {
    $web = ($this->in)(function () {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active', 'external_id' => 'web-1', 'identity' => 'tienda.co']);
        $web = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->chat->contact_id, 'channel_account_id' => $account->id, 'status' => 'open',
            'assignee_id' => $this->ana->id, 'last_message_at' => now(), 'last_inbound_at' => now()]);
        ConversationScore::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $web->id, 'contact_id' => $web->contact_id, 'latest' => true, 'score' => 2, 'resolution' => 'human',
            'sentiment' => 'neutral', 'ai_involved' => false, 'messages' => 4, 'source' => 'ai', 'scored_at' => now(),
            // La nota es de lo que Laura escribió ahí antes: ni así la ve quien solo entra porque la nombraron.
            'user_id' => $this->laura->id, 'people_at' => now()]);
        QualityRules::save($this->ws, true);

        return $web;
    });
    mentionsNote($this, '@Laura Gómez mira', null, [], $web);
    $url = "{$this->api}/conversations/{$web->publicId()}";
    $row = fn (User $as): array => collect($this->actingAs($as)->getJson("{$this->api}/conversations?status=all")->assertOk()->json('data'))->firstWhere('id', $web->publicId());
    // La nota la ve quien administra (docs/diseno/equipo-en-orden.md §7) y el otro chat, quien lleva este; a quien solo nombraron, nada.
    foreach ([[$this->owner, 2, $this->chat->publicId()], [$this->ana, null, $this->chat->publicId()], [$this->laura, null, null]] as [$who, $score, $whatsapp]) {
        $chat = $this->actingAs($who)->getJson($url)->assertOk()->json();
        expect([$chat['quality']['score'] ?? null, $chat['visitor']['whatsapp_conversation_id']])->toBe([$score, $whatsapp])
            ->and([$row($who)['quality_score'], $row($who)['visitor']['whatsapp_conversation_id']])->toBe([$score, $whatsapp]);
    }

    // Un recordatorio que ella misma pidió cuando llevaba el chat, todavía lo puede quitar.
    $reminder = ($this->in)(fn () => InboxReminder::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $web->id, 'user_id' => $this->laura->id, 'remind_at' => now()->addDay(), 'status' => 'pending']));
    $theirs = ($this->in)(fn () => InboxReminder::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $web->id, 'user_id' => $this->ana->id, 'remind_at' => now()->addDay(), 'status' => 'pending']));
    $this->actingAs($this->laura)->deleteJson("{$url}/reminders/{$theirs->publicId()}")->assertNotFound();
    $this->actingAs($this->laura)->deleteJson("{$url}/reminders/{$reminder->publicId()}")->assertOk();
});

it('el acceso dura 30 días y si lo vuelven a nombrar cuentan otros 30', function () {
    mentionsNote($this, '@Laura Gómez mira');
    $url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $this->travel(29)->days();
    $this->actingAs($this->laura)->getJson($url)->assertOk();
    mentionsNote($this, '@Laura Gómez otra vez');
    $this->travel(2)->days();
    $this->actingAs($this->laura)->getJson($url)->assertOk(); // el segundo sigue vigente
    $this->travel(29)->days();
    $this->actingAs($this->laura)->getJson($url)->assertNotFound();
    expect(mentionsList($this, $this->laura))->toBe([])->and(mentionsList($this, $this->laura, '?view=mentioned'))->toBe([])
        ->and(($this->in)(fn () => InboxAlerts::canSee($this->ws, $this->chat->refresh(), $this->laura->id)))->toBeFalse();
});

it('le llega un aviso que abre el chat en esa nota, una sola vez aunque lo nombren a él y a su equipo; a quien escribe, nada', function () {
    ($this->in)(fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => [$this->ana->id, $this->laura->id, $this->mateo->id, $this->viewer->id], 'method' => 'round_robin']));
    $note = mentionsNote($this, '@Laura Gómez y @Ventas: ¿le damos el 10%? Lo pide @Ana Ruiz');
    expect($note['told'])->toBe(['Laura Gómez', 'Ventas']);

    $notices = Notice::query()->withoutGlobalScopes()->where('kind', 'conversation.mentioned')->get()->keyBy('user_id');
    expect($notices)->toHaveCount(2)->and($notices->has($this->ana->id))->toBeFalse()->and($notices->has($this->viewer->id))->toBeFalse()
        ->and($notices[$this->laura->id]->title)->toBe('Ana te nombró en el chat de Carlos Rojas')
        ->and($notices[$this->mateo->id]->title)->toBe('Ana nombró a Ventas en el chat de Carlos Rojas')
        ->and($notices[$this->laura->id]->body)->toBe('«@Laura Gómez y @Ventas: ¿le damos el 10%? Lo pide @Ana Ruiz»')
        ->and($notices[$this->laura->id]->url)->toBe("/w/{$this->ws->publicId()}/bandeja/{$this->chat->publicId()}?mencion={$note['id']}");
    $sent = collect($this->push->sent)->where('title', 'Ana te nombró en el chat de Carlos Rojas');
    expect($sent)->toHaveCount(1)->and($sent->first()['user'])->toBe($this->laura->id)->and($sent->first()['body'])->toContain('¿le damos el 10%?');
    // Mateo entra por su equipo.
    $this->actingAs($this->mateo)->getJson("{$this->api}/conversations/{$this->chat->publicId()}")->assertOk();
    expect(ConversationMention::query()->withoutGlobalScopes()->whereNotNull('team_id')->pluck('user_id')->all())->toBe([$this->mateo->id]);
});

it('respeta «Mostrar el mensaje en el aviso», y nombrarse a uno mismo no avisa ni cambia nada', function () {
    ($this->in)(fn () => NoticePreference::query()->updateOrCreate(['workspace_id' => $this->ws->id, 'user_id' => $this->laura->id], ['settings' => ['conversations' => ['preview' => false]]]));
    mentionsNote($this, '@Laura Gómez ¿le damos el 10%?');
    $push = collect($this->push->sent)->firstWhere('user', $this->laura->id);
    expect($push)->not->toBeNull()->and($push['title'])->toBe('Ana te nombró en el chat de Carlos Rojas')->and((string) $push['body'])->not->toContain('10%');

    $done = mentionsNote($this, 'Queda pendiente para @Ana Ruiz');
    expect($done['told'])->toBe([])->and(ConversationMention::query()->withoutGlobalScopes()->where('user_id', $this->ana->id)->count())->toBe(0)
        ->and(Notice::query()->withoutGlobalScopes()->where('user_id', $this->ana->id)->count())->toBe(0);
});

it('«Te nombraron»: la vista con su número hasta que abre el chat, y el aviso de la campana queda leído', function () {
    $list = fn (User $as, string $query = '') => $this->actingAs($as)->getJson("{$this->api}/conversations{$query}")->assertOk()->json();
    expect($list($this->laura)['available']['mentioned'])->toBeFalse()->and($list($this->laura)['counts']['mentioned'])->toBe(0);
    mentionsNote($this, '@Laura Gómez mira');
    ($this->in)(fn () => $this->chat->forceFill(['status' => 'closed', 'unread_count' => 2, 'awaiting_since' => now()->subHour()])->save());

    $page = $list($this->laura, '?view=mentioned');
    expect(array_column($page['data'], 'id'))->toBe([$this->chat->publicId()])->and($page['counts']['mentioned'])->toBe(1)->and($page['available']['mentioned'])->toBeTrue()
        ->and($page['data'][0]['mention'])->toMatchArray(['by' => 'Ana Ruiz', 'seen' => false, 'guest' => true]);
    // Verlo por adelantado (la lista, el chat que se trae al pasar el puntero) no cuenta; «ya lo vio» lo dice la pantalla.
    $this->actingAs($this->laura)->getJson("{$this->api}/conversations/{$this->chat->publicId()}")->assertOk();
    expect($list($this->laura)['counts']['mentioned'])->toBe(1);
    $this->actingAs($this->laura)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/mentions/seen")->assertOk();
    expect($list($this->laura)['counts']['mentioned'])->toBe(0)->and(array_column($list($this->laura, '?view=mentioned')['data'], 'id'))->toBe([$this->chat->publicId()])
        ->and(Notice::query()->withoutGlobalScopes()->where('user_id', $this->laura->id)->whereNull('read_at')->count())->toBe(0);
    // A quien no lo nombraron no le sirve de puerta.
    $this->actingAs($this->mateo)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/mentions/seen")->assertNotFound();
});

it('lo que está por atender es de quien lleva el chat: no suma en los números de quien solo nombraron', function () {
    ($this->in)(fn () => $this->chat->forceFill(['unread_count' => 3, 'awaiting_since' => now()->subHour()])->save());
    $mine = mentionsChat($this, 'Rosa', 'Mora', $this->laura, ['unread_count' => 1]);
    mentionsNote($this, '@Laura Gómez mira');
    $page = $this->actingAs($this->laura)->getJson("{$this->api}/conversations")->assertOk()->json();
    expect(array_column($page['data'], 'id'))->toEqualCanonicalizing([$this->chat->publicId(), $mine->publicId()])
        ->and($page['counts'])->toMatchArray(['unread' => 1, 'unread_view' => 1, 'needs_person' => 0, 'mine' => 1, 'mentioned' => 1])
        ->and(mentionsList($this, $this->laura, '?unread=1'))->toBe([$mine->publicId()])
        ->and(mentionsList($this, $this->laura, '?view=mine'))->toBe([$mine->publicId()])
        ->and(mentionsList($this, $this->laura, '?view=needs_person'))->toBe([])
        ->and($this->actingAs($this->laura)->getJson("{$this->api}/badge")->assertOk()->json('unread'))->toBe(1);
    // Con otro filtro puesto, «No leídos» sigue contando los suyos.
    $filtered = $this->actingAs($this->laura)->getJson("{$this->api}/conversations?channel=whatsapp")->assertOk()->json();
    expect($filtered['data'])->toHaveCount(2)->and($filtered['counts']['unread_view'])->toBe(1);

    // Que lo abra quien solo nombraron no se lo quita de «No leídos» a quienes lo pueden tomar, aunque no tenga dueño.
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => null])->save());
    $read = fn (User $as, Conversation $c) => $this->actingAs($as)->postJson("{$this->api}/conversations/{$c->publicId()}/read")->assertOk()->json('read');
    expect($read($this->laura, $this->chat))->toBeFalse()->and(($this->in)(fn () => $this->chat->refresh())->unread_count)->toBe(3)
        ->and($read($this->laura, $mine))->toBeTrue()->and($read($this->owner, $this->chat))->toBeTrue();
});

it('quien sale del equipo o deja de atender pierde el acceso al instante, y no lo recupera al volver', function () {
    mentionsNote($this, '@Laura Gómez y @Mateo Peña, miren');
    $url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $this->actingAs($this->laura)->getJson($url)->assertOk();
    app(ChangeMemberRole::class)->handle($this->ws, $this->laura, WorkspaceRole::Viewer, WorkspaceRole::Owner);
    $this->actingAs($this->laura)->getJson($url)->assertForbidden();
    app(ChangeMemberRole::class)->handle($this->ws, $this->laura, WorkspaceRole::Agent, WorkspaceRole::Owner);
    $this->actingAs($this->laura)->getJson($url)->assertNotFound();

    $this->actingAs($this->mateo)->getJson($url)->assertOk();
    app(ChangeMemberRole::class)->handle($this->ws, $this->mateo, null, WorkspaceRole::Owner);
    $this->actingAs($this->mateo)->getJson($url)->assertNotFound();
    $this->ws->users()->attach($this->mateo->id, ['role' => WorkspaceRole::Agent->value]);
    $this->actingAs($this->mateo)->getJson($url)->assertNotFound();
});

it('los avisos en vivo y las llamadas usan la misma regla, sin mirar a uno por uno', function () {
    mentionsNote($this, '@Laura Gómez mira');
    ($this->in)(function () {
        $chat = $this->chat->refresh();
        expect(InboxAlerts::canSee($this->ws, $chat, $this->laura->id))->toBeTrue()->and(InboxAlerts::canSee($this->ws, $chat, $this->mateo->id))->toBeFalse()
            ->and(InboxAlerts::canSee($this->ws, $chat, $this->owner->id))->toBeTrue()->and(InboxAlerts::canSee($this->ws, $chat, $this->viewer->id))->toBeFalse()
            ->and(CallRinging::canAnswer(WorkspaceRole::Agent, $this->laura->id, $chat))->toBeTrue()
            ->and(CallRinging::canAnswer(WorkspaceRole::Agent, $this->mateo->id, $chat))->toBeFalse();
        DB::enableQueryLog();
        expect(ChatAccess::among($chat, [$this->laura->id, $this->mateo->id, $this->ana->id, $this->owner->id]))->toEqualCanonicalizing([$this->laura->id, $this->ana->id])
            ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(2);
        DB::disableQueryLog();
    });
});

it('la lista no pregunta por cada fila: las mismas consultas con uno que con ocho chats', function () {
    $count = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->laura)->getJson("{$this->api}/conversations")->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    mentionsNote($this, '@Laura Gómez mira');
    $count(); // calienta las cachés
    $one = $count();
    foreach (range(1, 7) as $i) {
        mentionsNote($this, '@Laura Gómez mira', null, [], mentionsChat($this, "Cliente {$i}", 'Uno', $this->ana));
    }
    expect($count())->toBe($one)->and(mentionsList($this, $this->laura))->toHaveCount(8);
});

it('una instrucción para la IA no nombra a nadie, y al borrar los datos de la persona se va todo', function () {
    // La IA la lee para escribirle al cliente: queda el nombre, sin la «@»; lo que no es de nadie del equipo no se toca.
    $this->actingAs($this->ana)->postJson("{$this->api}/conversations/{$this->chat->publicId()}/notes", ['body' => '@Mateo, dile que @Laura Gómez lo llama y que nos siga en @tienda.sonrisa', 'for_ai' => true])
        ->assertCreated()->assertJson(['told' => [], 'which' => [], 'body' => 'Mateo, dile que Laura Gómez lo llama y que nos siga en @tienda.sonrisa']);
    expect(ConversationMention::query()->withoutGlobalScopes()->count())->toBe(0);
    mentionsNote($this, '@Laura Gómez mira');
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, Contact::query()->findOrFail($this->chat->contact_id)));
    expect(ConversationMention::query()->withoutGlobalScopes()->count())->toBe(0)->and(ConversationNote::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Notice::query()->withoutGlobalScopes()->where('kind', 'conversation.mentioned')->count())->toBe(0);
});

it('una respuesta rápida de quien solo fue nombrado manda el mensaje y no le hace nada al chat', function () {
    $reply = $this->actingAs($this->owner)->postJson("{$this->api}/quick-replies", ['shortcut' => 'listo', 'title' => 'Listo', 'body' => 'Quedó listo.', 'steps' => [['type' => 'labels', 'add' => ['Listo'], 'remove' => []], ['type' => 'close']]])
        ->assertCreated()->json('id');
    mentionsNote($this, '@Laura Gómez ¿le confirmas?');
    $url = "{$this->api}/conversations/{$this->chat->publicId()}";
    $sent = $this->actingAs($this->laura)->postJson("{$url}/messages", ['client_id' => (string) Str::uuid(), 'type' => 'text', 'text' => 'Quedó listo.', 'quick_reply_id' => $reply])->assertCreated();
    expect($sent->json('steps'))->toBeNull();
    // Programada, tampoco: ni al salir.
    $this->postJson("{$url}/scheduled", ['preset' => 'in_1h', 'type' => 'text', 'text' => 'Te cuento en un rato', 'quick_reply_id' => $reply])->assertCreated();
    expect($this->getJson("{$url}/later")->assertOk()->json('data.scheduled.0.does'))->toBe([]);
    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    // La que solo hace cosas, sin mensaje, es del que lleva el chat; y la barra de varios no lo toca.
    $only = $this->actingAs($this->owner)->postJson("{$this->api}/quick-replies", ['shortcut' => 'cerrar', 'title' => 'Cerrar', 'body' => '', 'steps' => [['type' => 'close']]])->assertCreated()->json('id');
    $this->actingAs($this->laura)->postJson("{$url}/quick-replies/{$only}/run", ['client_id' => (string) Str::uuid()])->assertForbidden();
    $this->postJson("{$this->api}/bulk", ['action' => 'close', 'conversations' => [$this->chat->publicId()]])->assertOk()->assertJsonPath('done', 0)->assertJsonPath('skipped', [['reason' => 'gone', 'count' => 1]]);
    expect(($this->in)(fn () => $this->chat->refresh()->only(['status', 'labels', 'assignee_id'])))->toBe(['status' => 'open', 'labels' => null, 'assignee_id' => $this->ana->id])
        ->and(($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'out')->count()))->toBe(2);
});
