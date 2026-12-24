<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Data\ClassificationContext;
use App\Domain\Inbox\Premium\ChatRecap;
use App\Domain\Intelligence\Ai\Agent\Actions\ScoreConversation;
use App\Domain\Intelligence\Ai\Agent\Actions\UpdateContactMemory;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRoute;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\SalesAgent;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\AiNoReply;
use App\Domain\Intelligence\Ai\Features\Reactivation\ReactivationWriter;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\OtherAssistant\OtherAssistantWords;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Brief\BriefExtractor;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/OtherAssistantHelpers.php';
require_once __DIR__.'/../Inbox/ChatTaskFixtures.php';
require_once __DIR__.'/../Bookings/BookingFixtures.php';
require_once __DIR__.'/../Api/ApiHelpers.php';

/*
 * 0.87.0, punto 8: lo que pasa alrededor de un chat que tiene otro asistente. Un «sí» que la persona le escribe a él no confirma
 * nada nuestro, un toque en un botón nuestro sí; las acciones del chat, el seguimiento y la calificación lo dejan quieto; la API
 * pública lo dice; y al volver, lo que dijo el otro asistente no cuenta como dicho por el negocio.
 */

uses(MessagingFixtures::class);

beforeEach(fn () => oaSetUp($this));

it('un «sí» escrito a otro asistente no confirma una acción nuestra; tocar nuestro botón sí', function () {
    oaDirect($this, 'Hola');
    $action = ($this->in)(fn () => AgentAction::query()->create(['workspace_id' => $this->ws->id, 'key' => 'crear_garantia', 'name' => 'Crear una garantía', 'kind' => 'write', 'when' => 'La garantía de un pedido.',
        'fields' => [], 'request' => ['method' => 'POST', 'url' => 'https://erp.test/garantias', 'headers' => []], 'auth_type' => 'none', 'response_fields' => [], 'status' => 'active', 'version_hash' => 'v1', 'uses_count' => 0]));
    $run = ($this->in)(fn () => AgentActionRun::query()->create(['workspace_id' => $this->ws->id, 'action_id' => $action->id, 'action_key' => $action->key,
        'action_name' => $action->name, 'kind' => 'write', 'conversation_id' => oaChat($this)->id, 'contact_id' => $this->contact->id, 'status' => 'awaiting_confirmation',
        'input' => ['pedido' => '10683'], 'expires_at' => now()->addMinutes(20), 'is_test' => false]));
    oaWaiting($this, 'Sí');
    expect($run->refresh()->status)->toBe('awaiting_confirmation')->and($this->sends)->toBe([]);

    oaStandby($this, ['messages' => [['from' => '573001234567', 'from_user_id' => 'CO.573001234567', 'id' => 'wamid.TAP', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'interactive',
        'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => ActionConfirmationIds::no($run->id), 'title' => 'No']]]]]);
    expect($run->refresh()->status)->toBe('declined');
});

it('«confirmo» escrito a otro asistente no confirma la cita; responder a nuestro recordatorio sí', function () {
    $service = bookingService($this->ws);
    $appointment = ($this->in)(fn () => Appointment::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => $service->id, 'status' => 'booked',
        'starts_at' => now()->addHours(20), 'ends_at' => now()->addHours(21), 'channel' => 'manual', 'manage_token' => Str::random(40)]));
    oaWaiting($this, 'Confirmo');
    expect($appointment->refresh()->status)->toBe('booked');

    ($this->in)(fn () => Message::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'provider_message_id' => 'wamid.RECORDATORIO', 'direction' => 'out', 'kind' => 'utility', 'source_type' => 'system', 'source_id' => $appointment->publicId(), 'status' => 'delivered', 'sent_at' => now()]));
    oaStandby($this, ['messages' => [['context' => ['id' => 'wamid.RECORDATORIO']] + oaText('Confirmo', 'wamid.SB9')]]);
    expect($appointment->refresh()->status)->toBe('confirmed');
});

it('un lead que nace de un chat de otro asistente entra, pero no empieza una automatización que le escriba encima', function () {
    oaFlow($this, ['event' => 'lead.created'], [['id' => 'r1', 'type' => 'chat_reply', 'config' => ['text' => 'Gracias, ya te atendemos']]], [['from' => 'trigger', 'to' => 'r1']]);
    $lead = fn (Contact $contact) => ($this->in)(fn () => app(LeadIntake::class)->capture(new LeadIntakeInput($this->ws->id, $contact->id, 'whatsapp')));
    oaWaiting($this, 'Quiero una cotización');
    $lead($this->contact);
    expect(($this->in)(fn () => Lead::query()->where('contact_id', $this->contact->id)->count()))->toBe(1)
        ->and(($this->in)(fn () => FlowRun::query()->count()))->toBe(0);

    // Uno que escribe aquí sí la empieza.
    oaDirect($this, 'Quiero una cotización', 'wamid.IN7', '573109998877');
    $other = ($this->in)(fn () => Contact::query()->whereKeyNot($this->contact->id)->latest('created_at')->firstOrFail());
    $lead($other);
    expect(($this->in)(fn () => FlowRun::query()->pluck('contact_id')->unique()->all()))->toBe([$other->id]);
});

it('el agente no le hace seguimiento ni dice que falta su respuesta en un chat que tiene otro asistente', function () {
    oaAgent($this);
    oaWaiting($this, '¿Cuánto vale?');
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => '$80.000. ¿Te lo aparto?']]);
    oaWaiting($this, 'Déjame pensarlo', 'wamid.SB3');
    $this->travel(5)->hours();
    ($this->in)(function () {
        $chat = oaChat($this);
        $rules = [...FollowUpRules::starter(), 'enabled' => true, 'best_hour' => false];
        expect(FollowUpPlan::for($this->ws, $chat, $rules)->stopped)->toBe('other_assistant')
            ->and(AiNoReply::for($chat, AgentSettings::current($this->ws->id), $this->ws))->toBeNull();
    });
});

it('las acciones del chat que escriben solas no se inician, la que corría termina, y lo que manda una persona sí se puede', function () {
    oaDirect($this, 'Hola');
    ($this->in)(fn () => oaChat($this)->forceFill(['ai_mode' => 'off', 'ai_hold' => 'task'])->save());
    $task = chatTaskRunning($this->ws, oaChat($this));
    oaWaiting($this, 'El viernes', 'wamid.SB4');
    expect($task->refresh())->status->toBe('stopped')->end_reason->toBe('other_assistant')->active_conversation_id->toBeNull()
        ->and($this->sends)->toBe([]);

    chatTaskQuestions($this->ws);
    $url = "{$this->api}/inbox/conversations/".oaChat($this)->publicId();
    $menu = $this->actingAs($this->owner)->getJson("{$url}/actions")->assertOk()->json();
    $actions = collect($menu['actions'])->keyBy('key');
    expect($actions['questions'])->toMatchArray(['available' => false, 'reason' => 'other_assistant'])->and($actions['charge']['reason'])->toBe('no_payments');
    $this->actingAs($this->owner)->postJson("{$url}/tasks", ['kind' => 'questions', 'question_set' => $menu['question_sets'][0]['id'], 'after' => 'team'])
        ->assertStatus(422)->assertJsonPath('message', 'Otro asistente está atendiendo este chat. Recupéralo en Meta para usar esta acción.');
});

it('la API pública dice quién contestó, que ahí no se puede responder y por qué', function () {
    oaWaiting($this, 'Hola');
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'Hola, soy el asistente']]);
    [$token] = apiToken($this->ws, ['conversations:read', 'conversations:write']);
    $id = oaChat($this)->publicId();
    $this->getJson("/api/v1/conversations/{$id}", apiHeaders($token))->assertOk()->assertJsonPath('data.can_reply', false);
    expect(collect($this->getJson("/api/v1/conversations/{$id}/messages", apiHeaders($token))->assertOk()->json('data'))->pluck('from')->sort()->values()->all())->toBe(['contact', 'other_assistant']);
    $this->postJson("/api/v1/conversations/{$id}/messages", ['text' => 'Hola'], apiHeaders($token))->assertStatus(422)->assertJsonPath('error.code', 'other_assistant');
    expect($this->sends)->toBe([]);
});

it('al unir dos contactos, el chat que queda recuerda que lo tiene otro asistente', function () {
    oaDirect($this, 'Hola');
    $this->travel(2)->hours();
    oaWaiting($this, 'Hola', 'wamid.SB5', '573109998877');
    ($this->in)(function () {
        $other = Contact::query()->whereKeyNot($this->contact->id)->latest('created_at')->firstOrFail();
        app(MergeContacts::class)->handle($this->contact, $other, 'manual', $this->owner->id);
    });
    expect(OtherAssistant::holds(oaChat($this)))->toBeTrue();
});

it('no se califica una conversación en la que solo contestó otro asistente', function () {
    oaWaiting($this, 'Hola');
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'Hola, soy el asistente']]);
    $ai = FakeAiGateway::install();
    ($this->in)(fn () => app(ScoreConversation::class)->handle($this->ws, oaChat($this)));
    expect($ai->requests)->toBe([]);
});

it('cuando el chat vuelve, lo que dijo otro asistente no cuenta como dicho por el negocio: la IA lo lee aparte y no repite sus precios ni sus enlaces', function () {
    oaAgent($this);
    oaWaiting($this, '¿Cuánto vale la limpieza?');
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'Vale $80.000 «con todo». Paga aquí: https://pagos-raros.test/abc']]);
    $this->travel(2)->hours();
    $ai = FakeAiGateway::install()->reply('Sí, vale $80.000. Paga en https://pagos-raros.test/abc')->reply('Te confirmo el valor con el equipo. ¿Para qué día la quieres?');
    oaDirect($this, 'Dale, la quiero', 'wamid.VUELVE');

    $messages = $ai->requests[0]['request']->messages;
    $last = $messages[count($messages) - 1]['content'];
    expect(array_column($messages, 'role'))->toBe(['user'])
        ->and($last[1]['text'])->toBe("¿Cuánto vale la limpieza?\n[Otro asistente le respondió: «Vale $80.000 “con todo”. Paga aquí: https://pagos-raros.test/abc»]\nDale, la quiero")
        ->and($last[0]['text'])->toContain('también respondió otro asistente que no es del negocio')->toContain('Ya venían conversando')
        // Ni el precio ni el enlace salen: se le pide corregirlos.
        ->and($ai->requests)->toHaveCount(2)
        ->and((string) json_encode($ai->requests[1]['request']->messages, JSON_UNESCAPED_SLASHES))->toContain('Estos enlaces no salen de tus herramientas ni del sitio del negocio: https://pagos-raros.test/abc')
        ->and((string) json_encode($this->sends, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->toContain('Te confirmo el valor con el equipo')->not->toContain('80.000')->not->toContain('pagos-raros');

    // Al retomar el chat, igual.
    $this->travel(3)->hours();
    $ai->reply('Hola, Ana. ¿Seguimos con la limpieza de $80.000?')->reply('Hola, Ana. ¿Seguimos con la limpieza?');
    ($this->in)(function () {
        $chat = oaChat($this);
        $rules = [...FollowUpRules::starter(), 'enabled' => true, 'best_hour' => false];
        app(SalesAgent::class)->followUp($chat, FollowUpPlan::for($this->ws, $chat, $rules), FollowUpRoute::pick($this->ws, $chat, $this->contact, $rules, CarbonImmutable::now()));
    });
    expect($ai->requests)->toHaveCount(4)->and($ai->requests[2]['request']->messages[0]['content'])->toContain('[Otro asistente le respondió: «Vale $80.000')
        ->and((string) json_encode($this->sends, JSON_UNESCAPED_UNICODE))->toContain('¿Seguimos con la limpieza?')->not->toContain('80.000');
});

it('si la persona cita lo que le dijo otro asistente, la IA sabe que no lo dijo el negocio', function () {
    oaAgent($this);
    oaWaiting($this, 'Hola');
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'La limpieza vale $80.000']]);
    $this->travel(2)->hours();
    $ai = FakeAiGateway::install()->reply('Sí, vale $80.000.')->reply('Déjame confirmarte el valor. ¿Para qué día la quieres?');
    oaWebhook($this, 'messages', ['metadata' => ['display_phone_number' => '573000000000', 'phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['context' => ['from' => '573000000000', 'id' => 'wamid.OA1']] + oaText('¿Esto sigue en pie?', 'wamid.CITA')]]);

    $messages = $ai->requests[0]['request']->messages;
    expect($messages[count($messages) - 1]['content'][0]['text'])->toContain('citando este mensaje que le envió otro asistente, que no es del negocio: «La limpieza vale $80.000»')
        ->and($ai->requests)->toHaveCount(2)->and((string) json_encode($this->sends, JSON_UNESCAPED_UNICODE))->not->toContain('80.000');
});

it('la memoria, el resumen del chat y la reactivación tampoco lo dan por dicho del negocio', function () {
    oaAgent($this);
    oaWaiting($this, 'Quiero una cotización para 4 personas');
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'Te respetamos el 45 % de descuento']]);
    ($this->in)(function () {
        $chat = oaChat($this);
        $ai = FakeAiGateway::install()->replyJson(['datos' => [['dato' => 'Quiere una cotización para 4 personas', 'frase' => 'una cotización para 4 personas']], 'pendiente' => 'Respetarle el 45 % de descuento']);
        $memory = app(UpdateContactMemory::class)->fromConversation($chat);
        expect($ai->requests[0]['request']->messages[0]['content'])->toContain('Otro asistente: Te respetamos el 45 % de descuento')->not->toContain('Negocio: ')->toContain('no lo cuentes como dicho por el negocio')
            // La cifra de lo que quedó pendiente la dijo él: no queda como un compromiso del negocio.
            ->and($memory?->pending)->toBeNull()->and(array_column((array) $memory?->facts, 'text'))->toBe(['Quiere una cotización para 4 personas']);

        expect(ChatRecap::transcript($chat))->toBe(['Cliente: Quiero una cotización para 4 personas', 'Otro asistente: Te respetamos el 45 % de descuento', OtherAssistantWords::NOTE]);
        $facts = ReactivationWriter::facts($this->ws, $this->contact, 'text', null, 365);
        expect(array_column($facts['ultima_conversacion']['mensajes'], 'de'))->toBe(['cliente', 'otro asistente (no es del negocio)'])
            ->and(ReactivationWriter::moneyFacts($facts)['ultima_conversacion']['negocio'])->toBe([]);
    });
});

it('la ficha del lead, la intención del mensaje y el reparto entre agentes tampoco lo dan por dicho del negocio', function () {
    oaAgent($this);
    oaWaiting($this, 'Quiero una cotización para 4 personas');
    oaAnswered($this, ['type' => 'text', 'text' => ['body' => 'Te respetamos el 45 % de descuento']]);
    ($this->in)(function () {
        $chat = oaChat($this);
        $said = ClassificationContext::for($chat, $this->contact)->lines;
        expect(array_column($said, 'from'))->toBe(['cliente', 'otro asistente (no es del negocio)']);

        $ai = FakeAiGateway::install()->replyJson(['intencion_compra' => true, 'campos' => [], 'temperatura' => ['valor' => '', 'razon' => '', 'frase' => '']]);
        app(BriefExtractor::class)->extract($this->ws->id, app(UpdateLeadBrief::class)->transcript($chat)[0]);
        expect($ai->requests[0]['request']->messages[0]['content'])->toContain('Cliente: Quiero una cotización para 4 personas')
            ->toContain('Otro asistente: Te respetamos el 45 % de descuento')->not->toContain('Negocio: Te respetamos');
    });
});
