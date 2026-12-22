<?php

use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\SiteForm;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Contracts\ConversationAgent;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Services\Leads\Actions\DismissLead;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Ingest\Schema\SchemaRegistry;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Flows\Support\FlowFixtures;

/*
 * Todas las respuestas de un formulario del sitio (0.75.0, eventos.md v17), de punta a punta por la ingesta: se guardan cifradas,
 * se ven en la ficha del lead, en el perfil, en el chat y las usa el agente con IA; no llegan a ClickHouse, a los registros ni a
 * las automatizaciones, y el negocio elige por formulario qué no se guarda.
 */
uses(FlowFixtures::class);

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->api = "/api/w/{$this->ws->publicId()}";
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(fn () => WorkspaceOnboarding::query()->create(['workspace_id' => $this->ws->id, 'business_type' => 'services']));
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    FakeMessageDispatcher::install();
});

/** @param array<string, mixed> $props */
function answersSubmit(object $test, array $props = [], int $version = 17): void
{
    $envelope = $test->envelope($test->site, 'form.submitted', $props + [
        'form_plugin' => 'fluentforms', 'form_id' => '3', 'form_name' => 'Cotización', 'page_path' => '/cotiza/',
        'fields' => ['email' => 'ana@ejemplo.com', 'first_name' => 'Ana', 'service' => 'Remodelación', 'message' => 'Quiero remodelar la cocina'],
        'answers' => [
            ['key' => 'tipo', 'question' => '¿Qué tipo de inmueble es?', 'answer' => 'Casa campestre'],
            ['key' => 'metros', 'question' => '¿Cuántos metros son?', 'answer' => '137'],
            ['key' => 'servicio', 'question' => '¿Qué servicio buscas?', 'answer' => 'Remodelación'],
            ['key' => 'mensaje', 'question' => 'Cuéntanos', 'answer' => 'Quiero remodelar la cocina'],
        ],
    ], ['schema_version' => $version]);
    $test->postSigned($test->site, $test->secret, [$envelope])->assertStatus(202)->assertJsonPath('rejected', []);
    $test->runWorker();
}

function answersClickHouse(object $test): string
{
    return (string) json_encode($test->chRows($test->ws, 'SELECT toJSONString(properties) AS p FROM events WHERE workspace_id = {workspace_id:UInt32}'), JSON_UNESCAPED_UNICODE);
}

it('guarda cada respuesta con su pregunta, cifrada, y la muestra en el lead, en el perfil y en el chat', function () {
    answersSubmit($this);
    $lead = ($this->in)(fn () => Lead::query()->sole());

    $res = $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk();
    $shown = $res->json('form_answers') ?? $res->json('data.form_answers');
    expect($shown)->toHaveCount(1)
        ->and($shown[0]['source'])->toBe('site')->and($shown[0]['form'])->toBe('Cotización')
        ->and(array_column($shown[0]['answers'], 'answer', 'question'))->toBe([
            '¿Qué tipo de inmueble es?' => 'Casa campestre', '¿Cuántos metros son?' => '137', '¿Qué servicio buscas?' => 'Remodelación', 'Cuéntanos' => 'Quiero remodelar la cocina',
        ]);
    $this->getJson("{$this->api}/contacts/ct_{$lead->contact_id}")->assertOk()->assertJsonPath('form_answers.0.answers.0.answer', 'Casa campestre');

    // En la base, cifrado; en ClickHouse y en los registros, nada de lo que escribió.
    expect((string) DB::table('form_submissions')->value('data'))->not->toContain('campestre')
        ->and(answersClickHouse($this))->toContain('Cotización')->not->toContain('campestre')->not->toContain('metros')->not->toContain('cocina');

    // La IA que califica el lead lee todas las respuestas, no solo el mensaje.
    Queue::assertPushed(QualifyLeadWithAi::class, fn (QualifyLeadWithAi $job) => str_contains(serialize($job), '¿Cuántos metros son?: 137'));
});

it('el envío de un plugin de antes (v16) guarda lo que venía en sus campos', function () {
    $envelope = $this->envelope($this->site, 'form.submitted', [
        'form_plugin' => 'cf7', 'form_id' => '12', 'form_name' => 'Contacto', 'page_path' => '/contacto/',
        'fields' => ['email' => 'ana@ejemplo.com', 'first_name' => 'Ana', 'service' => 'Remodelación', 'budget' => '5 a 10 millones'],
    ], ['schema_version' => 16]);
    $this->postSigned($this->site, $this->secret, [$envelope])->assertJsonPath('rejected', []);
    $this->runWorker();
    expect(($this->in)(fn () => FormSubmission::query()->sole()->data))->toBe([
        ['key' => 'service', 'question' => 'Servicio', 'answer' => 'Remodelación'],
        ['key' => 'budget', 'question' => 'Presupuesto', 'answer' => '5 a 10 millones'],
    ]);
    // El hub anuncia la última versión que acepta: con eso el plugin nuevo sabe si puede mandar las respuestas.
    $this->signedJson('GET', '/v1/s/config', $this->site, $this->secret)->assertOk()->assertJsonPath('events.schema_version', SchemaRegistry::VERSION);
});

it('el negocio elige qué respuestas de un formulario no se guardan, y no quedan en ninguna parte', function () {
    answersSubmit($this);
    $form = $this->actingAs($this->owner)->getJson("{$this->api}/capture/site-forms")->assertOk()->json('data.0');
    expect($form['name'])->toBe('Cotización')->and(array_column($form['questions'], 'key'))->toBe(['tipo', 'metros', 'servicio', 'mensaje'])->and($form['skip'])->toBe([]);

    $this->putJson("{$this->api}/capture/site-forms/{$form['id']}", ['skip' => ['tipo', 'servicio', 'mensaje', 'no_existe']])->assertOk()
        ->assertJsonPath('data.skip', ['tipo', 'servicio', 'mensaje']);
    expect(DB::table('audit_logs')->where('action', 'site_forms.skip_updated')->count())->toBe(1);

    ($this->in)(fn () => Lead::query()->delete());
    ($this->in)(fn () => FormSubmission::query()->delete());
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    answersSubmit($this);
    expect(($this->in)(fn () => FormSubmission::query()->sole()->data))->toBe([['key' => 'metros', 'question' => '¿Cuántos metros son?', 'answer' => '137']])
        // Tampoco por el campo mapeado: el servicio del lead sale de esa misma respuesta.
        ->and(($this->in)(fn () => Lead::query()->sole()->service))->toBeNull();
    Queue::assertPushed(QualifyLeadWithAi::class, fn (QualifyLeadWithAi $job) => ! str_contains(serialize($job), 'cocina'));

    // Quien no administra los leads no lo cambia, y un formulario de otro negocio no existe.
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Agent))->putJson("{$this->api}/capture/site-forms/{$form['id']}", ['skip' => []])->assertForbidden();
    $stranger = $this->userWith2fa();
    $other = $this->workspaceFor($stranger, 'Otra');
    $this->actingAs($stranger)->putJson("/api/w/{$other->publicId()}/capture/site-forms/{$form['id']}", ['skip' => []])->assertNotFound();
});

it('nunca guarda contraseñas, tarjetas ni documentos aunque el sitio los mande', function () {
    answersSubmit($this, ['fields' => ['email' => 'ana@ejemplo.com', 'service' => 'Remodelación'], 'answers' => [
        ['key' => 'cedula', 'question' => 'Número de cédula', 'answer' => '1053123456'],
        ['key' => 'nit_empresa', 'question' => 'Empresa', 'answer' => '900123456'],
        ['key' => 'sede', 'question' => 'Sede', 'answer' => 'Norte'],
    ]]);
    expect(($this->in)(fn () => FormSubmission::query()->sole()->data))->toBe([['key' => 'sede', 'question' => 'Sede', 'answer' => 'Norte']])
        ->and(($this->in)(fn () => json_encode(SiteForm::query()->sole()->questions)))->not->toContain('cedula');
});

it('el mismo evento dos veces no duplica las respuestas, y se borran, exportan y sueltan con la persona y el lead', function () {
    answersSubmit($this);
    $lead = ($this->in)(fn () => Lead::query()->sole());
    $contact = ($this->in)(fn () => Contact::query()->findOrFail($lead->contact_id));
    expect((string) json_encode(($this->in)(fn () => app(ExportContactData::class)->handle($this->ws, $contact)), JSON_UNESCAPED_UNICODE))->toContain('Casa campestre');
    ($this->in)(fn () => app(DismissLead::class)->handle($lead, 'spam'));
    expect(DB::table('form_submissions')->value('lead_id'))->toBeNull();
    ($this->in)(fn () => app(DeleteContactData::class)->handle($this->ws, $contact));
    expect(DB::table('form_submissions')->count())->toBe(0);
});

it('el agente con IA las lee como datos de la persona', function () {
    answersSubmit($this);
    $contactId = ($this->in)(fn () => Lead::query()->sole()->contact_id);
    $account = ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'display_name' => 'WA', 'status' => 'active', 'external_id' => '1001', 'config' => ['phone_number_id' => '1001', 'access_token' => 'EAAG-prueba']]));
    $conversation = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contactId,
        'channel_account_id' => $account->id, 'status' => 'open', 'ai_mode' => 'auto', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()]));
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6,
        'profile' => ['about' => 'Hacemos remodelaciones.'], 'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false]]));
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    Http::fake(['graph.facebook.com/*' => Http::response(['success' => true])]);
    $inbound = ($this->in)(function () use ($contactId, $account, $conversation) {
        $m = new Message;
        $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $contactId, 'channel_account_id' => $account->id, 'conversation_id' => $conversation->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.f1', 'direction' => 'in', 'kind' => 'service',
            'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Hola, llené el formulario'], 'created_at' => now()])->save();

        return $m;
    });
    $ai = FakeAiGateway::install()->reply('¡Hola, Ana! Vi que es una casa campestre de 137 metros. ¿Qué te gustaría cambiar primero?');

    ($this->in)(fn () => app(ConversationAgent::class)->onInbound($conversation->fresh(), $inbound));

    $request = $ai->requests[0]['request'];
    $last = $request->messages[count($request->messages) - 1];
    expect($last['content'][0]['text'])->toContain('Lo que respondió en los formularios')->toContain('¿Qué tipo de inmueble es?: Casa campestre')
        ->and($request->system)->not->toContain('campestre')
        // Los 137 metros los dijo la persona en el formulario: repetirlos no es inventar.
        ->and($ai->requests)->toHaveCount(1);

    $this->actingAs($this->owner)->getJson("{$this->api}/inbox/conversations/{$conversation->publicId()}/panel")->assertOk()
        ->assertJsonPath('form_answers.0.answers.1.answer', '137');
});

it('un formulario del sitio con la fecha del evento arranca «Inscripción a evento», y las respuestas no quedan en la automatización', function () {
    $this->flowTemplates();
    foreach (['whatsapp' => 'meta_cloud', 'email' => 'ses'] as $channel => $provider) {
        ($this->in)(fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => $channel, 'provider' => $provider, 'display_name' => $channel, 'status' => 'active', 'is_default' => true]));
    }
    ($this->in)(fn () => app(CreateFlowFromLibrary::class)->handle('event_registration', true));
    $date = now('America/Bogota')->addDays(5)->format('Y-m-d').' 18:00';
    answersSubmit($this, ['fields' => ['email' => 'ana@ejemplo.com', 'event_date' => $date, 'event_name' => 'Webinar de color'], 'answers' => [
        ['key' => 'fecha', 'question' => 'Fecha del evento', 'answer' => $date], ['key' => 'colegio', 'question' => '¿Dónde estudiaste?', 'answer' => 'Normal Superior'],
    ]]);
    $run = ($this->in)(fn () => FlowRun::query()->sole());
    expect((string) DB::table('flow_runs')->where('id', $run->id)->value('context'))->toContain('Webinar de color')->not->toContain('Normal Superior');
});

it('las respuestas de un anuncio se ven en el lead con la pregunta', function () {
    $this->travelTo(now()->startOfSecond());
    $contact = ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Luisa']));
    $lead = ($this->in)(fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'google_lead_form', 'score' => 0, 'temperature' => 'cold', 'score_reasons' => []]));
    ($this->in)(fn () => LeadAdLead::query()->create(['workspace_id' => $this->ws->id, 'source_id' => str_repeat('0', 26), 'platform' => 'google', 'external_id' => 'g1', 'status' => 'processed',
        'contact_id' => $contact->id, 'lead_id' => $lead->id, 'received_at' => now(), 'data' => [
            'answers' => ['full_name' => 'Luisa', 'phone_number' => '3104445566', 'presupuesto' => 'Más de 10 millones', 'cual_es_tu_ciudad' => 'Pereira'],
            'labels' => ['presupuesto' => '¿Cuál es tu presupuesto?'], 'form_name' => 'Valoración']]));
    $res = $this->actingAs($this->owner)->getJson("{$this->api}/leads/{$lead->publicId()}")->assertOk();
    expect($res->json('form_answers') ?? $res->json('data.form_answers'))->toMatchArray([['source' => 'google', 'form' => 'Valoración', 'at' => now()->toIso8601String(), 'answers' => [
        ['question' => '¿Cuál es tu presupuesto?', 'answer' => 'Más de 10 millones'], ['question' => 'Cual es tu ciudad', 'answer' => 'Pereira'],
    ]]]);
});
