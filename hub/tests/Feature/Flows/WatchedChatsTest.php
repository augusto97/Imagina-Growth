<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Actions\CloseIdleChats;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\SnoozeChat;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\WaitingFlows;

uses(WaitingFlows::class);

/*
 * «Cuando algo no pasa» en los chats (0.93.0): el cliente no ha vuelto a escribir desde que le contestaron y un chat que lleva en espera.
 * Lo que se cuida: el que nadie ha contestado es de «Nadie de tu equipo le ha respondido», el pospuesto con hora no lleva pendiente, y un
 * recordatorio que manda la propia automatización no vuelve a empezar la cuenta.
 */

beforeEach(fn () => $this->waitingWorld());

it('el cliente no ha vuelto a escribir: cuenta desde que le contestaron y una sola vez', function () {
    $this->waitingFlow($this->watchOf('customer_silent', 1, 'days'));
    $chat = $this->chatOf();

    $this->later(1435);
    expect($this->entered())->toBe([]);
    $this->later(20); // una regla de un día se mira cada cuarto de hora
    $run = $this->runs()[0];
    expect($this->entered())->toBe([$chat->id])->and($run->context['trigger'])->toBe('watch.customer_silent')
        ->and($run->context['props'])->toMatchArray(['conversation_id' => $chat->publicId(), 'channel' => 'whatsapp', 'team_id' => null, 'assignee_id' => null]);
    $this->later(600);
    expect($this->entered())->toHaveCount(1);

    // Escribe, le contestan y otra vez se queda callado: es otra vez.
    $this->chat($chat, ['last_inbound_at' => now(), 'awaiting_since' => now()]);
    $this->later(5);
    $this->chat($chat, ['awaiting_since' => null, 'answered_at' => now(), 'last_outbound_at' => now()]);
    $this->later(1455);
    expect($this->entered())->toBe([$chat->id, $chat->id]);
});

it('no es de este momento el chat que nadie ha contestado, el que espera a una persona o el que tiene algo en camino', function (array $attrs, ?callable $more) {
    $chat = $this->chatOf($attrs);
    if ($more !== null) {
        $this->inside(fn () => $more($chat, $this));
    }
    $this->waitingFlow($this->watchOf('customer_silent', 1, 'hours'));
    $this->later(61);
    expect($this->entered())->toBe([]);
})->with([
    'nadie le ha contestado' => [fn () => ['answered_at' => null, 'last_outbound_at' => null, 'awaiting_since' => now()], null],
    'escribió después de lo último que le dijeron' => [fn () => ['answered_at' => now()->subHour(), 'last_inbound_at' => now()], null],
    'la IA lo pasó y nadie llega' => [fn () => ['ai_hold' => 'handoff', 'person_since' => now()], null],
    'una respuesta de la IA espera que la aprueben' => [fn () => ['ai_hold' => 'review'], null],
    'una acción en curso' => [fn () => ['ai_hold' => 'task'], null],
    'en espera' => [fn () => ['status' => 'pending'], null],
    'cerrado' => [fn () => ['status' => 'closed'], null],
    'nunca ha escrito' => [fn () => ['last_inbound_at' => null], null],
    'un mensaje programado' => [fn () => [], fn (Conversation $c) => DB::table('inbox_scheduled_messages')->insert(['id' => strtoupper((string) str()->ulid()), 'workspace_id' => $c->workspace_id,
        'conversation_id' => $c->id, 'user_id' => strtoupper((string) str()->ulid()), 'type' => 'text', 'payload' => '{}', 'status' => 'scheduled', 'send_at' => now()->addDays(2), 'created_at' => now(), 'updated_at' => now()])],
    'un «Recuérdame» pendiente' => [fn () => [], fn (Conversation $c) => DB::table('inbox_reminders')->insert(['id' => strtoupper((string) str()->ulid()), 'workspace_id' => $c->workspace_id,
        'conversation_id' => $c->id, 'user_id' => strtoupper((string) str()->ulid()), 'remind_at' => now()->addDays(2), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()])],
    'es de la familia' => [fn () => [], fn (Conversation $c) => Contact::query()->whereKey($c->contact_id)->update(['relationship' => 'personal'])],
]);

it('lo que manda la propia automatización no cuenta como respuesta: si el cliente vuelve a escribir, termina', function () {
    $this->waitingFlow($this->watchOf('customer_silent', 1, 'days'), [
        ['id' => 'ask', 'type' => 'chat_reply', 'config' => ['text' => '¿Sigues ahí?']], self::waitStep(1, 'days'), self::messageStep(),
    ]);
    $chat = $this->chatOf(['window_expires_at' => now()->addDays(5)]);
    $answered = $chat->answered_at->toDateTimeString();
    $this->later(1440);
    expect($this->sent->dispatched)->toHaveCount(1)->and($this->runs()[0]->status)->toBe('waiting')
        ->and($this->inside(fn () => $chat->refresh())->answered_at->toDateTimeString())->toBe($answered);

    $this->later(60);
    $this->chat($chat, ['last_inbound_at' => now(), 'awaiting_since' => now()]);
    $this->later(1440);
    expect($this->runs()[0]->exit_reason)->toBe('not_needed')->and($this->sent->dispatched)->toHaveCount(1);
});

it('lo que escribe el equipo desde la bandeja es una respuesta: vuelve a contar desde ahí', function () {
    $this->waitingFlow($this->watchOf('customer_silent', 1, 'days'));
    $chat = $this->chatOf();
    $this->later(1000);
    $this->inside(fn () => app(SendInboxMessage::class)->handle($chat->refresh(), ['type' => 'text', 'text' => 'Aquí sigo por si necesitas algo'], $this->owner->id));
    expect($this->inside(fn () => $chat->refresh())->answered_at->toDateTimeString())->toBe(now()->toDateTimeString());
    $this->later(1430);
    expect($this->entered())->toBe([]);
    $this->later(25);
    expect($this->entered())->toBe([$chat->id]);
});

it('un chat lleva en espera: cuenta desde que lo dejaron así; el pospuesto con hora no', function () {
    $this->waitingFlow($this->watchOf('chat_pending', 4, 'hours'));
    $held = $this->chatOf();
    $snoozed = $this->chatOf([], $this->flowContact('leo@ejemplo.com', '+573009998877')->id);
    $this->later(60);
    $this->inside(function () use ($held, $snoozed) {
        app(UpdateConversation::class)->status($held->refresh(), 'pending', $this->owner->id);
        app(SnoozeChat::class)->handle($snoozed->refresh(), CarbonImmutable::now()->addDays(2), $this->owner->id);
    });
    expect($held->refresh()->pending_since->toDateTimeString())->toBe(now()->toDateTimeString());
    $this->later(238);
    expect($this->entered())->toBe([]);
    $this->later(5);
    expect($this->entered())->toBe([$held->id])->and($this->runs()[0]->context['trigger'])->toBe('watch.chat_pending');

    // Lo abren y lo vuelven a dejar en espera: es otra vez.
    $this->inside(fn () => app(UpdateConversation::class)->status($held->refresh(), 'open', $this->owner->id));
    $this->later(10);
    $this->inside(fn () => app(UpdateConversation::class)->status($held->refresh(), 'pending', $this->owner->id));
    $this->later(243);
    expect($this->entered())->toBe([$held->id, $held->id]);
});

it('en espera contando solo el horario del negocio: la noche no cuenta', function () {
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->settings, ['business_hours' => ['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-18:00', 'sat' => null, 'sun' => null, 'closed_holidays' => true]])])->save();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 16:00:00', 'America/Bogota'));
    $this->waitingFlow($this->watchOf('chat_pending', 4, 'hours', hours: true));
    $chat = $this->chatOf(['status' => 'pending', 'pending_since' => now()]);
    $this->later(600);
    expect($this->entered())->toBe([]);
    $this->travelTo(CarbonImmutable::parse('2026-11-19 09:58:00', 'America/Bogota'));
    $this->later(0);
    expect($this->entered())->toBe([]);
    $this->later(5);
    expect($this->entered())->toBe([$chat->id]);
});

it('solo los chats del canal y del equipo que se eligieron', function (string $moment, array $state) {
    [$sales, $other] = $this->inside(fn () => [InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Ventas', 'member_ids' => []]),
        ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'Segundo', 'status' => 'active'])]);
    $first = $this->inside(fn () => ChannelAccount::query()->where('channel', 'whatsapp')->where('display_name', 'whatsapp')->sole());
    $this->waitingFlow($this->watchOf($moment, 1, 'hours', ['channels' => [$first->publicId()], 'teams' => [$sales->publicId()]]));
    $yes = $this->chatOf(['team_id' => $sales->id, 'channel_account_id' => $first->id] + array_map(fn ($v) => $v === 'now' ? now() : $v, $state));
    foreach ([['team_id' => null, 'channel_account_id' => $first->id], ['team_id' => $sales->id, 'channel_account_id' => $other->id]] as $i => $attrs) {
        $this->chatOf($attrs + array_map(fn ($v) => $v === 'now' ? now() : $v, $state), $this->flowContact("otro{$i}@ejemplo.com", "+57300999887{$i}")->id);
    }
    $this->later(60);
    expect($this->entered())->toBe([$yes->id]);
})->with([['customer_silent', []], ['chat_pending', ['status' => 'pending', 'pending_since' => 'now']]]);

it('la respuesta del agente cuenta como respuesta y el «¿Sigues ahí?» del cierre por inactividad no', function () {
    $chat = $this->chatOf(['answered_at' => null, 'last_outbound_at' => null, 'awaiting_since' => now(), 'window_expires_at' => now()->addDays(5)]);
    $this->travel(3)->minutes();
    $this->inside(fn () => app(AiServiceMessage::class)->send($chat->refresh(), 'Sí tenemos, ¿para qué día lo necesitas?', 'prueba:1'));
    $answered = now()->toDateTimeString();
    expect($this->inside(fn () => $chat->refresh())->answered_at->toDateTimeString())->toBe($answered);

    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['inbox' => ['service' => ['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 3, 'close_hours' => 48]]]])])->save();
    $this->travel(4)->hours();
    $this->inside(fn () => app(CloseIdleChats::class)->handle($this->ws->fresh()));
    $chat = $this->inside(fn () => $chat->refresh());
    expect($chat->idle_reminded_at)->not->toBeNull()->and($chat->last_outbound_at->toDateTimeString())->toBe(now()->toDateTimeString())->and($chat->answered_at->toDateTimeString())->toBe($answered);
});

it('mientras alguien le está contestando (todavía lo puede deshacer), nadie más lo toca', function () {
    $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'));
    $chat = $this->waitingChat(25);
    $this->travel(5)->minutes();
    $held = $this->inside(fn () => HeldSend::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id, 'user_id' => $this->owner->id, 'client_id' => (string) Str::uuid(),
        'items' => [], 'status' => 'held', 'clicked_at' => now(), 'release_at' => now()->addSeconds(10)]));
    $this->later(0);
    expect($this->entered())->toBe([]);
    // Lo deshizo: el cliente sigue sin respuesta.
    $this->inside(fn () => $held->forceFill(['status' => 'undone'])->save());
    $this->later(1);
    expect($this->entered())->toBe([$chat->id]);
});

it('se pausa una semana y vuelve: quien iba a mitad de camino solo sigue si todavía hace falta, y lo de la pausa no entra', function () {
    $flow = $this->waitingFlow($this->watchOf('chat_unanswered', 30, 'minutes'), [self::waitStep(1), self::messageStep()]);
    $still = $this->waitingChat();
    $answered = $this->waitingChat(0, contactId: $this->flowContact('leo@ejemplo.com', '+573009998877')->id);
    $this->later(31);
    expect($this->runs())->toHaveCount(2);

    $this->inside(fn () => app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::PAUSED));
    $this->waitingChat(0, contactId: $this->flowContact('eva@ejemplo.com', '+573008887766')->id);
    $this->later(3 * 1440);
    $this->chat($answered, ['awaiting_since' => null, 'answered_at' => now(), 'last_outbound_at' => now()]);
    $this->later(4 * 1440);
    expect($this->sent->dispatched)->toBe([])->and($this->runs())->toHaveCount(2);

    $this->inside(fn () => app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE));
    $this->later(5);
    expect($this->sent->dispatched)->toHaveCount(1)->and($this->sent->dispatched[0]->contactId)->toBe($still->contact_id)
        ->and(array_map(fn ($run) => $run->exit_reason, $this->runs()))->toEqualCanonicalizing(['completed', 'not_needed']);

    // Lo que empieza a esperar desde ahí sí entra, como siempre.
    $new = $this->waitingChat(0, contactId: $this->flowContact('iris@ejemplo.com', '+573007776655')->id);
    $this->later(31);
    expect(array_slice($this->entered(), 2))->toBe([$new->id]);
});
