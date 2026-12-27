<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\CloseIdleChats;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Messaging\Support\MailboxFixtures;

uses(MailboxFixtures::class);

/*
 * Un correo tiene su propio tiempo (0.96.0, docs/diseno/correo-que-entra.md §4.3): nadie espera que se conteste en quince minutos. Lo que
 * más importa: el aviso, el chat en rojo, «Ahora» y la lista que abre dicen lo mismo, y ni la encuesta ni el cierre solo salen por correo.
 */

beforeEach(function () {
    $this->setUpMailbox();
    $this->travelTo(now()->setTime(15, 0));
});

/** @param array<string, mixed> $response */
function mailService($test, array $response): void
{
    ($test->in)(fn () => $test->ws->forceFill(['settings' => array_replace_recursive((array) $test->ws->settings,
        ['inbox' => ['service' => ServiceLevel::normalize(['response' => ['enabled' => true, 'minutes' => 15, 'hours_only' => false] + $response, 'rating' => ['enabled' => true], 'idle' => ['enabled' => true]])]])])->save());
}

function mailLook($test, Conversation $chat): bool
{
    $now = Conversation::withoutWorkspaceScope()->findOrFail($chat->id);
    WatchResponseTime::dispatchSync($test->ws->id, $chat->id, WaitingChats::clock($now)->getTimestamp());

    return Conversation::withoutWorkspaceScope()->findOrFail($chat->id)->getAttribute('response_late_at') !== null;
}

it('un correo no lleva mucho esperando a los quince minutos, y sí cuando pasa su propio tiempo', function () {
    mailService($this, ['mail_minutes' => 120]);
    $this->arrives($this->mail('¿Tienen vinilo blanco?'));
    $chat = $this->mailChats()->sole();

    $this->travel(20)->minutes();
    expect(mailLook($this, $chat))->toBeFalse();
    $this->travel(101)->minutes();
    expect(mailLook($this, $chat))->toBeTrue();
});

it('«Ahora» y la lista que abre cuentan el correo con su tiempo y los demás chats con el suyo', function () {
    mailService($this, ['mail_minutes' => 120]);
    $this->arrives($this->mail('¿Tienen vinilo blanco?'));
    $mail = $this->mailChats()->sole();
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'ai_mode' => 'off',
        'contact_id' => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Dani'])->id, 'awaiting_since' => now(), 'last_inbound_at' => now(), 'last_message_at' => now()]));
    $now = function (): array {
        Cache::forget(RedisKey::for($this->ws->id, 'inbox:now'));

        return $this->actingAs($this->owner)->getJson("{$this->api}/inbox/now")->assertOk()->json('data');
    };
    $list = fn (): array => array_column($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations?view=needs_person&sort=waiting&waited=15")->assertOk()->json('data'), 'id');

    $this->travel(20)->minutes();
    $data = $now();
    expect($data['waiting'])->toMatchArray(['total' => 2, 'late' => 1])
        ->and(collect($data['waiting']['rows'])->mapWithKeys(fn ($r) => [$r['id'] => $r['late']])->all())->toEqualCanonicalizing([$mail->publicId() => false, $chat->publicId() => true])
        ->and($list())->toBe([$chat->publicId()]);

    $this->travel(101)->minutes();
    $data = $now();
    expect($data['waiting'])->toMatchArray(['total' => 2, 'late' => 2])->and($list())->toHaveCount(2);
});

it('sin un tiempo máximo puesto, un correo lleva mucho después de cuatro horas', function () {
    $this->arrives($this->mail('¿Tienen vinilo blanco?'));
    $late = fn (): int => ($this->in)(fn () => WaitingChats::longerThan(Conversation::query(), $this->ws, 15)->count());

    $this->travel(200)->minutes();
    expect($late())->toBe(0);
    $this->travel(41)->minutes();
    expect($late())->toBe(1);
});

it('el tiempo del correo se guarda, tiene límites y una pestaña de antes no lo cambia', function () {
    $body = ['response' => ['enabled' => true, 'minutes' => 30, 'hours_only' => true, 'reassign' => false, 'away' => false], 'rating' => ['enabled' => false],
        'idle' => ['enabled' => false, 'remind' => true, 'remind_hours' => 4, 'close_hours' => 12, 'text' => null]];
    $put = fn (array $data) => $this->actingAs($this->owner)->putJson("{$this->api}/inbox/service", $data);

    $put($body)->assertOk()->assertJsonPath('service.response.mail_minutes', 240);
    $put(array_replace_recursive($body, ['response' => ['mail_minutes' => 480]]))->assertOk()->assertJsonPath('service.response.mail_minutes', 480);
    $put($body)->assertOk()->assertJsonPath('service.response.mail_minutes', 480);
    $put(array_replace_recursive($body, ['response' => ['mail_minutes' => 0]]))->assertUnprocessable();
    $put(array_replace_recursive($body, ['response' => ['mail_minutes' => 1441]]))->assertUnprocessable();
});

it('por correo no sale ni «¿Cómo te atendimos?» ni «¿Sigues ahí?», y el chat no se cierra solo', function () {
    mailService($this, []);
    $this->arrives($this->mail('¿Tienen vinilo blanco?'));
    $chat = $this->mailChats()->sole();
    $this->answersMail($chat, 'Sí, en blanco mate y brillante.')->assertSuccessful();
    $this->travel(2)->minutes();
    $sent = $this->sentCount();

    $this->travel(5)->days();
    ($this->in)(fn () => app(CloseIdleChats::class)->handle($this->ws));
    expect(Conversation::withoutWorkspaceScope()->findOrFail($chat->id)->status)->toBe('open');

    $this->actingAs($this->owner)->patchJson("{$this->api}/inbox/conversations/{$chat->publicId()}", ['status' => 'closed'])->assertOk();
    $this->travel(10)->minutes();
    expect($this->sentCount())->toBe($sent)
        ->and(Message::withoutWorkspaceScope()->where('conversation_id', $chat->id)->where('direction', 'out')->count())->toBe(1);
});
