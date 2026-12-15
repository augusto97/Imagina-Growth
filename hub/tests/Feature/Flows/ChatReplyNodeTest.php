<?php

use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowRunStep;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Ingest\HubEvents;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * 0.53.0 «Responder en el chat» (`chat_reply`, modulos.md M09): una automatización contesta en el chat donde la persona
 * acaba de escribir (Instagram, Messenger, WhatsApp o la web), como servicio y solo con la ventana de 24 h abierta. Con el
 * evento `social.inbound` sirve para agradecer una mención en una historia o responder una pregunta sugerida.
 */

uses(FlowFixtures::class);

beforeEach(function () {
    $this->flowWorld();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    $this->inWs = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    [$this->instagram, $this->chat] = ($this->inWs)(function () {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'instagram', 'provider' => 'meta_instagram', 'display_name' => '@pinturas',
            'status' => 'active', 'is_default' => true, 'external_id' => '1784', 'config' => ['page_id' => '5551', 'page_access_token' => 'EAAP-token']]);
        $chat = Conversation::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => $account->id, 'contact_id' => $this->contact->id,
            'status' => 'open', 'last_inbound_at' => now(), 'last_message_at' => now(), 'window_expires_at' => now()->addHours(23)]);

        return [$account, $chat];
    });
});

/** Un flujo activo: `social.inbound` con este tipo → responder en el chat. */
function chatReplyFlow($test, string $text, string $type = 'story_mention', int $holdout = 0): Flow
{
    return app(CurrentWorkspace::class)->run($test->ws, function () use ($text, $type, $holdout) {
        $graph = ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'r1', 'type' => 'chat_reply', 'config' => ['text' => $text]]],
            'edges' => [['from' => 'trigger', 'to' => 'r1']]];
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Gracias por la mención', 'holdout_pct' => $holdout,
            'trigger' => ['type' => 'event', 'event' => 'social.inbound', 'filters' => [['prop' => 'type', 'operator' => 'eq', 'value' => $type]]],
            'reentry_policy' => ['mode' => 'always'], 'graph' => $graph])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}

function socialInbound($test, string $type, ?ChannelAccount $account = null): void
{
    $account ??= $test->instagram;
    app(HubEvents::class)->emit($test->ws, 'social.inbound', [
        'message_id' => 'msg_01JFAKEFAKEFAKEFAKEFAKEFAK', 'channel_account_id' => $account->publicId(), 'channel' => $account->channel->value,
        'type' => $type, 'provider' => $account->provider,
    ], $test->contact->id);
}

it('agradece la mención en el mismo chat de Instagram, como servicio y con el nombre', function () {
    $fake = FakeMessageDispatcher::install();
    chatReplyFlow($this, '¡Gracias por la mención, {{ contacto.nombre }}! 💛');

    socialInbound($this, 'text'); // otro tipo: no entra
    expect($fake->dispatched)->toBe([]);
    socialInbound($this, 'story_mention');

    $run = ($this->inWs)(fn () => FlowRun::query()->sole());
    expect($fake->dispatched)->toHaveCount(1)
        ->and($fake->dispatched[0]->channel->value)->toBe('instagram')
        ->and($fake->dispatched[0]->kind->value)->toBe('service')
        ->and($fake->dispatched[0]->channelAccountId)->toBe($this->instagram->id)
        ->and($fake->dispatched[0]->context['text'])->toBe('¡Gracias por la mención, Ana! 💛')
        ->and($fake->dispatched[0]->idempotencyKey)->toBe("run:{$run->id}:r1:1");
    $step = ($this->inWs)(fn () => FlowRunStep::query()->where('node_id', 'r1')->sole());
    expect($step->outcome)->toBe('sent')->and($step->details['channel'])->toBe('instagram');
    // La historia del chat dice que lo mandó una automatización.
    $event = ($this->inWs)(fn () => ConversationEvent::query()->where('conversation_id', $this->chat->id)->where('kind', 'message')->sole());
    expect($event->actor)->toBe('flow');
    expect(($this->inWs)(fn () => $this->chat->refresh()->last_outbound_at))->not->toBeNull();
});

it('sin chat abierto o con la ventana vencida sigue por «falló» y no manda nada', function () {
    $fake = FakeMessageDispatcher::install();
    ($this->inWs)(fn () => $this->chat->forceFill(['window_expires_at' => now()->subMinute()])->save());
    chatReplyFlow($this, 'Gracias');

    socialInbound($this, 'story_mention');

    $step = ($this->inWs)(fn () => FlowRunStep::query()->where('node_id', 'r1')->sole());
    expect($fake->dispatched)->toBe([])->and($step->outcome)->toBe('failed')->and($step->details['reason'])->toBe('no_open_chat');
});

it('si el despachador lo niega (baja, supresión) sigue por «falló»', function () {
    $fake = FakeMessageDispatcher::install()->respondWith(fn () => DispatchResult::denied('suppressed'));
    chatReplyFlow($this, 'Gracias');
    socialInbound($this, 'story_mention');
    $step = ($this->inWs)(fn () => FlowRunStep::query()->where('node_id', 'r1')->sole());
    expect($fake->dispatched)->toBe([])->and($step->outcome)->toBe('denied')->and($step->details['reason'])->toBe('suppressed');
});

it('el grupo de control no manda nada', function () {
    $fake = FakeMessageDispatcher::install();
    $flow = chatReplyFlow($this, 'Gracias', holdout: 50);
    // Fuerza el sorteo: todos al grupo de control.
    ($this->inWs)(fn () => $flow->forceFill(['holdout_pct' => 100])->save());
    socialInbound($this, 'story_mention');

    $step = ($this->inWs)(fn () => FlowRunStep::query()->where('node_id', 'r1')->sole());
    expect($fake->dispatched)->toBe([])->and($step->outcome)->toBe('skipped_holdout');
});

it('valida el texto: obligatorio, hasta 1.000 caracteres y solo datos de la persona y la tienda', function () {
    $errors = fn (array $config) => ($this->inWs)(fn () => app(GraphValidator::class)->validate(Graph::fromArray(['nodes' => [
        ['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'r1', 'type' => 'chat_reply', 'config' => $config],
    ], 'edges' => [['from' => 'trigger', 'to' => 'r1']]]), $this->ws->id));

    expect($errors(['text' => '  '])['r1'])->toContain('Escribe la respuesta (máximo 1000 caracteres).')
        ->and($errors(['text' => str_repeat('a', 1001)])['r1'])->toContain('Escribe la respuesta (máximo 1000 caracteres).')
        ->and(implode(' ', $errors(['text' => 'Tu pedido {{ pedido.numero }}'])['r1']))->toContain('pedido')
        ->and($errors(['text' => 'Hola {{ contacto.nombre }}, gracias'])['r1'] ?? [])->toBe([]);
});
