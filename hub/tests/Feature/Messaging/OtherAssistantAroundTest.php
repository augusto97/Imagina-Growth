<?php

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Intelligence\Ai\Agent\Actions\ScoreConversation;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpRules;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\ActionConfirmationIds;
use App\Domain\Intelligence\Ai\Agent\Support\AiNoReply;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/OtherAssistantHelpers.php';
require_once __DIR__.'/../Inbox/ChatTaskFixtures.php';
require_once __DIR__.'/../Bookings/BookingFixtures.php';
require_once __DIR__.'/../Api/ApiHelpers.php';

/*
 * 0.87.0, punto 8: lo que pasa alrededor de un chat que tiene otro asistente. Un «sí» que la persona le escribe a él no confirma
 * nada nuestro, un toque en un botón nuestro sí; las acciones del chat, el seguimiento y la calificación lo dejan quieto; y la
 * API pública lo dice.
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
