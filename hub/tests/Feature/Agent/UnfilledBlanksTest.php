<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyGuard;
use App\Domain\Intelligence\Ai\Agent\Support\UnfilledBlanks;
use App\Domain\Intelligence\Ai\Agent\Tools\AgentToolbox;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Messaging\Comments\CommentCheck;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Un espacio sin llenar («[precio de la valoración]») nunca le llega a un cliente (0.89.0, inteligencia.md §6): el agente sabe
 * que es un dato que el negocio no ha escrito, y si aun así lo escribe, esa respuesta no sale.
 */

beforeEach(function () {
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']));
    $this->contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']));
    $this->conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id,
        'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    $this->agent = fn (array $values = []) => ($this->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $this->ws->id], ['enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], ...$values]));
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->turn = function (string $text): AgentTurn {
        $inbound = ($this->in)(fn () => Message::query()->create([
            'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->conversation->id,
        ]));
        ($this->in)(fn () => app(ConversationAgent::class)->onInbound($this->conversation->fresh(), $inbound));

        return ($this->in)(fn () => AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail());
    };
});

it('reconoce un espacio por llenar y lo distingue de un enlace o una lista', function () {
    expect(UnfilledBlanks::in('La valoración cuesta [precio de la valoración] y queda en [dirección]. Repito: [dirección].'))->toBe(['[precio de la valoración]', '[dirección]'])
        ->and(UnfilledBlanks::in('Mira [nuestra carta](https://ejemplo.co/carta), punto [1], tarea [ ] y [x].'))->toBe([])
        ->and(UnfilledBlanks::in('Todo claro, sin espacios.'))->toBe([]);
});

it('una respuesta con un espacio sin llenar se corrige antes de salir', function () {
    ($this->agent)(['profile' => ['offer' => 'La valoración cuesta [precio de la valoración].']]);
    $ai = FakeAiGateway::install()->reply('¡Hola, Ana! La valoración cuesta [precio de la valoración]. ¿Te agendo?')
        ->reply('¡Hola, Ana! El precio de la valoración te lo confirma una persona del equipo. ¿Te agendo?');
    $turn = ($this->turn)('¿Cuánto cuesta la valoración?');
    $asked = $ai->requests[1]['request']->messages;

    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and($turn->validation['attempts'][0]['blanks'])->toBe(['[precio de la valoración]'])
        ->and(end($asked)['content'])->toContain('[precio de la valoración]')->toContain('no lo ha escrito')
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->not->toContain('[');
});

it('si insiste, pasa el chat a una persona y el corchete no sale nunca', function () {
    ($this->agent)(['profile' => ['offer' => 'La valoración cuesta [precio de la valoración].']]);
    $ai = FakeAiGateway::install()->reply('Cuesta [precio de la valoración].')->reply('La valoración vale [precio].')->reply('Son [precio de la valoración] por persona.');
    $turn = ($this->turn)('¿Cuánto cuesta la valoración?');
    $last = $ai->requests[2]['request']->messages;

    expect($turn->status)->toBe('handoff')->and($turn->handoff_reason)->toBe('unverified_numbers')
        ->and(end($last)['content'])->toContain('[precio]')->toContain('sin ese dato')
        ->and($this->dispatcher->dispatched)->toHaveCount(1)
        ->and($this->dispatcher->dispatched[0]->context['text'])->not->toContain('[');
});

it('en sugerencias, la respuesta con un espacio queda marcada para corregirla', function () {
    ($this->agent)(['default_mode' => 'assist']);
    $this->conversation->forceFill(['ai_mode' => 'assist'])->save();
    FakeAiGateway::install()->reply('Estamos en [dirección].')->reply('Quedamos en [dirección].')->reply('Quedamos en [dirección].');
    $turn = ($this->turn)('¿Dónde quedan?');

    expect($turn->status)->toBe('suggested')->and($turn->flagged)->toBeTrue()->and($turn->review_status)->toBe('needs_fix')
        ->and($this->dispatcher->dispatched)->toBe([]);
});

it('la IA sabe qué es un espacio sin llenar: la regla va solo cuando algo que lee trae uno', function () {
    ($this->agent)(['profile' => ['offer' => 'La valoración dura una hora.']]);
    $ai = FakeAiGateway::install()->reply('¡Hola! ¿Qué necesitas?')->reply('¡Hola! ¿Qué necesitas?')->reply('¡Hola! ¿Qué necesitas?');
    ($this->turn)('Hola');
    ($this->agent)(['profile' => ['contact' => 'Estamos en [dirección].']]);
    ($this->turn)('Hola');
    ($this->agent)(['profile' => [], 'instruction_sections' => [['key' => 'tono', 'title' => 'Tono', 'body' => 'Saluda así: Hola, [nombre].']], 'instructions' => 'Saluda así: Hola, [nombre].']);
    ($this->turn)('Hola');

    expect($ai->requests[0]['request']->system)->not->toContain(UnfilledBlanks::RULE)
        ->and($ai->requests[1]['request']->system)->toContain(UnfilledBlanks::RULE)
        ->and($ai->requests[2]['request']->system)->toContain(UnfilledBlanks::RULE)->toContain('Hola, [nombre]');
});

it('lo que encuentra en la biblioteca o abre como procedimiento avisa si trae un espacio sin llenar', function () {
    ($this->agent)();
    $notes = ($this->in)(function () {
        app(SaveKnowledgeSource::class)->create($this->ws, 'faq', ['question' => '¿Cuánto cuesta la valoración?', 'body' => 'La valoración cuesta [precio de la valoración].'], null, $this->owner->id);
        app(SaveKnowledgeSource::class)->create($this->ws, 'faq', ['question' => '¿Tienen parqueadero?', 'body' => 'Sí, hay parqueadero para clientes.'], null, $this->owner->id);
        $run = new AgentRun($this->ws, AgentSettings::current($this->ws->id), null, null, null, true);
        $procedure = fn (string $key, string $steps) => new AgentProcedure(['workspace_id' => $this->ws->id, 'key' => $key, 'name' => $key, 'trigger' => 'Pregunta por eso', 'steps' => $steps, 'status' => 'active']);
        $run->procedures = [$procedure('garantia', 'La garantía dura [tiempo].'), $procedure('cambios', 'Pídele el número del pedido.')];
        $run->proceduresLoaded = true;
        $tools = collect(app(AgentToolbox::class)->for($run))->keyBy('name');
        $note = fn (string $tool, array $in): string => (string) ($tools[$tool]->handler)($in)['note'];

        return [$note('search_knowledge', ['query' => 'valoración']), $note('search_knowledge', ['query' => 'parqueadero']),
            $note('open_procedure', ['key' => 'garantia']), $note('open_procedure', ['key' => 'cambios'])];
    });

    expect($notes[0])->toContain(UnfilledBlanks::RULE)->and($notes[1])->not->toContain(UnfilledBlanks::RULE)
        ->and($notes[2])->toContain(UnfilledBlanks::RULE)->and($notes[3])->not->toContain(UnfilledBlanks::RULE);
});

it('la revisión de cifras también dice los espacios que quedaron', function () {
    $check = app(ReplyGuard::class)->check('Quedamos en [dirección].', [], [], []);
    expect($check['ok'])->toBeFalse()->and($check['blanks'])->toBe(['[dirección]'])
        ->and(app(ReplyGuard::class)->check('Quedamos en el centro.', [], [], [])['ok'])->toBeTrue();
});

it('los corchetes de un producto o de lo que escribió la persona no son un espacio sin llenar', function () {
    $guard = app(ReplyGuard::class);
    $call = fn (string $name, array $output): array => ['name' => $name, 'input' => [], 'output' => $output, 'error' => null];
    $product = $call('search_products', ['found' => true, 'products' => [['name' => 'Camiseta [Edición negra]']]]);
    $library = $call('search_knowledge', ['found' => true, 'results' => [['text' => 'La garantía dura [tiempo].']]]);

    expect($guard->check('Sí, tenemos la Camiseta [Edición negra].', [$product], [], [])['blanks'])->toBe([])
        ->and($guard->check('Claro, el pedido [Laura y Juan] queda anotado.', [], [], ['Es el pedido [Laura y Juan]'])['blanks'])->toBe([])
        ->and($guard->check('La garantía dura [tiempo].', [$library], [], [])['blanks'])->toBe(['[tiempo]']);
});

it('la respuesta a un comentario tampoco sale con un espacio sin llenar', function () {
    $check = app(CommentCheck::class);
    expect($check->problems('¡Hola! Cuesta [precio].', ['La valoración cuesta [precio].'], [], 400))->toHaveKey('numbers')
        ->and($check->problems('¡Hola! Escríbenos y te contamos.', ['La valoración cuesta [precio].'], [], 400))->toBe([]);
});
