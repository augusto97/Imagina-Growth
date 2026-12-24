<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\UnsubscribeService;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Lo que ya estaba en la fila se vuelve a revisar justo antes del proveedor (0.75.0): quien se dio de baja, quedó excluido o
 * ya compró no lo recibe, el motivo queda a la vista y el cupo de frecuencia vuelve. Nada se queda en la fila para siempre.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    // Martes 17 de noviembre de 2026, 10:00 en Bogotá: dentro de la ventana legal.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.HBg1']]])]);
    Queue::fake([SendMessageJob::class]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
});

/** Encola un mensaje de WhatsApp sin que ningún proceso lo atienda todavía. */
function queuedMessage($test, MessageKind $kind = MessageKind::Marketing, ?string $key = null): Message
{
    $result = ($test->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $test->ws->id, $test->contact->id, Channel::WhatsApp, $kind, 'flow', sourceId: 'fl_01', templateId: 'tpl_wa', idempotencyKey: $key,
    )));
    expect($result->status)->toBe(DispatchResult::QUEUED);

    return ($test->in)(fn () => Message::query()->findOrFail($result->messageId));
}

/** El proceso de la cola toma el mensaje. */
function workMessage($test, Message $message): Message
{
    ($test->in)(fn () => app()->call([new SendMessageJob($test->ws->id, $message->id), 'handle']));

    return $message->refresh();
}

function sentToMeta(): int
{
    return Http::recorded(fn ($r) => str_contains($r->url(), 'graph.test'))->count();
}

function unsubscribeAna($test): void
{
    ($test->in)(fn () => app(UnsubscribeService::class)->unsubscribe($test->ws, $test->contact->id, 'whatsapp', 'channel', 'keyword'));
}

it('quien se da de baja no recibe la promoción que ya estaba en la fila; el motivo queda a la vista y su cupo vuelve', function () {
    $message = queuedMessage($this);
    unsubscribeAna($this);

    workMessage($this, $message);

    expect($message->status)->toBe('denied')->and($message->policy_reason)->toBe(PolicyDecision::UNSUBSCRIBED)
        ->and($message->failed_reason)->toBe('Se dio de baja')->and(sentToMeta())->toBe(0);
    // Si vuelve a aceptar, hoy se le puede escribir: el mensaje que no salió no gastó su cupo del día.
    DB::table('contact_consents')->where('contact_id', $this->contact->id)->update(['status' => 'granted', 'revoked_at' => null, 'granted_at' => now()]);
    expect(workMessage($this, queuedMessage($this))->status)->toBe('sent');
});

it('lo aplazado por la noche tampoco sale si se dio de baja mientras esperaba', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-17 18:59:50', 'America/Bogota'));
    $message = queuedMessage($this);
    $this->travelTo(CarbonImmutable::parse('2026-11-17 19:00:20', 'America/Bogota'));
    expect(workMessage($this, $message)->status)->toBe('deferred');
    unsubscribeAna($this);

    $this->travelTo(CarbonImmutable::parse('2026-11-18 07:00:30', 'America/Bogota'));
    $this->artisan('igr:messages:requeue')->assertSuccessful();
    expect(workMessage($this, $message)->status)->toBe('denied')->and($message->policy_reason)->toBe('unsubscribed')
        ->and($message->deferred_until)->toBeNull()->and(sentToMeta())->toBe(0);
});

it('un excluido a mano o en un registro oficial tampoco lo recibe', function (string $suppression, string $reason) {
    $message = queuedMessage($this);
    DB::table('suppressions')->insert(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp',
        'value_bidx' => BlindIndex::phone($this->ws->id, '+573001234567'), 'reason' => $suppression, 'created_at' => now()]);

    expect(workMessage($this, $message)->status)->toBe('denied')->and($message->policy_reason)->toBe($reason)->and(sentToMeta())->toBe(0);
})->with([['manual', 'suppressed'], ['rne', 'excluded_registry']]);

it('un mensaje de servicio sale aunque se haya dado de baja de las promociones', function () {
    $message = queuedMessage($this, MessageKind::Transactional);
    unsubscribeAna($this);

    expect(workMessage($this, $message)->status)->toBe('sent')->and(sentToMeta())->toBe(1);
});

/** Un recorrido de carrito abandonado con su paso de envío y el mensaje en la fila. */
function cartReminder($test, string $trigger = 'cart.abandoned', array $props = [], MessageKind $kind = MessageKind::Marketing): array
{
    $run = ($test->in)(fn () => FlowRun::query()->create([
        'workspace_id' => $test->ws->id, 'flow_id' => strtoupper((string) Str::ulid()), 'flow_version_id' => strtoupper((string) Str::ulid()), 'contact_id' => $test->contact->id,
        'status' => FlowRun::COMPLETED, 'started_at' => now()->subHour(), 'context' => ['trigger' => $trigger, 'props' => $props],
    ]));
    ($test->in)(fn () => FlowRunStep::query()->create(['workspace_id' => $test->ws->id, 'run_id' => $run->id, 'node_id' => 'wa1', 'attempt' => 1, 'outcome' => 'sent', 'details' => ['channel' => 'whatsapp'], 'executed_at' => now()]));

    return [$run, queuedMessage($test, $kind, "run:{$run->id}:wa1:1")];
}

function orderOfAna($test, array $attrs = []): Order
{
    return ($test->in)(fn () => Order::query()->forceCreate($attrs + [
        'workspace_id' => $test->ws->id, 'site_id' => strtoupper((string) Str::ulid()), 'external_id' => '1234', 'contact_id' => $test->contact->id,
        'status' => 'processing', 'currency' => 'COP', 'total' => 90000, 'is_paid' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

it('el recordatorio de carrito no llega a quien ya compró, y el paso de la automatización dice por qué', function () {
    [$run, $message] = cartReminder($this);
    orderOfAna($this);

    expect(workMessage($this, $message)->status)->toBe('denied')->and($message->policy_reason)->toBe('already_bought')
        ->and($message->failed_reason)->toBe('Ya compró')->and(sentToMeta())->toBe(0);
    $step = ($this->in)(fn () => FlowRunStep::query()->where('run_id', $run->id)->firstOrFail());
    expect($step->outcome)->toBe('denied')->and($step->details)->toMatchArray(['reason' => 'already_bought', 'channel' => 'whatsapp']);
});

it('sí llega si no ha comprado: un pedido de antes o uno cancelado no cuentan', function () {
    [, $message] = cartReminder($this);
    orderOfAna($this, ['external_id' => '1', 'created_at' => now()->subDays(3)]);
    orderOfAna($this, ['external_id' => '2', 'status' => 'cancelled', 'is_paid' => false]);

    expect(workMessage($this, $message)->status)->toBe('sent');
});

it('el recordatorio de pago no llega si ese pedido ya se pagó', function (bool $paid, string $status) {
    [, $message] = cartReminder($this, 'order.payment_pending', ['order' => ['order_id' => 1234]]);
    orderOfAna($this, ['is_paid' => $paid, 'status' => $paid ? 'processing' : 'on-hold']);

    expect(workMessage($this, $message)->status)->toBe($status);
})->with([[true, 'denied'], [false, 'sent']]);

it('un trabajo que la cola da por perdido cierra su mensaje como vencido', function () {
    $message = queuedMessage($this);
    (new SendMessageJob($this->ws->id, $message->id))->failed(new MaxAttemptsExceededException('attempted too many times'));

    expect($message->refresh()->status)->toBe('failed')->and($message->error_code)->toBe('expired')->and($message->failed_reason)->toBe('Venció antes de poder salir');
    // Uno que ya salió no se toca.
    DB::table('messages')->where('id', $message->id)->update(['status' => 'sent']);
    (new SendMessageJob($this->ws->id, $message->id))->failed();
    expect($message->refresh()->status)->toBe('sent');
});

it('un mensaje perdido en la fila vuelve a la cola y, pasado un día, se cierra sin salir', function () {
    $lost = queuedMessage($this, MessageKind::Transactional, 'lost');
    $old = queuedMessage($this, MessageKind::Transactional, 'old');
    DB::table('messages')->where('id', $lost->id)->update(['queued_at' => now()->subHours(3), 'updated_at' => now()->subHours(3)]);
    DB::table('messages')->where('id', $old->id)->update(['queued_at' => now()->subHours(30), 'updated_at' => now()->subHours(30)]);
    Queue::fake([SendMessageJob::class]);

    $this->artisan('igr:messages:stuck')->assertSuccessful();
    $this->artisan('igr:messages:stuck')->assertSuccessful();   // la segunda pasada no lo encola otra vez

    Queue::assertPushedOn('messages:whatsapp', SendMessageJob::class, fn (SendMessageJob $job) => $job->messageId === $lost->id);
    Queue::assertPushed(SendMessageJob::class, 1);
    expect($lost->refresh()->status)->toBe('queued')->and($old->refresh()->status)->toBe('failed')->and($old->error_code)->toBe('expired');
});

it('un aviso de un pedido que se canceló o se borró mientras esperaba en la fila no sale, sea promoción o no (0.78.0)', function (string $status, string $expected) {
    $order = orderOfAna($this);
    [$run] = cartReminder($this, 'order.created', ['order' => ['order_id' => '1234']]);
    $message = queuedMessage($this, MessageKind::Utility, "run:{$run->id}:wa2:1");
    ($this->in)(fn () => $order->forceFill(['status' => $status])->save());

    expect(workMessage($this, $message)->status)->toBe($expected);
    if ($expected === 'denied') {
        expect($message->policy_reason)->toBe(PolicyDecision::ORDER_CLOSED)->and($message->failed_reason)->toBe('El pedido se canceló o se borró');
    }
})->with([['cancelled', 'denied'], ['trash', 'denied'], ['completed', 'sent']]);

it('«¿sigues ahí?» no sale si mientras estaba en la fila alguien le contestó', function (bool $answered, string $status) {
    // La automatización empezó porque nadie contestaba ese chat (0.93.0): el mensaje se vuelve a mirar justo antes de mandarlo.
    $since = now()->subHour();
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open',
        'awaiting_since' => $since, 'last_inbound_at' => $since, 'last_message_at' => $since]));
    [$run, $message] = cartReminder($this, 'watch.chat_unanswered', ['conversation_id' => 'cnv_'.$chat->id], MessageKind::Transactional);
    ($this->in)(fn () => $run->forceFill(['context' => $run->context + ['watch' => ['moment' => 'chat_unanswered', 'subject' => 'chat', 'thing' => $chat->id, 'since' => $since->utc()->toIso8601ZuluString(), 'settings' => []]]])->save());
    if ($answered) {
        ($this->in)(fn () => $chat->forceFill(['awaiting_since' => null])->save());
    }

    expect(workMessage($this, $message)->status)->toBe($status)->and(sentToMeta())->toBe($answered ? 0 : 1);
    if ($answered) {
        expect($message->policy_reason)->toBe('not_needed')->and($message->failed_reason)->toBe('Ya no hacía falta');
    }
})->with([[true, 'denied'], [false, 'sent']]);
