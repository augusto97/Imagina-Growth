<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Knowledge\Actions\IndexKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;

require_once __DIR__.'/HelpFixtures.php';

/*
 * El agente manda el enlace de una respuesta de la página de ayuda cuando es larga (0.91.0, inteligencia.md §6.8): solo el de una que está a la vista,
 * y nunca uno que se inventó.
 */

beforeEach(function () {
    hlpSetup($this);
    $this->long = "Empacamos en un día. A Pasto llega en cinco días.\n\n".str_repeat('El pedido viaja en una caja de cartón con relleno de papel para que nada se rompa. ', 12);
    hlpIn($this, function () {
        $account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001']);
        $contact = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567']);
        $this->chat = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account->id,
            'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]);
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
            'profile' => ['about' => 'Tienda de velas.', 'returns' => str_repeat('Tienes treinta días para cambiarla si no la has prendido y conservas la caja. ', 12)],
            'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]);
    });
    $this->dispatcher = FakeMessageDispatcher::install();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->ask = function (string $text): AgentTurn {
        return hlpIn($this, function () use ($text): AgentTurn {
            $inbound = Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->chat->contact_id, 'channel_account_id' => $this->chat->channel_account_id, 'channel' => 'whatsapp',
                'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
                'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->chat->id]);
            app(ConversationAgent::class)->onInbound($this->chat->fresh(), $inbound);

            return AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail();
        });
    };
    $this->indexed = function (string $question, string $answer): KnowledgeSource {
        $source = hlpFaq($this, $question, $answer);
        hlpIn($this, fn () => app(IndexKnowledgeSource::class)->handle($source));

        return $source->refresh();
    };
});

it('la búsqueda trae el enlace de una respuesta larga que está en la página, y el agente lo puede mandar', function () {
    $source = ($this->indexed)('¿Cómo hacen los envíos?', $this->long);
    hlpShow($this, $source);
    hlpOn($this);
    $url = rtrim((string) config('app.url'), '/')."{$this->page}/como-hacen-los-envios";

    $ai = FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'envios'])->reply("Empacamos en un día y a Pasto llega en cinco días. Aquí lo ves completo: {$url}");
    $turn = ($this->ask)('¿Cómo hacen los envíos?');
    expect($turn->status)->toBe('replied')->and($turn->validation['ok'])->toBeTrue()
        ->and($this->dispatcher->dispatched[0]->context['text'])->toContain($url);
    expect($ai->requests[0]['request']->system)->toContain('Respuestas largas')->toContain('agendar o leer completo algo largo');
});

it('sin la página, con una respuesta corta o con una que no está a la vista, no hay enlace', function () {
    // Lo que lee el agente al buscar.
    $tool = function (): string {
        FakeAiGateway::install()->callTool('search_knowledge', ['query' => 'envios'])->reply('Empacamos en un día.');
        $output = collect(($this->ask)('¿Cómo hacen los envíos?')->tool_calls)->firstWhere('name', 'search_knowledge')['output'];
        expect($output)->toContain('"found":true')->toContain('Empacamos en un día');

        return $output;
    };
    $source = ($this->indexed)('¿Cómo hacen los envíos?', $this->long);
    expect($tool())->not->toContain('"link"');
    hlpOn($this);
    expect($tool())->not->toContain('"link"');
    hlpShow($this, $source);
    expect($tool())->toContain('/ayuda/como-hacen-los-envios"');
    // Quitada de la página, el agente la sigue sabiendo.
    $this->actingAs($this->owner)->putJson("{$this->api}/items", ['items' => [['id' => $source->publicId(), 'show' => false]]])->assertOk();
    expect($tool())->not->toContain('"link"');
    // En espera de que alguien la lea tampoco se manda.
    hlpShow($this, $source);
    hlpIn($this, fn () => $source->refresh()->forceFill(['body' => $this->long.' Dudas: carolina.perez@gmail.com'])->save());
    expect($tool())->not->toContain('"link"');
    hlpIn($this, fn () => $source->refresh()->forceFill(['body' => $this->long])->save());
    expect($tool())->toContain('"link"');
    HelpSettings::save($this->ws, ['on' => false]);
    expect($tool())->not->toContain('"link"');
    HelpSettings::save($this->ws, ['on' => true]);
    hlpIn($this, fn () => $source->refresh()->forceFill(['body' => 'Empacamos en un día.'])->save());
    expect($tool())->not->toContain('"link"');
});

it('una política larga de la ficha lleva su enlace en lo que lee el agente, solo si está en la página', function () {
    $system = function (): string {
        $ai = FakeAiGateway::install()->reply('Tienes treinta días.');
        ($this->ask)('¿Puedo cambiarla?');

        return $ai->requests[0]['request']->system;
    };
    $before = $system();
    expect($before)->not->toContain('/ayuda')->not->toContain('Respuestas largas');
    hlpOn($this);
    expect($system())->toBe($before);
    hlpShow($this, 'profile:returns');
    $url = rtrim((string) config('app.url'), '/')."{$this->page}/cambios-y-devoluciones";
    expect($system())->toContain('Respuestas largas')->toContain("(link: {$url})");
    FakeAiGateway::install()->reply("Tienes treinta días si no la has prendido. Aquí lo ves completo: {$url}");
    expect(($this->ask)('¿Y si ya la abrí?')->validation['ok'])->toBeTrue();
});

it('un enlace de la página de ayuda que no abre nada no sale: se corrige y, si insiste, se quita', function () {
    $source = ($this->indexed)('¿Cómo hacen los envíos?', $this->long);
    hlpShow($this, $source);
    hlpOn($this);
    $page = rtrim((string) config('app.url'), '/').$this->page;
    $other = $this->workspaceFor($this->owner, 'Otra tienda');
    foreach (["{$page}/garantias", "{$page}/hasta-cuanto-puedo-bajar", str_replace($this->ws->publicId(), $other->publicId(), $page).'/como-hacen-los-envios'] as $bad) {
        FakeAiGateway::install()->reply("Míralo aquí: {$bad}")->reply("Empacamos en un día. {$bad}")->reply('Empacamos en un día.');
        $turn = ($this->ask)('¿Tienen garantía?');
        expect($turn->validation['attempts'][0]['links'])->toBe([$bad])
            ->and(end($this->dispatcher->dispatched)->context['text'])->not->toContain('/ayuda');
    }
    // La portada sí se puede compartir mientras esté prendida.
    FakeAiGateway::install()->reply("Aquí están todas las respuestas: {$page}");
    expect(($this->ask)('¿Dónde veo todo?')->validation['attempts'][0]['links'])->toBe([]);
    HelpSettings::save($this->ws, ['on' => false]);
    FakeAiGateway::install()->reply("Aquí están todas las respuestas: {$page}")->reply('Te cuento por aquí.');
    expect(($this->ask)('¿Dónde veo todo?')->validation['attempts'][0]['links'])->toBe([$page]);
});
