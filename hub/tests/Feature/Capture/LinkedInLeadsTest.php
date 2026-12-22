<?php

use App\Domain\Capture\LeadAds\AdLeadData;
use App\Domain\Capture\LeadAds\LinkedInLeads;
use App\Domain\Capture\LeadAds\SyncLinkedInLeads;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Capture\Models\LeadAdSource;
use App\Domain\Connections\Mail\ConnectionAlertMail;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Services\Leads\Jobs\QualifyLeadWithAi;
use App\Domain\Services\Leads\Jobs\RescoreLeadHistory;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Connections\Support\ConnectionFixtures;

require_once __DIR__.'/CaptureFixtures.php';

/*
 * Leads de los formularios de anuncios de LinkedIn (0.66.0, modulos.md M18): la cuenta publicitaria elegida en la
 * conexión, la revisión cada 10 minutos con cursor (Lead Sync API), el webhook firmado con el Client Secret, el mismo
 * camino de los de Meta y Google (contacto por correo o teléfono, consentimiento solo con la casilla asignada, origen
 * `linkedin_lead_form` con la campaña y el anuncio) e idempotentes por el ID de la respuesta. Todo con Http::fake.
 */
uses(ConnectionFixtures::class);

const LI_LEAD_SCOPES = ['r_ads', 'r_organization_admin', 'r_marketing_leadgen_automation', 'rw_conversions'];

beforeEach(function () {
    $this->setUpConnections();
    $this->useIngestInfrastructure();
    config([
        'igr-connections.linkedin.client_id' => '86abc123xyz',
        'igr-connections.linkedin.client_secret' => 'li-secret-de-prueba',
        'igr-connections.linkedin.api_url' => 'https://api.linkedin.test/rest',
    ]);
    Queue::fake([QualifyLeadWithAi::class, RescoreLeadHistory::class]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'America/Bogota'));
    $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
    FakeMessageDispatcher::install();
});

function liLeadsConnection(object $test, array $scopes = LI_LEAD_SCOPES): OAuthConnection
{
    return captureIn($test->ws, fn () => OAuthConnection::query()->create([
        'workspace_id' => $test->ws->id, 'provider' => 'linkedin', 'subject' => '', 'status' => 'active', 'account_name' => 'Clínica Sonrisa Ads',
        'scopes' => $scopes, 'credentials' => ['access_token' => 'AQV-acceso-linkedin', 'refresh_token' => 'AQX-refresh'], 'expires_at' => now()->addDays(50),
        'assets' => ['linkedin' => [
            'ad_accounts' => [['id' => '507404993', 'urn' => 'urn:li:sponsoredAccount:507404993', 'name' => 'Clínica Sonrisa Ads', 'currency' => 'COP', 'status' => 'ACTIVE', 'test' => false]],
            'pages' => [['id' => '2414183', 'urn' => 'urn:li:organization:2414183', 'name' => 'Clínica Sonrisa']],
            'ad_account' => 'urn:li:sponsoredAccount:507404993', 'page' => 'urn:li:organization:2414183',
        ]],
    ]));
}

/** El formulario de LinkedIn: nombre, apellido, correo, teléfono, empresa, una pregunta propia, un dato sensible y dos casillas. */
function liLeadsForm(): array
{
    return [
        'id' => 3162, 'name' => 'Valoración gratis', 'state' => 'PUBLISHED',
        'content' => [
            'questions' => [
                ['questionId' => 1, 'name' => 'firstName', 'predefinedField' => 'FIRST_NAME', 'question' => ['localized' => ['es_ES' => 'Nombre']]],
                ['questionId' => 2, 'name' => 'lastName', 'predefinedField' => 'LAST_NAME', 'question' => ['localized' => ['es_ES' => 'Apellidos']]],
                ['questionId' => 3, 'name' => 'email', 'predefinedField' => 'EMAIL', 'question' => ['localized' => ['es_ES' => 'Correo']]],
                ['questionId' => 4, 'name' => 'phone', 'predefinedField' => 'PHONE_NUMBER', 'question' => ['localized' => ['es_ES' => 'Teléfono']]],
                ['questionId' => 5, 'name' => 'company', 'predefinedField' => 'COMPANY_NAME', 'question' => ['localized' => ['es_ES' => 'Empresa']]],
                ['questionId' => 6, 'name' => 'Servicio', 'question' => ['localized' => ['es_ES' => '¿Qué servicio te interesa?']],
                    'questionDetails' => ['multipleChoiceQuestionDetails' => ['options' => [['id' => 1, 'text' => ['localized' => ['es_ES' => 'Ortodoncia']]], ['id' => 2, 'text' => ['localized' => ['es_ES' => 'Implantes']]]]]]],
                ['questionId' => 7, 'name' => 'Cédula', 'question' => ['localized' => ['es_ES' => 'Número de cédula']]],
            ],
            'legalInfo' => ['consents' => [
                ['id' => 11, 'consent' => ['localized' => ['es_ES' => 'Quiero recibir promociones de Clínica Sonrisa por WhatsApp']], 'checkRequired' => false],
                ['id' => 12, 'consent' => ['localized' => ['es_ES' => 'Acepto la política de datos']], 'checkRequired' => true],
            ]],
        ],
    ];
}

/** Una respuesta de Lead Sync. */
function liLeadsResponse(string $id, int $submittedAt, array $consents = [['consentId' => 11, 'accepted' => true], ['consentId' => 12, 'accepted' => true]]): array
{
    return [
        'id' => $id, 'submittedAt' => $submittedAt, 'testLead' => false, 'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:507404993'],
        'versionedLeadGenFormUrn' => 'urn:li:versionedLeadGenForm:(urn:li:leadGenForm:3162,1)',
        'leadMetadata' => ['sponsoredLeadMetadata' => ['campaign' => 'urn:li:sponsoredCampaign:301234567']],
        'leadMetadataInfo' => ['sponsoredLeadMetadataInfo' => ['campaign' => ['name' => 'Valoración gratis diciembre']]],
        'associatedEntity' => ['associatedCreative' => 'urn:li:sponsoredCreative:701234567'],
        'formResponse' => [
            'answers' => [
                ['questionId' => 1, 'answerDetails' => ['textQuestionAnswer' => ['answer' => 'Luisa Fernanda']]],
                ['questionId' => 2, 'answerDetails' => ['textQuestionAnswer' => ['answer' => 'Gómez']]],
                ['questionId' => 3, 'answerDetails' => ['textQuestionAnswer' => ['answer' => 'Luisa@Example.com']]],
                ['questionId' => 4, 'answerDetails' => ['textQuestionAnswer' => ['answer' => '+573104445566']]],
                ['questionId' => 5, 'answerDetails' => ['textQuestionAnswer' => ['answer' => 'Dental Andes SAS']]],
                ['questionId' => 6, 'answerDetails' => ['multipleChoiceAnswer' => ['options' => [1]]]],
                ['questionId' => 7, 'answerDetails' => ['textQuestionAnswer' => ['answer' => '1053000000']]],
            ],
            'consentResponses' => $consents,
        ],
    ];
}

/** LinkedIn con un lead: la lista de la revisión, el formulario y la suscripción del webhook. */
function liLeadsFake(array $elements, array $extra = []): void
{
    Http::fake($extra + [
        'api.linkedin.test/rest/leadNotifications' => Http::response(null, 201, ['x-restli-id' => '9001']),
        'api.linkedin.test/rest/leadNotifications/*' => Http::response(null, 204),
        'api.linkedin.test/rest/leadForms*' => fn (Request $r) => str_contains($r->url(), 'q=owner')
            ? Http::response(['elements' => [liLeadsForm()]])
            : Http::response(liLeadsForm()),
        'api.linkedin.test/rest/leadFormResponses*' => Http::response(['elements' => $elements, 'paging' => ['start' => 0, 'count' => 100, 'total' => count($elements)]]),
    ]);
}

function liLeadsEnable(object $test): LeadAdSource
{
    $test->actingAs($test->owner)->postJson("{$test->api}/capture/lead-ads/linkedin", ['ad_account' => 'urn:li:sponsoredAccount:507404993'])->assertCreated();

    return LeadAdSource::withoutWorkspaceScope()->where('platform', 'linkedin')->sole();
}

function liLeadsSync(object $test, LeadAdSource $source): void
{
    SyncLinkedInLeads::dispatchSync($test->ws->id, $source->id);
}

it('el estado dice en palabras lo que falta: la app, la conexión, el producto Lead Sync o elegir la cuenta', function () {
    config(['igr-connections.linkedin.client_id' => '']);
    $state = fn () => $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk()->json('linkedin');
    expect($state())->toMatchArray(['status' => 'not_configured'])->and($state()['message'])->toContain('Pídele a quien te dio acceso');

    config(['igr-connections.linkedin.client_id' => '86abc123xyz']);
    expect($state()['status'])->toBe('not_connected')->and($state()['message'])->toContain('Conecta LinkedIn en Conexiones');

    $connection = liLeadsConnection($this, ['r_ads', 'rw_conversions']);
    expect($state()['status'])->toBe('missing_permissions')->and($state()['message'])->toContain('Lead Sync API');
    $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/linkedin")->assertUnprocessable()->assertJsonValidationErrors('connection');

    $connection->forceFill(['scopes' => LI_LEAD_SCOPES])->save();
    expect($state())->toMatchArray(['status' => 'ready', 'ad_account' => 'urn:li:sponsoredAccount:507404993'])
        ->and($state()['ad_accounts'])->toBe([['urn' => 'urn:li:sponsoredAccount:507404993', 'name' => 'Clínica Sonrisa Ads']]);

    $connection->forceFill(['status' => 'expired'])->save();
    expect($state()['status'])->toBe('reconnect');
});

it('prende la cuenta: suscribe el webhook, trae los últimos 7 días y crea el contacto y el lead con la campaña, la empresa y el consentimiento asignado', function () {
    liLeadsConnection($this);
    $at = CarbonImmutable::parse('2026-12-09 15:30', 'America/Bogota')->getTimestampMs();
    liLeadsFake([liLeadsResponse('d5a1a556-dd8a-4c6d-bf89-d0cba0d4f5fd', $at)]);
    $events = captureEvents();

    // La casilla de WhatsApp se asigna antes de que llegue el primero (desde la lista de formularios de la cuenta).
    $res = $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/linkedin", ['ad_account' => 'urn:li:sponsoredAccount:507404993'])->assertCreated();
    $sourceId = (string) $res->json('id');
    expect($res->json())->toMatchArray(['platform' => 'linkedin', 'ad_account' => 'urn:li:sponsoredAccount:507404993', 'name' => 'Clínica Sonrisa Ads', 'webhook' => 'active']);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), 'rest/leadNotifications')
        && $r['webhook'] === 'https://growth.test/webhooks/linkedin/leads' && $r['owner'] === ['sponsoredAccount' => 'urn:li:sponsoredAccount:507404993'] && $r['leadType'] === 'SPONSORED');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'rest/leadFormResponses?q=owner&owner=(sponsoredAccount:urn%3Ali%3AsponsoredAccount%3A507404993)')
        && str_contains($r->url(), 'leadType=(leadType:SPONSORED)') && str_contains($r->url(), 'submittedAtTimeRange=(start:')
        && $r->hasHeader('LinkedIn-Version') && $r->hasHeader('Authorization', 'Bearer AQV-acceso-linkedin'));
    expect(DB::table('audit_logs')->where('action', 'lead_ads.linkedin_enabled')->count())->toBe(1);

    $contact = captureIn($this->ws, fn () => Contact::query()->where('phone_bidx', BlindIndex::phone($this->ws->id, '+573104445566'))->sole());
    expect($contact->first_name)->toBe('Luisa Fernanda')->and($contact->last_name)->toBe('Gómez')->and($contact->email)->toBe('luisa@example.com')
        ->and($contact->first_source)->toMatchArray(['channel' => 'paid_linkedin', 'utm_source' => 'linkedin', 'via' => 'linkedin_lead_form']);
    // Sin casilla asignada todavía: entra sin consentimiento de marketing.
    expect(DB::table('contact_consents')->where('contact_id', $contact->id)->count())->toBe(0);

    $lead = captureIn($this->ws, fn () => Lead::query()->sole());
    $row = captureIn($this->ws, fn () => LeadAdLead::query()->sole());
    expect($lead->origin)->toBe('linkedin_lead_form')->and($lead->origin_ref)->toBe($row->publicId())
        ->and($lead->source)->toMatchArray(['channel' => 'paid_linkedin', 'utm_source' => 'linkedin', 'utm_medium' => 'paid_social', 'utm_campaign' => 'Valoración gratis diciembre',
            'campaign_id' => '301234567', 'ad_id' => '701234567', 'form_id' => 'linkedin:3162', 'form_name' => 'Valoración gratis',
            'li_lead' => 'urn:li:leadGenFormResponse:d5a1a556-dd8a-4c6d-bf89-d0cba0d4f5fd'])
        ->and($row->status)->toBe('processed')->and($row->external_id)->toBe('d5a1a556-dd8a-4c6d-bf89-d0cba0d4f5fd')
        ->and($row->received_at?->getTimestampMs())->toBe($at)
        ->and($row->data['answers'])->toMatchArray(['first_name' => 'Luisa Fernanda', 'company_name' => 'Dental Andes SAS', 'servicio' => 'Ortodoncia'])
        ->and($row->data['answers'])->not->toHaveKey('c_dula')
        ->and($row->data)->not->toHaveKey('response')
        ->and((string) DB::table('lead_ad_leads')->value('data'))->not->toContain('Luisa');
    $created = collect($events)->firstWhere('event', 'lead.created');
    expect($created->envelope['properties'])->toMatchArray(['origin' => 'linkedin_lead_form', 'channel' => 'paid_linkedin', 'form_id' => 'linkedin:3162']);

    // El formulario: preguntas con sus claves estándar y las casillas para asignar.
    $forms = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads/sources/{$sourceId}/forms")->assertOk();
    expect(collect($forms->json('data.0.questions'))->pluck('key')->all())->toBe(['first_name', 'last_name', 'email', 'phone_number', 'company_name', 'servicio', 'c_dula'])
        ->and($forms->json('data.0.checkboxes.0'))->toMatchArray(['key' => 'consent_11', 'text' => 'Quiero recibir promociones de Clínica Sonrisa por WhatsApp', 'checked_by_default' => false]);
    $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$sourceId}/forms/3162", ['consent' => [['key' => 'consent_99', 'channel' => 'whatsapp']]])->assertUnprocessable();
    $this->actingAs($this->owner)->putJson("{$this->api}/capture/lead-ads/sources/{$sourceId}/forms/3162", [
        'consent' => [['key' => 'consent_11', 'channel' => 'whatsapp']], 'service_key' => 'servicio',
    ])->assertOk();

    // El siguiente, con la casilla marcada, da el permiso de WhatsApp con su prueba.
    $source = LeadAdSource::withoutWorkspaceScope()->sole();
    $this->travel(15)->minutes();
    $this->refake([]);
    liLeadsFake([liLeadsResponse('e6b2b667-ee9b-4d7e-c09a-e1dcb1e5a6ae', now()->subMinutes(5)->getTimestampMs())]);
    liLeadsSync($this, $source);
    $second = captureIn($this->ws, fn () => LeadAdLead::query()->where('external_id', 'e6b2b667-ee9b-4d7e-c09a-e1dcb1e5a6ae')->sole());
    expect($second->consents)->toBe(['whatsapp']);
    $consent = DB::table('contact_consents')->where('contact_id', $contact->id)->where('status', 'granted')->get();
    expect($consent->pluck('channel')->all())->toBe(['whatsapp'])->and($consent->first()->source)->toBe('linkedin_lead_form');
    $evidence = json_decode((string) DB::table('consent_events')->where('contact_id', $contact->id)->value('evidence'), true);
    expect($evidence)->toMatchArray(['platform' => 'linkedin', 'form_id' => '3162', 'question' => 'consent_11', 'answer' => 'checked',
        'text' => 'Quiero recibir promociones de Clínica Sonrisa por WhatsApp', 'campaign_id' => '301234567']);
    // El mismo correo y teléfono: el mismo contacto (se une, no se duplica).
    expect(captureIn($this->ws, fn () => Contact::query()->count()))->toBe(1);
});

it('la revisión avanza el cursor, es idempotente por el ID de la respuesta y dice en palabras cuándo fue y si falló', function () {
    liLeadsConnection($this);
    $at = now()->subHour()->getTimestampMs();
    liLeadsFake([liLeadsResponse('lead-0001', $at)]);
    $source = liLeadsEnable($this);
    $settings = $source->fresh()->settings;
    expect($settings['cursor_ms'])->toBe(now()->getTimestampMs())->and($settings['last_sync_new'])->toBe(1)
        ->and($settings['last_sync_at'])->toBe(now()->toIso8601String());

    // La misma respuesta otra vez (por el margen de 10 minutos): nada nuevo.
    $this->travel(10)->minutes();
    liLeadsSync($this, $source);
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(1)->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1)
        ->and($source->fresh()->settings['last_sync_new'])->toBe(0);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'submittedAtTimeRange=(start:'.($settings['cursor_ms'] - 600_000).',end:'));

    // Una falla pasajera (500) se reintenta y queda el motivo; un 403 (sin rol en la cuenta) deja la cuenta en error.
    $this->refake(['api.linkedin.test/rest/leadFormResponses*' => Http::response(['message' => 'Internal error'], 500)]);
    expect(fn () => app(LinkedInLeads::class)->sync($source->fresh()))->toThrow(ConnectionError::class);
    expect($source->fresh()->status)->toBe('active')->and($source->fresh()->settings['sync_error'])->toContain('LinkedIn respondió: Internal error');

    $this->refake(['api.linkedin.test/rest/leadFormResponses*' => Http::response(['status' => 403, 'serviceErrorCode' => 100, 'message' => 'Not enough permissions to access: leadFormResponses'], 403)]);
    Mail::fake();
    liLeadsSync($this, $source);
    // El equipo se entera una sola vez (0.80.0), aunque la revisión siga fallando.
    liLeadsSync($this, $source->fresh());
    Mail::assertSent(ConnectionAlertMail::class, 1);
    Mail::assertSent(ConnectionAlertMail::class, fn (ConnectionAlertMail $m) => $m->state === 'lead_ads' && $m->hasTo($this->owner->email) && str_contains($m->render(), 'LinkedIn'));
    $source = $source->fresh();
    expect($source->status)->toBe('error')->and($source->last_error)->toContain('rol en la cuenta publicitaria');
    $state = $this->actingAs($this->owner)->getJson("{$this->api}/capture/lead-ads")->assertOk()->json('linkedin');
    expect($state['status'])->toBe('error')->and($state['accounts'][0])->toMatchArray(['last_sync_at' => now()->toIso8601String(), 'leads_30d' => 1, 'webhook' => 'active'])
        ->and($state['accounts'][0]['sync_error'])->toContain('rol en la cuenta publicitaria');

    // «Revisar ahora» limpia el error y vuelve a revisar (una vez por minuto).
    $this->refake([]);
    liLeadsFake([]);
    $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/linkedin/{$source->publicId()}/sync")->assertStatus(202);
    $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/linkedin/{$source->publicId()}/sync")->assertStatus(429);
    expect($source->fresh()->status)->toBe('active')->and($source->fresh()->settings)->not->toHaveKey('sync_error');
});

it('el webhook valida el reto y la firma con el Client Secret, lee la respuesta por la API y no duplica lo que trae la revisión', function () {
    liLeadsConnection($this);
    liLeadsFake([]);
    $source = liLeadsEnable($this);

    $challenge = $this->getJson('/webhooks/linkedin/leads?challengeCode=890e4665-4dfe-4ab1-b689-ed553bceeed2')->assertOk();
    expect($challenge->json())->toBe(['challengeCode' => '890e4665-4dfe-4ab1-b689-ed553bceeed2',
        'challengeResponse' => hash_hmac('sha256', '890e4665-4dfe-4ab1-b689-ed553bceeed2', 'li-secret-de-prueba')]);

    $notice = (string) json_encode(['type' => 'LEAD_ACTION', 'leadGenFormResponse' => 'urn:li:leadGenFormResponse:lead-0002', 'leadGenForm' => 'urn:li:leadGenForm:3162',
        'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:507404993'], 'leadAction' => 'CREATED', 'occuredAt' => now()->getTimestampMs()]);
    $post = fn (string $body, string $secret = 'li-secret-de-prueba') => $this->call('POST', '/webhooks/linkedin/leads', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => hash_hmac('sha256', 'hmacsha256='.$body, $secret),
    ], $body);

    $post($notice, 'otra-clave')->assertForbidden();
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(0);

    $this->refake([]);
    liLeadsFake([], ['api.linkedin.test/rest/leadFormResponses/lead-0002' => Http::response(liLeadsResponse('lead-0002', now()->getTimestampMs()))]);
    $post($notice)->assertOk()->assertJsonPath('queued', 1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'rest/leadFormResponses/lead-0002') && $r->hasHeader('Authorization', 'Bearer AQV-acceso-linkedin'));
    expect(captureIn($this->ws, fn () => Lead::query()->sole()->origin))->toBe('linkedin_lead_form');

    // El mismo aviso otra vez, o la revisión que trae la misma respuesta: nada nuevo.
    $post($notice)->assertOk()->assertJsonPath('queued', 0);
    $this->refake([]);
    liLeadsFake([liLeadsResponse('lead-0002', now()->getTimestampMs())]);
    liLeadsSync($this, $source);
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(1)->and(captureIn($this->ws, fn () => Lead::query()->count()))->toBe(1);

    // Un aviso de otra cuenta o que no es CREATED no hace nada.
    $other = (string) json_encode(['leadGenFormResponse' => 'urn:li:leadGenFormResponse:lead-0003', 'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:1'], 'leadAction' => 'CREATED']);
    $post($other)->assertOk()->assertJsonPath('queued', 0);
    $deleted = (string) json_encode(['leadGenFormResponse' => 'urn:li:leadGenFormResponse:lead-0002', 'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:507404993'], 'leadAction' => 'DELETED']);
    $post($deleted)->assertOk()->assertJsonPath('queued', 0);
});

it('un error al leer la respuesta deja el lead fallido con el motivo en palabras y se puede reintentar', function () {
    liLeadsConnection($this);
    liLeadsFake([]);
    $source = liLeadsEnable($this);
    $this->refake([]);
    liLeadsFake([], ['api.linkedin.test/rest/leadForms/*' => Http::response(['message' => 'Not enough permissions'], 403)]);
    liLeadsSync($this, $source);
    $this->refake([]);
    liLeadsFake([liLeadsResponse('lead-0010', now()->getTimestampMs())], ['api.linkedin.test/rest/leadForms/*' => Http::response(['message' => 'Not enough permissions'], 403)]);
    liLeadsSync($this, $source);
    $row = captureIn($this->ws, fn () => LeadAdLead::query()->sole());
    expect($row->status)->toBe('failed')->and($row->error)->toContain('LinkedIn no dio permiso');

    $this->refake([]);
    liLeadsFake([]);
    $this->actingAs($this->owner)->postJson("{$this->api}/capture/lead-ads/leads/{$row->publicId()}/retry")->assertOk();
    expect($row->fresh()->status)->toBe('processed');
});

it('desconectar LinkedIn suelta el webhook y deja la cuenta esperando; al reconectar vuelve sola', function () {
    $connection = liLeadsConnection($this);
    liLeadsFake([]);
    $source = liLeadsEnable($this);
    expect($source->settings['webhook'])->toMatchArray(['id' => '9001', 'status' => 'active']);

    $this->actingAs($this->owner)->deleteJson("{$this->api}/connections/{$connection->publicId()}")->assertOk();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), 'rest/leadNotifications/9001'));
    $source = $source->fresh();
    expect($source->status)->toBe('error')->and($source->last_error)->toContain('Se desconectó LinkedIn')->and($source->settings)->not->toHaveKey('webhook');
    // Sin conexión, la revisión no llama a LinkedIn.
    $calls = count(Http::recorded());
    liLeadsSync($this, $source);
    expect(count(Http::recorded()))->toBe($calls);

    // La misma fila de la conexión vuelve a estar activa (como al pasar por el callback).
    $connection = captureIn($this->ws, fn () => $connection->fresh());
    $connection->forceFill(['status' => 'active', 'credentials' => ['access_token' => 'AQV-nuevo', 'refresh_token' => 'AQX-nuevo'], 'expires_at' => now()->addDays(60), 'revoked_at' => null])->save();
    captureIn($this->ws, fn () => app(LinkedInLeads::class)->reattach($connection->fresh()));
    $source = $source->fresh();
    expect($source->status)->toBe('active')->and($source->last_error)->toBeNull()->and($source->settings['webhook']['status'])->toBe('active');

    // Apagar la cuenta: borra la suscripción y deja de revisarla.
    $this->actingAs($this->owner)->deleteJson("{$this->api}/capture/lead-ads/linkedin/{$source->publicId()}")->assertOk();
    expect($source->fresh()->status)->toBe('disabled')
        ->and(DB::table('audit_logs')->where('action', 'lead_ads.linkedin_disabled')->count())->toBe(1);
});

it('sin webhook aprobado queda solo la revisión, y el comando revisa cada cuenta activa', function () {
    liLeadsConnection($this);
    liLeadsFake([], ['api.linkedin.test/rest/leadNotifications' => Http::response(['message' => 'Webhook not allowed for this application'], 403)]);
    $source = liLeadsEnable($this);
    expect($source->settings['webhook'])->toMatchArray(['status' => 'off'])->and($source->settings['webhook']['error'])->toContain('LinkedIn no dio permiso');

    Queue::fake([SyncLinkedInLeads::class]);
    $this->artisan('igr:lead-ads:linkedin')->assertSuccessful();
    Queue::assertPushed(SyncLinkedInLeads::class, fn (SyncLinkedInLeads $job) => $job->sourceId === $source->id && $job->workspaceId() === $this->ws->id);
});

it('lee las respuestas de LinkedIn con las claves estándar como las de Meta y sin datos sensibles', function () {
    $data = AdLeadData::fromLinkedIn(liLeadsResponse('r-1', 1_765_000_000_000), LinkedInLeads::normalizeForm(liLeadsForm()));
    expect($data->email())->toBe('luisa@example.com')->and($data->phone())->toBe('+573104445566')
        ->and($data->names())->toBe(['Luisa Fernanda', 'Gómez'])
        ->and($data->answers)->toMatchArray(['company_name' => 'Dental Andes SAS', 'servicio' => 'Ortodoncia'])->not->toHaveKey('c_dula')
        ->and($data->checkboxes)->toBe(['consent_11' => true, 'consent_12' => true])
        ->and($data->campaignId)->toBe('301234567')->and($data->adId)->toBe('701234567')->and($data->formId)->toBe('3162')
        ->and($data->leadUrn)->toBe('urn:li:leadGenFormResponse:r-1');
});

it('el reto solo firma un UUID: ya no sirve para sacar la firma de un aviso inventado (0.67.0, auditoría C1)', function () {
    liLeadsConnection($this);
    liLeadsFake([]);
    liLeadsEnable($this);
    $forged = (string) json_encode(['leadGenFormResponse' => 'urn:li:leadGenFormResponse:x', 'owner' => ['sponsoredAccount' => 507404993], 'leadAction' => 'CREATED']);

    foreach (['hmacsha256='.$forged, '{"a":1}', 'abc', str_repeat('a', 36), '890e4665-4dfe-4ab1-b689-ed553bceeed2x'] as $code) {
        $this->getJson('/webhooks/linkedin/leads?challengeCode='.urlencode($code))->assertStatus(400)->assertJsonMissingPath('challengeResponse');
    }
    // El reto real de LinkedIn sigue funcionando.
    $this->getJson('/webhooks/linkedin/leads?challengeCode=890E4665-4dfe-4ab1-b689-ed553bceeed2')->assertOk();

    // Sin el oráculo, la firma que alguien pudiera inventar no sirve: nada entra.
    $this->call('POST', '/webhooks/linkedin/leads', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => hash('sha256', $forged)], $forged)->assertForbidden();
    expect(LeadAdLead::withoutWorkspaceScope()->count())->toBe(0);
});

it('un aviso de una respuesta que LinkedIn no encuentra (404) deja solo esa fila fallida: la cuenta sigue activa (0.67.0, C1)', function () {
    liLeadsConnection($this);
    liLeadsFake([]);
    $source = liLeadsEnable($this);
    $this->refake([]);
    liLeadsFake([], ['api.linkedin.test/rest/leadFormResponses/no-existe' => Http::response(['message' => 'Not found'], 404)]);
    $body = (string) json_encode(['leadGenFormResponse' => 'urn:li:leadGenFormResponse:no-existe', 'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:507404993'], 'leadAction' => 'CREATED']);
    $this->call('POST', '/webhooks/linkedin/leads', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => hash_hmac('sha256', 'hmacsha256='.$body, 'li-secret-de-prueba'),
    ], $body)->assertOk()->assertJsonPath('queued', 1);

    expect(captureIn($this->ws, fn () => LeadAdLead::query()->sole()->status))->toBe('failed')
        ->and($source->fresh()->status)->toBe('active')
        ->and($source->fresh()->last_error)->toBeNull();
});

it('la basura con firma mala no gasta el cupo de los avisos buenos y se frena por red (0.67.0, auditoría C2)', function () {
    liLeadsConnection($this);
    liLeadsFake([]);
    liLeadsEnable($this);
    config(['igr-hooks.per_minute.linkedin' => 5, 'igr-hooks.bad_per_minute' => 20]);
    $body = (string) json_encode(['leadGenFormResponse' => 'urn:li:leadGenFormResponse:lead-0002', 'owner' => ['sponsoredAccount' => 'urn:li:sponsoredAccount:1'], 'leadAction' => 'CREATED']);
    $post = fn (string $ip, bool $good) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->call('POST', '/webhooks/linkedin/leads', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_LI_SIGNATURE' => hash_hmac('sha256', 'hmacsha256='.$body, $good ? 'li-secret-de-prueba' : 'otra'),
    ], $body);

    // 20 con firma mala desde una red: 403; la 21 ya es 429 con Retry-After.
    for ($i = 0; $i < 20; $i++) {
        $post('203.0.113.9', false)->assertForbidden();
    }
    $post('203.0.113.9', false)->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('error', 'too_many_requests');

    // Los buenos pasan, aun desde la misma red, hasta su propio tope (5 por minuto en esta prueba).
    for ($i = 0; $i < 5; $i++) {
        $post($i === 0 ? '203.0.113.9' : '198.51.100.'.$i, true)->assertOk();
    }
    $post('198.51.100.50', true)->assertStatus(429)->assertHeader('Retry-After');
});
