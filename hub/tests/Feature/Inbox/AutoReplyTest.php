<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\RunConversationAgent;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\AutoReply;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Bienvenida y ausencia sin IA (0.32.0, revisión de módulos C10, modulos.md M11): cuando la IA no va a responder, el
 * cliente recibe una respuesta automática según el horario del equipo (y los festivos), con el tiempo de respuesta
 * esperado; nunca dos veces (ni con la IA respondiendo, ni a una ráfaga, ni otra vez en 12 horas) y sin contar como
 * respuesta de una persona. De punta a punta desde el webhook de Meta.
 */
uses(MessagingFixtures::class);

/** El agente de prueba: anota a qué mensaje respondió y, si responde solo, deja su mensaje en el chat como la IA. */
final class AutoReplyAgentDouble implements ConversationAgent
{
    /** @var list<string> */
    public array $handled = [];

    public function onInbound(Conversation $conversation, Message $inbound): void
    {
        $this->handled[] = (string) (((array) $inbound->payload)['text'] ?? '');
        // Sin servicio de IA, el agente de verdad no envía nada.
        if ($conversation->ai_mode !== 'auto' || app(AiAvailability::class)->reason($conversation->workspace_id) !== null) {
            return;
        }
        $out = Message::query()->create(['workspace_id' => $conversation->workspace_id, 'contact_id' => $conversation->contact_id, 'conversation_id' => $conversation->id,
            'channel_account_id' => $conversation->channel_account_id, 'channel' => 'whatsapp', 'direction' => 'out', 'kind' => 'service', 'source_type' => 'inbox',
            'status' => 'sent', 'idempotency_key' => 'agent:'.Str::random(8), 'payload' => ['text' => 'Respuesta de la IA']]);
        ConversationEvent::record($conversation->workspace_id, $conversation->id, 'message', 'ai', ['message' => $out->publicId()]);
    }

    public function suggest(Conversation $conversation, ?Message $message = null): ?string
    {
        return null;
    }
}

beforeEach(function () {
    $this->setUpMessaging();
    // Miércoles 18 de noviembre de 2026, 10:00 a. m. en Bogotá: horario del equipo (lunes a viernes de 8:00 a 18:00).
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->agentDouble = new AutoReplyAgentDouble;
    app()->instance(ConversationAgent::class, $this->agentDouble);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
});

/** @param array<string, mixed> $rules */
function autoReplyRules($test, array $rules = []): void
{
    $value = array_replace(['welcome' => ['enabled' => true, 'text' => null], 'away' => ['enabled' => true, 'text' => null], 'reply_minutes' => 30], $rules);
    $settings = (array) ($test->ws->fresh()->settings ?? []);
    $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['auto_reply' => $value]);
    $test->ws->forceFill(['settings' => $settings])->save();
}

function autoReplyAgent($test, string $mode): void
{
    ($test->in)(fn () => AgentSettings::query()->updateOrCreate(['workspace_id' => $test->ws->id], ['enabled' => true, 'default_mode' => $mode, 'max_steps' => 6,
        'handoff_rules' => AgentSettings::defaultHandoff(), 'attention' => AgentSettings::defaultAttention(), 'discount_rules' => ['enabled' => false]]));
}

function autoReplySays($test, string $text): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** @return list<string> Los textos de las respuestas automáticas que salieron. */
function autoReplies($test): array
{
    return ($test->in)(fn () => Message::query()->where('direction', 'out')->where('idempotency_key', 'like', AutoReply::KEY_PREFIX.'%')->orderBy('id')->get()
        ->map(fn (Message $m) => (string) (((array) $m->payload)['text'] ?? ''))->all());
}

function autoReplyChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

it('con la IA apagada, en horario: la bienvenida con el tiempo de respuesta, una sola vez por ráfaga y no otra vez en 12 horas', function () {
    autoReplyRules($this);
    autoReplySays($this, 'Hola, ¿tienen el sofá gris?');
    autoReplySays($this, '¿Y en qué medidas?');
    expect(autoReplies($this))->toBe(['¡Hola! Gracias por escribirnos. Te respondemos en unos 30 minutos.']);

    // No cuenta como respuesta: el chat sigue esperando a una persona y sin primera respuesta.
    $chat = autoReplyChat($this);
    expect($chat->awaiting_since)->not->toBeNull()->and($chat->first_response_seconds)->toBeNull();
    $event = ($this->in)(fn () => ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'message')->firstOrFail());
    expect($event->actor)->toBe('auto')->and($event->data['auto'] ?? null)->toBe('welcome');
    // La bandeja la pinta como «Respuesta automática».
    $messages = $this->actingAs($this->owner)->getJson("{$this->api}/conversations/{$chat->publicId()}")->assertOk()->json('messages');
    $auto = collect($messages)->firstWhere('direction', 'out');
    expect($auto['author'])->toBe(['kind' => 'auto', 'name' => 'Respuesta automática']);

    // Responde el equipo y el cliente vuelve a escribir dos horas después: ya se le dijo, no se repite.
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat->publicId()}/messages", ['type' => 'text', 'text' => 'Sí, lo tenemos', 'client_id' => (string) Str::uuid()])
        ->assertSuccessful();
    $this->travel(2)->hours();
    autoReplySays($this, 'Gracias, ¿y el envío?');
    expect(autoReplies($this))->toHaveCount(1);

    // Al día siguiente (más de 12 horas), con el chat ya respondido, vuelve a salir.
    $this->actingAs($this->owner)->postJson("{$this->api}/conversations/{$chat->publicId()}/messages", ['type' => 'text', 'text' => 'Gratis', 'client_id' => (string) Str::uuid()])
        ->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2026-11-19 11:00:00', 'America/Bogota'));
    autoReplySays($this, 'Buenos días, quiero pedirlo');
    expect(autoReplies($this))->toHaveCount(2);
});

it('fuera del horario y en un festivo: la ausencia dice cuándo vuelve el equipo', function () {
    autoReplyRules($this, ['away' => ['enabled' => true, 'text' => 'Ya cerramos. Te escribimos {{regreso}}. Respondemos en {{tiempo}}.'], 'reply_minutes' => 120]);
    // Miércoles a las 9 de la noche.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 21:00:00', 'America/Bogota'));
    autoReplySays($this, 'Hola, ¿siguen abiertos?');
    expect(autoReplies($this))->toBe(['Ya cerramos. Te escribimos mañana a las 8:00 a. m. Respondemos en unas 2 horas.']);

    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    $at = fn (string $local) => AutoReply::backWords($this->ws, $settings, CarbonImmutable::parse($local, 'America/Bogota'));
    // Antes de abrir, el mismo día; un viernes de noche, el lunes; el lunes festivo (Independencia de Cartagena), el martes.
    expect($at('2026-11-18 06:30:00'))->toBe('hoy a las 8:00 a. m.')
        ->and($at('2026-11-20 19:00:00'))->toBe('el lunes a las 8:00 a. m.')
        ->and($at('2026-11-16 10:00:00'))->toBe('mañana a las 8:00 a. m.');

    // El festivo cuenta como fuera de horario de punta a punta: sale la ausencia (con un chat nuevo pasadas 12 horas).
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".autoReplyChat($this)->publicId(), ['status' => 'closed'])->assertOk();
    $this->travelTo(CarbonImmutable::parse('2026-12-08 10:00:00', 'America/Bogota'));
    autoReplySays($this, 'Hola, ¿atienden hoy?');
    expect(autoReplies($this)[1])->toStartWith('Ya cerramos. Te escribimos mañana a las 8:00 a. m.');

    // Con un horario de la tarde en Tu negocio, la hora sale en la tarde.
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['business_hours' => ['days' => [1, 2, 3, 4, 5], 'start' => '14:30', 'end' => '20:00']])])->save();
    expect(AutoReply::backWords($this->ws->fresh(), $settings, CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota')))->toBe('hoy a las 2:30 p. m.');
});

it('con la IA respondiendo sola no sale nada; si solo sugiere o se quedó sin servicio, sí', function () {
    autoReplyRules($this);
    $ai = FakeAiGateway::install();
    autoReplyAgent($this, 'auto');
    autoReplySays($this, 'Hola');
    expect(autoReplies($this))->toBe([])->and($this->agentDouble->handled)->toBe(['Hola']);

    // Solo sugiere: la bienvenida sale y la IA igual prepara su sugerencia (la respuesta automática no la «responde»).
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".autoReplyChat($this)->publicId(), ['status' => 'closed'])->assertOk();
    autoReplyAgent($this, 'assist');
    $this->travel(1)->days();
    autoReplySays($this, '¿Tienen envíos a Cali?');
    expect(autoReplies($this))->toHaveCount(1);
    $chat = autoReplyChat($this);
    $inbound = ($this->in)(fn () => Message::query()->where('conversation_id', $chat->id)->where('direction', 'in')->orderByDesc('id')->firstOrFail());
    expect(($this->in)(fn () => RunConversationAgent::answered($chat, $inbound)))->toBeFalse();

    // Atiende sola pero sin servicio de IA (apagada en la plataforma): sale la bienvenida.
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/{$chat->publicId()}", ['status' => 'closed'])->assertOk();
    autoReplyAgent($this, 'auto');
    $ai->enabled = false;
    config(['igr-ai.enabled' => false]);
    $this->travel(1)->days();
    autoReplySays($this, 'Hola otra vez');
    expect(autoReplies($this))->toHaveCount(2);
});

it('apagada, o a un familiar, no sale nada', function () {
    autoReplySays($this, 'Hola');
    expect(autoReplies($this))->toBe([]);

    autoReplyRules($this);
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".autoReplyChat($this)->publicId(), ['status' => 'closed'])->assertOk();
    ($this->in)(fn () => Contact::query()->whereKey($this->contact->id)->update(['relationship' => 'personal']));
    $this->travel(1)->days();
    autoReplySays($this, 'Hola mija, ¿cómo vas?');
    expect(autoReplies($this))->toBe([]);

    // Solo la ausencia encendida: en horario no sale la bienvenida.
    ($this->in)(fn () => Contact::query()->whereKey($this->contact->id)->update(['relationship' => null]));
    autoReplyRules($this, ['welcome' => ['enabled' => false, 'text' => null]]);
    $this->actingAs($this->owner)->patchJson("{$this->api}/conversations/".autoReplyChat($this)->publicId(), ['status' => 'closed'])->assertOk();
    $this->travel(1)->days();
    autoReplySays($this, 'Hola, quiero comprar');
    expect(autoReplies($this))->toBe([]);
});

it('los ajustes: se guardan sin tocar las reglas de asignación, con la vista previa, y solo los cambia quien administra la bandeja', function () {
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['auto_assign' => false, 'rules' => []])->assertOk();
    $saved = $this->actingAs($this->owner)->putJson("{$this->api}/auto-reply", [
        'welcome' => ['enabled' => true, 'text' => AutoReply::defaultText('welcome')],
        'away' => ['enabled' => false, 'text' => 'Volvemos {{regreso}}'],
        'reply_minutes' => 60,
    ])->assertOk()->json('auto_reply');
    // El texto de fábrica no se guarda (sigue al idioma y a las versiones); el propio sí.
    expect($saved['welcome'])->toBe(['enabled' => true, 'text' => null])
        ->and($saved['away'])->toBe(['enabled' => false, 'text' => 'Volvemos {{regreso}}'])
        ->and($saved['preview']['welcome'])->toBe('¡Hola! Gracias por escribirnos. Te respondemos en una hora.')
        ->and($saved['preview']['away'])->toBe('Volvemos mañana a las 8:00 a. m.');

    $show = $this->actingAs($this->owner)->getJson("{$this->api}/settings")->assertOk();
    expect($show->json('auto_assign'))->toBeFalse()->and($show->json('auto_reply.reply_minutes'))->toBe(60);
    // Guardar las reglas de asignación no borra la respuesta automática.
    $this->actingAs($this->owner)->putJson("{$this->api}/settings", ['auto_assign' => true, 'rules' => []])->assertOk();
    expect($this->actingAs($this->owner)->getJson("{$this->api}/settings")->json('auto_reply.welcome.enabled'))->toBeTrue();

    $this->actingAs($this->owner)->putJson("{$this->api}/auto-reply", ['welcome' => ['enabled' => true], 'away' => ['enabled' => true], 'reply_minutes' => 2])
        ->assertUnprocessable()->assertJsonValidationErrors('reply_minutes');
    $this->actingAs($this->owner)->putJson("{$this->api}/auto-reply", ['welcome' => ['enabled' => true, 'text' => str_repeat('a', 601)], 'away' => ['enabled' => true], 'reply_minutes' => 30])
        ->assertUnprocessable()->assertJsonValidationErrors('welcome.text');

    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $this->actingAs($agent)->putJson("{$this->api}/auto-reply", ['welcome' => ['enabled' => false], 'away' => ['enabled' => false], 'reply_minutes' => 30])->assertForbidden();
    expect(($this->in)(fn () => AuditLog::query()->where('action', 'inbox.auto_reply_saved')->count()))->toBe(1);
});

it('el tiempo en palabras y la próxima apertura', function () {
    expect(AutoReply::waitWords(5))->toBe('unos 5 minutos')
        ->and(AutoReply::waitWords(60))->toBe('una hora')
        ->and(AutoReply::waitWords(90))->toBe('unas 2 horas')
        ->and(AutoReply::waitWords(1440))->toBe('un día')
        ->and(AutoReply::normalize(['reply_minutes' => 99999, 'welcome' => ['enabled' => 'si', 'text' => '  ']])['reply_minutes'])->toBe(1440)
        ->and(AutoReply::normalize(['welcome' => ['enabled' => 'si', 'text' => '  ']])['welcome'])->toBe(['enabled' => false, 'text' => null]);

    // Sin días de atención no hay cuándo: «lo antes posible».
    $this->ws->forceFill(['settings' => array_replace((array) $this->ws->fresh()->settings, ['business_hours' => ['days' => [], 'start' => '08:00', 'end' => '18:00']])])->save();
    $settings = ($this->in)(fn () => AgentSettings::current($this->ws->id));
    expect(AutoReply::nextOpening($this->ws->fresh(), $settings, now()))->toBeNull()
        ->and(AutoReply::backWords($this->ws->fresh(), $settings))->toBe('lo antes posible');
});
