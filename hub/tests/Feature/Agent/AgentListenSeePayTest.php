<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Jobs\WatchUnansweredChat;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Support\ChatInstructions;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Inbox\Understanding\Vision\ReceiptAmount;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AiNoReply;
use App\Domain\Intelligence\Ai\Agent\Support\PaymentClaims;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Notices\Models\Notice;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Queue;

/*
 * El agente con IA escucha, ve y cobra (0.16.0, inteligencia.md §6.13): espera la transcripción, pide que le escriban si
 * no pudo entender, nunca confirma un pago aunque llegue el comprobante (el monto leído sí vale como dato), sigue la
 * instrucción del equipo para ese chat y dice por qué no respondió.
 */
beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
        'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'policies' => ['payment_methods' => 'Nequi, PSE y contraentrega.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
});

/** @param array<string, mixed> $payload */
function lspInbound($test, array $payload): Message
{
    return ($test->in)(fn () => Message::query()->create([
        'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
        'payload' => $payload, 'conversation_id' => $test->conversation->id,
    ]));
}

function lspRun($test, Message $inbound): AgentTurn
{
    ($test->in)(fn () => app(ConversationAgent::class)->onInbound($test->conversation->fresh(), $inbound));

    return ($test->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
}

function lspReceipt(): array
{
    return ['type' => 'image', 'text' => '', 'media' => ['id' => 'M1', 'mime' => 'image/jpeg'],
        'vision' => ['status' => 'done', 'kind' => 'payment_receipt', 'description' => 'Comprobante de una transferencia por Nequi.',
            'receipt' => ['amount' => '85000', 'currency' => 'COP', 'bank' => 'Nequi', 'reference' => 'M12345']]];
}

it('lee la nota de voz como texto y espera mientras se transcribe', function () {
    // Mientras se transcribe, el trabajo del agente se vuelve a encolar en lugar de responder.
    $pending = lspInbound($this, ['type' => 'audio', 'text' => '', 'media' => ['id' => 'A1', 'mime' => 'audio/ogg'], 'transcript' => ['status' => 'pending']]);
    Queue::fake();
    ($this->in)(fn () => (new RunConversationAgent($this->ws->id, $this->conversation->id, $pending->id))->handle(app(ConversationAgent::class)));
    Queue::assertPushed(RunConversationAgent::class, fn (RunConversationAgent $job) => $job->waited === 1 && $job->messageId === $pending->id);
    expect(($this->in)(fn () => AgentTurn::query()->count()))->toBe(0);

    // Ya transcrita, el modelo la recibe como «[Nota de voz] …» y responde.
    ($this->in)(fn () => MediaUnderstanding::record($pending->fresh(), MediaUnderstanding::TRANSCRIPT, ['status' => 'done', 'text' => '¿Hacen envíos a Pereira?', 'provider' => 'local'], false));
    $fake = FakeAiGateway::install()->reply('¡Claro! Enviamos a Pereira.');
    $turn = lspRun($this, $pending->fresh());
    expect($turn->status)->toBe('replied')
        ->and(json_encode($fake->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('[Nota de voz] ¿Hacen envíos a Pereira?');
});

it('si no pudo escuchar la nota de voz, pide que le escriban o pasa el chat según el ajuste', function () {
    $fake = FakeAiGateway::install();
    $audio = lspInbound($this, ['type' => 'audio', 'text' => '', 'media' => ['id' => 'A2', 'mime' => 'audio/ogg'], 'transcript' => ['status' => 'failed', 'reason' => 'provider']]);
    $turn = lspRun($this, $audio);
    // Sin gastar una llamada al modelo.
    expect($fake->requests)->toBe([])
        ->and($turn->handoff_reason)->toBe('unreadable_audio')
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain('no pude escuchar tu nota de voz');

    // Con «pasar el chat», va a una persona.
    ($this->in)(fn () => AgentSettings::query()->where('workspace_id', $this->ws->id)->update(['handoff_rules' => array_replace(AgentSettings::defaultHandoff(), ['unreadable_media' => 'handoff'])]));
    $photo = lspInbound($this, ['type' => 'image', 'text' => '', 'media' => ['id' => 'I2', 'mime' => 'image/jpeg'], 'vision' => ['status' => 'failed', 'reason' => 'too_large']]);
    $turn = lspRun($this, $photo);
    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('unreadable_media')
        ->and($this->conversation->fresh()->ai_hold)->toBe('handoff');
});

it('nunca confirma un pago: corrige una vez y, si insiste, manda el texto fijo; el monto leído sí vale como dato', function () {
    $receipt = lspInbound($this, lspReceipt());
    $fake = FakeAiGateway::install()->reply('¡Listo! Tu pago de $85.000 quedó confirmado.')->reply('Pago recibido, ya despachamos.');
    $turn = lspRun($this, $receipt);
    expect($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->toBe(PaymentClaims::safeReply())
        ->and(collect($turn->validation['attempts'])->last())->toBe(['payment_claim' => 'replaced'])
        // El modelo supo que no confirma pagos (en el contexto del turno, no en el system en caché).
        ->and(json_encode($fake->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('comprobante')
        ->and($fake->requests[0]['request']->system)->toContain('Nunca confirmes un pago');

    // Agradecer y repetir el monto que se ve en el comprobante pasa la revisión de cifras.
    $again = lspInbound($this, lspReceipt());
    FakeAiGateway::install()->reply('Gracias, recibimos tu comprobante por $85.000. Nuestro equipo lo revisa y te confirma.');
    $turn = lspRun($this, $again);
    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and($this->dispatcher->dispatched[1]->context['text'])->toContain('$85.000');
});

it('sigue la instrucción del equipo para este chat como dato del turno, hasta que la quitan o se cierra el chat', function () {
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->conversation->publicId()}/notes", ['body' => str_repeat('a', 501), 'for_ai' => true])->assertUnprocessable();
    $note = $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->conversation->publicId()}/notes", ['body' => 'Si pregunta por envío, ofrécele el envío express en $9.900.', 'for_ai' => true])
        ->assertCreated()->json();
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$this->conversation->publicId()}")->assertOk();
    expect($detail->json('ai_instructions'))->toHaveCount(1)->and($detail->json('ai_instructions.0.body'))->toContain('$9.900');

    $fake = FakeAiGateway::install()->reply('Te puedo enviar express por $9.900.');
    $turn = lspRun($this, lspInbound($this, ['type' => 'text', 'text' => '¿Cómo me llega?']));
    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and($fake->requests[0]['request']->system)->not->toContain('envío express')
        ->and(json_encode($fake->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('Instrucción del equipo para este chat');

    // «Quitar» la saca; una segunda vez ya no existe.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/conversations/{$this->conversation->publicId()}/ai-instructions/{$note['id']}")->assertOk();
    $this->actingAs($this->owner)->deleteJson("{$this->api}/conversations/{$this->conversation->publicId()}/ai-instructions/{$note['id']}")->assertNotFound();
    expect(($this->in)(fn () => ChatInstructions::texts($this->conversation->fresh())))->toBe([]);

    // Cerrar el chat vence las que quedaban.
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->conversation->publicId()}/notes", ['body' => 'No ofrezcas descuentos.', 'for_ai' => true])->assertCreated();
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$this->conversation->publicId()}", ['status' => 'closed'])->assertOk();
    expect(($this->in)(fn () => ConversationNote::query()->where('for_ai', true)->whereNull('ai_cleared_at')->count()))->toBe(0);
});

it('«La IA no respondió» dice el motivo, y no aparece si la IA ya atendió', function () {
    expect(AiNoReply::reason('replied', null, null, false, false, true, true))->toBeNull()
        ->and(AiNoReply::reason('failed', null, 'budget', false, false, true, true))->toBe('no_balance')
        ->and(AiNoReply::reason('failed', null, 'disabled', false, false, true, true))->toBe('ai_disabled')
        ->and(AiNoReply::reason('failed', null, null, false, false, true, true))->toBe('provider')
        ->and(AiNoReply::reason('blocked', 'unreadable_audio', null, false, false, true, true))->toBe('unreadable')
        ->and(AiNoReply::reason(null, null, null, true, false, true, true))->toBe('team_hours')
        ->and(AiNoReply::reason(null, null, null, false, true, true, true))->toBe('understanding')
        ->and(AiNoReply::reason(null, null, null, false, false, false, true))->toBe('window_closed')
        ->and(AiNoReply::reason(null, null, null, false, false, true, false))->toBe('not_customer')
        ->and(AiNoReply::reason(null, null, null, false, false, true, true))->toBe('unknown');

    // Un cliente que lleva un minuto sin respuesta con la IA en automático: la bandeja lo dice.
    lspInbound($this, ['type' => 'text', 'text' => 'Hola']);
    ($this->in)(fn () => $this->conversation->forceFill(['awaiting_since' => now()->subMinute()])->save());
    $detail = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$this->conversation->publicId()}")->assertOk();
    expect($detail->json('ai_status.no_reply.reason'))->toBeIn(AiNoReply::REASONS);
});

it('avisa al equipo una vez cuando el cliente sigue sin respuesta, y solo por el último mensaje', function () {
    $first = lspInbound($this, ['type' => 'text', 'text' => 'Hola, ¿tienen envío a Pereira?']);
    ($this->in)(fn () => $this->conversation->forceFill(['awaiting_since' => now()->subMinutes(2)])->save());
    $watch = fn (Message $m) => ($this->in)(fn () => (new WatchUnansweredChat($this->ws->id, $this->conversation->id, $m->id))->handle());
    $notices = fn () => ($this->in)(fn () => Notice::query()->where('kind', 'conversation.no_reply')->where('user_id', $this->owner->id)->count());

    $watch($first);
    $watch($first);
    expect($notices())->toBe(1);

    // Llegó otro mensaje: el trabajo del primero no avisa (lo hace el del último).
    lspInbound($this, ['type' => 'text', 'text' => '¿Sigue ahí?']);
    ($this->in)(fn () => Notice::query()->where('kind', 'conversation.no_reply')->delete());
    $watch($first);
    expect($notices())->toBe(0);

    // Con el aviso apagado no se programa.
    Queue::fake();
    config(['igr-ai.agent.no_reply_notice_seconds' => 0]);
    WatchUnansweredChat::schedule($this->conversation->fresh(), $first);
    Queue::assertNotPushed(WatchUnansweredChat::class);
    config(['igr-ai.agent.no_reply_notice_seconds' => 90]);
    WatchUnansweredChat::schedule($this->conversation->fresh(), $first);
    Queue::assertPushed(WatchUnansweredChat::class, 1);
});

it('reconoce cuando una respuesta da un pago por confirmado', function (string $text, bool $confirms) {
    expect(PaymentClaims::confirms($text))->toBe($confirms);
})->with([
    ['¡Listo! Tu pago quedó confirmado.', true],
    ['Tu pago de $85.000 quedó aprobado.', true],
    ['El pago será revisado por el equipo.', false],
    ['Ya recibimos tu pago, gracias.', true],
    ['Confirmamos tu pago de $85.000.', true],
    ['Tu pago ya entró.', true],
    ['Gracias por el comprobante, el equipo lo revisa.', false],
    ['Recibimos tu comprobante y lo verificamos.', false],
    ['¿Cómo quieres pagar: Nequi o PSE?', false],
    // Lo que va en condición habla de lo que pasará (0.42.0).
    ['Apenas recibimos tu pago, te enviamos el pedido.', false],
    ['Cuando el pago quede confirmado te aviso.', false],
    ['Gracias, lo revisé: ya recibimos tu pago.', true],
    // Decir que no ha llegado no lo da por bueno (0.87.0).
    ['Todavía no nos llegó tu pago.', false],
    ['No hemos recibido el pago; aún no entró la transferencia.', false],
    ['No te preocupes, ya recibimos tu pago.', true],
]);

it('no da un pago por bueno aunque no haya comprobante: un «ya te pagué» escrito no basta (0.42.0)', function () {
    $said = lspInbound($this, ['type' => 'text', 'text' => 'Ya te pagué por Nequi, ¿me confirmas?']);
    $fake = FakeAiGateway::install()->reply('¡Listo! Tu pago quedó confirmado.')->reply('Sí, ya recibimos tu pago.');
    $turn = lspRun($this, $said);
    expect($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->toBe(PaymentClaims::safeReply(false))
        ->and($turn->validation['attempts'][0]['payment_claim'] ?? null)->toBeTrue()
        ->and(collect($turn->validation['attempts'])->last())->toBe(['payment_claim' => 'replaced'])
        // La corrección no habla de un comprobante que no llegó.
        ->and(json_encode($fake->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('no puedes confirmar pagos')
        ->and(json_encode($fake->requests[1]['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain('envió un comprobante');

    // Explicar cuándo se despacha no es confirmar nada.
    $ask = lspInbound($this, ['type' => 'text', 'text' => '¿Cuándo me lo envían?']);
    FakeAiGateway::install()->reply('Apenas recibimos tu pago, te enviamos el pedido.');
    $turn = lspRun($this, $ask);
    expect($turn->status)->toBe('replied')
        ->and($this->dispatcher->dispatched[1]->context['text'])->toBe('Apenas recibimos tu pago, te enviamos el pedido.');
});

it('lee el monto de un comprobante como lo escribe cada país', function (?string $raw, ?string $expected) {
    expect(ReceiptAmount::parse($raw))->toBe($expected);
})->with([
    ['$85.000', '85000'],
    ['85.000,50', '85000.50'],
    ['1,250.00 MXN', '1250.00'],
    ['COP 1.200.000', '1200000'],
    ['12,5', '12.5'],
    ['sin monto', null],
    [null, null],
]);

it('sugiere sobre un mensaje elegido del chat, nunca de otro', function () {
    ($this->in)(fn () => $this->conversation->forceFill(['ai_mode' => 'assist'])->save());
    $first = lspInbound($this, ['type' => 'text', 'text' => '¿Hacen envíos?']);
    lspInbound($this, ['type' => 'text', 'text' => 'Gracias']);
    $fake = FakeAiGateway::install()->reply('Sí, enviamos a todo el país.');
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->conversation->publicId()}/suggest", ['message_id' => $first->publicId()])
        ->assertOk()->assertJsonPath('suggestion', 'Sí, enviamos a todo el país.')->assertJsonPath('sources', []);
    expect(json_encode($fake->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('¿Hacen envíos?');
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$this->conversation->publicId()}/suggest", ['message_id' => 'msg_01JZZZZZZZZZZZZZZZZZZZZZZZ'])->assertNotFound();
});
