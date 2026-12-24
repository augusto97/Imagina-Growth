<?php

use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Jobs\ExtractLeadBrief;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * Ayudas de las pruebas de «otro asistente» (0.87.0, punto 8). Todas llevan el prefijo `oa`: las funciones de Pest son globales. Los
 * avisos imitan los de la documentación de Meta (Conversation Routing, leída el 24-dic-2026).
 */

/** Un número oficial (phone_number_id 1111), Ana y Meta de mentira: con `rejects`, contesta 131070 a los mensajes de servicio. */
function oaSetUp($test): void
{
    $test->setUpMessaging();
    $test->travelTo(CarbonImmutable::parse('2026-12-28 10:00:00', 'America/Bogota'));
    Mail::fake();
    Queue::fake([ExtractLeadBrief::class]);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $test->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($test->ws, $fn);
    $test->api = "/api/w/{$test->ws->publicId()}";
    $test->rejects = false; // Meta contesta 131070 a los mensajes de servicio
    $test->sends = [];
    Http::fake(['graph.test/*' => function (HttpRequest $r) use ($test) {
        if ($r->method() !== 'POST' || ! str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/messages')) {
            return Http::response(['success' => true]);
        }
        $body = json_decode($r->body(), true);
        if ($test->rejects && ($body['type'] ?? null) !== 'template') {
            return Http::response(['error' => ['code' => 131070, 'message' => '(#131070) Message failed to send because another app is controlling this thread now.']], 400);
        }
        $test->sends[] = $body;

        return Http::response(['messages' => [['id' => 'wamid.OUT'.count($test->sends)]]]);
    }]);
}

/** Un cambio del aviso de la WABA 2222, firmado como lo firma Meta. */
function oaWebhook($test, string $field, array $value): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => $field, 'value' => ['messaging_product' => 'whatsapp'] + $value]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

/** @return array<string, mixed> */
function oaText(string $text, string $id, string $from = '573001234567'): array
{
    return ['from' => $from, 'from_user_id' => 'CO.'.$from, 'id' => $id, 'timestamp' => (string) now()->getTimestamp(), 'type' => 'text', 'text' => ['body' => $text]];
}

/** Lo que la persona escribe y llega a Imagina Growth como siempre (campo `messages`). */
function oaDirect($test, string $text, string $id = 'wamid.IN1', string $from = '573001234567'): void
{
    oaWebhook($test, 'messages', ['metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Ana']]], 'messages' => [oaText($text, $id, $from)]]);
}

/** Lo que Meta manda en espera (campo `standby`): mensajes, lo que contestó el otro asistente o estados. */
function oaStandby($test, array $standby): void
{
    oaWebhook($test, 'standby', ['metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'], 'standby' => $standby]);
}

function oaWaiting($test, string $text, string $id = 'wamid.SB1', string $from = '573001234567'): void
{
    oaStandby($test, ['contacts' => [['profile' => ['name' => 'Ana'], 'wa_id' => $from, 'user_id' => 'CO.'.$from]], 'messages' => [oaText($text, $id, $from)]]);
}

/** Lo que contestó el otro asistente: `message` es el cuerpo que mandó a Meta. */
function oaAnswered($test, array $message, string $id = 'wamid.OA1', string $to = '573001234567'): void
{
    oaStandby($test, ['message_echoes' => [['id' => $id, 'timestamp' => (string) now()->getTimestamp(),
        'message' => ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to] + $message]]]);
}

/** El chat cambió de manos (campo `messaging_handovers`). */
function oaHandover($test, string $type, string $from, string $to, string $phone = '573001234567'): void
{
    oaWebhook($test, 'messaging_handovers', ['sender' => ['phone_number' => $phone], 'recipient' => ['phone_number_id' => '1111', 'display_phone_number' => '573000000000'],
        'type' => $type, 'timestamp' => (string) now()->getTimestamp(), $type => ['previous_owner_role' => $from, 'new_owner_role' => $to]]);
}

function oaChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->where('channel_account_id', $test->wa->id)->sole());
}

/** @return array<string, mixed> el chat como lo recibe el panel */
function oaDetail($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/inbox/conversations/".oaChat($test)->publicId())->assertOk()->json();
}

/** @return array<string, mixed> el número como lo recibe Canales */
function oaCard($test): array
{
    return collect($test->actingAs($test->owner)->getJson("{$test->api}/channels")->assertOk()->json('data'))->firstWhere('provider', 'meta_cloud');
}

/** @return list<array<string, mixed>> los avisos de Inicio y Conexiones */
function oaAlerts($test): array
{
    return $test->actingAs($test->owner)->getJson("{$test->api}/connections/alerts")->assertOk()->json('data');
}

function oaMails(string $state): int
{
    return Mail::sent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->state === $state)->count();
}

function oaAgent($test): void
{
    ($test->in)(fn () => AgentSettings::query()->create(['workspace_id' => $test->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 4,
        'policies' => [], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
}

/** Un mensaje de servicio que manda la IA, una automatización o el sistema. */
function oaService($test, string $key, bool $person = false, string $source = 'inbox'): DispatchResult
{
    return ($test->in)(fn () => app(MessageDispatcher::class)->dispatch(new OutboundMessage($test->ws->id, $test->contact->id, Channel::WhatsApp, MessageKind::Service, $source,
        context: ['text' => 'Hola, Ana'], idempotencyKey: $key, humanAgent: $person, channelAccountId: $test->wa->id)));
}

/** Una persona del equipo escribe en el chat. */
function oaWrites($test, string $text): void
{
    $test->actingAs($test->owner)->postJson("{$test->api}/inbox/conversations/".oaChat($test)->publicId().'/messages', ['type' => 'text', 'text' => $text, 'client_id' => (string) Str::uuid()])->assertSuccessful();
}

function oaFlow($test, array $trigger, array $nodes, array $edges): Flow
{
    return ($test->in)(function () use ($trigger, $nodes, $edges) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Prueba '.count($nodes).$trigger['event'], 'trigger' => ['type' => 'event'] + $trigger, 'reentry_policy' => ['mode' => 'always'],
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ...$nodes], 'edges' => $edges]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow->refresh();
    });
}
