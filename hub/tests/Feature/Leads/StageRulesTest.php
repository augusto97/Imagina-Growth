<?php

require_once __DIR__.'/LeadsHelpers.php';

use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Measurement\Conversions\ErrorTranslator;
use App\Domain\Measurement\Conversions\Platforms\MetaMessagingTarget;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdChatArrival;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Queries\ChatConversionsStatus;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Services\Leads\Support\StageRules;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/*
 * El agente por etapa del embudo (0.46.0, modulos.md M18): lo que hace la IA en cada etapa, sus preguntas, cuándo pasa
 * a ella, los leads quietos y la etapa de «lead calificado» que avisa a Meta (`QualifiedLead`) por el camino del anuncio.
 */

beforeEach(function () {
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    FakeMessageDispatcher::install();
    Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->pipeline = leadsRun($this, fn () => Pipelines::default($this->ws->id));
    $this->stageUrl = fn (string $stage) => "{$this->base}/leads/pipelines/{$this->pipeline->publicId()}/stages/{$stage}";
});

function stageMeta($test, ?array $events = null): AdDestination
{
    return leadsRun($test, fn () => AdDestination::query()->create([
        'workspace_id' => $test->ws->id, 'platform' => Platform::Meta, 'name' => 'Meta', 'config' => ['dataset_id' => '123456789012345', 'access_token' => 'EAAB-secreto'],
        'mode' => DestinationMode::Full, 'status' => 'active', 'events_enabled' => $events,
    ]));
}

/** @return Collection<int, array<string, mixed>> los eventos `QualifiedLead` que salieron a Meta */
function stageQualifiedSent(): Collection
{
    return collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_contains($r->url(), 'graph.facebook.com'))
        ->flatMap(fn ($r) => (array) ($r['data'] ?? []))->filter(fn ($e) => ($e['event_name'] ?? null) === 'QualifiedLead')->values();
}

/** Http::fake suma los stubs y gana el primero: para cambiar la respuesta de Meta se empieza con una fábrica nueva. */
function stageRefake(array $stubs): void
{
    Http::swap(new Factory(app('events')));
    Http::fake($stubs);
}

/** Un chat que llegó por un anuncio de clic a WhatsApp a un número del proveedor dado, y su lead. */
function stageCtwaLead($test, string $provider = 'meta_cloud', array $account = []): array
{
    $contact = leadsContact($test, ['phone' => '+573001234567']);
    $channel = leadsRun($test, function () use ($test, $contact, $provider, $account) {
        $config = $provider === 'meta_cloud' ? ['waba_id' => '987654321', 'phone_number_id' => '1111', 'access_token' => 'EAAB-x'] : ['api_key' => 'iw-clave'];
        $channel = ChannelAccount::query()->create($account + ['workspace_id' => $test->ws->id, 'channel' => 'whatsapp', 'provider' => $provider, 'display_name' => 'WA',
            'status' => 'active', 'external_id' => '1111', 'config' => $config]);
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $channel->id,
            'channel' => 'whatsapp', 'provider' => $provider, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received',
            'payload' => ['type' => 'text', 'text' => 'Hola, vi el anuncio', 'ctwa_clid' => 'ARAkLk-clid']]);
        AdChatArrival::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'message_id' => $message->id, 'channel' => 'whatsapp',
            'platform' => 'meta', 'source_type' => 'ad', 'ad_id' => '120200000000', 'has_click_id' => true, 'arrived_at' => now()->subDay()]);

        return $channel;
    });
    $lead = leadsRun($test, fn () => Lead::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'whatsapp',
        'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'paid_meta'], 'last_activity_at' => now()]));

    return [$lead, $channel];
}

/** El error que muestra Medición en la tarjeta de los chats de anuncios de WhatsApp (0.75.0: ya no se mezcla con el del sitio). */
function stageChatError($test): ?string
{
    return leadsRun($test, fn () => app(ChatConversionsStatus::class)->handle($test->ws)['last_error']);
}

function stageMove($test, Lead $lead, string $to): Lead
{
    return leadsRun($test, fn () => app(ChangeLeadStage::class)->handle($test->ws, $lead->fresh() ?? $lead, $to, 'user', null));
}

// ── «Configurar etapa» ───────────────────────────────────────────────────────

it('el dueño guarda lo que hace la IA en una etapa: textos limpios, preguntas sin repetir y auditoría', function () {
    $res = $this->actingAs($this->owner)->putJson(($this->stageUrl)('contacted'), [
        'goal' => "  Averigua  qué servicio necesita\n y para cuándo ",
        'questions' => ['¿Qué servicio necesitas?', '  ', '¿qué servicio necesitas?', '¿Para cuándo lo necesitas?'],
        'advance_when' => 'Dijo el servicio y la fecha',
        'stale_days' => 3,
    ])->assertOk();

    expect($res->json('stage'))->toBe('contacted')
        ->and($res->json('rules'))->toMatchArray([
            'editable' => true, 'qualified' => false, 'goal' => 'Averigua qué servicio necesita y para cuándo',
            'questions' => ['¿Qué servicio necesitas?', '¿Para cuándo lo necesitas?'], 'advance_when' => 'Dijo el servicio y la fecha', 'stale_days' => 3,
        ])
        // Sin elegir, la calificada es la de clave «qualified».
        ->and($res->json('qualified_stage'))->toBe('qualified');

    $saved = leadsRun($this, fn () => LeadPipeline::query()->findOrFail($this->pipeline->id));
    expect(StageRules::for($saved, 'contacted')['questions'])->toHaveCount(2)
        ->and(StageRules::for($saved, 'new'))->toBe(StageRules::blank());
    $audit = DB::table('audit_logs')->where('workspace_id', $this->ws->id)->where('action', 'lead.stage_rules_saved')->sole();
    expect(json_decode((string) $audit->changes, true))->toMatchArray(['stage' => 'contacted', 'goal' => true, 'questions' => 2, 'stale_days' => 3, 'qualified' => false])
        ->and((string) $audit->changes)->not->toContain('Averigua');

    // Otra etapa no borra la anterior; marcarla como calificada mueve la marca.
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('proposal'), ['goal' => 'Manda la propuesta', 'qualified' => true])
        ->assertOk()->assertJsonPath('qualified_stage', 'proposal')->assertJsonPath('rules.qualified', true);
    $saved = leadsRun($this, fn () => LeadPipeline::query()->findOrFail($this->pipeline->id));
    expect(StageRules::for($saved, 'contacted')['goal'])->toBe('Averigua qué servicio necesita y para cuándo');
    // Quitar la marca de la calificada deja el embudo sin etapa calificada (no vuelve a la de fábrica).
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('proposal'), ['goal' => 'Manda la propuesta', 'qualified' => false])
        ->assertOk()->assertJsonPath('qualified_stage', null);
});

it('no deja reglas en ganado o perdido, ni más de 90 días, ni etapas que no existen, ni a quien no maneja el embudo', function () {
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('won'), ['goal' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('stage');
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('contacted'), ['stale_days' => 91])->assertUnprocessable()->assertJsonValidationErrors('stale_days');
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('inventada'), ['goal' => 'x'])->assertNotFound();
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/lpl_01ARZ3NDEKTSV4RRFFQ69G5FAV/stages/new", ['goal' => 'x'])->assertNotFound();
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->putJson(($this->stageUrl)('contacted'), ['goal' => 'x'])->assertForbidden();
});

it('el tablero trae las reglas, la etapa calificada y los leads quietos de cada columna', function () {
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('new'), ['stale_days' => 2])->assertOk();
    $quiet = leadsRow($this, ['stage' => 'new', 'created_at' => now()->subDays(3)]);
    leadsRow($this, ['stage' => 'new']);
    leadsRow($this, ['stage' => 'contacted', 'created_at' => now()->subDays(30)]);

    $board = $this->actingAs($this->owner)->getJson("{$this->base}/leads/board")->assertOk();
    $cols = collect($board->json('columns'))->keyBy('key');
    expect($board->json('qualified_stage'))->toBe('qualified')
        ->and($board->json('limits'))->toMatchArray(['stale_days' => 90, 'questions' => 20])
        ->and($cols['new']['rules'])->toMatchArray(['editable' => true, 'stale_days' => 2])
        ->and($cols['new']['stale'])->toBe(1)
        // Una etapa sin «a los cuántos días» no cuenta quietos; ganado y perdido no se editan.
        ->and($cols['contacted']['stale'])->toBe(0)
        ->and($cols['won']['rules']['editable'])->toBeFalse()
        ->and($cols['qualified']['rules']['qualified'])->toBeTrue();
    $leads = collect($cols['new']['leads'])->keyBy('id');
    expect($leads[$quiet->publicId()]['stale'])->toBeTrue()
        ->and($leads->where('stale', false))->toHaveCount(1);

    // Moverlo de etapa lo «despierta».
    $this->travel(1)->days();
    stageMove($this, $quiet, 'contacted');
    stageMove($this, leadsRun($this, fn () => Lead::query()->findOrFail($quiet->id)), 'new');
    $cols = collect($this->actingAs($this->owner)->getJson("{$this->base}/leads/board")->json('columns'))->keyBy('key');
    expect($cols['new']['stale'])->toBe(0);
});

it('al editar el embudo se quedan las reglas de las etapas que siguen abiertas y se van las demás', function () {
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('contacted'), ['goal' => 'Pregunta el servicio'])->assertOk();
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('proposal'), ['goal' => 'Manda la propuesta', 'qualified' => true])->assertOk();

    $stages = [
        ['key' => 'new', 'label' => 'Nuevo', 'kind' => 'open'],
        ['key' => 'contacted', 'label' => 'Le escribimos', 'kind' => 'open'],
        ['key' => 'qualified', 'label' => 'Calificado', 'kind' => 'open'],
        ['key' => 'won', 'label' => 'Ganado', 'kind' => 'won'],
        ['key' => 'lost', 'label' => 'Perdido', 'kind' => 'lost'],
    ];
    $this->actingAs($this->owner)->putJson("{$this->base}/leads/pipelines/{$this->pipeline->publicId()}", ['name' => 'Ventas', 'stages' => $stages])->assertOk();

    $saved = leadsRun($this, fn () => LeadPipeline::query()->findOrFail($this->pipeline->id));
    expect(StageRules::for($saved, 'contacted')['goal'])->toBe('Pregunta el servicio')
        ->and(StageRules::of($saved)['stages'])->not->toHaveKey('proposal')
        // La calificada que ya no existe vuelve a la de fábrica.
        ->and(StageRules::qualifiedStage($saved))->toBe('qualified');
});

// ── Lead calificado a Meta ───────────────────────────────────────────────────

it('un lead que llegó con fbclid avisa QualifiedLead a Meta una sola vez al entrar a la etapa calificada', function () {
    stageMeta($this);
    leadsForm($this, leadsContact($this, ['phone' => '+573001234567']), [], ['click_ids' => ['fbclid' => 'IwAR-fb']]);
    $lead = leadsOne($this);

    stageMove($this, $lead, 'contacted');
    expect(stageQualifiedSent())->toHaveCount(0);
    stageMove($this, $lead, 'qualified');

    expect(stageQualifiedSent())->toHaveCount(1);
    $event = stageQualifiedSent()->first();
    expect($event)->toMatchArray(['event_name' => 'QualifiedLead', 'action_source' => 'system_generated'])
        ->and($event['user_data']['fbc'])->toStartWith('fb.1.')->toEndWith('.IwAR-fb')
        ->and($event['user_data']['em'][0])->toBe(hash('sha256', 'ana@ruizabogados.co'))
        ->and($event)->not->toHaveKey('event_source_url');
    $lead = leadsRun($this, fn () => Lead::query()->findOrFail($lead->id));
    expect($lead->getAttribute('qualified_conversion_at'))->not->toBeNull();
    $activity = leadsActivities($this, $lead)->filter(fn ($a) => $a->kind === 'conversion')->sole();
    expect($activity->data)->toMatchArray(['kind' => 'qualified', 'status' => 'queued', 'route' => 'click', 'event' => 'QualifiedLead', 'platforms' => ['meta']]);

    // Volver y entrar otra vez, o pasar a una etapa después de la calificada, no lo manda de nuevo.
    stageMove($this, $lead, 'contacted');
    stageMove($this, $lead, 'proposal');
    expect(stageQualifiedSent())->toHaveCount(1);
});

it('pasar directo a una etapa después de la calificada también cuenta', function () {
    stageMeta($this);
    leadsForm($this, leadsContact($this), [], ['click_ids' => ['fbclid' => 'IwAR-fb']]);
    stageMove($this, leadsOne($this), 'proposal');

    expect(stageQualifiedSent())->toHaveCount(1);
});

it('un lead que llegó por un anuncio de clic a WhatsApp va al conjunto de datos de la cuenta de WhatsApp Business con el token del número (0.69.9)', function () {
    stageMeta($this);
    [$lead, $channel] = stageCtwaLead($this);
    stageRefake([
        // Crear el conjunto de datos de la cuenta de WhatsApp Business devuelve el que ya tiene.
        'graph.facebook.com/v27.0/987654321/dataset' => Http::response(['id' => '555000111222']),
        'graph.facebook.com/*' => Http::response(['events_received' => 1]),
    ]);

    stageMove($this, $lead, 'qualified');

    $event = stageQualifiedSent()->sole();
    expect($event)->toMatchArray(['event_name' => 'QualifiedLead', 'action_source' => 'business_messaging', 'messaging_channel' => 'whatsapp'])
        ->and($event['user_data'])->toMatchArray(['ctwa_clid' => 'ARAkLk-clid', 'whatsapp_business_account_id' => '987654321'])
        ->and($event['user_data']['ph'][0])->toBe(hash('sha256', '573001234567'));
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/987654321/dataset') && $r->hasHeader('Authorization', 'Bearer EAAB-x'));
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/555000111222/events') && $r->hasHeader('Authorization', 'Bearer EAAB-x'));
    // Ni el conjunto de datos ni el token del sitio web.
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '123456789012345') || $r->hasHeader('Authorization', 'Bearer EAAB-secreto'));
    expect(leadsRun($this, fn () => ChannelAccount::query()->findOrFail($channel->id)->credential(MetaMessagingTarget::DATASET_KEY)))->toBe('555000111222')
        ->and(leadsActivities($this, $lead)->firstWhere('kind', 'conversion')->data)->toMatchArray(['route' => 'whatsapp', 'status' => 'queued']);
});

it('con dos destinos de Meta el evento del chat sale una sola vez (Meta no quita los repetidos de mensajería)', function () {
    stageMeta($this);
    leadsRun($this, fn () => AdDestination::query()->create([
        'workspace_id' => $this->ws->id, 'platform' => Platform::Meta, 'name' => 'Meta 2', 'config' => ['dataset_id' => '999888777666555', 'access_token' => 'EAAB-otro'],
        'mode' => DestinationMode::Full, 'status' => 'active',
    ]));
    [$lead, $channel] = stageCtwaLead($this, account: ['config' => ['waba_id' => '987654321', 'phone_number_id' => '1111', 'access_token' => 'EAAB-x', MetaMessagingTarget::DATASET_KEY => '555000111222']]);
    stageRefake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

    stageMove($this, $lead, 'qualified');

    expect(stageQualifiedSent())->toHaveCount(1);
    // Con el conjunto de datos ya guardado no se le vuelve a pedir a Meta.
    Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/dataset'));
});

it('un chat de anuncio que llegó por un WhatsApp no oficial no va por la API de mensajería y lo anota', function () {
    stageMeta($this);
    [$lead] = stageCtwaLead($this, 'imagina_whats');

    stageMove($this, $lead, 'qualified');

    expect(stageQualifiedSent())->toHaveCount(0)
        ->and(leadsActivities($this, $lead)->firstWhere('kind', 'conversion')->data)->toMatchArray(['kind' => 'qualified', 'status' => 'skipped', 'reason' => 'whatsapp_unofficial']);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com'));
});

it('sin el permiso whatsapp_business_manage_events no llama a Meta y deja un error claro en la tarjeta de los chats de anuncios', function () {
    $destination = stageMeta($this);
    $connection = leadsRun($this, fn () => OAuthConnection::query()->create([
        'workspace_id' => $this->ws->id, 'provider' => 'meta_whatsapp', 'subject' => 'waba:987654321', 'status' => 'active', 'account_name' => 'Asesorías Ruiz',
        'credentials' => ['access_token' => 'EAA-conexion'], 'scopes' => ['whatsapp_business_management', 'whatsapp_business_messaging'],
        'assets' => ['whatsapp' => ['waba_id' => '987654321']],
    ]));
    [$lead] = stageCtwaLead($this, account: ['oauth_connection_id' => $connection->id]);

    stageMove($this, $lead, 'qualified');

    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com'));
    $error = (string) stageChatError($this);
    expect($error)->toBe(ErrorTranslator::messagingPermission())->toContain('whatsapp_business_manage_events')->toContain('Ajustes → Canales → WhatsApp')
        // El destino del sitio está bien: el error es del número de WhatsApp.
        ->and(leadsRun($this, fn () => AdDestination::query()->findOrFail($destination->id)->last_error))->toBeNull();
});

it('si Meta niega el permiso al enviar, el error dice cómo arreglarlo y no se reintenta', function () {
    stageMeta($this);
    [$lead] = stageCtwaLead($this, account: ['config' => ['waba_id' => '987654321', 'phone_number_id' => '1111', 'access_token' => 'EAAB-x', MetaMessagingTarget::DATASET_KEY => '555000111222']]);
    stageRefake(['graph.facebook.com/*' => Http::response(['error' => ['message' => '(#200) Requires whatsapp_business_manage_events permission', 'code' => 200]], 403)]);

    stageMove($this, $lead, 'qualified');

    expect(collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/events')))->toHaveCount(1)
        ->and((string) stageChatError($this))->toBe(ErrorTranslator::messagingPermission());
});

it('un corte esperando la respuesta de Meta no se reintenta: un repetido contaría dos veces', function () {
    stageMeta($this);
    [$lead] = stageCtwaLead($this, account: ['config' => ['waba_id' => '987654321', 'phone_number_id' => '1111', 'access_token' => 'EAAB-x', MetaMessagingTarget::DATASET_KEY => '555000111222']]);
    // Un stub que lanza no queda en Http::recorded(): se cuentan las llamadas aparte.
    $calls = new ArrayObject;
    stageRefake(['graph.facebook.com/*' => function () use ($calls) {
        $calls->append(1);
        throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received');
    }]);

    stageMove($this, $lead, 'qualified');

    expect($calls)->toHaveCount(1)
        ->and((string) stageChatError($this))->toContain('no sabemos si recibió');
    // Un corte antes de conectar sí se reintenta.
    expect(MetaMessagingTarget::connectionFailure(new ConnectionException('cURL error 7: Failed to connect to graph.facebook.com port 443'))->status)->toBe('retry')
        ->and(MetaMessagingTarget::connectionFailure(new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds'))->status)->toBe('failed');
});

it('si el conjunto de datos guardado ya no existe en Meta, lo olvida y el reintento pide el vigente', function () {
    $destination = stageMeta($this);
    [, $channel] = stageCtwaLead($this, account: ['config' => ['waba_id' => '987654321', 'phone_number_id' => '1111', 'access_token' => 'EAAB-x', MetaMessagingTarget::DATASET_KEY => '111']]);
    stageRefake([
        'graph.facebook.com/v27.0/111/events' => Http::response(['error' => ['message' => 'Unsupported post request.', 'code' => 100, 'error_subcode' => 33]], 400),
        'graph.facebook.com/v27.0/987654321/dataset' => Http::response(['id' => '555000111222']),
        'graph.facebook.com/v27.0/555000111222/events' => Http::response(['events_received' => 1]),
    ]);
    $target = app(MetaMessagingTarget::class);
    $payload = ['channel_account_id' => $channel->id, 'event' => ['event_name' => 'QualifiedLead', 'event_time' => time(), 'action_source' => 'business_messaging', 'messaging_channel' => 'whatsapp', 'user_data' => ['ctwa_clid' => 'ARAkLk-clid', 'whatsapp_business_account_id' => '987654321']]];

    $first = leadsRun($this, fn () => $target->send($destination, $payload));
    $second = leadsRun($this, fn () => $target->send($destination, $payload));

    expect($first->status)->toBe('retry')->and($second->isDelivered())->toBeTrue()
        ->and(leadsRun($this, fn () => ChannelAccount::query()->findOrFail($channel->id)->credential(MetaMessagingTarget::DATASET_KEY)))->toBe('555000111222');
});

it('un lead de un formulario de Meta va como lead de CRM con su lead_id', function () {
    stageMeta($this);
    $contact = leadsContact($this);
    $lead = leadsRun($this, fn () => Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'stage' => 'new', 'origin' => 'meta_lead_ads',
        'score' => 30, 'temperature' => 'warm', 'score_reasons' => [], 'source' => ['channel' => 'paid_meta'], 'last_activity_at' => now()]));
    leadsRun($this, fn () => LeadAdLead::query()->create(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'source_id' => strtoupper((string) Str::ulid()),
        'platform' => 'meta', 'external_id' => '1234567890123', 'status' => 'processed', 'contact_id' => $contact->id, 'lead_id' => $lead->id, 'received_at' => now()]));

    stageMove($this, $lead, 'qualified');

    $event = stageQualifiedSent()->sole();
    expect($event['action_source'])->toBe('system_generated')
        ->and($event['user_data']['lead_id'])->toBe(1234567890123)
        ->and($event['custom_data'])->toMatchArray(['event_source' => 'crm', 'lead_event_source' => 'Imagina Growth']);
});

it('sin anuncio no manda nada y lo anota; sin consentimiento de anuncios tampoco', function () {
    stageMeta($this);
    leadsForm($this, leadsContact($this), [], ['click_ids' => []]);
    stageMove($this, leadsOne($this), 'qualified');
    expect(stageQualifiedSent())->toHaveCount(0)
        ->and(leadsActivities($this, leadsOne($this))->firstWhere('kind', 'conversion')->data)->toMatchArray(['kind' => 'qualified', 'status' => 'skipped', 'reason' => 'no_ad']);

    // Con el modo estricto y sin el permiso de anuncios, se salta por consentimiento.
    $this->ws->forceFill(['settings' => array_merge((array) $this->ws->settings, ['consent_mode' => 'strict'])])->save();
    $other = leadsContact($this, ['email' => 'beto@empresa.co']);
    leadsForm($this, $other, ['email' => 'beto@empresa.co'], ['click_ids' => ['fbclid' => 'IwAR-2']]);
    $lead = leadsRun($this, fn () => Lead::query()->where('contact_id', $other->id)->sole());
    stageMove($this, $lead, 'qualified');
    expect(stageQualifiedSent())->toHaveCount(0)
        ->and(leadsActivities($this, $lead)->firstWhere('kind', 'conversion')->data)->toMatchArray(['status' => 'skipped', 'reason' => 'consent']);
});

it('sin un destino de Meta que mande el evento, o sin etapa calificada, no hace nada ni lo marca', function () {
    // Destino de Meta con el evento apagado.
    stageMeta($this, ['lead.qualified' => false]);
    leadsForm($this, leadsContact($this), [], ['click_ids' => ['fbclid' => 'IwAR-fb']]);
    $lead = leadsOne($this);
    stageMove($this, $lead, 'qualified');
    $lead = leadsRun($this, fn () => Lead::query()->findOrFail($lead->id));
    expect(stageQualifiedSent())->toHaveCount(0)
        ->and($lead->getAttribute('qualified_conversion_at'))->toBeNull()
        ->and(leadsActivities($this, $lead)->where('kind', 'conversion'))->toHaveCount(0);

    // Con el embudo sin etapa calificada, tampoco.
    leadsRun($this, fn () => AdDestination::query()->update(['events_enabled' => null]));
    $this->actingAs($this->owner)->putJson(($this->stageUrl)('qualified'), ['qualified' => false])->assertOk()->assertJsonPath('qualified_stage', null);
    stageMove($this, $lead, 'contacted');
    stageMove($this, $lead, 'proposal');
    expect(stageQualifiedSent())->toHaveCount(0);
});

// ── Escribirles uno por uno y automatización desde una columna ─────────────────

it('«Escribirles uno por uno» desde una columna lista a las personas con un lead abierto en esa etapa', function () {
    $here = leadsRow($this, ['stage' => 'contacted']);
    leadsRow($this, ['stage' => 'new']);
    leadsRow($this, ['stage' => 'won', 'won_at' => now()]);
    $source = 'stage:'.$this->pipeline->publicId().':contacted';

    $res = $this->actingAs($this->owner)->getJson("{$this->base}/one-by-one?source=".urlencode($source))->assertOk();
    $here = leadsRun($this, fn () => $here->contact()->firstOrFail());
    expect($res->json('total'))->toBe(1)
        ->and($res->json('items.0.contact.id'))->toBe($here->publicId())
        ->and($res->json('source.label'))->toContain('Contactado');

    // Ganado no es una lista; una etapa que no existe, tampoco.
    $this->actingAs($this->owner)->getJson("{$this->base}/one-by-one?source=".urlencode('stage:'.$this->pipeline->publicId().':won'))->assertNotFound();
    $this->actingAs($this->owner)->getJson("{$this->base}/one-by-one?source=".urlencode('stage:'.$this->pipeline->publicId().':nada'))->assertNotFound();
});

it('«Crear automatización al entrar» nace con el disparador de esa etapa de ese embudo', function () {
    $res = $this->actingAs($this->owner)->postJson("{$this->base}/flows", ['name' => 'Al calificar', 'lead_stage' => ['pipeline' => $this->pipeline->publicId(), 'stage' => 'qualified']])
        ->assertCreated();
    expect($res->json('trigger'))->toBe(['type' => 'event', 'event' => 'lead.stage_changed', 'filters' => [
        ['prop' => 'to', 'operator' => 'eq', 'value' => 'qualified'],
        ['prop' => 'pipeline_id', 'operator' => 'eq', 'value' => $this->pipeline->publicId()],
    ]]);

    $this->actingAs($this->owner)->postJson("{$this->base}/flows", ['name' => 'X', 'lead_stage' => ['pipeline' => $this->pipeline->publicId(), 'stage' => 'nada']])
        ->assertUnprocessable()->assertJsonValidationErrors('lead_stage');
});
