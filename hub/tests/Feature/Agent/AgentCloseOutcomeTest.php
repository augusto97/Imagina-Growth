<?php

use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Jobs\LearnFromTeam;
use App\Domain\Intelligence\Ai\Agent\Jobs\RememberConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Tools\OrganizeTools;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * Cuando el chat lo cierra la IA también queda con qué terminó (0.88.0, docs/diseno/equipo-en-orden.md §4, inteligencia.md §6.19): lo elige
 * de la lista del negocio, nunca uno inventado, y lo que ya pagó manda sobre lo que ella diga.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->api = "/api/w/{$this->ws->publicId()}";
    Queue::fake([ExtractLeadBrief::class, QualifyLeadWithAi::class, RescoreLeadHistory::class, RememberConversation::class, LearnFromTeam::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]])]);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 8, 'policies' => [],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'organize' => ['close' => ['enabled' => true, 'when' => null]]]));
    $this->says = function (string $text): Conversation {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
            'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();

        return ($this->in)(fn () => Conversation::query()->where('contact_id', $this->contact->id)->sole());
    };
});

it('la IA cierra con uno de la lista, y la historia del chat y el turno lo dicen', function () {
    FakeAiGateway::install()->callTool('close_conversation', ['reason' => 'Se le hizo caro y se despidió.', 'outcome' => 'Muy caro'])->reply('Entiendo, Ana. Aquí estamos cuando quieras.');
    $c = ($this->says)('Uy no, muy caro. Gracias');
    expect([$c->status, $c->outcome, $c->outcome_by])->toBe(['closed', 'expensive', 'ai'])->and($c->outcome_at?->toIso8601String())->toBe(now()->toIso8601String());
    $event = collect($this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$c->publicId()}")->assertOk()->json('events'))->firstWhere('kind', 'status');
    expect($event['actor']['kind'])->toBe('ai')->and($event['data'])->toMatchArray(['to' => 'closed', 'result' => 'Muy caro']);
    expect(collect(($this->in)(fn () => AgentTurn::query()->sole())->validation['organize'])->firstWhere('kind', 'close'))->toBe(['kind' => 'close', 'reason' => 'Se le hizo caro y se despidió.', 'result' => 'Muy caro']);
});

it('la herramienta solo le ofrece los del negocio, con su nombre', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/inbox/outcomes", ['mode' => 'ask', 'outcomes' => [['key' => 'sold', 'name' => 'Reservó'], ['key' => 'resolved'], ['name' => 'Pidió visita', 'color' => 'pink']]])->assertOk();
    $tools = ($this->in)(function () {
        $run = new AgentRun($this->ws->refresh(), AgentSettings::current($this->ws->id), null, null, null, true);
        $run->organizing = true;

        return app(OrganizeTools::class)->for($run);
    });
    $close = collect($tools)->first(fn ($t) => $t->name === OrganizeTools::CLOSE);
    expect(((array) $close->inputSchema['properties'])['outcome']['enum'])->toBe(['Reservó', 'Resuelto', 'Pidió visita', 'ninguno']);
});

it('un resultado inventado no se pone: queda lo que digan los datos, o nada', function () {
    FakeAiGateway::install()->callTool('close_conversation', ['reason' => 'Se despidió.', 'outcome' => 'Cliente feliz'])->reply('¡Con gusto!');
    $c = ($this->says)('Gracias, eso era todo');
    expect([$c->status, $c->outcome, $c->outcome_by])->toBe(['closed', null, 'ai']);
});

it('si ya pagó desde este chat, terminó en venta aunque la IA diga otra cosa', function () {
    FakeAiGateway::install()->reply('¡Hola!');
    $c = ($this->says)('Hola');
    ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'contact_id' => $c->contact_id, 'conversation_id' => $c->id, 'kind' => 'payment', 'concept' => 'Asesoría', 'amount' => '80000',
        'currency' => 'COP', 'status' => 'paid', 'paid_at' => now(), 'created_via' => 'inbox']));
    FakeAiGateway::install()->callTool('close_conversation', ['reason' => 'Ya pagó.', 'outcome' => 'Resuelto'])->reply('¡Gracias, Ana!');
    expect(($this->says)('Listo, ya pagué. Gracias')->outcome)->toBe('sold');
});

it('aunque el negocio cierre sin preguntar, lo que cierra la IA queda con su resultado', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/inbox/outcomes", ['mode' => 'skip'])->assertOk();
    FakeAiGateway::install()->callTool('close_conversation', ['reason' => 'Se despidió.', 'outcome' => 'Resuelto'])->reply('¡Con gusto!');
    expect(($this->says)('Gracias, eso era todo')->outcome)->toBe('resolved')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'status')->sole())->data)->toMatchArray(['outcome' => 'resolved', 'outcome_name' => 'Resuelto']);
});
