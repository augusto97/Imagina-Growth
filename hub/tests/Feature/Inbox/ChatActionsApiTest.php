<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/ChatActionsFixtures.php';

/*
 * La API de las acciones del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §11): qué se puede hacer en un chat, iniciar,
 * detener y las preguntas del equipo, con los permisos de cada rol y sin pasar de un negocio a otro.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    cbrSetUp($this);
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    $this->owner->forceFill(['name' => 'Laura'])->save();
    $this->base = "/api/w/{$this->ws->publicId()}/inbox";
    $this->tasks = "{$this->base}/conversations/{$this->chat->publicId()}/tasks";
    $this->actions = fn () => $this->actingAs($this->owner)->getJson("{$this->base}/conversations/{$this->chat->publicId()}/actions")->assertOk()->json();
    $this->question = ['text' => '¿Cuál es tu sitio web?', 'type' => 'text', 'options' => [], 'optional' => false, 'field' => null];
});

it('dice qué se puede hacer con esa persona, con lo que ya se sabe y el primer mensaje', function () {
    ($this->in)(fn () => ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'sitio_web', 'label' => 'Sitio web', 'type' => 'text', 'source' => 'panel']));
    ($this->in)(fn () => $this->contact->forceFill(['custom_attributes' => ['sitio_web' => 'mitienda.com']])->save());
    $set = chatTaskQuestions($this->ws, ['questions' => [['id' => 'q1', 'field' => 'sitio_web'] + $this->question, ['id' => 'q2', 'text' => '¿Qué necesitas?'] + $this->question]]);
    chatTaskQuestions($this->ws, ['active' => false]);
    $data = ($this->actions)();
    expect(array_column($data['actions'], 'available', 'key'))->toBe(['booking' => true, 'questions' => true, 'charge' => true, 'quote' => true, 'access_link' => true, 'form' => true, 'case' => true])
        ->and($data['ai'])->toBeTrue()->and($data['pick_preview'])->toContain('¿Qué necesitas agendar?');
    $services = collect($data['services'])->keyBy('service.name');
    expect($services['Soporte de tu plan'])->decision->toMatchArray(['allowed' => false, 'reason' => 'restricted'])->preview->toBeNull()
        ->and($services['Soporte por horas'])->decision->toMatchArray(['allowed' => true, 'payment' => 'before', 'amount' => '80000.00'])->preview->toContain('$80.000');
    expect($data['question_sets'])->toHaveCount(1)
        ->and($data['question_sets'][0])->toMatchArray(['id' => $set->publicId(), 'known' => ['q1' => 'mitienda.com'], 'preview' => "Te hago unas preguntas cortas.\n\n¿Qué necesitas?"]);
    // El menú no busca horarios ni inicia nada.
    ($this->in)(fn () => expect(ChatTask::query()->count())->toBe(0));
});

it('cada acción dice por qué no se puede, y «Cobrar» sigue en Messenger después de 24 horas', function () {
    $reasons = fn () => array_column(($this->actions)()['actions'], 'reason', 'key');
    ($this->in)(fn () => PaymentAccount::query()->delete());
    ($this->in)(fn () => BookingService::query()->update(['active' => false]));
    expect($reasons())->toBe(['booking' => 'no_services', 'questions' => null, 'charge' => 'no_payments', 'quote' => null, 'access_link' => 'no_services', 'form' => null, 'case' => null]);
    ($this->in)(fn () => $this->chat->forceFill(['last_inbound_at' => now()->subHours(30), 'window_expires_at' => now()->subHours(6)])->save());
    // «Cotizar» se puede igual: con el chat cerrado sale con su plantilla o por correo (0.92.0).
    expect($reasons())->toEqual(['quote' => null, 'case' => null] + array_fill_keys(['booking', 'questions', 'charge', 'access_link', 'form'], 'window_closed'));

    ($this->in)(fn () => BookingService::query()->update(['active' => true]));
    ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP', 'country' => 'CO',
        'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
    $this->chat = ctaChat($this, 'messenger', 'meta_messenger');
    ($this->in)(fn () => $this->chat->forceFill(['last_inbound_at' => now()->subHours(30), 'window_expires_at' => now()->subHours(6)])->save());
    expect($reasons())->toBe(['booking' => 'human_agent', 'questions' => 'human_agent', 'charge' => null, 'quote' => null, 'access_link' => null, 'case' => null]);
});

it('«Vender un paquete» solo sale si hay alguno en venta por el chat, y se lo manda por ese chat', function () {
    $keys = fn (): array => array_column(($this->actions)()['actions'], 'key');
    $before = $keys();
    $pack = ($this->in)(fn () => BookingPackage::query()->create(['workspace_id' => $this->ws->id, 'name' => '5 horas de soporte', 'service_ids' => [$this->hours->id], 'sessions' => 5, 'price' => '350000', 'on_chat' => false]));
    expect($before)->toBe(['booking', 'questions', 'charge', 'quote', 'access_link', 'form', 'case'])->and($keys())->toBe($before);
    $pack->forceFill(['on_chat' => true])->save();
    expect($keys())->toBe(['booking', 'questions', 'charge', 'quote', 'package', 'access_link', 'form', 'case']);

    // Con dos chats abiertos sale por el que tiene abierto el asesor, no por el más reciente.
    $other = ctaChat($this, 'whatsapp', 'imagina_whats');
    ($this->in)(fn () => $other->forceFill(['last_message_at' => now()->addMinute()])->save());
    $url = "/api/w/{$this->ws->publicId()}/bookings/packages/{$pack->publicId()}/sell";
    $sell = ['contact' => $this->contact->publicId(), 'send' => true, 'conversation' => $this->chat->publicId()];
    $sent = $this->postJson($url, $sell + ['client_id' => (string) Str::uuid()])->assertCreated()->json();
    expect(ctaSent($this))->toHaveCount(1)->and(ctaSent($this)[0])->toContain('5 horas de soporte')->toContain('$350.000')->and(ctaSent($this, $other))->toBe([]);
    ($this->in)(function () use ($sent) {
        expect(PaymentLink::query()->sole())->conversation_id->toBe($this->chat->id)->created_via->toBe('inbox')->publicId()->toBe($sent['link']['id'])
            ->and(PackagePurchase::query()->sole()->status)->toBe('pending');
    });

    // El chat de otra persona no sirve, y pasadas las 24 horas dice que primero va una plantilla.
    $stranger = ($this->in)(fn () => $this->contact->replicate(['email', 'email_bidx', 'phone', 'phone_bidx'])->forceFill(['first_name' => 'Luis']));
    ($this->in)(fn () => $stranger->save());
    $this->postJson($url, ['contact' => $stranger->publicId()] + $sell + ['client_id' => (string) Str::uuid()])->assertNotFound();
    ($this->in)(fn () => expect(PackagePurchase::query()->count())->toBe(1));
    ($this->in)(fn () => $this->chat->forceFill(['last_inbound_at' => now()->subHours(30), 'window_expires_at' => now()->subHours(6)])->save());
    expect(collect(($this->actions)()['actions'])->firstWhere('key', 'package'))->toBe(['key' => 'package', 'available' => false, 'reason' => 'window_closed']);
});

it('inicia, dice qué corre y quién la inició, y la detiene', function () {
    $task = $this->actingAs($this->owner)->postJson($this->tasks, ['kind' => 'booking', 'service' => $this->web->publicId(), 'date' => 'soon', 'part' => null, 'after' => 'team'])
        ->assertCreated()->assertJson(['kind' => 'booking', 'status' => 'running', 'name' => 'Asesoría para tu página web', 'after' => 'team', 'started_by' => 'Laura', 'question' => null])->json();
    expect($task['offered'])->toBeGreaterThan(3);

    $detail = $this->getJson("{$this->base}/conversations/{$this->chat->publicId()}")->assertOk()->json();
    $detail = $detail['data'] ?? $detail;
    expect($detail['task'])->toMatchArray(['id' => $task['id'], 'status' => 'running'])->and($detail['hold'])->toBeNull()->and($detail['ai_hold'])->toBe('task')
        ->and(collect($detail['events'])->firstWhere('kind', 'chat_task')['data'])->toBe(['kind' => 'booking', 'status' => 'running', 'name' => 'Asesoría para tu página web']);
    expect($this->getJson("{$this->base}/conversations")->assertOk()->json('data.0.task_kind'))->toBe('booking');

    $this->postJson($this->tasks, ['kind' => 'booking', 'after' => 'team'])->assertStatus(409)
        ->assertJson(['error' => 'running', 'by' => 'Laura', 'message' => 'Ya hay una acción en curso en este chat. La inició Laura.']);
    expect(($this->actions)()['actions'][0])->toBe(['key' => 'booking', 'available' => false, 'reason' => 'running', 'by' => 'Laura']);

    $this->postJson("{$this->tasks}/{$task['id']}/stop")->assertOk();
    $this->postJson("{$this->tasks}/{$task['id']}/stop")->assertOk(); // otra vez no pasa nada
    expect(ctaTask($this))->status->toBe('stopped')->end_reason->toBe('team_stopped')->ended_by->toBe($this->owner->id)
        ->and(count(ctaEvents($this)))->toBe(2);
    expect($this->getJson("{$this->base}/conversations")->json('data.0.task_kind'))->toBeNull();
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->whereIn('action', ['chat_task.started', 'chat_task.ended'])->count())->toBe(2);
});

it('muestra la hora apartada de la persona, con su enlace mientras se puede pagar', function () {
    cbrHold($this);
    $detail = $this->actingAs($this->owner)->getJson("{$this->base}/conversations/{$this->chat->publicId()}")->assertOk()->json();
    expect(($detail['data'] ?? $detail)['hold'])->toMatchArray(['status' => 'held', 'price' => '80000.00', 'currency' => 'COP', 'processing' => false, 'payment_url' => null,
        'starts_at' => '2027-01-07T20:00:00Z', 'conversation_id' => $this->chat->publicId()])->service->toMatchArray(['name' => 'Soporte por horas']);
});

it('rechaza lo que no se puede con su código: el plan, la ventana, el día pasado y los servicios que no puede', function () {
    $post = fn (array $body) => $this->actingAs($this->owner)->postJson($this->tasks, $body + ['kind' => 'booking', 'after' => 'team']);
    $post(['date' => '2026-12-31'])->assertStatus(422)->assertJsonValidationErrors('date');
    $post(['date' => 'mañana'])->assertStatus(422)->assertJsonValidationErrors('date');
    $post(['kind' => 'questions'])->assertStatus(422)->assertJsonValidationErrors('question_set');
    $post(['service' => $this->plan->publicId()])->assertStatus(422)->assertJsonMissingPath('by');
    $set = chatTaskQuestions($this->ws);
    $post(['kind' => 'questions', 'question_set' => $set->publicId(), 'skip' => ['q1', 'q2']])->assertStatus(422)->assertJson(['message' => 'Deja al menos una pregunta.']);
    ($this->in)(fn () => $this->chat->forceFill(['window_expires_at' => now()->subMinute(), 'last_inbound_at' => now()->subDay()->subMinute()])->save());
    $post([])->assertStatus(422)->assertJson(['error' => 'window_closed']);
    ($this->in)(fn () => $this->chat->forceFill(['window_expires_at' => now()->addDay(), 'last_inbound_at' => now()])->save());

    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function allows(Workspace $workspace, string $module): bool
        {
            return $module !== 'bookings';
        }

        public function planFor(Workspace $workspace): ?string
        {
            return null;
        }

        public function limit(Workspace $workspace, string $key): ?int
        {
            return null;
        }
    });
    $post([])->assertStatus(402)->assertJson(['error' => 'plan_required', 'module' => 'bookings']);
    expect(array_column(($this->actions)()['actions'], 'reason', 'key'))->toMatchArray(['booking' => 'plan', 'questions' => null, 'access_link' => 'plan']);
    ($this->in)(fn () => expect(ChatTask::query()->count())->toBe(0));
    expect($this->chat->fresh()->ai_hold)->toBeNull();
});

it('respeta los roles y el acceso a cada chat, y nunca pasa de un negocio a otro', function () {
    $set = chatTaskQuestions($this->ws);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    $start = ['kind' => 'questions', 'question_set' => $set->publicId(), 'after' => 'team'];
    // Un asesor solo entra a sus chats y usa las preguntas, no las cambia.
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $this->owner->id])->save());
    $this->actingAs($agent)->getJson("{$this->base}/conversations/{$this->chat->publicId()}/actions")->assertNotFound();
    $this->postJson($this->tasks, $start)->assertNotFound();
    $this->getJson("{$this->base}/question-sets")->assertOk()->assertJsonCount(1, 'data');
    $this->postJson("{$this->base}/question-sets", ['name' => 'X', 'shortcut' => 'x', 'questions' => [$this->question]])->assertForbidden();
    $this->patchJson("{$this->base}/question-sets/{$set->publicId()}", ['name' => 'Y'])->assertForbidden();
    $this->deleteJson("{$this->base}/question-sets/{$set->publicId()}")->assertForbidden();
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());
    $task = $this->postJson($this->tasks, $start)->assertCreated()->json('id');
    // Quien solo mira los informes no entra a la bandeja.
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer, true);
    $this->actingAs($viewer)->getJson("{$this->base}/question-sets")->assertForbidden();
    $this->postJson("{$this->tasks}/{$task}/stop")->assertForbidden();

    // Otro negocio, con su propio dueño: ni el chat, ni la acción, ni las preguntas.
    $other = $this->userWith2fa();
    $ws = $this->workspaceFor($other, 'Otra');
    $theirs = "/api/w/{$ws->publicId()}/inbox";
    $this->actingAs($other)->getJson("{$theirs}/question-sets")->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("{$theirs}/conversations/{$this->chat->publicId()}/tasks", $start)->assertNotFound();
    $this->postJson("{$theirs}/conversations/{$this->chat->publicId()}/tasks/{$task}/stop")->assertNotFound();
    $this->patchJson("{$theirs}/question-sets/{$set->publicId()}", ['name' => 'Y'])->assertNotFound();
    $this->deleteJson("{$theirs}/question-sets/{$set->publicId()}")->assertNotFound();
    // La acción de un chat no se detiene desde otro.
    $second = ctaChat($this, 'web', 'web');
    $this->actingAs($this->owner)->postJson("{$this->base}/conversations/{$second->publicId()}/tasks/{$task}/stop")->assertNotFound();
    expect(ctaTask($this)->status)->toBe('running');
});

it('guarda las preguntas del equipo, conserva su id al editarlas y las borra', function () {
    ($this->in)(fn () => ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'plan', 'label' => 'Plan', 'type' => 'enum', 'options' => ['Básico', 'Pro'], 'source' => 'panel']));
    $url = "{$this->base}/question-sets";
    $set = $this->actingAs($this->owner)->postJson($url, ['name' => 'Datos para soporte', 'shortcut' => 'datos-soporte', 'intro' => ' Hola ', 'outro' => '', 'active' => true, 'questions' => [
        $this->question, ['text' => '¿Qué plan tienes?', 'type' => 'choice', 'options' => ['Pro', 'Básico', 'Pro'], 'optional' => true, 'field' => 'plan'],
    ]])->assertCreated()->assertJson(['shortcut' => 'datos-soporte', 'intro' => 'Hola', 'outro' => null, 'active' => true])->json();
    [$a, $b] = $set['questions'];
    expect($a['id'])->not->toBe($b['id'])->and($b['options'])->toBe(['Pro', 'Básico']);
    // Cambia el orden y agrega una: las dos de antes siguen siendo las mismas.
    $saved = $this->patchJson("{$url}/{$set['id']}", ['questions' => [$b, ['id' => $a['id'], 'text' => '¿Tu página?'] + $a, ['id' => 'inventado', 'text' => '¿Algo más?'] + $this->question]])->assertOk()->json('questions');
    expect(array_column($saved, 'id'))->toMatchArray([$b['id'], $a['id']])->and($saved[2]['id'])->not->toBe('inventado');
    $this->patchJson("{$url}/{$set['id']}", ['active' => false])->assertOk()->assertJson(['active' => false, 'name' => 'Datos para soporte']);
    $this->deleteJson("{$url}/{$set['id']}")->assertOk();
    ($this->in)(fn () => expect(ChatQuestionSet::query()->count())->toBe(0));
    expect(DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'like', 'question_set.%')->count())->toBe(4);
});

it('no deja pedir documentos, tarjetas ni claves, ni guardar donde no va', function () {
    ($this->in)(function () {
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'salud', 'label' => 'Salud', 'type' => 'text', 'source' => 'panel', 'is_sensitive' => true]);
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'productos', 'label' => 'Productos', 'type' => 'number', 'source' => 'panel']);
        ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => 'plan', 'label' => 'Plan', 'type' => 'enum', 'options' => ['Básico', 'Pro'], 'source' => 'panel']);
    });
    $post = fn (array $question, array $more = []) => $this->actingAs($this->owner)->postJson("{$this->base}/question-sets", $more + ['name' => 'X', 'shortcut' => 'x', 'questions' => [$question + $this->question]]);
    foreach (['¿Cuál es tu cédula?', 'Número de documento', 'C.C.', '¿Me das tu NIT?', '¿Cuál es el número de tu tarjeta?', 'Contraseña de tu sitio', '¿Cuál es tu clave?', 'CURP'] as $text) {
        $post(['text' => $text])->assertStatus(422)
            ->assertJsonValidationErrors(['questions.0.text' => 'Por seguridad no pedimos cédulas, NIT, tarjetas ni contraseñas por el chat. Cambia esa pregunta.']);
    }
    foreach (['¿Qué documento necesitas traducir?', '¿Pagas con tarjeta o en efectivo?', '¿Qué palabras clave te interesan?'] as $i => $text) {
        $post(['text' => $text], ['shortcut' => "bien-{$i}"])->assertCreated();
    }
    $post(['field' => 'salud'])->assertJsonValidationErrors('questions.0.field');
    $post(['field' => 'no_existe'])->assertJsonValidationErrors('questions.0.field');
    $post(['field' => 'productos'])->assertJsonValidationErrors('questions.0.field');
    $post(['type' => 'email', 'field' => 'productos'])->assertJsonValidationErrors('questions.0.field');
    $post(['type' => 'choice', 'options' => ['Básico', 'Otro'], 'field' => 'plan'])->assertJsonValidationErrors('questions.0.field');
    $post(['type' => 'choice', 'options' => ['Una']])->assertJsonValidationErrors('questions.0.options');
    $post([], ['shortcut' => 'Con Espacio'])->assertJsonValidationErrors('shortcut');
    $post([], ['shortcut' => 'agendar'])->assertJsonValidationErrors(['shortcut' => 'Ese atajo ya abre una acción del chat. Usa otro.']);
    $post([], ['shortcut' => 'caso'])->assertJsonValidationErrors(['shortcut' => 'Ese atajo ya abre una acción del chat. Usa otro.']);
    $post([], ['shortcut' => 'bien-0'])->assertJsonValidationErrors(['shortcut' => 'Ya hay unas preguntas con ese atajo.']);
    $post([], ['questions' => array_fill(0, 9, $this->question)])->assertJsonValidationErrors('questions');
    $post([], ['questions' => []])->assertJsonValidationErrors('questions');
});
