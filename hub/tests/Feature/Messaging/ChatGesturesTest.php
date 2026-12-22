<?php

use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Messaging\Support\MetaChatFixtures;

/*
 * «Visto», «escribiendo…» y botones (0.80.0): al abrir el chat, Meta lo marca como leído (también en el celular del negocio) si el
 * negocio no lo apagó; en Messenger e Instagram la IA muestra que está escribiendo; y las opciones salen como respuestas rápidas,
 * sin quitar el texto numerado para quien no las ve.
 */

uses(MetaChatFixtures::class);

beforeEach(function () {
    $this->setUpMetaChat();
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
    $this->reads = fn (): array => array_values(array_filter($this->graphBodies('/1111/messages'), fn (?array $b) => ($b['status'] ?? null) === 'read'));
    $this->gestures = fn (): array => array_map(fn (array $b) => [$b['recipient']['id'], $b['sender_action']], array_values(array_filter($this->graphBodies('/5551/messages'), fn (?array $b) => isset($b['sender_action']))));
    $this->open = fn (Conversation $c, $who = null) => $this->actingAs($who ?? $this->owner)->postJson("{$this->api}/conversations/{$c->publicId()}/read")->assertOk();
    $this->choices = fn (ChannelAccount $account, array $interactive) => $this->in(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
        $this->ws->id, $this->chatOf($account)->contact_id, $account->channel, MessageKind::Service, 'system', channelAccountId: $account->id,
        context: ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive], idempotencyKey: 'choices:1',
    )));
});

function gesturesAgent($test): void
{
    Queue::fake();
    FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $test->in(fn () => AgentSettings::query()->create(['workspace_id' => $test->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
}

it('abrir el chat marca leído el último mensaje, una sola vez, en WhatsApp, Messenger e Instagram', function () {
    $this->waIn('wamid.G1', ['type' => 'text', 'text' => ['body' => 'Hola']]);
    $this->travel(1)->minutes();
    $this->waIn('wamid.G2', ['type' => 'text', 'text' => ['body' => '¿Están?']]);
    ($this->open)($this->chatOf($this->wa));
    ($this->open)($this->chatOf($this->wa));
    expect(($this->reads)())->toBe([['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => 'wamid.G2']]);

    $this->socialIn('messenger', ['message' => ['mid' => 'm_G1', 'text' => 'Hola']]);
    $this->socialIn('instagram', ['message' => ['mid' => 'm_G2', 'text' => 'Hola']], '7001');
    ($this->open)($this->chatOf($this->messenger));
    ($this->open)($this->chatOf($this->instagram));
    expect(($this->gestures)())->toBe([['9001', 'mark_seen'], ['7001', 'mark_seen']]);
});

it('no lo marca quien solo mira el chat de otra persona, ni en un chat que tiene otra app, ni si Meta falla se nota', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->waIn('wamid.G3', ['type' => 'text', 'text' => ['body' => 'Hola']]);
    $this->chatOf($this->wa)->forceFill(['assignee_id' => $agent->id])->save();
    ($this->open)($this->chatOf($this->wa));
    expect(($this->reads)())->toBe([]);

    $this->socialIn('messenger', ['message' => ['mid' => 'm_G3', 'text' => 'Hola']], '9001', 'standby');
    ($this->open)($this->chatOf($this->messenger));
    expect(($this->gestures)())->toBe([]);

    $this->onGraph = fn (string $path, string $method, ?array $body) => ($body['status'] ?? null) === 'read' ? Http::response(['error' => ['code' => 1]], 500) : null;
    ($this->open)($this->chatOf($this->wa), $agent);
    expect(($this->reads)())->toHaveCount(1)->and((int) $this->chatOf($this->wa)->unread_count)->toBe(0);
});

it('el ajuste se apaga por espacio de trabajo: abrir ya no marca leído y queda en la auditoría', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/settings")->assertOk()->json('read_receipts'))->toBeTrue();
    $this->actingAs($agent)->putJson("{$this->api}/read-receipts", ['enabled' => false])->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$this->api}/read-receipts", [])->assertUnprocessable();
    $this->actingAs($this->owner)->putJson("{$this->api}/read-receipts", ['enabled' => false])->assertOk()->assertJson(['read_receipts' => false]);
    expect($this->actingAs($this->owner)->getJson("{$this->api}/settings")->json('read_receipts'))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'inbox.read_receipts_saved')->where('workspace_id', $this->ws->id)->count())->toBe(1);

    $this->ws->refresh();
    $this->waIn('wamid.G4', ['type' => 'text', 'text' => ['body' => 'Hola']]);
    $this->socialIn('messenger', ['message' => ['mid' => 'm_G4', 'text' => 'Hola']]);
    ($this->open)($this->chatOf($this->wa));
    ($this->open)($this->chatOf($this->messenger));
    expect(($this->reads)())->toBe([])->and(($this->gestures)())->toBe([])->and((int) $this->chatOf($this->wa)->unread_count)->toBe(0);
});

it('la IA muestra «visto» y «escribiendo…» en Messenger, y sin «visto» si el negocio lo apagó', function () {
    gesturesAgent($this);
    $this->socialIn('messenger', ['message' => ['mid' => 'm_G5', 'text' => 'Hola, ¿me ayudas?']]);
    $answer = function (string $mid): void {
        $chat = $this->chatOf($this->messenger);
        $chat->forceFill(['ai_mode' => 'auto', 'ai_hold' => null])->save();
        FakeAiGateway::install()->reply('¡Hola! Claro, cuéntame.');
        $this->in(fn () => app(ConversationAgent::class)->onInbound($chat->fresh(), $this->stored($mid)));
    };
    $answer('m_G5');
    expect(($this->gestures)())->toBe([['9001', 'mark_seen'], ['9001', 'typing_on']]);

    $this->ws->forceFill(['settings' => ['inbox' => ['read_receipts' => false]] + (array) $this->ws->settings])->save();
    $this->graph = [];
    $this->travel(5)->minutes();
    $this->socialIn('messenger', ['message' => ['mid' => 'm_G6', 'text' => '¿Y qué horario tienen?']]);
    $answer('m_G6');
    expect(($this->gestures)())->toBe([['9001', 'typing_on']]);
});

it('las opciones salen como respuestas rápidas con el texto numerado, y tocar una la elige', function () {
    $this->socialIn('messenger', ['message' => ['mid' => 'm_G7', 'text' => 'Hola']]);
    ($this->choices)($this->messenger, WhatsAppInteractive::buttons('¿Qué día te sirve?', [['id' => 'dia_lun', 'title' => 'Lunes'], ['id' => 'dia_mar', 'title' => 'Martes']]));
    $sent = $this->graphBodies('/5551/messages');
    expect(end($sent)['message'])->toBe([
        'text' => "¿Qué día te sirve?\n\n1. Lunes\n2. Martes\n\nResponde con el número de tu opción (1 a 2).",
        'quick_replies' => [['content_type' => 'text', 'title' => 'Lunes', 'payload' => 'dia_lun'], ['content_type' => 'text', 'title' => 'Martes', 'payload' => 'dia_mar']],
    ]);

    $this->socialIn('messenger', ['message' => ['mid' => 'm_G8', 'text' => 'Martes', 'quick_reply' => ['payload' => 'dia_mar']]]);
    $this->travel(1)->minutes();
    expect($this->stored('m_G8')->payload)->toMatchArray(['text' => 'Martes', 'button_payload' => 'dia_mar']);
});

it('respeta los límites de Meta: 13 opciones de 20 letras, y ninguna fuera de las 24 horas', function () {
    $this->socialIn('instagram', ['message' => ['mid' => 'm_G9', 'text' => 'Hola']], '7001');
    $options = array_map(fn (int $n) => ['n' => $n, 'id' => "o{$n}", 'title' => $n === 12 ? 'Miércoles 23 de diciembre · 10:30 a. m.' : "Opción {$n}"], range(1, 15));
    $send = function (?string $tag, string $text = 'Elige una') use ($options): array {
        $this->in(fn () => app(DriverRegistry::class)->for('meta_instagram')->send($this->instagram, new OutgoingMessage(messageId: 'msg', isMarketing: false, to: '7001', text: $text, messagingTag: $tag, options: $options)));
        $sent = $this->graphBodies('/5551/messages');

        return end($sent)['message'];
    };
    $replies = $send(null)['quick_replies'];
    expect($replies)->toHaveCount(13)
        ->and($replies[11])->toBe(['content_type' => 'text', 'title' => '12. Miércoles 23 de…', 'payload' => 'o12'])
        ->and(max(array_map(fn (array $r) => mb_strlen($r['title']), $replies)))->toBeLessThanOrEqual(20)
        ->and($send('HUMAN_AGENT'))->toBe(['text' => 'Elige una']);
    expect(Message::withoutWorkspaceScope()->where('direction', 'out')->count())->toBe(0);
});
