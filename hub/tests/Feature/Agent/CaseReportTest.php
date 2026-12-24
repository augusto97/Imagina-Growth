<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Intelligence\Ai\Agent\Actions\ScoreConversation;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Queries\AgentPerformance;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Reports\Queries\ChatResults;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/../Cases/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * «Terminó en un caso» en el informe del agente (0.94.0, docs/diseno/casos-pqr-ayuda.md §3.2): a esos chats no los resolvió la IA y tampoco
 * cuentan en su contra. Son los que atendió en el periodo y en los que la persona contó, en ese mismo periodo, lo que quedó en un caso.
 */

beforeEach(function () {
    FakeAiGateway::install();
    casSetup($this);
    $this->api = "/api/w/{$this->ws->publicId()}";
});

/** Un chat de alguien más que atendió la IA. Con `handoff`, lo pasó a una persona. */
function creChat($test, string $status = 'replied', ?string $agent = null): Conversation
{
    $chat = casChat($test, casIn($test, fn () => Contact::query()->create(['workspace_id' => $test->ws->id, 'first_name' => 'Luz'])));
    creTurn($test, $chat, $status, $agent);

    return $chat;
}

function creTurn($test, Conversation $chat, string $status = 'replied', ?string $agent = null): void
{
    DB::table('ai_agent_turns')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $test->ws->id, 'conversation_id' => $chat->id, 'ai_agent_id' => $agent,
        'mode' => 'auto', 'status' => $status, 'is_test' => false, 'created_at' => now(), 'updated_at' => now()]);
}

/** El caso que se abrió en ese chat: la IA (`agent`) o alguien del equipo (`chat`). */
function creCase($test, Conversation $chat, string $via = 'agent'): SupportCase
{
    return casOpen($test, ['via' => $via, 'by' => $via === 'agent' ? null : $test->owner->id, 'chat' => $chat, 'contact' => casIn($test, fn () => Contact::query()->findOrFail($chat->contact_id))]);
}

function creReport($test, string $query = 'days=7'): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/agent/performance?{$query}")->assertOk()->json();
}

it('un chat que terminó en un caso no lo resolvió la IA ni cuenta en su contra', function () {
    // Hace diez días terminó en un caso. Lo que preguntó hoy sí lo resolvió la IA.
    $this->travelTo(now()->subDays(10));
    $old = creChat($this);
    creCase($this, $old);
    $this->travelTo(now()->addDays(10));
    creTurn($this, $old);

    creChat($this);                                                 // lo resolvió
    creChat($this, 'handoff');                                      // lo pasó a una persona
    creCase($this, creChat($this));                                 // el caso lo abrió la IA
    creCase($this, creChat($this, 'handoff'), 'chat');              // lo pasó y el equipo abrió el caso
    $wrong = creCase($this, creChat($this), 'chat');                // se abrió por error
    casDo($this, fn (CaseDesk $d) => $d->cancel($wrong, 'Era de otra persona', false, $this->owner->id));

    $report = creReport($this);
    expect($report)->toMatchArray(['conversations' => 6, 'ended_in_case' => 2, 'resolved_alone' => 3, 'resolved_rate' => 0.75, 'handoffs' => 2])
        ->and($report['previous'])->toMatchArray(['conversations' => 1, 'ended_in_case' => 1, 'resolved_alone' => 0, 'resolved_rate' => null]);
    // La misma cuenta en el Inicio, en el correo semanal y en el reporte del mes.
    $now = CarbonImmutable::now();
    expect(casIn($this, fn () => app(ChatResults::class)->figures($this->ws, $now->subDays(7), $now->addSecond())))->toMatchArray(['atendidos_por_la_ia' => 6, 'resueltos_por_la_ia' => 3]);
});

it('la cifra y la lista de chats dicen lo mismo, también por agente', function () {
    $agent = casIn($this, fn () => AgentProfile::query()->create(['workspace_id' => $this->ws->id, 'key' => 'soporte', 'name' => 'Soporte', 'role' => 'support', 'status' => 'active', 'position' => 1, 'pending_delete' => false]));
    creChat($this);
    creCase($this, $main = creChat($this));
    creChat($this, 'handoff', $agent->id);
    creCase($this, $handed = creChat($this, 'handoff', $agent->id), 'chat');
    casIn($this, fn () => ConversationEvent::record($this->ws->id, $handed->id, 'handoff', 'ai', ['reason' => 'complaint', 'agent' => 'soporte']));
    // El que abrió en la página y después se unió a este chat no nació aquí. Uno sin turnos de la IA no es suyo.
    $web = creChat($this, 'replied', $agent->id);
    $form = casOpen($this, ['via' => 'form', 'by' => null, 'contact' => casIn($this, fn () => Contact::query()->findOrFail($web->contact_id))]);
    casDo($this, fn (CaseDesk $d) => $d->join($form, $web));
    creCase($this, casChat($this), 'chat');

    $performance = app(AgentPerformance::class);
    $from = CarbonImmutable::now()->subDay();
    casIn($this, function () use ($performance, $from, $agent, $main, $handed) {
        foreach ([[null, null, false], [CarbonImmutable::now()->addSecond(), null, false], [CarbonImmutable::now()->subHour(), null, false], [null, 'main', null], [null, 'soporte', $agent->id]] as [$to, $key, $id]) {
            $lists = $performance->conversations($from, $to, $key, $id);
            expect($performance->counts($from, $to, $key, $id))->toBe(array_map(fn (array|int $v) => is_array($v) ? count($v) : $v, $lists));
        }
        expect($performance->conversations($from)['cases'])->toEqualCanonicalizing([$main->id, $handed->id]);
    });
    $rows = collect(creReport($this)['by_agent'])->keyBy('key');
    expect($rows['main'])->toMatchArray(['chats' => 2, 'resolved' => 1, 'cases' => 1, 'handoffs' => 0])
        ->and($rows['soporte'])->toMatchArray(['chats' => 3, 'resolved' => 1, 'cases' => 1, 'handoffs' => 2])
        ->and(creReport($this, 'days=7&agent=soporte'))->toMatchArray(['conversations' => 3, 'ended_in_case' => 1, 'resolved_alone' => 1, 'resolved_rate' => 0.5]);
});

it('la cifra abre esos chats, con el mismo periodo del informe', function () {
    // El informe cuenta desde el comienzo de ese día: uno que atendió justo ahí también se abre.
    $this->travelTo(AgentPerformance::since(30));
    creCase($this, $first = creChat($this));
    $this->travelTo(CarbonImmutable::parse('2027-01-04 08:00', 'America/Bogota'));
    creCase($this, $last = creChat($this));
    creChat($this);

    $sheet = fn ($who, string $period) => $this->actingAs($who)->getJson("{$this->api}/home/detail?metric=ended_in_case&period={$period}");
    $month = $sheet($this->owner, 'last30')->assertOk()->json();
    expect($month)->toMatchArray(['kind' => 'conversations', 'total' => 2])->and($month['total'])->toBe(creReport($this, 'days=30')['ended_in_case'])
        ->and(array_column($month['rows'], 'id'))->toEqualCanonicalizing([$first->publicId(), $last->publicId()])
        ->and($sheet($this->owner, 'last7')->assertOk()->json('rows.*.id'))->toBe([$last->publicId()]);
    $sheet($this->owner, 'last45')->assertJsonValidationErrors('period');
    // Un asesor ve la cifra, pero no la lista de los chats de todos.
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $sheet($agent, 'last7')->assertForbidden();
    expect($this->actingAs($agent)->getJson("{$this->api}/agent/performance?days=7")->assertOk()->json('ended_in_case'))->toBe(1);
});

it('la nota del chat tampoco dice que lo resolvió la IA', function () {
    $ai = FakeAiGateway::install();
    $chat = casChat($this);
    // Cada vez es un tramo nuevo en el que solo escribieron la persona y la IA.
    $score = function (string $verdict, bool $case) use ($ai, $chat): string {
        $this->travel(1)->hours();
        casIn($this, function () use ($chat): void {
            foreach (['in' => 'Me llegó roto', 'out' => 'Lo siento mucho'] as $direction => $text) {
                $message = Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $chat->contact_id, 'channel_account_id' => $chat->channel_account_id, 'conversation_id' => $chat->id,
                    'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'payload' => ['type' => 'text', 'text' => $text]]);
            }
            ConversationEvent::record($this->ws->id, $chat->id, 'message', 'ai', ['message' => $message->publicId()]);
        });
        if ($case) {
            creCase($this, $chat);
        }
        $ai->replyJson(['nota' => 4, 'motivo' => 'Atendió bien', 'resolucion' => $verdict, 'sentimiento' => 'neutral', 'tema' => 'Daños', 'mensaje' => 0]);

        return (string) casIn($this, fn () => app(ScoreConversation::class)->handle($this->ws, $chat))?->resolution;
    };

    expect($score('equipo', false))->toBe('ai', 'nadie del equipo escribió')
        // Con un caso queda en manos del equipo, igual que cuando le pasa el chat.
        ->and($score('ia', true))->toBe('team')->and($score('equipo', true))->toBe('team')
        ->and($score('ia', false))->toBe('ai', 'el caso es de un tramo de antes');
});
