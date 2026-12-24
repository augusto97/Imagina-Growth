<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Actions\RevertContactMerge;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\Verify\HandOver;
use App\Domain\Privacy\Actions\DeleteContactData;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * Una persona que se une con otra a mitad de camino (0.93.0): dos perfiles que eran la misma, o quien comprueba quién es en el chat de la
 * web. Si sus dos chats quedan en uno, la espera es la misma: la automatización sigue en el chat que queda, y no vuelve a empezar.
 */

beforeEach(function () {
    $this->waitingWorld();
    $this->other = $this->flowContact('beto@correo.co', '+573015550102');
    $this->flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'), [
        ['id' => 'tag', 'type' => 'chat_label', 'config' => ['add' => ['Sin respuesta']]], self::waitStep(1), self::messageStep()]);
});

function wmgMerge($test): mixed
{
    return $test->inside(fn () => app(MergeContacts::class)->handle($test->contact->refresh(), $test->other->refresh(), 'manual', $test->owner->id)['merge']);
}

/** @return array<string, list<string>> por cómo va, el chat de cada recorrido */
function wmgRuns($test): array
{
    $by = [];
    foreach ($test->runs() as $run) {
        $by[$run->status.($run->status === FlowRun::EXITED ? ':'.$run->exit_reason : '')][] = $run->context['watch']['thing'];
    }

    return $by;
}

it('sus dos chats quedan en uno: sigue en ese, el mensaje sale una sola vez y no vuelve a empezar', function () {
    $kept = $this->chatOf(['last_message_at' => now()->addMinute()]);
    $chat = $this->waitingChat(0, contactId: $this->other->id);
    $this->later(31);
    expect(wmgRuns($this))->toBe(['waiting' => [$chat->id]]);

    wmgMerge($this);
    expect($this->inside(fn () => Conversation::query()->find($chat->id)))->toBeNull()
        ->and(wmgRuns($this))->toBe(['waiting' => [$kept->id]])
        ->and($this->runs()[0]->context['props']['conversation_id'])->toBe($kept->publicId())
        ->and($this->runs()[0]->contact_id)->toBe($this->contact->id);
    $this->later(5);
    expect($this->runs())->toHaveCount(1);
    $this->later(60);
    expect($this->sent->dispatched)->toHaveCount(1)->and($this->sent->dispatched[0]->contactId)->toBe($this->contact->id)
        ->and(wmgRuns($this))->toBe(['completed' => [$kept->id]]);

    // Le contestan y otra vez se queda esperando: es otra vez.
    $this->chat($kept, ['awaiting_since' => null, 'answered_at' => now()]);
    $this->later(5);
    $this->chat($kept, ['awaiting_since' => now(), 'last_inbound_at' => now()]);
    $this->later(31);
    expect($this->runs())->toHaveCount(2);
});

it('si le contestaron en el que queda, ya no hacía falta', function () {
    $kept = $this->chatOf(['last_message_at' => now()->addMinute()]);
    $this->waitingChat(0, contactId: $this->other->id);
    $this->later(31);
    wmgMerge($this);
    $this->chat($kept, ['awaiting_since' => null, 'answered_at' => now(), 'last_outbound_at' => now()]);
    $this->later(61);
    expect($this->sent->dispatched)->toBe([])->and(wmgRuns($this))->toBe(['exited:not_needed' => [$kept->id]])
        ->and($this->runs()[0]->context['watch']['ended']['what'])->toBe('answered');
});

it('los dos esperaban y los dos entraron: sigue uno solo', function () {
    $this->waitingChat(1);
    $this->waitingChat(0, contactId: $this->other->id);
    $this->later(31);
    expect($this->runs())->toHaveCount(2);
    wmgMerge($this);
    $this->later(5);
    $kept = $this->inside(fn () => Conversation::query()->sole());
    expect(wmgRuns($this))->toEqualCanonicalizing(['waiting' => [$kept->id], 'exited:merged' => [$kept->id]]);
    $this->later(60);
    expect($this->sent->dispatched)->toHaveCount(1)->and($this->runs())->toHaveCount(2);
});

it('si deshacen la unión, cada chat sigue con lo suyo', function () {
    $this->chatOf(['last_message_at' => now()->addMinute()]);
    $chat = $this->waitingChat(0, contactId: $this->other->id);
    $this->later(31);
    $merge = wmgMerge($this);
    $this->inside(fn () => app(RevertContactMerge::class)->handle($merge->refresh(), $this->owner->id));
    expect(wmgRuns($this))->toBe(['waiting' => [$chat->id]])->and($this->runs()[0]->contact_id)->toBe($this->other->id);
    $this->later(61);
    expect($this->sent->dispatched)->toHaveCount(1)->and($this->sent->dispatched[0]->contactId)->toBe($this->other->id)
        ->and(wmgRuns($this))->toBe(['completed' => [$chat->id]]);
});

it('cada uno escribía por un número distinto: los dos chats siguen, y sus recorridos también', function () {
    $line = $this->inside(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Línea 2', 'status' => 'active']));
    $mine = $this->waitingChat();
    $theirs = $this->waitingChat(0, ['channel_account_id' => $line->id], $this->other->id);
    $this->later(31);
    wmgMerge($this);
    $this->later(5);
    expect(wmgRuns($this)['waiting'])->toEqualCanonicalizing([$mine->id, $theirs->id])
        ->and(array_unique(array_map(fn (FlowRun $run): string => $run->contact_id, $this->runs())))->toBe([$this->contact->id]);
});

it('en la web, comprueba quién es después de esperar: el recorrido sigue con ella, en su chat', function (bool $had, bool $older) {
    $web = $this->inside(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Chat de la web', 'status' => 'active']));
    $visitor = $this->inside(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Visitante', 'country' => 'CO', 'lifecycle_stage' => 'visitor']));
    $chat = $this->waitingChat(0, ['channel_account_id' => $web->id], $visitor->id);
    $says = fn (int $daysAgo) => $this->inside(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'contact_id' => $visitor->id, 'channel' => 'web', 'channel_account_id' => $web->id,
        'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['text' => 'Hola'], 'idempotency_key' => 'in-'.$daysAgo]))->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
    $older ? $says(3) : null;
    $says(0);
    $own = $had ? $this->chatOf(['channel_account_id' => $web->id, 'last_inbound_at' => now()->subDays(9), 'last_outbound_at' => now()->subDays(9), 'last_message_at' => now()->subDays(9), 'answered_at' => now()->subDays(9)]) : null;
    $this->later(31);
    expect($this->entered())->toBe([$chat->id]);

    $to = $this->inside(fn () => DB::transaction(fn () => app(HandOver::class)->handle($this->ws->id, $chat->refresh(), $this->contact->id)))['chat'];
    expect($to)->toBe(match (true) {
        ! $older => $chat->id, // el suyo de siempre, o el más reciente de los dos
        $had => $own->id,
        default => $to,
    });
    $this->later(5);
    expect(wmgRuns($this))->toBe(['waiting' => [$to]])->and($this->runs()[0]->contact_id)->toBe($this->contact->id);
    $this->later(60);
    expect($this->sent->dispatched)->toHaveCount(1)->and($this->sent->dispatched[0]->contactId)->toBe($this->contact->id)->and($this->runs())->toHaveCount(1);
})->with(['todo el chat es suyo' => [false, false], 'ya tenía el suyo' => [true, false], 'hay mensajes de otro día' => [false, true], 'de otro día, y ya tenía el suyo' => [true, true]]);

it('borran a la persona a mitad de camino: no sale nada más y no deja rastro de ella', function () {
    $this->waitingChat(0, contactId: $this->other->id);
    $this->later(31);
    $this->inside(fn () => app(DeleteContactData::class)->handle($this->ws, $this->other->refresh()));
    $this->later(61);
    expect($this->sent->dispatched)->toBe([])->and($this->inside(fn () => FlowRun::query()->where('contact_id', $this->other->id)->count()))->toBe(0);
});
