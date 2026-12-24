<?php

use App\Domain\Consent\Policy\ChatGuard;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Jobs\WatchResponseTime;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Queries\ConnectedTime;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Inbox\Support\ChatRating;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Atención medible (0.47.0, competencia-funciones-2026-12.md, modulos.md M11): la encuesta «¿Cómo te atendimos?» al
 * cerrar un chat, el tiempo máximo de respuesta con aviso y reparto, el cierre por inactividad con «¿Sigues ahí?», las
 * horas conectadas de cada persona y las promociones que respetan los chats (paso 5c de SendPolicy). De punta a punta
 * desde el webhook de Meta.
 */
uses(MessagingFixtures::class);

/** El agente de prueba: no responde (la IA no participa en estas pruebas). */
final class MeasuredAttentionAgentDouble implements ConversationAgent
{
    public function onInbound(Conversation $conversation, Message $inbound): void {}

    public function suggest(Conversation $conversation, ?Message $message = null): ?string
    {
        return null;
    }
}

beforeEach(function () {
    $this->setUpMessaging();
    // Miércoles 18 de noviembre de 2026, 10:00 a. m. en Bogotá.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00:00', 'America/Bogota'));
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    app()->instance(ConversationAgent::class, new MeasuredAttentionAgentDouble);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    Http::fake(['graph.test/*' => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->api = "/api/w/{$this->ws->publicId()}/inbox";
});

/** @param array<string, mixed> $value */
function attService($test, array $value): void
{
    $settings = (array) ($test->ws->fresh()->settings ?? []);
    $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['service' => ServiceLevel::normalize($value)]);
    $test->ws->forceFill(['settings' => $settings])->save();
}

/** @param array<string, mixed> $message */
function attWebhook($test, array $message): void
{
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'],
        'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.IN'.Str::random(10), 'timestamp' => (string) now()->getTimestamp()] + $message],
    ]]]]]]);
    $test->call('POST', '/webhooks/meta', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret'),
    ], $body)->assertOk();
}

function attSays($test, string $text): void
{
    attWebhook($test, ['type' => 'text', 'text' => ['body' => $text]]);
}

function attTaps($test, string $id, string $title): void
{
    attWebhook($test, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => $title]]]);
}

function attChat($test): Conversation
{
    return ($test->in)(fn () => Conversation::query()->where('contact_id', $test->contact->id)->firstOrFail());
}

function attReply($test, User $user, string $text = 'Con gusto, te cuento.'): void
{
    $test->actingAs($user)->postJson("{$test->api}/conversations/".attChat($test)->publicId().'/messages', ['type' => 'text', 'text' => $text, 'client_id' => (string) Str::uuid()])->assertSuccessful();
}

function attClose($test, User $user): void
{
    $test->actingAs($user)->patchJson("{$test->api}/conversations/".attChat($test)->publicId(), ['status' => 'closed'])->assertOk();
}

/** @return list<string> las claves de los mensajes automáticos que salieron con ese prefijo */
function attSent($test, string $prefix): array
{
    return ($test->in)(fn () => Message::query()->where('direction', 'out')->where('idempotency_key', 'like', $prefix.'%')->orderBy('id')->pluck('idempotency_key')->all());
}

function attEvents($test, string $kind): Collection
{
    return ($test->in)(fn () => ConversationEvent::query()->where('conversation_id', attChat($test)->id)->where('kind', $kind)->orderBy('id')->get());
}

it('pregunta «¿Cómo te atendimos?» al cerrar, guarda la respuesta con quien atendió, no reabre el chat y la mala avisa', function () {
    attService($this, ['rating' => ['enabled' => true]]);
    attSays($this, 'Hola, ¿hacen envíos a Cali?');
    attReply($this, $this->owner);
    attClose($this, $this->owner);

    // Sale un minuto después del cierre (la cola de prueba lo corre ya): tres botones y el evento con la atribución.
    expect(attSent($this, ChatRating::KEY_PREFIX))->toHaveCount(1);
    $asked = attEvents($this, ChatRating::ASKED)->sole();
    expect($asked->actor)->toBe('auto')->and($asked->data)->toBe(['user' => PrefixedId::encode(User::ID_PREFIX, $this->owner->id), 'ai' => false]);
    $graph = collect(Http::recorded())->map(fn ($r) => $r[0]->data())->filter(fn ($d) => ($d['type'] ?? null) === 'interactive')->values();
    expect($graph)->toHaveCount(1)->and(array_column($graph[0]['interactive']['action']['buttons'], 'reply'))->toHaveCount(3);

    // El cliente toca «😞 Mal»: queda la calificación, el chat sigue cerrado y sin no leídos, y se avisa a quien atendió.
    attTaps($this, 'csat:1', '😞 Mal');
    $chat = attChat($this);
    expect($chat->status)->toBe('closed')->and($chat->unread_count)->toBe(0)->and($chat->awaiting_since)->toBeNull();
    $rating = attEvents($this, 'visitor_rating')->sole();
    expect($rating->actor)->toBe('contact')->and($rating->data['score'])->toBe(1)
        ->and($rating->data['user'])->toBe(PrefixedId::encode(User::ID_PREFIX, $this->owner->id))->and($rating->data['via'])->toBe('buttons');
    expect(attSent($this, ChatRating::KEY_PREFIX.'thanks:'))->toHaveCount(1)
        ->and(DB::table('notices')->where('kind', 'conversation.bad_rating')->where('user_id', $this->owner->id)->count())->toBe(1);
    // Ni la intención del chat ni un ciclo nuevo: el toque no es una conversación.
    expect(attEvents($this, 'opened'))->toHaveCount(1)->and($chat->intent)->not->toBe('complaint');

    // Un segundo toque ya no cuenta (una respuesta por pregunta) y entra como un mensaje normal.
    attTaps($this, 'csat:5', '😀 Muy bien');
    expect(attEvents($this, 'visitor_rating'))->toHaveCount(1);

    // Las métricas de la bandeja: la calificación por persona y en total.
    $m = $this->actingAs($this->owner)->getJson("{$this->api}/metrics?days=7")->assertOk();
    $row = collect($m->json('agents'))->firstWhere('id', PrefixedId::encode(User::ID_PREFIX, $this->owner->id));
    expect($row['rating'])->toBe(['count' => 1, 'avg' => 1, 'good_pct' => 0])
        ->and($m->json('rating.count'))->toBe(1)->and($m->json('rating.ai.count'))->toBe(0);
});

it('lo que escribe una automatización no es atender: por eso no pregunta, y si además contestó la IA, la nota es de la IA (0.93.0)', function () {
    attService($this, ['rating' => ['enabled' => true]]);
    $says = fn (string $actor) => ($this->in)(fn () => ConversationEvent::record($this->ws->id, attChat($this)->id, 'message', $actor, ['type' => 'text']));
    attSays($this, 'Hola');
    $says(ChatActor::FLOW);
    attClose($this, $this->owner);
    expect(attSent($this, ChatRating::KEY_PREFIX))->toBe([]);

    attSays($this, '¿Siguen ahí?');
    $says('ai');
    $says(ChatActor::FLOW);
    attClose($this, $this->owner);
    expect(attEvents($this, ChatRating::ASKED)->sole()->data)->toBe(['ai' => true]);
});

it('no pregunta si nadie respondió, ni dos veces en tres días, ni con la encuesta apagada', function () {
    attSays($this, 'Hola');
    attReply($this, $this->owner);
    attClose($this, $this->owner);
    expect(attSent($this, ChatRating::KEY_PREFIX))->toBe([]); // apagada

    attService($this, ['rating' => ['enabled' => true]]);
    attSays($this, '¿Siguen ahí?');
    attClose($this, $this->owner);
    expect(attSent($this, ChatRating::KEY_PREFIX))->toBe([]); // nadie le respondió en este ciclo

    attSays($this, 'Otra pregunta');
    attReply($this, $this->owner);
    attClose($this, $this->owner);
    $this->travel(1)->days();
    attSays($this, 'Una más');
    attReply($this, $this->owner);
    attClose($this, $this->owner);
    expect(attSent($this, ChatRating::KEY_PREFIX))->toHaveCount(1); // la segunda, dentro de los tres días, no sale

    // Una respuesta escrita que no es un toque reabre el chat como siempre.
    attSays($this, 'Gracias');
    expect(attChat($this)->status)->toBe('open');
});

it('marca la espera que pasa el tiempo máximo, avisa y pasa el chat a otra persona disponible', function () {
    attService($this, ['response' => ['enabled' => true, 'minutes' => 15, 'hours_only' => false, 'reassign' => true]]);
    attSays($this, 'Necesito ayuda con mi pedido');
    $chat = attChat($this);
    ($this->in)(fn () => Conversation::query()->whereKey($chat->id)->update(['assignee_id' => $this->owner->id]));
    $since = attChat($this)->awaiting_since;
    $job = fn () => ($this->in)(fn () => (new WatchResponseTime($this->ws->id, $chat->id, $since->getTimestamp()))->handle(app(AssignConversation::class)));

    // Antes de tiempo no marca nada (la cola de prueba lo corrió al llegar el mensaje).
    $job();
    expect(attChat($this)->getAttribute('response_late_at'))->toBeNull();

    $this->travel(16)->minutes();
    app(InboxPresence::class)->heartbeat($this->ws->id, $this->agent->id, true);
    $job();
    $chat = attChat($this);
    expect($chat->getAttribute('response_late_at'))->not->toBeNull()->and($chat->assignee_id)->toBe($this->agent->id);
    $late = attEvents($this, 'response_late')->sole();
    expect($late->data)->toBe(['minutes' => 15, 'user' => PrefixedId::encode(User::ID_PREFIX, $this->owner->id)]);
    expect(DB::table('notices')->where('kind', 'conversation.response_late')->pluck('user_id')->all())->toContain($this->owner->id, $this->agent->id);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertJsonPath('data.0.late', true);

    // Una sola vez por espera; al responder, la marca se va.
    $job();
    expect(attEvents($this, 'response_late'))->toHaveCount(1);
    attReply($this, $this->agent);
    $this->actingAs($this->owner)->getJson("{$this->api}/conversations")->assertJsonPath('data.0.late', false);
    $m = $this->actingAs($this->owner)->getJson("{$this->api}/metrics?days=7")->assertOk();
    expect($m->json('service'))->toBe(['enabled' => true, 'minutes' => 15, 'late' => 1])
        ->and(collect($m->json('agents'))->firstWhere('id', PrefixedId::encode(User::ID_PREFIX, $this->owner->id))['late'])->toBe(1);
});

it('con «solo en el horario del equipo» el reloj se detiene cuando cierran', function () {
    $hours = ['mon' => '08:00-18:00', 'tue' => '08:00-18:00', 'wed' => '08:00-18:00', 'thu' => '08:00-18:00', 'fri' => '08:00-18:00'];
    $response = ['minutes' => 15, 'hours_only' => true];
    $at = fn (string $local) => ServiceLevel::dueAt($this->ws, $response, $hours, CarbonImmutable::parse($local, 'America/Bogota'))->setTimezone('America/Bogota')->format('D H:i');

    expect($at('2026-11-18 10:00'))->toBe('Wed 10:15')
        ->and($at('2026-11-18 17:55'))->toBe('Thu 08:10')
        ->and($at('2026-11-20 17:50'))->toBe('Mon 08:05') // viernes tarde: sigue el lunes
        ->and($at('2026-11-21 11:00'))->toBe('Mon 08:15') // sábado
        ->and(ServiceLevel::dueAt($this->ws, ['minutes' => 15, 'hours_only' => false], $hours, CarbonImmutable::parse('2026-11-21 11:00', 'America/Bogota'))
            ->setTimezone('America/Bogota')->format('D H:i'))->toBe('Sat 11:15');
});

it('cierre por inactividad: «¿Sigues ahí?» a las horas pedidas y después cierra sin encuesta', function () {
    attService($this, ['rating' => ['enabled' => true], 'idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 2, 'close_hours' => 3]]);
    attSays($this, '¿Cuánto cuesta el envío?');
    attReply($this, $this->owner, 'Son $12.000 a Cali.');

    $this->travel(1)->hours();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(attSent($this, 'auto:idle:'))->toBe([]);

    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(attSent($this, 'auto:idle:'))->toHaveCount(1)->and(attChat($this)->getAttribute('idle_reminded_at'))->not->toBeNull();
    $reminder = ($this->in)(fn () => Message::query()->where('idempotency_key', 'like', 'auto:idle:%')->sole());
    expect($reminder->payload['text'])->toBe(ServiceLevel::defaultIdleText())->and($reminder->conversation_id)->toBe(attChat($this)->id);
    // Correrlo otra vez no lo repite.
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(attSent($this, 'auto:idle:'))->toHaveCount(1);

    $this->travel(3)->hours();
    $this->travel(1)->minutes();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    $chat = attChat($this);
    expect($chat->status)->toBe('closed');
    $closed = attEvents($this, 'status')->last();
    expect($closed->actor)->toBe('system')->and($closed->data['reason'])->toBe('idle')
        ->and(attSent($this, ChatRating::KEY_PREFIX))->toBe([]); // un cierre del sistema no pregunta
});

it('el cierre por inactividad respeta lo que el equipo dejó para después: «En espera», un mensaje programado o un «Recuérdame» (0.78.0)', function () {
    attService($this, ['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 1, 'close_hours' => 1]]);
    attSays($this, 'Hola');
    attReply($this, $this->owner, 'Mañana te mando la cotización.');
    $chat = attChat($this);
    $url = "{$this->api}/conversations/{$chat->publicId()}";
    $run = function (): string {
        $this->artisan('igr:inbox:idle')->assertSuccessful();

        return attChat($this)->status.':'.count(attSent($this, 'auto:idle:'));
    };
    $at = now('America/Bogota')->addHours(5)->format('Y-m-d\TH:i');

    $scheduled = $this->actingAs($this->owner)->postJson("{$url}/scheduled", ['type' => 'text', 'text' => 'Aquí va', 'at' => $at])->assertCreated()->json('data.id');
    $this->travel(3)->hours();
    expect($run())->toBe('open:0');
    $this->actingAs($this->owner)->deleteJson("{$url}/scheduled/{$scheduled}")->assertOk();

    $this->actingAs($this->owner)->postJson("{$url}/reminders", ['at' => $at])->assertCreated();
    expect($run())->toBe('open:0');
    // El recordatorio acaba de sonar: la persona alcanza a atenderlo antes de que se cierre.
    $this->travel(125)->minutes();
    $this->artisan('igr:inbox:later')->assertSuccessful();
    expect($run())->toBe('open:0');
    ($this->in)(fn () => Conversation::query()->whereKey($chat->id)->update(['status' => 'pending']));
    $this->travel(3)->hours();
    expect($run())->toBe('pending:0');

    // Sin nada pendiente, el cierre sigue su curso.
    ($this->in)(fn () => Conversation::query()->whereKey($chat->id)->update(['status' => 'open']));
    expect($run())->toBe('open:1');
});

it('«¿Sigues ahí?» sale de día en la hora de la persona, nunca de madrugada, y con los valores de fábrica a las 4 horas (0.84.0)', function () {
    expect(ServiceLevel::normalize(['idle' => ['enabled' => true]])['idle'])->toBe(['enabled' => true, 'remind' => true, 'remind_hours' => 4, 'close_hours' => 12, 'text' => null]);
    // A qué hora sale (en la zona dada) si el equipo contesta en `$answered` y el comando corre cada 30 minutos.
    $sentAt = function (string $answered, string $until, string $zone = 'America/Bogota'): ?string {
        $this->travelTo(CarbonImmutable::parse($answered, 'America/Bogota')->subMinutes(5));
        attSays($this, 'Hola, ¿hacen envíos a Cali?');
        $this->travelTo(CarbonImmutable::parse($answered, 'America/Bogota'));
        attReply($this, $this->owner, 'Sí, llegamos en 2 días.');
        $before = count(attSent($this, 'auto:idle:'));
        for ($t = CarbonImmutable::parse($answered, 'America/Bogota'); $t->lessThan(CarbonImmutable::parse($until, 'America/Bogota')); $t = $t->addMinutes(30)) {
            $this->travelTo($t);
            $this->artisan('igr:inbox:idle')->assertSuccessful();
            if (count(attSent($this, 'auto:idle:')) > $before) {
                return $t->setTimezone($zone)->format('D H:i');
            }
        }

        return null;
    };

    // Con el valor de antes (12 horas), lo contestado a las 15:30 preguntaba a las 3:30 a. m.
    attService($this, ['idle' => ['enabled' => true, 'remind_hours' => 12]]);
    expect($sentAt('2026-11-18 15:30:00', '2026-11-19 12:00:00'))->toBe('Thu 08:00');

    attService($this, ['idle' => ['enabled' => true]]);
    expect($sentAt('2026-11-20 10:00:00', '2026-11-20 23:00:00'))->toBe('Fri 14:00')
        ->and($sentAt('2026-11-23 18:30:00', '2026-11-24 12:00:00'))->toBe('Tue 08:00');

    // Alguien que está en España: a las 14:00 de Bogotá allá ya son las 20:00.
    ($this->in)(fn () => $this->contact->fresh()->forceFill(['country' => 'ES', 'timezone' => 'Europe/Madrid'])->save());
    expect($sentAt('2026-11-25 10:00:00', '2026-11-26 12:00:00', 'Europe/Madrid'))->toBe('Thu 08:00');
});

it('si al amanecer ya no se le puede escribir, no pregunta y el chat se cierra igual', function () {
    attService($this, ['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 12, 'close_hours' => 2]]);
    attSays($this, 'Hola'); // miércoles 10:00: la ventana de WhatsApp se cierra el jueves a las 10:00
    $this->travelTo(CarbonImmutable::parse('2026-11-18 22:30:00', 'America/Bogota'));
    attReply($this, $this->owner);
    $this->travelTo(CarbonImmutable::parse('2026-11-19 10:31:00', 'America/Bogota'));
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(attSent($this, 'auto:idle:'))->toBe([])->and(attChat($this)->status)->toBe('open');
    $this->travelTo(CarbonImmutable::parse('2026-11-19 12:32:00', 'America/Bogota'));
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(attChat($this)->status)->toBe('closed')->and(attSent($this, 'auto:idle:'))->toBe([]);
});

it('si el cliente vuelve a escribir después del recordatorio, el chat no se cierra', function () {
    attService($this, ['idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 1, 'close_hours' => 1, 'text' => '¿Te ayudo con algo más?']]);
    attSays($this, 'Hola');
    attReply($this, $this->owner);
    $this->travel(61)->minutes();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(($this->in)(fn () => Message::query()->where('idempotency_key', 'like', 'auto:idle:%')->sole()->payload['text']))->toBe('¿Te ayudo con algo más?');

    attSays($this, 'Sí, una cosa más');
    $this->travel(5)->hours();
    $this->artisan('igr:inbox:idle')->assertSuccessful();
    expect(attChat($this)->status)->toBe('open');
});

it('cuenta las horas conectadas de cada persona por tramos', function () {
    $presence = app(InboxPresence::class);
    $presence->heartbeat($this->ws->id, $this->agent->id, true);
    foreach (range(1, 30) as $i) {
        $this->travel(1)->minutes();
        $presence->heartbeat($this->ws->id, $this->agent->id, true);
    }
    // Se fue sin avisar: diez minutos sin latido; el tramo termina en el último latido y empieza otro.
    $this->travel(10)->minutes();
    $presence->heartbeat($this->ws->id, $this->agent->id, true);
    foreach (range(1, 14) as $i) {
        $this->travel(1)->minutes();
        $presence->heartbeat($this->ws->id, $this->agent->id, true);
    }
    // «No disponible» termina el tramo ya.
    $this->travel(1)->minutes();
    $presence->heartbeat($this->ws->id, $this->agent->id, false);

    $sessions = DB::table('inbox_presence_sessions')->where('workspace_id', $this->ws->id)->orderBy('id')->get();
    expect($sessions)->toHaveCount(2)->and($sessions->whereNull('ended_at'))->toHaveCount(0);
    $seconds = ConnectedTime::byUser($this->ws->id, [$this->agent->id], now()->subDay(), now());
    expect($seconds[$this->agent->id])->toBe(30 * 60 + 15 * 60);
    // Solo la parte dentro de la ventana.
    expect(ConnectedTime::byUser($this->ws->id, [$this->agent->id], now()->subMinutes(5), now())[$this->agent->id])->toBe(5 * 60);

    $row = collect($this->actingAs($this->owner)->getJson("{$this->api}/metrics?days=7")->json('agents'))
        ->firstWhere('id', PrefixedId::encode(User::ID_PREFIX, $this->agent->id));
    expect($row['connected_seconds'])->toBe(45 * 60);
});

it('las promociones esperan a que pase el chat y no le llegan a quien se quejó', function () {
    $policy = app(SendPolicy::class);
    $check = fn () => ($this->in)(fn () => $policy->check(new PolicyRequest($this->ws->fresh(), $this->contact->fresh(), Channel::WhatsApp, MessageKind::Marketing)));
    expect($check()->allowed())->toBeTrue();

    attSays($this, 'Hola, quiero saber de los colores nuevos');
    $d = $check();
    expect($d->decision)->toBe(PolicyDecision::DEFER)->and($d->reason)->toBe(PolicyDecision::ACTIVE_CHAT)
        ->and($d->until?->toIso8601String())->toBe(now()->addHours(ChatGuard::ACTIVE_HOURS)->addMinute()->utc()->toIso8601String());
    // Los mensajes de servicio no esperan.
    expect(($this->in)(fn () => $policy->check(new PolicyRequest($this->ws->fresh(), $this->contact->fresh(), Channel::WhatsApp, MessageKind::Service, 'inbox')))->allowed())->toBeTrue();

    ($this->in)(fn () => Conversation::query()->whereKey(attChat($this)->id)->update(['intent' => 'complaint', 'status' => 'closed']));
    $d = $check();
    expect($d->decision)->toBe(PolicyDecision::DENY)->and($d->reason)->toBe(PolicyDecision::OPEN_COMPLAINT);

    // Se apagan en «Reglas de envío».
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/consent/sending-rules", ['skip_complaints' => false, 'pause_active_chat' => false])
        ->assertOk()->assertJsonPath('frequency.skip_complaints', false)->assertJsonPath('frequency.pause_active_chat', false);
    expect($check()->allowed())->toBeTrue();

    // A los siete días la queja ya no frena.
    $this->actingAs($this->owner)->putJson("/api/w/{$this->ws->publicId()}/consent/sending-rules", ['skip_complaints' => true])->assertOk();
    $this->travel(8)->days();
    expect($check()->allowed())->toBeTrue();
});

it('los ajustes: de fábrica apagados, se guardan dentro de los límites y quedan en la actividad', function () {
    $this->actingAs($this->agent)->getJson("{$this->api}/settings")->assertOk()
        ->assertJsonPath('service.response.enabled', false)->assertJsonPath('service.rating.enabled', false)
        ->assertJsonPath('service.idle.enabled', false)->assertJsonPath('service.default_idle_text', ServiceLevel::defaultIdleText())
        ->assertJsonPath('service.limits.remind_hours', [1, 23]);

    $body = ['response' => ['enabled' => true, 'minutes' => 30, 'hours_only' => true, 'reassign' => false], 'rating' => ['enabled' => true],
        'idle' => ['enabled' => true, 'remind' => true, 'remind_hours' => 30, 'close_hours' => 24, 'text' => ServiceLevel::defaultIdleText()]];
    $this->actingAs($this->agent)->putJson("{$this->api}/service", $body)->assertForbidden();
    $this->actingAs($this->owner)->putJson("{$this->api}/service", $body)->assertUnprocessable()->assertJsonValidationErrors('idle.remind_hours');

    $body['idle']['remind_hours'] = 20;
    $this->actingAs($this->owner)->putJson("{$this->api}/service", $body)->assertOk()
        ->assertJsonPath('service.response.minutes', 30)->assertJsonPath('service.idle.text', null); // el de fábrica no se guarda
    expect(ServiceLevel::of($this->ws->fresh())['idle']['remind_hours'])->toBe(20);
    $log = ($this->in)(fn () => AuditLog::query()->where('action', 'inbox.service_saved')->sole());
    expect($log->changes)->toBe(['response' => 30, 'rating' => true, 'idle' => 24]);
});
