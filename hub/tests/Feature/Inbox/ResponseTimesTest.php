<?php

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\LostSales\LostSales;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Queries\InboxMetrics;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Intelligence\Ai\Agent\Support\AiServiceMessage;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * El reloj de la primera respuesta (0.76.0, `ResponseClock`, modulos.md M11): a una persona se le cuenta desde que el cliente
 * empezó a esperarla, la IA va aparte, y escribir en un chat cerrado empieza un ciclo nuevo. Desde el webhook de Meta.
 */
uses(MessagingFixtures::class);

/** El agente de prueba no responde solo: cada prueba dice qué hace la IA. */
final class ResponseTimesAgentDouble implements ConversationAgent
{
    /** @var list<string> */
    public array $inbound = [];

    public function onInbound(Conversation $conversation, Message $inbound): void
    {
        $this->inbound[] = $inbound->id;
    }

    public function suggest(Conversation $conversation, ?Message $message = null): ?string
    {
        return null;
    }
}

beforeEach(function () {
    $this->setUpMessaging();
    // Martes 17 de noviembre de 2026, 10:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-17 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->ai = new ResponseTimesAgentDouble;
    app()->instance(ConversationAgent::class, $this->ai);
    FakePushNotifier::install();
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(8)]]])]);
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
});

function rtSays($test, string $text): Conversation
{
    $body = (string) json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret'),
    ], $body)->assertOk();

    return rtChat($test);
}

function rtChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

function rtAi($test, string $text): void
{
    expect(($test->in)(fn () => app(AiServiceMessage::class)->send(rtChat($test), $text, 'agent:'.Str::random(12))))->not->toBeNull();
}

function rtReply($test, User $user, string $text = 'Con gusto, te cuento.'): void
{
    $test->actingAs($user)->postJson("{$test->api}/conversations/".rtChat($test)->publicId().'/messages', ['type' => 'text', 'text' => $text, 'client_id' => (string) Str::uuid()])->assertSuccessful();
}

function rtAssign($test, User $user): void
{
    ($test->in)(fn () => app(AssignConversation::class)->assign(rtChat($test), $user->id, 'system'));
}

/** @return list<array{0: string, 1: array<string, mixed>|null}> los eventos `first_response`: quién y sus datos */
function rtFirsts($test): array
{
    return ($test->in)(fn () => ConversationEvent::query()->where('kind', 'first_response')->orderBy('id')->get()->map(fn (ConversationEvent $e) => [$e->actor, $e->data])->all());
}

/** @return array{team: int|null, ai: int|null, agent: int|null} las medianas de las métricas */
function rtMetrics($test, int $days = 90): array
{
    $m = ($test->in)(fn () => app(InboxMetrics::class)->handle($test->ws->fresh(), $days));

    return ['team' => $m['first_response']['median'], 'ai' => $m['ai']['first_response']['median'],
        'agent' => collect($m['agents'])->firstWhere('id', $test->agent->publicId())['first_response']['median']];
}

it('si la IA contesta y horas después pasa el chat, la persona se mide desde el traspaso y la IA aparte; no queda como «Le respondimos tarde»', function () {
    rtSays($this, 'Hola, ¿tienen pintura azul?');
    $this->travel(20)->seconds();
    rtAi($this, 'Sí, tenemos pintura azul.');
    $this->travel(7)->hours();
    rtSays($this, 'Quiero hablar con una persona');
    $this->travel(5)->seconds();
    rtAi($this, 'Te comunico con una persona de nuestro equipo.');
    ($this->in)(fn () => app(UpdateConversation::class)->handoff(rtChat($this), 'asked_for_person', 'ai'));
    rtAssign($this, $this->agent);
    $this->travel(2)->minutes();
    rtReply($this, $this->agent);

    expect(rtFirsts($this))->toBe([['ai', ['seconds' => 20]], [$this->agent->id, ['seconds' => 120]]])
        ->and(rtChat($this)->first_response_seconds)->toBe(120)
        ->and(rtMetrics($this))->toBe(['team' => 120, 'ai' => 20, 'agent' => 120]);

    // «Ventas sin cerrar» usa la misma medida.
    rtChat($this)->forceFill(['purchase_intent_at' => now(), 'intent' => 'purchase'])->save();
    $this->travel(3)->days();
    $rows = fn () => ($this->in)(fn () => app(LostSales::class)->rows($this->ws, 30, CarbonImmutable::now()));
    expect(array_column($rows(), 'cause'))->toBe(['went_quiet']);
    rtChat($this)->forceFill(['first_response_seconds' => 7 * 3600])->save();
    expect(array_column($rows(), 'cause'))->toBe(['slow_reply']);
});

it('si la IA pasó el chat pero siguió respondiendo, la persona se mide desde el traspaso', function () {
    rtSays($this, '¿Cuánto vale el galón?');
    ($this->in)(fn () => app(UpdateConversation::class)->handoff(rtChat($this), 'unverified_numbers', 'ai', keepAi: true));
    $this->travel(10)->minutes();
    rtSays($this, '¿Y hacen envíos?');
    rtAi($this, 'Sí, hacemos envíos.');
    expect(rtChat($this)->awaiting_since)->toBeNull();
    $this->travel(5)->minutes();
    rtReply($this, $this->owner);

    expect(rtChat($this)->first_response_seconds)->toBe(900);
});

it('lo que escribe una automatización mientras el cliente espera no es la respuesta de una persona (0.93.0)', function () {
    rtSays($this, '¿Cuánto vale el galón?');
    ($this->in)(fn () => app(UpdateConversation::class)->handoff(rtChat($this), 'unverified_numbers', 'ai', keepAi: true));
    $this->travel(10)->minutes();
    rtSays($this, '¿Y hacen envíos?');
    rtAi($this, 'Sí, hacemos envíos.');
    // «Si nadie contesta», el paso «Responder en el chat» de una automatización le escribe ahí mismo.
    ($this->in)(fn () => ConversationEvent::record($this->ws->id, rtChat($this)->id, 'message', ChatActor::FLOW, ['type' => 'text']));
    $this->travel(5)->minutes();
    rtReply($this, $this->owner);

    expect(rtChat($this)->first_response_seconds)->toBe(900);
});

it('escribir en un chat que la IA atiende, sin que nadie espere, no cuenta como una respuesta tarde', function () {
    rtSays($this, 'Hola');
    rtAi($this, '¡Hola! ¿En qué te ayudo?');
    rtAssign($this, $this->agent);
    $this->travel(5)->hours();
    rtReply($this, $this->agent, 'Hola, soy Laura. ¿Pudiste ver lo que buscabas?');
    expect(rtChat($this)->first_response_seconds)->toBeNull()->and(rtMetrics($this)['team'])->toBeNull();

    // El cliente responde y ahora sí espera a la persona.
    $this->travel(1)->hours();
    rtSays($this, 'Sí, gracias. ¿Me lo separas?');
    $this->travel(3)->minutes();
    rtReply($this, $this->agent);
    expect(rtChat($this)->first_response_seconds)->toBe(180);
});

it('por persona se cuenta desde que el chat fue suyo; en total, lo que esperó el cliente', function () {
    rtSays($this, '¿Me ayudan?');
    $this->travel(3)->hours();
    rtAssign($this, $this->agent);
    $this->travel(5)->minutes();
    rtReply($this, $this->agent);

    expect(rtFirsts($this))->toBe([[$this->agent->id, ['seconds' => 11100, 'own_seconds' => 300]]])
        ->and(rtMetrics($this))->toBe(['team' => 11100, 'ai' => null, 'agent' => 300]);
});

it('con el horario de atención guardado, las horas cerradas no le cuentan a la persona', function () {
    $this->ws->forceFill(['settings' => ['business_hours' => ['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00',
        'fri' => '08:00-18:00', 'sat' => null, 'sun' => null, 'closed_holidays' => true]] + (array) ($this->ws->settings ?? [])])->save();
    // Escribe el viernes a las 5:50 p. m.; le responden el lunes a las 8:05 a. m.: 10 minutos del viernes y 5 del lunes.
    $this->travelTo(CarbonImmutable::parse('2026-11-20 17:50:00', 'America/Bogota'));
    rtSays($this, '¿Todavía atienden?');
    rtAssign($this, $this->agent);
    $this->travelTo(CarbonImmutable::parse('2026-11-23 08:05:00', 'America/Bogota'));
    rtChat($this)->forceFill(['window_expires_at' => now()->addHour()])->save();
    rtReply($this, $this->agent);

    $waited = (int) CarbonImmutable::parse('2026-11-20 17:50:00')->diffInSeconds(CarbonImmutable::parse('2026-11-23 08:05:00'));
    expect(rtMetrics($this))->toBe(['team' => $waited, 'ai' => null, 'agent' => 900]);
});

it('escribir en un chat cerrado empieza un ciclo nuevo: la resolución no arrastra el mes anterior y la IA no contesta encima', function () {
    DB::table('ai_agent_settings')->insert(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'created_at' => now(), 'updated_at' => now()]);
    $close = fn () => $this->actingAs($this->agent)->patchJson("{$this->api}/conversations/".rtChat($this)->publicId(), ['status' => 'closed'])->assertOk();
    $resolutions = fn () => ($this->in)(fn () => ConversationEvent::query()->where('kind', 'status')->orderBy('id')->get()->map(fn (ConversationEvent $e) => $e->data['resolution_seconds'] ?? null)->all());
    rtSays($this, 'Hola');
    rtAssign($this, $this->agent);
    $this->travel(2)->minutes();
    rtReply($this, $this->agent);
    $close();
    $inbound = count($this->ai->inbound);

    // Un mes después el chat sigue cerrado y la persona escribe primero, con el cliente dentro de la ventana de 24 h.
    $this->travel(30)->days();
    rtChat($this)->forceFill(['window_expires_at' => now()->addHours(5)])->save();
    rtReply($this, $this->agent, 'Hola, Ana. ¿Cómo te fue con la pintura?');
    $c = rtChat($this);
    expect($c->status)->toBe('open')->and($c->resolved_at)->toBeNull()->and($c->opened_at?->getTimestamp())->toBe(now()->getTimestamp())
        ->and($c->first_response_seconds)->toBeNull()->and($c->ai_hold)->toBe('team')
        ->and(($this->in)(fn () => ConversationEvent::query()->where('kind', 'opened')->count()))->toBe(2);

    // Lo que contesta el cliente sigue en ese ciclo y lo atiende la persona: la IA está en pausa.
    $this->travel(4)->minutes();
    rtSays($this, 'Muy bien, gracias. ¿Tienen rodillos?');
    expect($this->ai->inbound)->toHaveCount($inbound)->and(rtChat($this)->ai_hold)->toBe('team');
    $this->travel(1)->minutes();
    rtReply($this, $this->agent);
    $this->travel(5)->minutes();
    $close();

    expect($resolutions())->toBe([120, 600])->and(rtChat($this)->first_response_seconds)->toBe(60);
});

it('al actualizar, las primeras respuestas de chats que atendió la IA se vuelven a medir y se puede volver atrás', function () {
    $start = CarbonImmutable::now()->subDays(3);
    $chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
        'status' => 'open', 'opened_at' => $start, 'first_response_seconds' => 25320]));
    $event = fn (string $kind, string $actor, int $seconds, ?array $data = null) => DB::table('conversation_events')->insertGetId(['workspace_id' => $this->ws->id, 'conversation_id' => $chat->id,
        'kind' => $kind, 'actor' => $actor, 'data' => $data !== null ? json_encode($data) : null, 'created_at' => $start->addSeconds($seconds)]);
    $event('opened', 'system', 0);
    $event('message', 'ai', 10);
    $event('message', 'ai', 25200);
    $event('handoff', 'ai', 25200, ['reason' => 'asked_for_person']);
    $event('message', $this->agent->id, 25320);
    $handed = $event('first_response', $this->agent->id, 25320, ['seconds' => 25320]);
    // Otro, del equipo solo: ya estaba bien y no se toca.
    $plain = DB::table('conversation_events')->insertGetId(['workspace_id' => $this->ws->id, 'conversation_id' => (string) Str::ulid(), 'kind' => 'first_response',
        'actor' => $this->agent->id, 'data' => json_encode(['seconds' => 300]), 'created_at' => $start->addSeconds(300)]);
    $data = fn (int $id) => json_decode((string) DB::table('conversation_events')->where('id', $id)->value('data'), true);

    $migration = require database_path('migrations/2027_09_14_760401_remeasure_first_responses.php');
    $migration->up();
    $migration->up();
    expect($data($handed))->toBe(['seconds' => 120, 'old_seconds' => 25320])->and($data($plain))->toBe(['seconds' => 300])
        ->and($chat->fresh()->first_response_seconds)->toBe(120);

    $migration->down();
    expect($data($handed))->toBe(['seconds' => 25320])->and($chat->fresh()->first_response_seconds)->toBe(25320);
});
