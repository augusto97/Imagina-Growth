<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Actions\RunAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentMoment;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentCase;
use App\Domain\Messaging\Comments\CommentKnowledge;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Messaging\Support\MessagingFixtures;

uses(MessagingFixtures::class);

/*
 * El aviso del momento (0.93.0, docs/diseno/reglas-y-ritmo.md §4): lo que el agente tiene que saber hoy y mañana ya no. Manda sobre lo que sabe de
 * siempre, vence solo y nadie tiene que acordarse de quitarlo.
 */

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota')); // miércoles
    $this->ws->forceFill(['settings' => ['business_hours' => ['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-18:00', 'sat' => null, 'sun' => null, 'closed_holidays' => true]]])->save();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->url = "/api/w/{$this->ws->publicId()}/agent/moments";
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'profile' => ['shipping' => 'Envío gratis desde $150.000.'],
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    ($this->in)(function (): void {
        $this->who = Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'phone' => '+573001234567', 'country' => 'CO']);
        $this->chat = Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->who->id, 'channel_account_id' => $this->wa->id, 'status' => 'open', 'ai_mode' => 'auto',
            'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]);
    });
    FakeMessageDispatcher::install()->respondWith(fn (OutboundMessage $m) => DispatchResult::queued(($this->in)(fn () => Message::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->who->id,
        'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'agent', 'status' => 'sent',
        'payload' => ['type' => 'text', 'text' => (string) ($m->context['text'] ?? '')], 'conversation_id' => $this->chat->id, 'created_at' => now()]))->id));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->ai = FakeAiGateway::install();
    $this->asks = fn (string $text): AgentTurn => ($this->in)(function () use ($text) {
        $inbound = Message::query()->forceCreate(['workspace_id' => $this->ws->id, 'contact_id' => $this->who->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'provider_message_id' => 'wamid.'.uniqid(), 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => $text], 'conversation_id' => $this->chat->id, 'created_at' => now()]);
        app(ConversationAgent::class)->onInbound($this->chat->fresh(), $inbound);

        return AgentTurn::query()->where('inbound_message_id', $inbound->id)->firstOrFail();
    });
    $this->read = fn (): string => json_encode($this->ai->requests === [] ? '' : end($this->ai->requests)['request'], JSON_UNESCAPED_UNICODE);
    $this->put = fn (string $text, array $until = ['until' => 'closing'], $who = null) => $this->actingAs($who ?? $this->owner)->postJson($this->url, ['text' => $text] + $until);
});

it('se escribe en una línea, dice cuánto le queda y vence solo', function () {
    $made = ($this->put)('  Hoy cerramos a las 3  ', ['at' => '2026-11-18T15:00'])->assertCreated();
    expect($made->json('data.0'))->toMatchArray(['text' => 'Hoy cerramos a las 3', 'until' => 'hoy a las 3:00 p. m.', 'local' => '2026-11-18T15:00', 'by' => $this->owner->name, 'can_change' => true])
        ->and($made->json('presets.*.key'))->toBe(['in_1h', 'in_3h', 'closing', 'today', 'tomorrow'])->and($made->json('presets.2.local'))->toBe('2026-11-18T18:00');
    $this->travelTo(CarbonImmutable::parse('2026-11-18 14:59:00', 'America/Bogota'));
    expect($this->getJson($this->url)->json('data'))->toHaveCount(1);
    $this->travelTo(CarbonImmutable::parse('2026-11-18 15:00:00', 'America/Bogota'));
    expect($this->getJson($this->url)->json('data'))->toBe([])->and(DB::table('audit_logs')->where('action', 'agent.moment_created')->count())->toBe(1);
});

it('dice si nadie lo está contando: con el agente apagado, o prendido sin IA con qué contestar', function () {
    $on = fn (): bool => $this->actingAs($this->owner)->getJson($this->url)->json('agent_on');
    expect($on())->toBeTrue();
    $this->ai->enabled = false;
    expect($on())->toBeFalse();
    $this->ai->enabled = true;
    ($this->in)(fn () => AgentSettings::query()->update(['enabled' => false]));
    expect($on())->toBeFalse();
});

it('el agente lo cuenta en el chat, manda sobre lo de siempre y se ve en qué se basó', function () {
    ($this->put)('Hoy cerramos a las 3. El cupón NAVIDAD no funciona: lo arreglamos en una hora.')->assertCreated();
    $this->ai->reply('Hoy cerramos a las 3.');
    $turn = ($this->asks)('¿Hasta qué hora atienden hoy?');
    expect(($this->read)())->toContain('Hoy cerramos a las 3. El cupón NAVIDAD no funciona')->toContain('vale hasta hoy a las 6:00 p. m.')
        ->and($turn->status)->toBe('replied')
        ->and($this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/agent/turns/{$turn->publicId()}/basis")->json('items'))->toContain(['kind' => 'moment', 'name' => 'Hoy cerramos a las 3. El cupón NAVIDAD no funciona: lo arreglamos en una hora.']);

    // Vencido, la siguiente respuesta ya no lo tiene.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 18:30:00', 'America/Bogota'));
    $this->ai->reply('Atendemos de lunes a viernes.');
    ($this->asks)('¿Y mañana?');
    expect(($this->read)())->not->toContain('lo arreglamos en una hora');
});

it('si vence mientras contesta, esa respuesta sale completa', function () {
    ($this->put)('El envío hoy cuesta $9.900', ['until' => 'in_1h'])->assertCreated();
    $this->ai->during(fn () => $this->travel(2)->hours());
    $this->ai->reply('Hoy el envío te cuesta $9.900.');
    $turn = ($this->asks)('¿Cuánto vale el envío?');
    expect($turn->status)->toBe('replied')->and(array_map(fn (array $r): string => $r['request']->feature, $this->ai->requests))->toBe(['sales_agent', 'agent_memory']);
});

it('una cifra que no está en el aviso no sale por tenerlo puesto', function () {
    ($this->put)('Hoy hay descuento en las sillas', ['until' => 'today'])->assertCreated();
    $this->ai->reply('Las sillas están hoy al 40 % de descuento.')->reply('Hoy hay descuento en las sillas al 40 %.')->reply('Hoy hay un 40 %.');
    $turn = ($this->asks)('¿Cuánto descuento?');
    expect($turn->status)->not->toBe('replied');
});

it('en «Pruébalo» se nota, en los casos de prueba no', function () {
    ($this->put)('Hoy cerramos a las 3')->assertCreated();
    $this->ai->reply('Hoy cerramos a las 3.');
    $this->actingAs($this->owner)->postJson("/api/w/{$this->ws->publicId()}/agent/sandbox", ['messages' => [['role' => 'user', 'content' => '¿Hasta qué hora?']]])->assertOk();
    expect(($this->read)())->toContain('Hoy cerramos a las 3');
    $this->ai->reply('Atendemos hasta las 6.');
    ($this->in)(fn () => app(SalesAgent::class)->sandbox($this->ws, [['role' => 'user', 'content' => '¿Hasta qué hora?']], moments: false));
    expect(($this->read)())->not->toContain('Hoy cerramos a las 3')->and((string) file_get_contents((new ReflectionClass(RunAgentTestCase::class))->getFileName()))->toContain('moments: false');
});

it('también lo sabe al contestar comentarios, si usa lo que sabe el negocio', function () {
    ($this->put)('Hoy no hay domicilios por la lluvia', ['until' => 'today'])->assertCreated();
    $facts = fn (bool $uses) => ($this->in)(fn () => app(CommentKnowledge::class)->gather(new CommentCase($this->ws->id, 'instagram', '¿hacen domicilios?', 'Nuevo menú', ['use_knowledge' => $uses] + CommentStyle::normalize([]), CommentAi::normalize([]))));
    expect($facts(true)->found)->toContain('[A1]')->toContain('Hoy no hay domicilios por la lluvia')->and($facts(true)->cited('A1'))->toBe([['kind' => 'moment', 'name' => 'Hoy no hay domicilios por la lluvia']])
        ->and($facts(false)->found)->not->toContain('domicilios');
});

it('dice qué falta cuando no se puede poner', function (array $body, string $field, string $says) {
    $this->actingAs($this->owner)->postJson($this->url, $body)->assertStatus(422)->assertJsonValidationErrors([$field => $says]);
    expect(($this->in)(fn () => AgentMoment::query()->count()))->toBe(0);
})->with([
    'sin texto' => [['text' => ' ', 'until' => 'today'], 'text', 'Escribe qué está pasando'],
    'muy largo' => [['text' => str_repeat('cerrado ', 50), 'until' => 'today'], 'text', 'más corto'],
    'sin hora' => [['text' => 'Hoy cerramos a las 3'], 'until', 'Elige hasta cuándo'],
    'una hora que ya pasó' => [['text' => 'Hoy cerramos a las 3', 'at' => '2026-11-18T09:00'], 'until', 'ya pasó'],
    'para siempre' => [['text' => 'Los domingos no abrimos', 'at' => '2026-12-18T09:00'], 'until', 'hasta 7 días'],
    'una hora que no se entiende' => [['text' => 'Hoy cerramos a las 3', 'at' => 'mañana'], 'until', 'Elige hasta cuándo'],
]);

it('hasta cinco a la vez, y uno vencido o quitado deja lugar', function () {
    foreach (range(1, 5) as $i) {
        ($this->put)('Aviso número '.$i, ['until' => $i === 1 ? 'in_1h' : 'today'])->assertCreated();
    }
    ($this->put)('Uno más', ['until' => 'today'])->assertStatus(422)->assertJsonValidationErrors(['moment' => 'Ya hay 5 avisos']);
    $id = $this->getJson($this->url)->json('data.4.id');
    $this->deleteJson("{$this->url}/{$id}")->assertOk();
    $this->deleteJson("{$this->url}/{$id}")->assertOk();
    ($this->put)('Uno más', ['until' => 'today'])->assertCreated();
    $this->travel(61)->minutes();
    ($this->put)('Y otro', ['until' => 'today'])->assertCreated();
    expect(DB::table('audit_logs')->where('action', 'agent.moment_removed')->count())->toBe(1);
});

it('se cambia mientras vale; lo que ya venció no revive', function () {
    $id = ($this->put)('Hoy cerramos a las 3', ['until' => 'in_1h'])->json('data.0.id');
    $this->patchJson("{$this->url}/{$id}", ['text' => 'Hoy cerramos a las 4', 'at' => '2026-11-18T16:00'])->assertOk()->assertJsonPath('data.0.text', 'Hoy cerramos a las 4')->assertJsonPath('data.0.until', 'hoy a las 4:00 p. m.');
    $this->travelTo(CarbonImmutable::parse('2026-11-18 16:01:00', 'America/Bogota'));
    $this->patchJson("{$this->url}/{$id}", ['text' => 'Hoy cerramos a las 5', 'until' => 'today'])->assertStatus(422)->assertJsonValidationErrors(['moment' => 'ya no está puesto']);
});

it('lo ve quien usa la bandeja; lo pone y lo quita quien administra', function () {
    $id = ($this->put)('Hoy cerramos a las 3')->json('data.0.id');
    $laura = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($laura)->getJson($this->url)->assertOk()->assertJsonPath('data.0.text', 'Hoy cerramos a las 3')->assertJsonPath('data.0.can_change', false)->assertJsonPath('can_add', false);
    ($this->put)('Mañana no abrimos', ['until' => 'tomorrow'], $laura)->assertForbidden();
    $this->actingAs($laura)->deleteJson("{$this->url}/{$id}")->assertForbidden();
    $this->actingAs($laura)->patchJson("{$this->url}/{$id}", ['text' => 'Otra cosa'])->assertForbidden();
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->getJson($this->url)->assertForbidden();
});
