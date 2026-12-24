<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Actions\SetInboxStatus;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * «Ausente si deja de responder» (0.88.0, `Actions\MarkAbsent`): tres chats de una persona pasan el tiempo máximo y ella no ha hecho
 * nada. Lo que se cuida es no marcar a quien sí está trabajando.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    Queue::fake([DeliverTeamNotice::class]);
    $this->owner->forceFill(['name' => 'Marta'])->save();
    $this->laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->laura->forceFill(['name' => 'Laura'])->save();
    $this->mateo = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    absentService($this, ['enabled' => true, 'minutes' => 15, 'hours_only' => false, 'away' => true]);
});

/** @param array<string, mixed> $response */
function absentService($test, array $response): void
{
    $settings = (array) ($test->ws->fresh()->settings ?? []);
    $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['service' => ServiceLevel::normalize(['response' => $response])]);
    $test->ws->forceFill(['settings' => $settings])->save();
}

/** Pasan los minutos con la app de esas personas abierta. */
function absentPass($test, int $minutes, User ...$open): void
{
    foreach (range(1, $minutes) as $_) {
        $test->travel(1)->minutes();
        foreach ($open as $user) {
            app(InboxPresence::class)->heartbeat($test->ws->id, $user->id, true);
        }
    }
}

/** Un cliente le escribe a alguien y se queda esperando. */
function absentWaiting($test, User $user, string $name): Conversation
{
    return ($test->in)(function () use ($test, $user, $name) {
        $contact = Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => $name, 'country' => 'CO']);
        $chat = Conversation::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $test->wa->id,
            'status' => 'open', 'opened_at' => now(), 'last_message_at' => now(), 'last_inbound_at' => now(), 'awaiting_since' => now()]);
        app(AssignConversation::class)->assign($chat, $user->id, 'system');

        return $chat;
    });
}

/** El reloj del tiempo máximo revisa esos chats ahora. */
function absentWatch($test, Conversation ...$chats): void
{
    foreach ($chats as $chat) {
        ($test->in)(fn () => app()->call([new WatchResponseTime($test->ws->id, $chat->id, $chat->awaiting_since->getTimestamp()), 'handle']));
    }
}

function absentStatus($test, User $user): ?string
{
    return ($test->in)(fn () => InboxStatus::query()->where('user_id', $user->id)->value('status'));
}

/** @return list<string> */
function absentTitles(): array
{
    return Queue::pushed(DeliverTeamNotice::class)->filter(fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'conversation.marked_absent')->map(fn (DeliverTeamNotice $j) => $j->notice['title'])->values()->all();
}

/** @return list<Conversation> tres clientes de Laura esperando, con ella y Mateo conectados desde hace 20 minutos */
function absentThree($test): array
{
    absentPass($test, 20, $test->laura, $test->mateo);
    $chats = [absentWaiting($test, $test->laura, 'Ana'), absentWaiting($test, $test->laura, 'Beto'), absentWaiting($test, $test->laura, 'Caro')];
    absentPass($test, 15, $test->laura, $test->mateo);

    return $chats;
}

it('con tres chats tarde y sin hacer nada queda «Ausente», deja de recibir y se les avisa a ella y a quien administra', function () {
    [$ana, $beto, $caro] = absentThree($this);
    absentWatch($this, $ana, $beto);
    expect(absentStatus($this, $this->laura))->toBeNull(); // con dos todavía no

    absentWatch($this, $caro);
    expect(absentStatus($this, $this->laura))->toBe('absent')
        ->and(app(InboxPresence::class)->isOnline($this->ws->id, $this->laura->id))->toBeFalse()
        ->and(absentTitles())->toBe(['Quedaste en «Ausente»', 'Laura quedó en «Ausente»']);
    [$hers, $managers] = Queue::pushed(DeliverTeamNotice::class)->filter(fn (DeliverTeamNotice $j) => $j->notice['kind'] === 'conversation.marked_absent')->values()->all();
    expect($hers->notice['userIds'])->toBe([$this->laura->id])->and($managers->notice['userIds'])->toBe([$this->owner->id])->and($managers->notice['path'])->toBe('bandeja?tab=ahora');

    // Su celular abierto no la devuelve: vuelve cuando ella toca «Disponible». Los suyos siguen a su nombre.
    absentPass($this, 2, $this->laura, $this->mateo);
    $new = absentWaiting($this, $this->mateo, 'Diego');
    ($this->in)(fn () => $new->fresh()->forceFill(['assignee_id' => null])->save());
    expect(($this->in)(fn () => app(AssignConversation::class)->auto($new->fresh())))->toBe($this->mateo->id)
        ->and(($this->in)(fn () => $ana->fresh()->assignee_id))->toBe($this->laura->id);
    $this->actingAs($this->laura)->putJson("/api/w/{$this->ws->publicId()}/inbox/status", ['status' => 'available'])->assertOk();
    expect(app(InboxPresence::class)->isOnline($this->ws->id, $this->laura->id))->toBeTrue();
});

it('no la marca si está trabajando o no le tocaba', function (Closure $situation) {
    $chats = $situation($this);
    absentWatch($this, ...$chats);
    expect(absentStatus($this, $this->laura))->not->toBe('absent')->and(absentTitles())->toBe([]);
})->with([
    'está apagado (de fábrica)' => [function ($t) {
        absentService($t, ['enabled' => true, 'minutes' => 15, 'hours_only' => false]);

        return absentThree($t);
    }],
    'escribió hace un momento en otro chat' => [function ($t) {
        $chats = absentThree($t);
        $other = absentWaiting($t, $t->laura, 'Elena');
        ($t->in)(fn () => ConversationEvent::record($t->ws->id, $other->id, 'message', $t->laura->id, []));

        return $chats;
    }],
    'está en una llamada' => [function ($t) {
        $chats = absentThree($t);
        ($t->in)(fn () => Call::query()->create(['workspace_id' => $t->ws->id, 'channel_account_id' => $t->wa->id, 'provider_call_id' => 'wacid.9', 'direction' => 'in',
            'status' => Call::ANSWERED, 'answered_by' => $t->laura->id, 'started_at' => now()->subMinutes(14), 'answered_at' => now()->subMinutes(14)]));

        return $chats;
    }],
    'acaba de volver del almuerzo' => [function ($t) {
        $chats = absentThree($t);
        ($t->in)(fn () => app(SetInboxStatus::class)->handle($t->ws->id, $t->laura->id, 'available', null, $t->laura->id));

        return $chats;
    }],
    'los chats se los pasaron cuando ya esperaban' => [function ($t) {
        absentPass($t, 20, $t->laura, $t->mateo);
        $chats = [absentWaiting($t, $t->mateo, 'Ana'), absentWaiting($t, $t->mateo, 'Beto'), absentWaiting($t, $t->mateo, 'Caro')];
        absentPass($t, 11, $t->laura, $t->mateo);
        ($t->in)(fn () => collect($chats)->each(fn (Conversation $c) => app(AssignConversation::class)->assign($c->fresh(), $t->laura->id, 'system')));
        absentPass($t, 4, $t->laura, $t->mateo);

        return $chats;
    }],
    'son tres esperas del mismo chat' => [function ($t) {
        absentPass($t, 20, $t->laura, $t->mateo);
        $chat = absentWaiting($t, $t->laura, 'Ana');
        absentPass($t, 15, $t->laura, $t->mateo);
        ($t->in)(function () use ($t, $chat) {
            foreach ([1, 2] as $_) {
                ConversationEvent::record($t->ws->id, $chat->id, 'response_late', 'system', ['minutes' => 15, 'user' => $t->laura->publicId()]);
            }
        });

        return [$chat];
    }],
    'ya no tiene la app abierta' => [function ($t) {
        $chats = absentThree($t);
        $t->travel(3)->minutes();

        return $chats;
    }],
    'atiende una sola persona' => [function ($t) {
        $chats = absentThree($t);
        $t->ws->users()->detach([$t->mateo->id, $t->owner->id]);

        return $chats;
    }],
]);

it('se prende en «Tiempo máximo para responder», viene apagado y una pestaña vieja no lo cambia', function () {
    $url = "/api/w/{$this->ws->publicId()}/inbox/service";
    expect(ServiceLevel::DEFAULTS['response']['away'])->toBeFalse();
    $body = ['response' => ['enabled' => true, 'minutes' => 10, 'hours_only' => true, 'reassign' => false], 'rating' => ['enabled' => false],
        'idle' => ['enabled' => false, 'remind' => true, 'remind_hours' => 4, 'close_hours' => 12, 'text' => null]];
    $this->actingAs($this->owner)->putJson($url, $body)->assertOk()->assertJsonPath('service.response.away', true); // estaba prendido
    $body['response']['away'] = false;
    $this->actingAs($this->owner)->putJson($url, $body)->assertOk()->assertJsonPath('service.response.away', false);
});
