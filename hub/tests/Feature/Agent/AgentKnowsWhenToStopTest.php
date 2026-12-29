<?php

declare(strict_types=1);

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Silence\NoReply;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/*
 * 0.96.2 (inteligencia.md §6.7 «Saber cuándo parar»): la IA contestaba todo lo que llegaba. Un «gracias» traía otro «con gusto», un sticker también, y
 * con otra IA del otro lado no paraban nunca.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 15:00:00', 'UTC'));
    $this->ws = $this->workspaceFor($this->userWith2fa());
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(function () {
        $this->account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active',
            'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]);
        $this->contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Laura', 'phone' => '+573001112233']);
        $this->conversation = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id, 'status' => 'open',
            'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now(), 'awaiting_since' => now()]);
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'profile' => ['about' => 'Vendemos ropa.'],
            'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
    });
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);

    $this->step = 0;
    // Un mensaje del chat, en orden: `in` lo escribió la persona; `ai`, la IA. Cada uno llega unos segundos después del anterior.
    $this->say = function (string $who, string|array $content, int $after = 40): Message {
        $this->step++;
        $this->travel($after)->seconds();

        return ($this->in)(function () use ($who, $content) {
            $m = new Message;
            $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id, 'conversation_id' => $this->conversation->id,
                'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.stop'.$this->step, 'direction' => $who === 'in' ? 'in' : 'out', 'kind' => 'service',
                'source_type' => 'inbox', 'status' => $who === 'in' ? 'received' : 'sent', 'payload' => is_array($content) ? $content : ['type' => 'text', 'text' => $content],
                'idempotency_key' => $who === 'ai' ? 'agent:stop'.$this->step : null, 'created_at' => now(), 'sent_at' => $who === 'in' ? null : now()])->save();

            return $m;
        });
    };
    $this->run = function (Message $m): void {
        $this->travel(6)->seconds();
        ($this->in)(fn () => (new RunConversationAgent($this->ws->id, $this->conversation->id, $m->id))->handle(app(ConversationAgent::class)));
    };
    $this->last = fn (): ?AgentTurn => ($this->in)(fn () => AgentTurn::query()->orderByDesc('id')->first());
});

it('no responde a un «gracias», un sticker o un «ok» cuando ya se despidió, y el chat deja de esperar', function (string|array $bye) {
    ($this->say)('in', '¿Cuánto vale el envío a Cali?');
    ($this->say)('ai', 'El envío a Cali cuesta $12.000. ¡Que tengas un lindo día!');
    $last = ($this->say)('in', $bye);
    $ai = FakeAiGateway::install();

    ($this->run)($last);

    expect($ai->requests)->toBe([])->and($this->dispatcher->dispatched)->toBe([])
        ->and(($this->last)()->status)->toBe('skipped')->and(($this->last)()->handoff_reason)->toBe(NoReply::OVER);
    ($this->in)(function () {
        $chat = $this->conversation->fresh();
        expect($chat->awaiting_since)->toBeNull()->and($chat->ai_mode)->toBe('auto')->and($chat->needs_human ?? false)->toBeFalse()
            ->and(ConversationEvent::query()->where('kind', 'ai_quiet')->count())->toBe(1);
    });
    // Un segundo intento del mismo mensaje tampoco despierta a la IA.
    ($this->run)($last);
    expect(($this->in)(fn () => AgentTurn::query()->count()))->toBe(1);
})->with(['gracias' => ['Muchas gracias 🙏'], 'despedida' => ['Igualmente, hasta luego'], 'ok' => ['ok'], 'sticker' => [['type' => 'sticker', 'media' => ['mime' => 'image/webp']]]]);

it('se despide una sola vez: al segundo «gracias» ya no contesta', function () {
    ($this->say)('in', '¿Tienen talla M?');
    ($this->say)('ai', 'Sí, en negro y en blanco.');
    $first = ($this->say)('in', 'Gracias');
    $ai = FakeAiGateway::install()->reply('¡Con gusto, Laura!');

    ($this->run)($first);
    expect($ai->requests)->toHaveCount(1)->and($this->dispatcher->dispatched)->toHaveCount(1);

    ($this->say)('ai', '¡Con gusto, Laura!');
    ($this->run)(($this->say)('in', 'jajaja 😂'));
    expect($ai->requests)->toHaveCount(1)->and($this->dispatcher->dispatched)->toHaveCount(1)->and(($this->last)()->handoff_reason)->toBe(NoReply::OVER);
});

it('sigue atendiendo cuando sí espera algo', function (string $before, string $now) {
    ($this->say)('in', 'Hola, quiero una camiseta');
    ($this->say)('ai', $before);
    $last = ($this->say)('in', $now);
    $ai = FakeAiGateway::install()->reply('Claro, te ayudo con eso.');

    ($this->run)($last);

    expect($ai->requests)->toHaveCount(1)->and($this->dispatcher->dispatched)->toHaveCount(1)->and(($this->last)()->status)->toBe('replied');
})->with([
    'contesta la pregunta' => ['¿Te la separo en talla M?', 'listo, gracias'],
    'contesta lo que se le pidió' => ['Escríbeme «listo» cuando hayas pagado. Quedo atenta.', 'Listo'],
    'pregunta otra cosa' => ['¡Con gusto! Que tengas buen día.', 'Gracias, ¿y hacen envíos?'],
    'pide algo más' => ['¡Con gusto! Que tengas buen día.', 'Gracias, quiero otra'],
    'está molesta' => ['¡Con gusto! Que tengas buen día.', 'Gracias por nada 😡'],
    'pregunta por un aviso que le llegó' => ['¡Con gusto! Que tengas buen día.', 'Me llegó esto: «Este es un mensaje automático. Tu paquete fue retenido». ¿Es de ustedes?'],
    'contesta lo que falta' => ['¡Perfecto! Necesito tu nombre y tu dirección. Quedo atenta.', 'Listo'],
    'dice que sí' => ['Te la separo hasta mañana. Aquí estamos.', 'Sí'],
]);

it('«¿cuánto vale?» y enseguida «gracias» es una pregunta', function () {
    ($this->say)('in', 'Hola');
    ($this->say)('ai', '¡Hasta luego, Laura!');
    ($this->say)('in', '¿Cuánto vale la negra?');
    $last = ($this->say)('in', 'Gracias', 2);
    // Aunque el modelo se confunda, el código no lo deja callar: le pide la respuesta.
    $ai = FakeAiGateway::install()->reply('SIN_RESPUESTA')->reply('Claro, te ayudo con eso.');

    ($this->run)($last);

    expect($ai->requests)->toHaveCount(2)->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and(($this->last)()->status)->toBe('replied')->and((string) json_encode($this->dispatcher->dispatched[0], JSON_UNESCAPED_UNICODE))->not->toContain('SIN_RESPUESTA');
});

it('la IA decide que ya no hay nada que responder y no sale ningún mensaje', function () {
    ($this->say)('in', '¿Tienen parqueadero?');
    ($this->say)('ai', 'Sí, al lado de la entrada.');
    $last = ($this->say)('in', 'Súper, entonces por allá nos vemos el sábado con mi mamá');
    $ai = FakeAiGateway::install()->reply('SIN_RESPUESTA');

    ($this->run)($last);

    expect((string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('escribe solo SIN_RESPUESTA')
        ->and($this->dispatcher->dispatched)->toBe([])->and(($this->last)()->status)->toBe('skipped')->and(($this->last)()->handoff_reason)->toBe(NoReply::OVER)
        ->and(($this->last)()->model)->not->toBeNull();
    expect(($this->in)(fn () => $this->conversation->fresh()->awaiting_since))->toBeNull();
});

it('en el primer mensaje siempre contesta: ahí no se le dice que puede callar', function () {
    $last = ($this->say)('in', 'Buenas noches');
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿En qué te ayudo?');

    ($this->run)($last);

    expect((string) json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->not->toContain('SIN_RESPUESTA')->and($this->dispatcher->dispatched)->toHaveCount(1);
});

it('si del otro lado hay otra IA, la primera vez calla y si insiste le deja el chat a una persona, sin escribirle nada', function () {
    ($this->say)('in', 'Hola, soy Sofía, la asistente virtual de Seguros Andinos. ¿Te gustaría cotizar tu póliza?');
    ($this->say)('ai', '¡Hola, Sofía! Aquí vendemos ropa. ¿Buscas algo?');
    $first = ($this->say)('in', 'Entiendo. En Seguros Andinos tenemos planes para ti. ¿Quieres que un asesor te llame?');
    $ai = FakeAiGateway::install()->reply('ES_UN_BOT')->reply('ES_UN_BOT');

    ($this->run)($first);
    expect(($this->last)()->status)->toBe('skipped')->and(($this->last)()->handoff_reason)->toBe(NoReply::AUTOMATIC)
        ->and(($this->in)(fn () => $this->conversation->fresh()->ai_mode))->toBe('auto');

    ($this->run)(($this->say)('in', '¿Sigues ahí? Puedo ayudarte con tu póliza cuando quieras.'));
    expect(($this->last)()->status)->toBe('handoff')->and(($this->last)()->handoff_reason)->toBe(NoReply::LOOP)
        ->and($this->dispatcher->dispatched)->toBe([])->and($ai->requests)->toHaveCount(2)
        ->and(($this->in)(fn () => $this->conversation->fresh()->ai_mode))->not->toBe('auto');
});

it('no le contesta a un mensaje que dice que es automático, y después sigue atendiendo a la persona', function () {
    ($this->say)('ai', 'Hola, Laura. Tu pedido ya va en camino.');
    ($this->run)(($this->say)('in', "¡Gracias por comunicarte con nosotros!\nEste es un mensaje automático. En un momento te atendemos.", 2));
    expect($this->dispatcher->dispatched)->toBe([])->and(($this->last)()->handoff_reason)->toBe(NoReply::AUTOMATIC);

    $ai = FakeAiGateway::install()->reply('Llega mañana, Laura.');
    ($this->run)(($this->say)('in', 'Hola, ¿a qué hora llega?'));
    expect($ai->requests)->toHaveCount(1)->and($this->dispatcher->dispatched)->toHaveCount(1);
});

it('corta el ida y vuelta con un bot que repite lo mismo', function () {
    $menu = 'Bienvenido a Transportes Norte, turno %d. Marca una opción: ventas, soporte o facturación.';
    ($this->say)('in', sprintf($menu, 11), 3);
    ($this->say)('ai', '¡Hola! ¿En qué te ayudo?');
    ($this->say)('in', sprintf($menu, 12), 3);
    ($this->say)('ai', 'Creo que esto es un menú. ¿Hablo con alguien?');
    $last = ($this->say)('in', sprintf($menu, 13), 3);
    $ai = FakeAiGateway::install();

    ($this->run)($last);

    expect($ai->requests)->toBe([])->and($this->dispatcher->dispatched)->toBe([])->and(($this->last)()->status)->toBe('handoff')->and(($this->last)()->handoff_reason)->toBe(NoReply::LOOP);
});

it('quien insiste con la misma pregunta no es un bot', function (string $text, int $seconds) {
    foreach (range(1, 3) as $i) {
        $last = ($this->say)('in', $text, $seconds);
        $i < 3 && ($this->say)('ai', 'Déjame revisarlo con el equipo.');
    }
    $ai = FakeAiGateway::install()->reply('Lo sigo revisando, Laura.');

    ($this->run)($last);

    expect($ai->requests)->toHaveCount(1)->and(($this->last)()->status)->toBe('replied');
})->with(['una corta, enseguida' => ['¿Dónde va mi envío? La guía es 4455', 5], 'un reclamo pegado, a las horas' => ['Llevo tres días esperando mi pedido y nadie me responde nada, quiero que me devuelvan la plata ya mismo', 7200]]);

it('corta el ida y vuelta con quien contesta más rápido de lo que se puede escribir', function (int $seconds, int $calls) {
    foreach (['pólizas de vida', 'planes de salud', 'seguros de viaje', 'seguros de hogar'] as $i => $about) {
        ($this->say)('ai', "Aquí vendemos ropa, no {$about}.", 20);
        $last = ($this->say)('in', "Con mucho gusto te cuento que en nuestra compañía tenemos {$about} con cubrimiento en todo el país, asesoría permanente y precios muy cómodos ".str_repeat('para ti ', $i + 1), $seconds);
    }
    $ai = FakeAiGateway::install()->reply('Gracias, no lo necesitamos.');

    ($this->run)($last);

    expect($ai->requests)->toHaveCount($calls)->and(($this->last)()->handoff_reason)->toBe($calls === 0 ? NoReply::LOOP : null);
})->with(['en 6 segundos' => [6, 0], 'en un minuto' => [60, 1]]);

it('con demasiadas respuestas en un día, sigue una persona', function () {
    config(['igr-ai.agent.replies_per_day' => 3]);
    foreach (range(1, 3) as $i) {
        $out = ($this->say)('ai', "Respuesta {$i}", 3 * 3600);
        ($this->in)(fn () => AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->conversation->id, 'mode' => 'auto', 'is_test' => false, 'status' => 'replied',
            'reply_message_id' => $out->id, 'model' => 'm']));
    }
    $ai = FakeAiGateway::install();
    ($this->run)(($this->say)('in', '¿Y en verde?'));

    expect($ai->requests)->toBe([])->and(($this->last)()->handoff_reason)->toBe('rate_limit');
});

it('cuando la IA solo sugiere, prepara el borrador como siempre', function () {
    ($this->in)(fn () => $this->conversation->forceFill(['ai_mode' => 'assist'])->save());
    ($this->say)('ai', '¡Con gusto! Que tengas buen día.');
    $ai = FakeAiGateway::install()->reply('¡Igualmente, Laura!');
    ($this->run)(($this->say)('in', 'Gracias'));

    expect($ai->requests)->toHaveCount(1)->and(($this->last)()->status)->toBe('suggested')->and((string) json_encode($ai->requests[0]['request']->messages))->not->toContain('SIN_RESPUESTA');
});

it('«Pruébalo» muestra que ahí no contestaría', function () {
    FakeAiGateway::install()->reply('SIN_RESPUESTA');
    $turn = ($this->in)(fn () => app(SalesAgent::class)->sandbox($this->ws, [['role' => 'user', 'content' => '¿Abren hoy?'], ['role' => 'assistant', 'content' => 'Sí, hasta las 6. ¡Feliz tarde!'],
        ['role' => 'user', 'content' => 'Gracias']]));

    expect($turn->status)->toBe('skipped')->and($turn->handoff_reason)->toBe(NoReply::OVER)->and($turn->suggestion)->toBeNull();
});

it('si vuelve a mandar algo que no se alcanza a leer, no le repite lo mismo: lo mira una persona', function () {
    $photo = ['type' => 'image', 'media' => ['mime' => 'image/jpeg', 'error' => 'unreadable'], 'vision' => ['status' => 'failed']];
    ($this->say)('in', '¿Abren hoy?');
    ($this->say)('ai', 'Sí, hasta las 6.');
    FakeAiGateway::install();
    ($this->run)(($this->say)('in', $photo));
    expect($this->dispatcher->dispatched)->toHaveCount(1)->and((string) json_encode($this->dispatcher->dispatched[0], JSON_UNESCAPED_UNICODE))->toContain('no alcancé a ver bien');
    ($this->in)(fn () => AgentTurn::query()->orderByDesc('id')->first()->forceFill(['reply_message_id' => ($this->say)('ai', 'Disculpa, no alcancé a ver bien lo que enviaste.')->id])->save());

    ($this->run)(($this->say)('in', $photo));
    expect(($this->last)()->status)->toBe('handoff')->and(($this->last)()->handoff_reason)->toBe('unreadable_media');
});

// 0.96.3: chats que quedaban en «Necesitan a una persona» justo cuando la persona se despedía.

it('si falla o llega a su tope con una despedida, no le deja el chat a una persona', function (Closure $breaks) {
    ($this->say)('in', '¿Tienen talla M?');
    ($this->say)('ai', 'Sí, en negro y en blanco.');
    $bye = ($this->say)('in', 'Muchas gracias');
    $breaks($this);

    ($this->run)($bye);

    expect($this->dispatcher->dispatched)->toBe([])->and(($this->last)()->status)->toBe('skipped')->and(($this->last)()->handoff_reason)->toBe(NoReply::OVER);
    ($this->in)(function () {
        $chat = $this->conversation->fresh();
        expect($chat->awaiting_since)->toBeNull()->and($chat->ai_hold)->toBeNull()->and($chat->ai_mode)->toBe('auto');
    });
})->with([
    'responde vacío' => [fn () => FakeAiGateway::install()->reply('')->reply('')],
    'no contesta' => [fn () => FakeAiGateway::install()->failWith('provider')],
    'llegó a su tope' => [function ($test) {
        FakeAiGateway::install();
        config(['igr-ai.agent.replies_per_day' => 1]);
        ($test->in)(fn () => AgentTurn::query()->create(['workspace_id' => $test->ws->id, 'conversation_id' => $test->conversation->id, 'mode' => 'auto', 'is_test' => false, 'status' => 'replied',
            'reply_message_id' => Message::query()->where('direction', 'out')->latest('id')->value('id'), 'model' => 'm']));
    }],
]);

it('si falla con una pregunta, el chat sí pasa a una persona', function () {
    ($this->say)('in', '¿Tienen talla M?');
    ($this->say)('ai', 'Sí, en negro y en blanco.');
    $asks = ($this->say)('in', 'Gracias, ¿y cuánto vale?');
    FakeAiGateway::install()->reply('')->reply('');

    ($this->run)($asks);

    expect(($this->last)()->status)->toBe('handoff')->and(($this->in)(fn () => $this->conversation->fresh()->ai_hold))->toBe('handoff');
});

it('para pasar el chat por un «gracias», la IA tiene que decir qué falta', function (bool $insists) {
    ($this->say)('in', '¿Tienen talla M?');
    ($this->say)('ai', 'Sí, en negro y en blanco.');
    $bye = ($this->say)('in', 'Gracias');
    $ai = FakeAiGateway::install()->callTool('handoff_to_human', ['reason' => 'needs_person', 'summary' => 'Se despidió.']);
    $insists ? $ai->callTool('handoff_to_human', ['reason' => 'needs_person', 'summary' => 'Falta confirmarle la bodega.'])->reply('Ya le digo a alguien del equipo que te confirme.') : $ai->reply('¡Con gusto, Laura!');

    ($this->run)($bye);

    expect(($this->last)()->status)->toBe($insists ? 'handoff' : 'replied')->and(($this->in)(fn () => $this->conversation->fresh()->ai_hold))->toBe($insists ? 'handoff' : null);
})->with(['no falta nada' => [false], 'sí falta algo' => [true]]);
