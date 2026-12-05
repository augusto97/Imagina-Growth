<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\RepeatedQuestions;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;

/*
 * Lote 0.12.0 (inteligencia.md §6.7): el agente no vuelve a preguntar lo que ya le respondieron. La falla venía de las
 * ráfagas: la persona contesta en varios mensajes seguidos (del mismo segundo) y la IA no los veía todos, o uno llegaba
 * mientras la IA escribía y quedaba como «respondido». Ahora espera a que termine de escribir, lee todo lo del mismo
 * segundo, no envía una respuesta vieja si llegó algo nuevo y corrige una pregunta repetida antes de enviarla.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id,
        'channel_account_id' => $this->account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Hacemos páginas web.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
});

/** Un mensaje de la persona (o de la IA, con `$out`), con la hora que se le pida. */
function burstMessage($test, string $text, bool $out = false, ?CarbonInterface $at = null): Message
{
    return ($test->in)(function () use ($test, $text, $out, $at) {
        $m = new Message;
        $m->forceFill([
            'workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'channel_account_id' => $test->account->id, 'conversation_id' => $test->conversation->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => $out ? 'out' : 'in', 'kind' => 'service',
            'source_type' => 'inbox', 'status' => $out ? 'sent' : 'received', 'payload' => ['type' => 'text', 'text' => $text],
            'idempotency_key' => $out ? 'agent:'.uniqid() : null, 'created_at' => $at ?? now(),
        ])->save();

        return $m;
    });
}

function burstRun($test, Message $inbound): void
{
    ($test->in)(fn () => (new RunConversationAgent($test->ws->id, $test->conversation->id, $inbound->id))->handle(app(ConversationAgent::class)));
}

/** Todo lo que vio el modelo en un pedido, en un solo texto. */
function burstSeen(array $request): string
{
    return (string) json_encode($request['request']->messages, JSON_UNESCAPED_UNICODE);
}

it('lee todos los mensajes que la persona mandó seguidos, también los del mismo segundo', function () {
    burstMessage($this, 'Hola, quiero una página web', at: now()->subMinutes(3));
    burstMessage($this, '¡Hola! Con gusto. ¿Qué tipo de página necesitas? ¿Ya tienen página o empezarían desde cero?', out: true, at: now()->subMinutes(2));
    // La respuesta llega en tres mensajes del mismo segundo (así los entrega WhatsApp cuando la persona escribe rápido).
    burstMessage($this, 'Informativo');
    burstMessage($this, 'Recibir pedidos por wsp');
    $last = burstMessage($this, 'Desde cero');
    $ai = FakeAiGateway::install()->reply('¡Perfecto! Una página informativa desde cero, con botón para recibir pedidos por WhatsApp. ¿Te paso los planes?');

    burstRun($this, $last);

    $seen = burstSeen($ai->requests[0]);
    expect($seen)->toContain('Informativo')->toContain('Recibir pedidos por wsp')->toContain('Desde cero')
        ->and($this->dispatcher->dispatched)->toHaveCount(1);
});

it('espera a que la persona termine de escribir: el trabajo del primer mensaje no responde si llegó otro hace segundos', function () {
    $first = burstMessage($this, 'Informativo', at: now()->subSecond());
    $second = burstMessage($this, 'Desde cero');
    $ai = FakeAiGateway::install()->reply('¡Listo! Te paso los planes de página informativa.');

    burstRun($this, $first);
    expect($ai->requests)->toBe([])->and($this->dispatcher->dispatched)->toBe([]);

    // El trabajo del último mensaje (que sale unos segundos después) responde los dos juntos.
    $this->travel(6)->seconds();
    burstRun($this, $second);
    expect($ai->requests)->toHaveCount(1)->and(burstSeen($ai->requests[0]))->toContain('Informativo')->toContain('Desde cero')
        ->and($this->dispatcher->dispatched)->toHaveCount(1);
});

it('si llega un mensaje mientras la IA prepara la respuesta, no la envía y el turno del mensaje nuevo responde todo junto', function () {
    $first = burstMessage($this, '¿Cuánto vale una página informativa?', at: now()->subMinute());
    $second = null;
    $ai = FakeAiGateway::install()
        ->during(function () use (&$second) {
            $second = burstMessage($this, 'Y que reciba pedidos por WhatsApp');
        })
        ->reply('La página informativa está desde el plan básico. ¿Quieres que te cuente qué incluye?')
        ->reply('Claro: una página informativa con botón para recibir pedidos por WhatsApp. ¿Te paso los planes?');

    burstRun($this, $first);
    $turn = ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $first->id)->firstOrFail());
    expect($turn->status)->toBe('superseded')->and($turn->reply_message_id)->toBeNull()
        ->and($this->dispatcher->dispatched)->toBe([]);

    // El mensaje nuevo no quedó como «respondido» por la IA: su turno lo contesta, con los dos mensajes a la vista.
    $this->travel(6)->seconds();
    burstRun($this, $second);
    $next = ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $second->id)->firstOrFail());
    expect($next->status)->toBe('replied')->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and(burstSeen(end($ai->requests)))->toContain('¿Cuánto vale una página informativa?')->toContain('Y que reciba pedidos por WhatsApp');
});

it('lo que la IA envió para un mensaje anterior no cuenta como respuesta del mensaje nuevo; lo que escribe el equipo sí', function () {
    $first = burstMessage($this, 'Hola', at: now()->subSeconds(20));
    $second = burstMessage($this, 'Quiero una página', at: now()->subSeconds(10));
    // La IA respondió el primer mensaje, pero su respuesta salió después de que llegó el segundo.
    $reply = burstMessage($this, '¡Hola! ¿En qué te ayudo?', out: true);
    ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->conversation->id, 'inbound_message_id' => $first->id,
        'reply_message_id' => $reply->id, 'mode' => 'auto', 'status' => 'replied']));

    expect(($this->in)(fn () => RunConversationAgent::answered($this->conversation, $second)))->toBeFalse()
        ->and(($this->in)(fn () => RunConversationAgent::answered($this->conversation, $first)))->toBeTrue();

    $team = burstMessage($this, 'Hola Laura, ya te ayudo', out: true);
    ($this->in)(fn () => $team->forceFill(['idempotency_key' => null])->save());
    expect(($this->in)(fn () => RunConversationAgent::answered($this->conversation, $second)))->toBeTrue();
});

it('reconoce una pregunta que ya hizo y la persona respondió, aunque cambien las palabras', function () {
    $history = [
        ['role' => 'assistant', 'content' => '¡Hola! ¿Ya tienen página o empezarían desde cero?'],
        ['role' => 'user', 'content' => 'Desde cero'],
    ];

    expect(RepeatedQuestions::find('¡Genial! Para cotizarte, ¿ya tienen página web o empezaríamos de cero?', $history))->toHaveCount(1)
        ->and(RepeatedQuestions::find('¡Genial! ¿Para cuándo la necesitas?', $history))->toBe([])
        // Si la persona todavía no respondió, volver a preguntar no es repetir.
        ->and(RepeatedQuestions::find('¿Ya tienen página o empezarían desde cero?', [$history[0]]))->toBe([])
        ->and(RepeatedQuestions::questions('Hola. ¿Qué tipo de página? Y otra cosa: ¿para cuándo?'))->toBe(['Qué tipo de página', 'para cuándo']);
});

it('si la respuesta vuelve a preguntar lo que la persona ya respondió, se corrige una vez antes de enviarla', function () {
    burstMessage($this, 'Hola, quiero una página web', at: now()->subMinutes(3));
    burstMessage($this, '¡Hola! ¿Ya tienen página o empezarían desde cero?', out: true, at: now()->subMinutes(2));
    $last = burstMessage($this, 'Desde cero');
    $ai = FakeAiGateway::install()
        ->reply('¡Perfecto! ¿Ya tienen página o empezarían desde cero?')
        ->reply('¡Perfecto, arrancamos desde cero! ¿Qué te gustaría que tenga la página?');

    burstRun($this, $last);

    $turn = ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $last->id)->firstOrFail());
    expect($turn->status)->toBe('replied')
        ->and(burstSeen(end($ai->requests)))->toContain('Ya habías preguntado')
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->toBe('¡Perfecto, arrancamos desde cero! ¿Qué te gustaría que tenga la página?');
});

it('las instrucciones piden leer la ráfaga junta, no volver a preguntar y avanzar', function () {
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');
    burstRun($this, burstMessage($this, 'Hola'));

    expect($ai->requests[0]['request']->system)->toContain('respóndelos juntos en un solo mensaje')
        ->toContain('Nunca vuelvas a preguntar algo que la persona ya respondió')->toContain('Como mucho una o dos preguntas por mensaje');
});
